<?php
// ============================================================
// NeoCode POS — Service Orders API
// File    : api/service_orders.php
// Version : 2.0.0
//
// ──────────────────────────────────────────────────────────
// STATE MACHINE
// ──────────────────────────────────────────────────────────
// Allowed transitions:
//   received          → diagnosing | cancelled
//   diagnosing        → quoted | in_repair | cancelled
//   quoted            → awaiting_approval | in_repair | cancelled
//   awaiting_approval → in_repair | cancelled
//   in_repair         → repaired | cancelled
//   repaired          → delivered            (terminal OK)
//   delivered         → (terminal — CEO can force-cancel only)
//   cancelled         → (terminal)
//
// Stock operations:
//   → in_repair   : deducts stock for all catalog parts (stock_movement=service)
//   → cancelled   : returns stock if previously deducted  (stock_movement=return)
//
// ──────────────────────────────────────────────────────────
// ENDPOINTS
// ──────────────────────────────────────────────────────────
// GET    /service_orders              → list (filters: status, branch, customer, technician)
// GET    /service_orders?id=N         → single order + parts + labor + history
// POST   /service_orders              → create order (received)
// PUT    /service_orders?id=N         → update editable fields
// PUT    /service_orders?id=N&action=status → transition state
// DELETE /service_orders?id=N         → soft-cancel (CEO only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

// ── Allowed transitions map ──────────────────────────────────
const STATUS_TRANSITIONS = [
    'received' => ['diagnosing', 'cancelled'],
    'diagnosing' => ['quoted', 'in_repair', 'cancelled'],
    'quoted' => ['awaiting_approval', 'in_repair', 'cancelled'],
    'awaiting_approval' => ['in_repair', 'cancelled'],
    'in_repair' => ['repaired', 'cancelled'],
    'repaired' => ['delivered'],
    'delivered' => [],   // Terminal — CEO bypass handled explicitly
    'cancelled' => [],   // Terminal
];

// Statuses from which stock has already been deducted
const STOCK_DEDUCTED_STATUSES = ['in_repair', 'repaired', 'delivered'];

