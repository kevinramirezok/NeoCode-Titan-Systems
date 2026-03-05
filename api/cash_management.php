<?php
// ============================================================
// NeoCode POS — Cash Management API
// File    : api/cash_management.php
// Version : 2.0.0
//
// Handles cash shift lifecycle + manual cash in/out movements.
// All money movements write to cash_transactions (immutable ledger).
//
// ──────────────────────────────────────────────────────────
// ENDPOINTS
// ──────────────────────────────────────────────────────────
// GET    /cash_management/shift           → current open shift for branch
// GET    /cash_management/shift?id=N      → closed shift detail + transactions
// GET    /cash_management/shifts          → paginated shift history
// POST   /cash_management?action=open     → open a new shift
// POST   /cash_management?action=close    → close shift (expected vs actual)
// POST   /cash_management?action=cash_in  → manual cash in (e.g. loan)
// POST   /cash_management?action=cash_out → expense / cash out
// GET    /cash_management?action=summary  → daily summary (totals by method)
// GET    /cash_management?action=transactions → paginated cash_transactions
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$action = getParam('action', '');
$id = (int) getParam('id', 0);

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'cash_management');

    // Dispatch
    if ($method === 'GET') {
        match ($action) {
            'summary' => handleSummary($db, $session),
            'transactions' => handleTransactions($db, $session),
            'shifts' => handleShiftHistory($db, $session),
            default => handleGetShift($db, $session, $id),
        };
    }

    if ($method === 'POST') {
        match ($action) {
            'open' => handleOpen($db, $session),
            'close' => handleClose($db, $session),
            'cash_in' => handleCashIn($db, $session),
            'cash_out' => handleCashOut($db, $session),
            default => jsonResponse(['success' => false, 'message' => "Unknown action: {$action}"], 400),
        };
    }

    jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);

} catch (PDOException $e) {
    error_log('[DB ERROR] cash_management.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// GET current open shift (or specific closed shift by id)
// ============================================================
function handleGetShift(PDO $db, array $session, int $id): never
{
    $branchId = (int) ($session['branch_id'] ?? getParam('branch_id', 1) ?? 1);

    if ($id) {
        $stmt = $db->prepare("
            SELECT cs.*, u.name AS user_name
            FROM cash_shifts cs
            LEFT JOIN users u ON u.id = cs.user_id
            WHERE cs.id = ?
        ");
        $stmt->execute([$id]);
        $shift = $stmt->fetch();

        if (!$shift)
            jsonResponse(['success' => false, 'message' => 'Shift not found'], 404);

        // Include transaction summary for this shift
        $shift['transactions_summary'] = shiftTransactionSummary($db, $id);
        jsonResponse(['success' => true, 'data' => $shift]);
    }

    $stmt = $db->prepare("
        SELECT cs.*, u.name AS user_name
        FROM cash_shifts cs
        LEFT JOIN users u ON u.id = cs.user_id
        WHERE cs.branch_id = ? AND cs.status = 'open'
        ORDER BY cs.id DESC LIMIT 1
    ");
    $stmt->execute([$branchId]);
    $shift = $stmt->fetch();

    jsonResponse([
        'success' => true,
        'open_shift' => $shift ?: null,
        'has_open' => (bool) $shift,
    ]);
}

// ============================================================
// GET paginated shift history
// ============================================================
function handleShiftHistory(PDO $db, array $session): never
{
    $branchId = (int) getParam('branch_id', $session['branch_id'] ?? 1);
    $status = getParam('status', '');
    $dateFrom = getParam('date_from', '');
    $dateTo = getParam('date_to', '');
    $page = max(1, (int) getParam('page', 1));
    $limit = min(100, max(1, (int) getParam('limit', 30)));
    $offset = ($page - 1) * $limit;

    $where = ['cs.branch_id = ?'];
    $params = [$branchId];

    if ($status) {
        $where[] = 'cs.status = ?';
        $params[] = $status;
    }
    if ($dateFrom) {
        $where[] = 'cs.opened_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo) {
        $where[] = 'cs.opened_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }

    $whereSQL = implode(' AND ', $where);
    $countStmt = $db->prepare("SELECT COUNT(*) FROM cash_shifts cs WHERE {$whereSQL}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;

    $listStmt = $db->prepare("
        SELECT cs.id, cs.branch_id, cs.user_id, cs.opened_by, cs.closed_by,
               cs.status, cs.opening_fund, cs.expected_cash, cs.actual_cash,
               cs.difference, cs.total_sales, cs.total_cash_in, cs.total_cash_out,
               cs.opened_at, cs.closed_at
        FROM cash_shifts cs
        WHERE {$whereSQL}
        ORDER BY cs.id DESC
        LIMIT ? OFFSET ?
    ");
    $listStmt->execute($params);

    jsonResponse([
        'success' => true,
        'data' => $listStmt->fetchAll(),
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => (int) ceil($total / $limit),
        ],
    ]);
}

// ============================================================
// OPEN shift
// POST /cash_management?action=open   body: { branch_id?, opening_fund?, notes? }
// ============================================================
function handleOpen(PDO $db, array $session): never
{
    $data = getJsonInput();
    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);
    $fund = round((float) ($data['opening_fund'] ?? 0), 2);

    // Enforce: only one open shift per branch
    $existsStmt = $db->prepare("SELECT id FROM cash_shifts WHERE branch_id = ? AND status = 'open' LIMIT 1");
    $existsStmt->execute([$branchId]);
    $existing = $existsStmt->fetch();

    if ($existing) {
        jsonResponse([
            'success' => false,
            'message' => "Branch already has an open shift (id={$existing['id']}). Close it first.",
            'shift_id' => $existing['id'],
        ], 409);
    }

    $db->beginTransaction();
    try {
        $db->prepare("
            INSERT INTO cash_shifts (branch_id, user_id, opened_by, status, opening_fund, expected_cash)
            VALUES (?, ?, ?, 'open', ?, ?)
        ")->execute([$branchId, $session['user_id'], $session['username'], $fund, $fund]);

        $shiftId = (int) $db->lastInsertId();

        // Record opening fund as cash_in
        if ($fund > 0) {
            $db->prepare("
                INSERT INTO cash_transactions
                    (branch_id, cash_shift_id, transaction_type, amount, method,
                     reference_type, reference_id, description, registered_by)
                VALUES (?, ?, 'cash_in', ?, 'cash', 'cash_shifts', ?, 'Opening fund', ?)
            ")->execute([$branchId, $shiftId, $fund, $shiftId, $session['username']]);
        }

        $db->commit();

        logAudit($db, 'SHIFT_OPENED', "Shift #{$shiftId} opened with fund={$fund}", 'cash_shifts', $shiftId, $session['user_id']);

        jsonResponse([
            'success' => true,
            'message' => 'Cash shift opened',
            'shift_id' => $shiftId,
        ], 201);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// CLOSE shift
// POST /cash_management?action=close
// body: { shift_id, actual_cash, notes? }
// ============================================================
function handleClose(PDO $db, array $session): never
{
    $data = getJsonInput();
    $shiftId = (int) ($data['shift_id'] ?? 0);

    if (!$shiftId)
        jsonResponse(['success' => false, 'message' => 'shift_id is required'], 400);

    $db->beginTransaction();
    try {
        $lockStmt = $db->prepare("SELECT * FROM cash_shifts WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$shiftId]);
        $shift = $lockStmt->fetch();

        if (!$shift) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Shift not found'], 404);
        }
        if ($shift['status'] === 'closed') {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Shift already closed'], 409);
        }

        $actualCash = isset($data['actual_cash']) ? round((float) $data['actual_cash'], 2) : null;
        $expectedCash = (float) $shift['expected_cash'];
        $difference = $actualCash !== null ? round($actualCash - $expectedCash, 2) : null;

        $db->prepare("
            UPDATE cash_shifts
            SET status      = 'closed',
                closed_by   = ?,
                actual_cash = ?,
                difference  = ?,
                notes       = CONCAT_WS(' | ', notes, ?),
                closed_at   = NOW()
            WHERE id = ?
        ")->execute([
                    $session['username'],
                    $actualCash,
                    $difference,
                    $data['notes'] ?? null,
                    $shiftId,
                ]);

        $db->commit();

        logAudit(
            $db,
            'SHIFT_CLOSED',
            "Shift #{$shiftId} closed. Expected={$expectedCash}, Actual={$actualCash}, Diff={$difference}",
            'cash_shifts',
            $shiftId,
            $session['user_id']
        );

        jsonResponse([
            'success' => true,
            'message' => 'Cash shift closed',
            'shift_id' => $shiftId,
            'expected_cash' => $expectedCash,
            'actual_cash' => $actualCash,
            'difference' => $difference,
            'summary' => shiftTransactionSummary($db, $shiftId),
        ]);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// CASH IN (manual deposit: loan, fund transfer, etc.)
// POST /cash_management?action=cash_in
// body: { shift_id?, branch_id?, amount, method, description, reference? }
// ============================================================
function handleCashIn(PDO $db, array $session): never
{
    $data = getJsonInput();
    $amount = round((float) ($data['amount'] ?? 0), 2);

    if ($amount <= 0)
        jsonResponse(['success' => false, 'message' => 'Amount must be positive'], 400);

    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);
    $shiftId = resolveShift($db, $branchId, $data);

    $db->beginTransaction();
    try {
        $db->prepare("
            INSERT INTO cash_transactions
                (branch_id, cash_shift_id, transaction_type, amount, method,
                 reference_type, reference_id, description, registered_by)
            VALUES (?, ?, 'cash_in', ?, ?, 'cash_shifts', ?, ?, ?)
        ")->execute([
                    $branchId,
                    $shiftId,
                    $amount,
                    $data['method'] ?? 'cash',
                    $shiftId,
                    $data['description'] ?? 'Manual cash in',
                    $session['username'],
                ]);

        // Update shift
        if ($shiftId) {
            $db->prepare("
                UPDATE cash_shifts
                SET total_cash_in = total_cash_in + ?,
                    expected_cash = expected_cash + ?
                WHERE id = ?
            ")->execute([$amount, $amount, $shiftId]);
        }

        $db->commit();

        logAudit($db, 'CASH_IN', "Cash in: {$amount}", 'cash_transactions', null, $session['user_id']);
        jsonResponse(['success' => true, 'message' => 'Cash in recorded', 'amount' => $amount]);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// CASH OUT (expense)
// POST /cash_management?action=cash_out
// body: { shift_id?, branch_id?, amount, method, concept, description?, category? }
// ============================================================
function handleCashOut(PDO $db, array $session): never
{
    $data = getJsonInput();
    $amount = round((float) ($data['amount'] ?? 0), 2);
    $concept = trim($data['concept'] ?? '');

    if ($amount <= 0)
        jsonResponse(['success' => false, 'message' => 'Amount must be positive'], 400);
    if ($concept === '')
        jsonResponse(['success' => false, 'message' => 'Concept is required'], 400);

    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);
    $shiftId = resolveShift($db, $branchId, $data);
    $method = $data['method'] ?? 'cash';

    $db->beginTransaction();
    try {
        // Write to cash_outs expense table
        $db->prepare("
            INSERT INTO cash_outs (branch_id, concept, category, description, amount, method, registered_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
                    $branchId,
                    $concept,
                    $data['category'] ?? null,
                    $data['description'] ?? null,
                    $amount,
                    $method,
                    $session['username'],
                ]);

        $outId = (int) $db->lastInsertId();

        // Write immutable cash transaction (negative amount = outflow)
        $db->prepare("
            INSERT INTO cash_transactions
                (branch_id, cash_shift_id, transaction_type, amount, method,
                 reference_type, reference_id, description, registered_by)
            VALUES (?, ?, 'cash_out', ?, ?, 'cash_outs', ?, ?, ?)
        ")->execute([
                    $branchId,
                    $shiftId,
                    -$amount,
                    $method,
                    $outId,
                    $concept,
                    $session['username'],
                ]);

        // Update shift
        if ($shiftId) {
            $db->prepare("
                UPDATE cash_shifts
                SET total_cash_out = total_cash_out + ?,
                    expected_cash  = GREATEST(0, expected_cash - ?)
                WHERE id = ?
            ")->execute([$amount, $amount, $shiftId]);
        }

        $db->commit();

        logAudit($db, 'CASH_OUT', "Cash out: {$concept} — {$amount}", 'cash_outs', $outId, $session['user_id']);
        jsonResponse([
            'success' => true,
            'message' => 'Cash out recorded',
            'amount' => $amount,
            'cash_out_id' => $outId,
        ], 201);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// SUMMARY (live report of current or specified shift/date)
// GET /cash_management?action=summary&branch_id=N&date=YYYY-MM-DD
// ============================================================
function handleSummary(PDO $db, array $session): never
{
    $branchId = (int) getParam('branch_id', $session['branch_id'] ?? 1);
    $date = getParam('date', date('Y-m-d'));
    $shiftId = (int) getParam('shift_id', 0);

    $where = ['ct.branch_id = ?'];
    $params = [$branchId];

    if ($shiftId) {
        $where[] = 'ct.cash_shift_id = ?';
        $params[] = $shiftId;
    } else {
        $where[] = 'DATE(ct.created_at) = ?';
        $params[] = $date;
    }

    $whereSQL = implode(' AND ', $where);

    // Totals by method
    $methodStmt = $db->prepare("
        SELECT method,
               COALESCE(SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END), 0)  AS total_in,
               COALESCE(SUM(CASE WHEN amount < 0 THEN ABS(amount) ELSE 0 END), 0) AS total_out,
               COALESCE(SUM(amount), 0) AS net
        FROM cash_transactions ct
        WHERE {$whereSQL}
        GROUP BY method
        ORDER BY method
    ");
    $methodStmt->execute($params);
    $byMethod = $methodStmt->fetchAll();

    // Totals by type
    $typeStmt = $db->prepare("
        SELECT transaction_type,
               COUNT(*) AS count,
               COALESCE(SUM(amount), 0) AS total
        FROM cash_transactions ct
        WHERE {$whereSQL}
        GROUP BY transaction_type
        ORDER BY transaction_type
    ");
    $typeStmt->execute($params);
    $byType = $typeStmt->fetchAll();

    // Net
    $netStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM cash_transactions ct WHERE {$whereSQL}");
    $netStmt->execute($params);
    $netTotal = (float) $netStmt->fetchColumn();

    // Current open shift for branch
    $shiftStmt = $db->prepare("SELECT id, opening_fund, expected_cash, total_sales, total_cash_in, total_cash_out, opened_at FROM cash_shifts WHERE branch_id = ? AND status = 'open' LIMIT 1");
    $shiftStmt->execute([$branchId]);
    $currentShift = $shiftStmt->fetch() ?: null;

    jsonResponse([
        'success' => true,
        'date' => $date,
        'branch_id' => $branchId,
        'net_total' => round($netTotal, 2),
        'by_method' => $byMethod,
        'by_type' => $byType,
        'current_shift' => $currentShift,
    ]);
}

// ============================================================
// TRANSACTIONS — paginated cash_transactions log
// GET /cash_management?action=transactions
// ============================================================
function handleTransactions(PDO $db, array $session): never
{
    $branchId = (int) getParam('branch_id', $session['branch_id'] ?? 1);
    $shiftId = (int) getParam('shift_id', 0);
    $type = getParam('type', '');
    $method = getParam('method', '');
    $dateFrom = getParam('date_from', '');
    $dateTo = getParam('date_to', '');
    $page = max(1, (int) getParam('page', 1));
    $limit = min(200, max(1, (int) getParam('limit', 50)));
    $offset = ($page - 1) * $limit;

    $where = ['ct.branch_id = ?'];
    $params = [$branchId];

    if ($shiftId) {
        $where[] = 'ct.cash_shift_id = ?';
        $params[] = $shiftId;
    }
    if ($type) {
        $where[] = 'ct.transaction_type = ?';
        $params[] = $type;
    }
    if ($method) {
        $where[] = 'ct.method = ?';
        $params[] = $method;
    }
    if ($dateFrom) {
        $where[] = 'ct.created_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo) {
        $where[] = 'ct.created_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }

    $whereSQL = implode(' AND ', $where);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM cash_transactions ct WHERE {$whereSQL}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;

    $listStmt = $db->prepare("
        SELECT ct.id, ct.cash_shift_id, ct.transaction_type, ct.amount, ct.method,
               ct.reference_type, ct.reference_id, ct.description, ct.registered_by, ct.created_at
        FROM cash_transactions ct
        WHERE {$whereSQL}
        ORDER BY ct.id DESC
        LIMIT ? OFFSET ?
    ");
    $listStmt->execute($params);

    jsonResponse([
        'success' => true,
        'data' => $listStmt->fetchAll(),
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => (int) ceil($total / $limit),
        ],
    ]);
}

// ============================================================
// INTERNAL: transaction summary for a shift
// ============================================================
function shiftTransactionSummary(PDO $db, int $shiftId): array
{
    $stmt = $db->prepare("
        SELECT transaction_type, method,
               COUNT(*)          AS count,
               SUM(amount)       AS total
        FROM cash_transactions
        WHERE cash_shift_id = ?
        GROUP BY transaction_type, method
        ORDER BY transaction_type, method
    ");
    $stmt->execute([$shiftId]);
    return $stmt->fetchAll();
}

// ============================================================
// INTERNAL: resolve shift_id from request or open shift
// Returns null if no shift tracking required
// ============================================================
function resolveShift(PDO $db, int $branchId, array $data): ?int
{
    if (!empty($data['shift_id']))
        return (int) $data['shift_id'];

    $stmt = $db->prepare("SELECT id FROM cash_shifts WHERE branch_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$branchId]);
    $shift = $stmt->fetch();

    return $shift ? (int) $shift['id'] : null;
}
