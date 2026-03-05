<?php
// ============================================================
// NeoCode POS — Reports API
// File    : api/reports.php   Version : 2.0.0
//
// ACCESS:
//   consolidated   → CEO / admin only
//   All others     → CEO/admin (global) | manager (own branch)
//
// ENDPOINTS
// GET /reports?type=consolidated     CEO multi-branch overview
// GET /reports?type=sales            Sales detail report
// GET /reports?type=services         Service orders report
// GET /reports?type=inventory        Stock movement report
// GET /reports?type=cash_shifts      Shift reconciliation report
// GET /reports?type=technician       Technician performance report
//
// COMMON QUERY PARAMS
//   start_date=YYYY-MM-DD  end_date=YYYY-MM-DD
//   branch_id=N  (CEO/admin override)
//   page=N  limit=N
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

if (getMethod() !== 'GET')
    jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);

try {
    $db = getConnection();
    $session = requireAuth($db);

    if (!in_array($session['role'], ['ceo', 'admin', 'manager'], true))
        jsonResponse(['success' => false, 'message' => 'Insufficient permissions'], 403);

    checkRateLimit($db, 60, 'reports');

    $type = getParam('type', 'consolidated');
    $branchId = resolveReportBranch($session, $type);
    $startDate = getParam('start_date', date('Y-m-01'));
    $endDate = getParam('end_date', date('Y-m-d'));
    $page = max(1, (int) getParam('page', 1));
    $limit = min(500, max(1, (int) getParam('limit', 100)));

    // Validate dates
    if (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)
    )
        jsonResponse(['success' => false, 'message' => 'Invalid date format. Use YYYY-MM-DD'], 400);

    $dateRange = [
        'start' => $startDate . ' 00:00:00',
        'end' => $endDate . ' 23:59:59',
    ];

    $reportFns = [
        'consolidated' => fn() => reportConsolidated($db, $session, $dateRange),
        'sales' => fn() => reportSales($db, $branchId, $dateRange, $page, $limit),
        'services' => fn() => reportServices($db, $branchId, $dateRange, $page, $limit),
        'inventory' => fn() => reportInventory($db, $branchId, $dateRange, $page, $limit),
        'cash_shifts' => fn() => reportCashShifts($db, $branchId, $dateRange, $page, $limit),
        'technician' => fn() => reportTechnician($db, $branchId, $dateRange),
    ];

    if (!isset($reportFns[$type]))
        jsonResponse(['success' => false, 'message' => "Unknown report type: {$type}"], 400);

    $data = ($reportFns[$type])();

    jsonResponse([
        'success' => true,
        'type' => $type,
        'filters' => ['start_date' => $startDate, 'end_date' => $endDate, 'branch_id' => $branchId],
        'generated_at' => date('Y-m-d H:i:s'),
        'data' => $data,
    ]);

} catch (PDOException $e) {
    error_log('[DB ERROR] reports.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ── Branch scope enforcement ─────────────────────────────────
function resolveReportBranch(array $session, string $type): ?int
{
    // consolidated is CEO/admin only, already checked below
    if ($type === 'consolidated') {
        if (!in_array($session['role'], ['ceo', 'admin'], true))
            jsonResponse(['success' => false, 'message' => 'Report "consolidated" requires CEO or admin role'], 403);
        $override = (int) getParam('branch_id', 0);
        return $override ?: null; // null = all branches
    }
    if (in_array($session['role'], ['ceo', 'admin'], true)) {
        $override = (int) getParam('branch_id', 0);
        return $override ?: null;
    }
    return (int) ($session['branch_id'] ?? 1); // manager enforced
}

function branchWhere(?int $branchId, string $col = 'branch_id'): array
{
    return $branchId !== null
        ? ['sql' => " AND {$col} = ?", 'params' => [$branchId]]
        : ['sql' => '', 'params' => []];
}

// ── REPORT: Consolidated multi-branch (CEO/admin) ────────────
// Single response with per-branch breakdown + global totals
function reportConsolidated(PDO $db, array $session, array $dr): array
{
    // Sales per branch
    $salesStmt = $db->prepare("
        SELECT b.id AS branch_id, b.name AS branch_name,
               COUNT(s.id)               AS total_sales,
               COALESCE(SUM(s.subtotal),0) AS subtotal,
               COALESCE(SUM(s.discount),0) AS discounts,
               COALESCE(SUM(s.tax_amount),0) AS taxes,
               COALESCE(SUM(s.total),0)    AS total_revenue,
               COALESCE(SUM(s.amount_paid),0) AS collected,
               COALESCE(SUM(s.balance_due),0) AS outstanding
        FROM branches b
        LEFT JOIN sales s ON s.branch_id=b.id
            AND s.status!='cancelled' AND s.deleted_at IS NULL
            AND s.created_at BETWEEN ? AND ?
        GROUP BY b.id,b.name
        ORDER BY total_revenue DESC
    ");
    $salesStmt->execute([$dr['start'], $dr['end']]);
    $salesRows = $salesStmt->fetchAll();

    // Service orders per branch
    $svcStmt = $db->prepare("
        SELECT b.id AS branch_id,
               COUNT(so.id)                 AS total_orders,
               COALESCE(SUM(so.total),0)    AS service_revenue,
               COALESCE(SUM(so.amount_paid),0) AS service_collected,
               COALESCE(SUM(CASE WHEN so.status='delivered' THEN 1 ELSE 0 END),0) AS delivered,
               COALESCE(SUM(CASE WHEN so.status='cancelled' THEN 1 ELSE 0 END),0) AS cancelled
        FROM branches b
        LEFT JOIN service_orders so ON so.branch_id=b.id
            AND so.deleted_at IS NULL
            AND so.created_at BETWEEN ? AND ?
        GROUP BY b.id
        ORDER BY b.id
    ");
    $svcStmt->execute([$dr['start'], $dr['end']]);
    $svcRows = $svcStmt->fetchAll();
    $svcByBranch = array_column($svcRows, null, 'branch_id');

    // Cash out per branch
    $outStmt = $db->prepare("
        SELECT branch_id,
               COALESCE(SUM(amount),0) AS total_expenses
        FROM cash_outs
        WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?
        GROUP BY branch_id
    ");
    $outStmt->execute([$dr['start'], $dr['end']]);
    $outByBranch = array_column($outStmt->fetchAll(), null, 'branch_id');

    // Shift discrepancies per branch
    $shiftStmt = $db->prepare("
        SELECT branch_id,
               COUNT(*)                        AS total_shifts,
               COALESCE(SUM(difference),0)     AS total_difference,
               COALESCE(AVG(difference),0)     AS avg_difference
        FROM cash_shifts
        WHERE status='closed' AND closed_at BETWEEN ? AND ?
        GROUP BY branch_id
    ");
    $shiftStmt->execute([$dr['start'], $dr['end']]);
    $shiftByBranch = array_column($shiftStmt->fetchAll(), null, 'branch_id');

    // Merge
    $branches = [];
    $globalTotals = ['revenue' => 0, 'service_revenue' => 0, 'collected' => 0, 'expenses' => 0, 'net' => 0];

    foreach ($salesRows as $sr) {
        $bid = $sr['branch_id'];
        $svc = $svcByBranch[$bid] ?? [];
        $out = $outByBranch[$bid] ?? [];
        $shift = $shiftByBranch[$bid] ?? [];

        $revenue = (float) $sr['total_revenue'] + (float) ($svc['service_revenue'] ?? 0);
        $collected = (float) $sr['collected'] + (float) ($svc['service_collected'] ?? 0);
        $expenses = (float) ($out['total_expenses'] ?? 0);
        $net = $revenue - $expenses;

        $branches[] = [
            'branch_id' => $bid,
            'branch_name' => $sr['branch_name'],
            'sales' => [
                'count' => (int) $sr['total_sales'],
                'subtotal' => round((float) $sr['subtotal'], 2),
                'discounts' => round((float) $sr['discounts'], 2),
                'taxes' => round((float) $sr['taxes'], 2),
                'revenue' => round((float) $sr['total_revenue'], 2),
                'collected' => round((float) $sr['collected'], 2),
                'outstanding' => round((float) $sr['outstanding'], 2),
            ],
            'services' => [
                'count' => (int) ($svc['total_orders'] ?? 0),
                'revenue' => round((float) ($svc['service_revenue'] ?? 0), 2),
                'collected' => round((float) ($svc['service_collected'] ?? 0), 2),
                'delivered' => (int) ($svc['delivered'] ?? 0),
                'cancelled' => (int) ($svc['cancelled'] ?? 0),
            ],
            'cash_shifts' => [
                'count' => (int) ($shift['total_shifts'] ?? 0),
                'total_difference' => round((float) ($shift['total_difference'] ?? 0), 2),
                'avg_difference' => round((float) ($shift['avg_difference'] ?? 0), 2),
            ],
            'expenses' => round($expenses, 2),
            'total_revenue' => round($revenue, 2),
            'total_collected' => round($collected, 2),
            'net_result' => round($net, 2),
        ];

        $globalTotals['revenue'] += $revenue;
        $globalTotals['service_revenue'] += (float) ($svc['service_revenue'] ?? 0);
        $globalTotals['collected'] += $collected;
        $globalTotals['expenses'] += $expenses;
        $globalTotals['net'] += $net;
    }

    // Chart: stacked bar (revenue vs expenses per branch)
    $chart = [
        'labels' => array_column($branches, 'branch_name'),
        'datasets' => [
            ['label' => 'Ingresos Totales', 'data' => array_map(fn($b) => $b['total_revenue'], $branches)],
            ['label' => 'Gastos', 'data' => array_map(fn($b) => $b['expenses'], $branches)],
            ['label' => 'Neto', 'data' => array_map(fn($b) => $b['net_result'], $branches)],
        ],
    ];

    return [
        'chart' => $chart,
        'global_totals' => array_map(fn($v) => round($v, 2), $globalTotals),
        'branches' => $branches,
    ];
}

// ── REPORT: Sales detail ─────────────────────────────────────
function reportSales(PDO $db, ?int $branchId, array $dr, int $page, int $limit): array
{
    $bw = branchWhere($branchId, 's.branch_id');
    $params = [$dr['start'], $dr['end'], ...$bw['params']];

    $where = "s.deleted_at IS NULL AND s.created_at BETWEEN ? AND ? {$bw['sql']}";

    $countStmt = $db->prepare("SELECT COUNT(*) FROM sales s WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $limit;
    $params2 = [...$params, $limit, $offset];

    $stmt = $db->prepare("
        SELECT s.id, s.branch_id, b.name AS branch_name,
               CONCAT_WS(' ',c.first_name,c.last_name) AS customer,
               s.service_order_id, s.cash_shift_id,
               s.subtotal, s.discount, s.tax_amount, s.total,
               s.amount_paid, s.balance_due, s.status,
               s.created_by, s.notes, s.created_at, s.paid_at
        FROM sales s
        INNER JOIN branches b ON b.id=s.branch_id
        LEFT  JOIN customers c ON c.id=s.customer_id
        WHERE {$where}
        ORDER BY s.id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute($params2);
    $rows = $stmt->fetchAll();

    // Summary totals (no pagination)
    $sumStmt = $db->prepare("
        SELECT
            COUNT(*)                                                   AS count,
            COALESCE(SUM(CASE WHEN status!='cancelled' THEN total ELSE 0 END),0) AS total_revenue,
            COALESCE(SUM(CASE WHEN status!='cancelled' THEN amount_paid ELSE 0 END),0) AS collected,
            COALESCE(SUM(CASE WHEN status!='cancelled' THEN balance_due ELSE 0 END),0) AS outstanding,
            COALESCE(SUM(CASE WHEN status='cancelled'  THEN 1 ELSE 0 END),0) AS cancelled_count,
            COALESCE(SUM(discount),0) AS total_discounts
        FROM sales s WHERE {$where}
    ");
    $sumStmt->execute($params);
    $summary = $sumStmt->fetch();

    // Daily revenue chart
    $dailyStmt = $db->prepare("
        SELECT DATE(s.created_at) AS day,
               COALESCE(SUM(CASE WHEN s.status!='cancelled' THEN s.total ELSE 0 END),0) AS total
        FROM sales s WHERE {$where}
        GROUP BY DATE(s.created_at)
        ORDER BY day ASC
    ");
    $dailyStmt->execute($params);
    $daily = $dailyStmt->fetchAll();

    return [
        'chart' => [
            'labels' => array_column($daily, 'day'),
            'datasets' => [['label' => 'Ventas Diarias', 'data' => array_map(fn($r) => round((float) $r['total'], 2), $daily)]],
        ],
        'summary' => array_map(fn($v) => is_numeric($v) ? round((float) $v, 2) : $v, (array) $summary),
        'rows' => $rows,
        'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => (int) ceil($total / $limit)],
    ];
}

// ── REPORT: Service Orders ───────────────────────────────────
function reportServices(PDO $db, ?int $branchId, array $dr, int $page, int $limit): array
{
    $bw = branchWhere($branchId, 'so.branch_id');
    $params = [$dr['start'], $dr['end'], ...$bw['params']];
    $where = "so.deleted_at IS NULL AND so.created_at BETWEEN ? AND ? {$bw['sql']}";

    $countStmt = $db->prepare("SELECT COUNT(*) FROM service_orders so WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $limit;

    $stmt = $db->prepare("
        SELECT so.id, so.order_number, so.branch_id, b.name AS branch_name,
               so.status, so.payment_status,
               CONCAT_WS(' ',c.first_name,c.last_name) AS customer,
               u.name AS technician,
               so.total, so.amount_paid, so.balance_due,
               so.received_by, so.created_at, so.delivered_at
        FROM service_orders so
        INNER JOIN branches b ON b.id=so.branch_id
        LEFT  JOIN customers c ON c.id=so.customer_id
        LEFT  JOIN users u ON u.id=so.technician_id
        WHERE {$where}
        ORDER BY so.id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([...$params, $limit, $offset]);
    $rows = $stmt->fetchAll();

    // Status breakdown
    $statusStmt = $db->prepare("
        SELECT so.status, COUNT(*) AS cnt,
               COALESCE(SUM(so.total),0) AS total_value
        FROM service_orders so WHERE {$where}
        GROUP BY so.status
    ");
    $statusStmt->execute($params);
    $byStatus = $statusStmt->fetchAll();

    // Avg turnaround days (delivered orders only)
    $turnaroundStmt = $db->prepare("
        SELECT ROUND(AVG(TIMESTAMPDIFF(HOUR,so.created_at,so.delivered_at))/24,2) AS avg_days
        FROM service_orders so
        WHERE {$where} AND so.status='delivered' AND so.delivered_at IS NOT NULL
    ");
    $turnaroundStmt->execute($params);
    $avgDays = $turnaroundStmt->fetchColumn();

    return [
        'chart' => [
            'labels' => array_column($byStatus, 'status'),
            'datasets' => [['label' => 'Órdenes', 'data' => array_map(fn($r) => (int) $r['cnt'], $byStatus)]],
        ],
        'summary' => [
            'total_orders' => $total,
            'avg_turnaround_days' => $avgDays !== false ? (float) $avgDays : null,
            'by_status' => $byStatus,
        ],
        'rows' => $rows,
        'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => (int) ceil($total / $limit)],
    ];
}

// ── REPORT: Inventory movements ──────────────────────────────
function reportInventory(PDO $db, ?int $branchId, array $dr, int $page, int $limit): array
{
    $bw = branchWhere($branchId, 'sm.branch_id');
    $params = [$dr['start'], $dr['end'], ...$bw['params']];
    $where = "sm.created_at BETWEEN ? AND ? {$bw['sql']}";

    $countStmt = $db->prepare("SELECT COUNT(*) FROM stock_movements sm WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $limit;

    $stmt = $db->prepare("
        SELECT sm.id, sm.movement_type, sm.quantity,
               sm.stock_before, sm.stock_after,
               p.name AS product_name, p.sku,
               b.name AS branch_name,
               sm.reference_type, sm.reference_id,
               sm.notes, sm.created_by, sm.created_at
        FROM stock_movements sm
        INNER JOIN products p ON p.id=sm.product_id
        INNER JOIN branches b ON b.id=sm.branch_id
        WHERE {$where}
        ORDER BY sm.id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([...$params, $limit, $offset]);
    $rows = $stmt->fetchAll();

    // Summary by type
    $typeStmt = $db->prepare("
        SELECT sm.movement_type,
               COUNT(*)               AS count,
               SUM(sm.quantity)       AS total_qty
        FROM stock_movements sm WHERE {$where}
        GROUP BY sm.movement_type ORDER BY sm.movement_type
    ");
    $typeStmt->execute($params);

    return [
        'summary_by_type' => $typeStmt->fetchAll(),
        'rows' => $rows,
        'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => (int) ceil($total / $limit)],
    ];
}

// ── REPORT: Cash shifts reconciliation ───────────────────────
function reportCashShifts(PDO $db, ?int $branchId, array $dr, int $page, int $limit): array
{
    $bw = branchWhere($branchId, 'cs.branch_id');
    $params = [$dr['start'], $dr['end'], ...$bw['params']];
    $where = "cs.opened_at BETWEEN ? AND ? {$bw['sql']}";

    $countStmt = $db->prepare("SELECT COUNT(*) FROM cash_shifts cs WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $limit;

    $stmt = $db->prepare("
        SELECT cs.id, b.name AS branch_name,
               cs.opened_by, cs.closed_by, cs.status,
               cs.opening_fund, cs.total_sales,
               cs.total_cash_in, cs.total_cash_out,
               cs.expected_cash, cs.actual_cash, cs.difference,
               cs.opened_at, cs.closed_at,
               TIMESTAMPDIFF(MINUTE,cs.opened_at,IFNULL(cs.closed_at,NOW())) AS duration_min
        FROM cash_shifts cs
        INNER JOIN branches b ON b.id=cs.branch_id
        WHERE {$where}
        ORDER BY cs.id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([...$params, $limit, $offset]);
    $rows = $stmt->fetchAll();

    // Discrepancy summary
    $discStmt = $db->prepare("
        SELECT
            COUNT(CASE WHEN cs.difference < 0 THEN 1 END) AS shifts_short,
            COUNT(CASE WHEN cs.difference > 0 THEN 1 END) AS shifts_over,
            COUNT(CASE WHEN cs.difference = 0 THEN 1 END) AS shifts_exact,
            COALESCE(SUM(cs.difference),0)           AS total_difference,
            COALESCE(ABS(SUM(CASE WHEN cs.difference < 0 THEN cs.difference ELSE 0 END)),0) AS total_short
        FROM cash_shifts cs WHERE {$where} AND cs.status='closed'
    ");
    $discStmt->execute($params);

    return [
        'discrepancy_summary' => $discStmt->fetch(),
        'rows' => $rows,
        'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => (int) ceil($total / $limit)],
    ];
}

// ── REPORT: Technician performance ───────────────────────────
function reportTechnician(PDO $db, ?int $branchId, array $dr): array
{
    $bw = branchWhere($branchId, 'so.branch_id');
    $params = [$dr['start'], $dr['end'], ...$bw['params']];
    $where = "so.deleted_at IS NULL AND so.created_at BETWEEN ? AND ? {$bw['sql']}";

    $stmt = $db->prepare("
        SELECT
            u.id AS user_id,
            u.name AS technician,
            COUNT(so.id)                                               AS total_orders,
            COUNT(CASE WHEN so.status='delivered' THEN 1 END)         AS delivered,
            COUNT(CASE WHEN so.status='cancelled' THEN 1 END)         AS cancelled,
            ROUND(AVG(TIMESTAMPDIFF(HOUR,so.created_at,
                CASE WHEN so.delivered_at IS NOT NULL THEN so.delivered_at ELSE NOW() END))/24,2) AS avg_days,
            COALESCE(SUM(sol.line_total),0)                           AS labor_revenue,
            COALESCE(SUM(sol.hours),0)                                AS total_hours
        FROM service_orders so
        INNER JOIN users u ON u.id=so.technician_id
        LEFT  JOIN service_order_labor sol ON sol.service_order_id=so.id
        WHERE so.technician_id IS NOT NULL AND {$where}
        GROUP BY u.id,u.name
        ORDER BY delivered DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return [
        'chart' => [
            'labels' => array_column($rows, 'technician'),
            'datasets' => [
                ['label' => 'Órdenes Entregadas', 'data' => array_map(fn($r) => (int) $r['delivered'], $rows)],
                ['label' => 'Días Promedio', 'data' => array_map(fn($r) => (float) $r['avg_days'], $rows), 'yAxisID' => 'y1'],
            ],
        ],
        'rows' => $rows,
        'total_techs' => count($rows),
    ];
}