$method = getMethod();
$id = (int) getParam('id', 0);
$action = getParam('action', '');

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'service_orders');

    match (true) {
        $method === 'GET' => handleGet($db, $session, $id),
        $method === 'POST' => handleCreate($db, $session),
        $method === 'PUT' && $action === 'status' => handleTransition($db, $session, $id),
        $method === 'PUT' => handleUpdate($db, $session, $id),
        $method === 'DELETE' => handleCancel($db, $session, $id),
        default => jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405),
    };

} catch (PDOException $e) {
    error_log('[DB ERROR] service_orders.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// GET (list or single order)
// ============================================================
function handleGet(PDO $db, array $session, int $id): never
{
    if ($id) {
        // ── Single order with full detail ─────────────────────
        $stmt = $db->prepare("
            SELECT
                so.id, so.order_number, so.branch_id, b.name AS branch_name,
                so.customer_id,
                CONCAT_WS(' ', c.first_name, c.last_name) AS customer_name,
                c.phone AS customer_phone,
                so.technician_id,
                CONCAT_WS(' ', tu.name, '') AS technician_name,
                so.status, so.payment_status,
                so.total, so.amount_paid, so.balance_due,
                so.external_provider, so.external_status,
                so.received_by, so.paid_by, so.notes,
                so.created_at, so.updated_at, so.delivered_at, so.paid_at
            FROM service_orders so
            INNER JOIN branches  b  ON b.id  = so.branch_id
            LEFT  JOIN customers c  ON c.id  = so.customer_id
            LEFT  JOIN users     tu ON tu.id = so.technician_id
            WHERE so.id = ? AND so.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $order = $stmt->fetch();

        if (!$order) {
            jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
        }

        // Parts (service_order_parts)
        $partsStmt = $db->prepare("
            SELECT sop.id, sop.product_id, p.name AS product_name, p.sku,
                   sop.device_type, sop.device_brand, sop.device_model, sop.device_serial,
                   sop.device_color, sop.device_condition, sop.accessories,
                   sop.reported_issue, sop.diagnosis, sop.solution,
                   sop.description, sop.quantity, sop.unit_cost, sop.unit_price,
                   sop.line_total, sop.item_status, sop.priority, sop.created_at
            FROM service_order_parts sop
            LEFT JOIN products p ON p.id = sop.product_id
            WHERE sop.service_order_id = ?
            ORDER BY sop.priority ASC, sop.id ASC
        ");
        $partsStmt->execute([$id]);
        $order['parts'] = $partsStmt->fetchAll();

        // Labor (service_order_labor)
        $laborStmt = $db->prepare("
            SELECT id, description, technician, hours, unit_price, quantity, line_total, created_at
            FROM service_order_labor
            WHERE service_order_id = ?
            ORDER BY id ASC
        ");
        $laborStmt->execute([$id]);
        $order['labor'] = $laborStmt->fetchAll();

        // State history
        $histStmt = $db->prepare("
            SELECT id, from_status, to_status, changed_by, notes, created_at
            FROM service_order_history
            WHERE service_order_id = ?
            ORDER BY id ASC
        ");
        $histStmt->execute([$id]);
        $order['history'] = $histStmt->fetchAll();

        jsonResponse(['success' => true, 'data' => $order]);
    }

    // ── Paginated list ────────────────────────────────────────
    $where = ['so.deleted_at IS NULL'];
    $params = [];

    $status = getParam('status', '');
    $branchId = (int) getParam('branch_id', 0);
    $customerId = (int) getParam('customer_id', 0);
    $technicianId = (int) getParam('technician_id', 0);
    $search = trim(getParam('search', '') ?? '');
    $dateFrom = getParam('date_from', '');
    $dateTo = getParam('date_to', '');
    $page = max(1, (int) getParam('page', 1));
    $limit = min(100, max(1, (int) getParam('limit', 30)));
    $offset = ($page - 1) * $limit;

    if ($status) {
        $where[] = 'so.status = ?';
        $params[] = $status;
    }
    if ($branchId) {
        $where[] = 'so.branch_id = ?';
        $params[] = $branchId;
    }
    if ($customerId) {
        $where[] = 'so.customer_id = ?';
        $params[] = $customerId;
    }
    if ($technicianId) {
        $where[] = 'so.technician_id = ?';
        $params[] = $technicianId;
    }
    if ($dateFrom) {
        $where[] = 'so.created_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo) {
        $where[] = 'so.created_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }
    if ($search) {
        $like = '%' . $search . '%';
        $where[] = "(so.order_number LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ?)";
        $params = array_merge($params, [$like, $like, $like, $like]);
    }

    $whereSQL = implode(' AND ', $where);

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM service_orders so
        LEFT JOIN customers c ON c.id = so.customer_id
        WHERE {$whereSQL}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;

    $listStmt = $db->prepare("
        SELECT
            so.id, so.order_number,
            so.branch_id, b.name AS branch_name,
            so.customer_id,
            CONCAT_WS(' ', c.first_name, c.last_name) AS customer_name, c.phone AS customer_phone,
            so.technician_id, tu.name AS technician_name,
            so.status, so.payment_status,
            so.total, so.amount_paid, so.balance_due,
            so.received_by, so.created_at, so.updated_at
        FROM service_orders so
        INNER JOIN branches  b  ON b.id  = so.branch_id
        LEFT  JOIN customers c  ON c.id  = so.customer_id
        LEFT  JOIN users     tu ON tu.id = so.technician_id
        WHERE {$whereSQL}
        ORDER BY so.id DESC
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
// CREATE (status = received)
// ============================================================
function handleCreate(PDO $db, array $session): never
{
    $data = getJsonInput();

    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);

    $db->beginTransaction();
    try {
        $db->prepare("
            INSERT INTO service_orders
                (branch_id, customer_id, technician_id, status, payment_status,
                 total, amount_paid, balance_due,
                 external_provider, external_status,
                 received_by, notes)
            VALUES (?, ?, ?, 'received', 'pending', 0.00, 0.00, 0.00, ?, ?, ?, ?)
        ")->execute([
                    $branchId,
                    ($data['customer_id'] ?? null) ?: null,
                    ($data['technician_id'] ?? null) ?: null,
                    $data['external_provider'] ?? null,
                    $data['external_status'] ?? null,
                    $data['received_by'] ?? $session['username'],
                    $data['notes'] ?? null,
                ]);

        $orderId = (int) $db->lastInsertId();

        // Write initial history entry
        insertHistory($db, $orderId, null, 'received', $session, $data['notes'] ?? 'Order created');

        $db->commit();

        logAudit(
            $db,
            'SERVICE_ORDER_CREATED',
            "Order #{$orderId} created (received)",
            'service_orders',
            $orderId,
            $session['user_id']
        );

        jsonResponse([
            'success' => true,
            'message' => 'Service order created',
            'id' => $orderId,
        ], 201);

    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// ============================================================
// UPDATE (editable fields — not state)
// ============================================================
function handleUpdate(PDO $db, array $session, int $id): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Order ID required'], 400);

    $data = getJsonInput();

    // Fetch current order to verify it is not in a terminal state
    $order = fetchOrderOrFail($db, $id);
    if (in_array($order['status'], ['delivered', 'cancelled'], true)) {
        jsonResponse([
            'success' => false,
            'message' => "Cannot edit a {$order['status']} order.",
        ], 422);
    }

    $fields = [];
    $params = [];

    $editableFields = [
        'customer_id' => 'int',
        'technician_id' => 'int',
        'external_provider' => 'string',
        'external_status' => 'string',
        'received_by' => 'string',
        'notes' => 'string',
    ];

    foreach ($editableFields as $col => $type) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $val = $data[$col];
            $params[] = ($val === '' || $val === null) ? null
                : ($type === 'int' ? (int) $val : trim((string) $val));
        }
    }

    if (empty($fields)) {
        jsonResponse(['success' => false, 'message' => 'No editable fields provided'], 400);
    }

    $params[] = $id;
    $db->prepare("UPDATE service_orders SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($params);

    logAudit($db, 'SERVICE_ORDER_UPDATED', "Order #{$id} fields updated", 'service_orders', $id, $session['user_id']);
    jsonResponse(['success' => true, 'message' => 'Order updated']);
}

// ============================================================
// TRANSITION state machine
// PUT ?id=N&action=status   body: { "status": "...", "notes": "..." }
// ============================================================
function handleTransition(PDO $db, array $session, int $id): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Order ID required'], 400);

    $data = getJsonInput();
    $newStatus = trim($data['status'] ?? '');
    $notes = $data['notes'] ?? null;

    if ($newStatus === '') {
        jsonResponse(['success' => false, 'message' => '"status" is required in body'], 400);
    }

    $db->beginTransaction();
    try {
        // Lock the row
        $lockStmt = $db->prepare("SELECT * FROM service_orders WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $lockStmt->execute([$id]);
        $order = $lockStmt->fetch();

        if (!$order) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
        }

        $currentStatus = $order['status'];

        // ── CEO can force-cancel a delivered order ────────────
        if ($currentStatus === 'delivered' && $newStatus === 'cancelled') {
            requireCEO($session);
        }

        // ── Validate transition ───────────────────────────────
        $allowed = STATUS_TRANSITIONS[$currentStatus] ?? [];

        if (!in_array($newStatus, $allowed, true)) {
            $db->rollBack();
            jsonResponse([
                'success' => false,
                'message' => "Cannot transition from '{$currentStatus}' to '{$newStatus}'.",
                'allowed' => $allowed,
            ], 422);
        }

        // ── Stock operations ──────────────────────────────────

        // Entering in_repair → deduct catalog parts from stock
        if ($newStatus === 'in_repair') {
            deductPartsStock($db, $order, $session);
        }

        // Cancelling from a stock-deducted status → return parts
        if ($newStatus === 'cancelled' && in_array($currentStatus, STOCK_DEDUCTED_STATUSES, true)) {
            returnPartsStock($db, $order, $session);
        }

        // ── Update order status ───────────────────────────────
        $extraFields = '';
        if ($newStatus === 'delivered') {
            $extraFields = ', delivered_at = NOW()';
        }

        $db->prepare("UPDATE service_orders SET status = ?, updated_at = NOW() {$extraFields} WHERE id = ?")
            ->execute([$newStatus, $id]);

        // ── Write history entry ───────────────────────────────
        insertHistory($db, $id, $currentStatus, $newStatus, $session, $notes);

        $db->commit();

        logAudit(
            $db,
            'SERVICE_ORDER_STATUS',
            "Order #{$id}: {$currentStatus} → {$newStatus}",
            'service_orders',
            $id,
            $session['user_id']
        );

        jsonResponse([
            'success' => true,
            'message' => "Order transitioned to '{$newStatus}'",
            'from' => $currentStatus,
            'to' => $newStatus,
        ]);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// CANCEL / soft-delete (CEO only)
// ============================================================
function handleCancel(PDO $db, array $session, int $id): never
{
    requireCEO($session);

    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Order ID required'], 400);

    $db->beginTransaction();
    try {
        $lockStmt = $db->prepare("SELECT * FROM service_orders WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $lockStmt->execute([$id]);
        $order = $lockStmt->fetch();

        if (!$order) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
        }

        if ($order['status'] === 'delivered') {
            $db->rollBack();
            jsonResponse([
                'success' => false,
                'message' => 'Cannot delete a delivered order. Use status transition to cancel instead.',
            ], 422);
        }

        // Return stock if parts were deducted
        if (in_array($order['status'], STOCK_DEDUCTED_STATUSES, true)) {
            returnPartsStock($db, $order, $session);
        }

        $db->prepare("UPDATE service_orders SET deleted_at = NOW(), status = 'cancelled' WHERE id = ?")
            ->execute([$id]);

        insertHistory($db, $id, $order['status'], 'cancelled', $session, 'Force-deleted by CEO');

        $db->commit();

        logAudit($db, 'SERVICE_ORDER_DELETED', "Order #{$id} force-deleted by CEO", 'service_orders', $id, $session['user_id']);
        jsonResponse(['success' => true, 'message' => 'Service order deleted']);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// INTERNAL: recalculate service order total from parts + labor
// Call INSIDE an open transaction.
// ============================================================
function recalculateOrderTotal(PDO $db, int $orderId): float
{
    $partTotal = (float) $db->prepare("
        SELECT COALESCE(SUM(line_total), 0) FROM service_order_parts WHERE service_order_id = ?
    ")->execute([$orderId]) ? $db->query("SELECT COALESCE(SUM(line_total), 0) FROM service_order_parts WHERE service_order_id = {$orderId}")->fetchColumn() : 0;

    // Use proper prepared for accuracy
    $partStmt = $db->prepare("SELECT COALESCE(SUM(line_total), 0) FROM service_order_parts WHERE service_order_id = ?");
    $partStmt->execute([$orderId]);
    $partsTotal = (float) $partStmt->fetchColumn();

    $laborStmt = $db->prepare("SELECT COALESCE(SUM(line_total), 0) FROM service_order_labor WHERE service_order_id = ?");
    $laborStmt->execute([$orderId]);
    $laborTotal = (float) $laborStmt->fetchColumn();

    $total = $partsTotal + $laborTotal;

    $db->prepare("
        UPDATE service_orders
        SET total       = ?,
            balance_due = GREATEST(0.00, ? - amount_paid)
        WHERE id = ?
    ")->execute([$total, $total, $orderId]);

    return $total;
}

// ============================================================
// INTERNAL: deduct catalog-part stock when entering in_repair
// Runs inside the caller's transaction.
// ============================================================
function deductPartsStock(PDO $db, array $order, array $session): void
{
    $partsStmt = $db->prepare("
        SELECT sop.id, sop.product_id, sop.quantity
        FROM service_order_parts sop
        WHERE sop.service_order_id = ?
          AND sop.product_id IS NOT NULL
          AND sop.item_status NOT IN ('cancelled')
    ");
    $partsStmt->execute([$order['id']]);
    $parts = $partsStmt->fetchAll();

    foreach ($parts as $part) {
        // Lock inventory row
        $lockStmt = $db->prepare("SELECT stock FROM products WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$part['product_id']]);
        $product = $lockStmt->fetch();

        if (!$product)
            continue;

        $stockBefore = (float) $product['stock'];
        $qty = (float) $part['quantity'];
        $stockAfter = $stockBefore - $qty;

        if ($stockAfter < 0) {
            // Non-blocking: allow negative stock but flag it
            error_log("[STOCK WARN] Product #{$part['product_id']} would go negative on order #{$order['id']}");
        }

        $db->prepare("UPDATE products SET stock = ? WHERE id = ?")
            ->execute([$stockAfter, $part['product_id']]);

        // Record stock movement
        $db->prepare("
            INSERT INTO stock_movements
                (product_id, branch_id, movement_type, quantity,
                 stock_before, stock_after, reference_type, reference_id, notes, created_by)
            VALUES (?, ?, 'service', ?, ?, ?, 'service_orders', ?, ?, ?)
        ")->execute([
                    $part['product_id'],
                    $order['branch_id'],
                    number_format(-$qty, 4, '.', ''),
                    number_format($stockBefore, 4, '.', ''),
                    number_format($stockAfter, 4, '.', ''),
                    $order['id'],
                    "Parts deducted — order #{$order['id']} entered in_repair",
                    $session['username'],
                ]);

        // Mark part as installed
        $db->prepare("UPDATE service_order_parts SET item_status = 'installed' WHERE id = ?")
            ->execute([$part['id']]);
    }
}

// ============================================================
// INTERNAL: return parts stock on cancellation
// Runs inside the caller's transaction.
// ============================================================
function returnPartsStock(PDO $db, array $order, array $session): void
{
    $partsStmt = $db->prepare("
        SELECT sop.id, sop.product_id, sop.quantity
        FROM service_order_parts sop
        WHERE sop.service_order_id = ?
          AND sop.product_id IS NOT NULL
          AND sop.item_status = 'installed'
    ");
    $partsStmt->execute([$order['id']]);
    $parts = $partsStmt->fetchAll();

    foreach ($parts as $part) {
        $lockStmt = $db->prepare("SELECT stock FROM products WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$part['product_id']]);
        $product = $lockStmt->fetch();

        if (!$product)
            continue;

        $stockBefore = (float) $product['stock'];
        $qty = (float) $part['quantity'];
        $stockAfter = $stockBefore + $qty;

        $db->prepare("UPDATE products SET stock = ? WHERE id = ?")
            ->execute([$stockAfter, $part['product_id']]);

        $db->prepare("
            INSERT INTO stock_movements
                (product_id, branch_id, movement_type, quantity,
                 stock_before, stock_after, reference_type, reference_id, notes, created_by)
            VALUES (?, ?, 'return', ?, ?, ?, 'service_orders', ?, ?, ?)
        ")->execute([
                    $part['product_id'],
                    $order['branch_id'],
                    number_format($qty, 4, '.', ''),
                    number_format($stockBefore, 4, '.', ''),
                    number_format($stockAfter, 4, '.', ''),
                    $order['id'],
                    "Parts returned — order #{$order['id']} cancelled",
                    $session['username'],
                ]);

        $db->prepare("UPDATE service_order_parts SET item_status = 'cancelled' WHERE id = ?")
            ->execute([$part['id']]);
    }
}

// ============================================================
// INTERNAL: write one row to service_order_history
// ============================================================
function insertHistory(
    PDO $db,
    int $orderId,
    ?string $fromStatus,
    string $toStatus,
    array $session,
    ?string $notes = null
): void {
    $db->prepare("
        INSERT INTO service_order_history
            (service_order_id, from_status, to_status, user_id, changed_by, notes)
        VALUES (?, ?, ?, ?, ?, ?)
    ")->execute([
                $orderId,
                $fromStatus,
                $toStatus,
                $session['user_id'],
                $session['username'],
                $notes,
            ]);
}

// ============================================================
// INTERNAL: fetch order or respond 404
// ============================================================
function fetchOrderOrFail(PDO $db, int $id): array
{
    $stmt = $db->prepare("SELECT * FROM service_orders WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $order = $stmt->fetch();

    if (!$order) {
        jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
    }

    return $order;
}
