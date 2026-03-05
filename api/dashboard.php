<?php
// ============================================================
// NeoCode POS — Dashboard API (Business Intelligence)
// File    : api/dashboard.php   Version : 2.0.0
//
// ACCESS:  CEO/admin → global (all branches)
//          manager   → own branch only
// QUERIES: covering indexes from schema.sql — zero N+1
// FORMAT:  JSON ready for Chart.js injection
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

    checkRateLimit($db, 120, 'dashboard');

    $widget = getParam('widget', 'all');
    $branchId = resolveBranchScope($session);

    $widgets = [
        'revenue' => fn() => widgetRevenue($db, $branchId),
        'profit' => fn() => widgetProfit($db, $branchId),
        'funnel' => fn() => widgetFunnel($db, $branchId),
        'top_products' => fn() => widgetTopProducts($db, $branchId),
        'cash' => fn() => widgetCashToday($db, $branchId),
        'low_stock' => fn() => widgetLowStock($db),
    ];

    if ($widget !== 'all') {
        if (!isset($widgets[$widget]))
            jsonResponse(['success' => false, 'message' => "Unknown widget: {$widget}"], 400);
        jsonResponse(['success' => true, 'widget' => $widget, 'data' => ($widgets[$widget])()]);
    }

    $snapshot = [];
    foreach ($widgets as $name => $fn)
        $snapshot[$name] = $fn();

    jsonResponse([
        'success' => true,
        'scope' => ['role' => $session['role'], 'branch_id' => $branchId, 'global' => $branchId === null],
        'generated_at' => date('Y-m-d H:i:s'),
        'data' => $snapshot,
    ]);

} catch (PDOException $e) {
    error_log('[DB ERROR] dashboard.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ── Access scope ────────────────────────────────────────────
function resolveBranchScope(array $s): ?int
{
    if (in_array($s['role'], ['ceo', 'admin'], true)) {
        $override = (int) getParam('branch_id', 0);
        return $override ?: null;
    }
    return (int) ($s['branch_id'] ?? 1);
}

function branchFilter(?int $branchId, string $alias = ''): array
{
    $col = $alias ? "{$alias}.branch_id" : 'branch_id';
    return $branchId !== null
        ? ['sql' => " AND {$col} = ?", 'params' => [$branchId]]
        : ['sql' => '', 'params' => []];
}

// ── WIDGET: Revenue current vs previous month ───────────────
function widgetRevenue(PDO $db, ?int $branchId): array
{
    $bf = branchFilter($branchId, 's');
    $bfS = branchFilter($branchId, 'so');
    $since = date('Y-m') . '-01';

    $salesStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN DATE_FORMAT(s.created_at,'%Y-%m')=DATE_FORMAT(NOW(),'%Y-%m')
                         THEN s.total ELSE 0 END),0) AS cur,
            COALESCE(SUM(CASE WHEN DATE_FORMAT(s.created_at,'%Y-%m')=DATE_FORMAT(NOW()-INTERVAL 1 MONTH,'%Y-%m')
                         THEN s.total ELSE 0 END),0) AS prev,
            COALESCE(SUM(CASE WHEN DATE_FORMAT(s.created_at,'%Y-%m')=DATE_FORMAT(NOW(),'%Y-%m')
                         THEN s.amount_paid ELSE 0 END),0) AS collected
        FROM sales s
        WHERE s.status!='cancelled' AND s.deleted_at IS NULL
          AND s.created_at >= DATE_FORMAT(NOW()-INTERVAL 1 MONTH,'%Y-%m-01')
          {$bf['sql']}
    ");
    $salesStmt->execute($bf['params']);
    $sr = $salesStmt->fetch();

    $svcStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN DATE_FORMAT(so.created_at,'%Y-%m')=DATE_FORMAT(NOW(),'%Y-%m')
                         THEN so.total ELSE 0 END),0) AS cur,
            COALESCE(SUM(CASE WHEN DATE_FORMAT(so.created_at,'%Y-%m')=DATE_FORMAT(NOW()-INTERVAL 1 MONTH,'%Y-%m')
                         THEN so.total ELSE 0 END),0) AS prev
        FROM service_orders so
        WHERE so.status!='cancelled' AND so.deleted_at IS NULL
          AND so.created_at >= DATE_FORMAT(NOW()-INTERVAL 1 MONTH,'%Y-%m-01')
          {$bfS['sql']}
    ");
    $svcStmt->execute($bfS['params']);
    $svr = $svcStmt->fetch();

    $currTotal = (float) $sr['cur'] + (float) $svr['cur'];
    $prevTotal = (float) $sr['prev'] + (float) $svr['prev'];
    $growth = $prevTotal > 0 ? round(($currTotal - $prevTotal) / $prevTotal * 100, 2) : null;

    return [
        'chart' => [
            'labels' => [date('M Y', strtotime('-1 month')), date('M Y')],
            'datasets' => [
                ['label' => 'Ventas POS', 'data' => [round((float) $sr['prev'], 2), round((float) $sr['cur'], 2)]],
                ['label' => 'Servicios Taller', 'data' => [round((float) $svr['prev'], 2), round((float) $svr['cur'], 2)]],
            ],
        ],
        'kpi' => [
            'current_month' => round($currTotal, 2),
            'previous_month' => round($prevTotal, 2),
            'current_collected' => round((float) $sr['collected'], 2),
            'growth_pct' => $growth,
        ],
    ];
}

// ── WIDGET: Net Profitability ────────────────────────────────
function widgetProfit(PDO $db, ?int $branchId): array
{
    $bf = branchFilter($branchId, 's');
    $bfO = branchFilter($branchId, 'so');
    $bfC = branchFilter($branchId);

    $stmt = $db->prepare("
        SELECT
            COALESCE(SUM(si.unit_cost*si.quantity),0) AS cogs,
            COALESCE(SUM(s.total),0)                  AS revenue
        FROM sale_items si
        INNER JOIN sales s ON s.id=si.sale_id
        WHERE s.status!='cancelled' AND s.deleted_at IS NULL
          AND s.created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')
          {$bf['sql']}
    ");
    $stmt->execute($bf['params']);
    $row = $stmt->fetch();

    $svcStmt = $db->prepare("
        SELECT
            COALESCE(SUM(sop.unit_cost*sop.quantity),0) AS cogs,
            COALESCE(SUM(so.total),0)                   AS revenue
        FROM service_order_parts sop
        INNER JOIN service_orders so ON so.id=sop.service_order_id
        WHERE so.status!='cancelled' AND so.deleted_at IS NULL
          AND sop.product_id IS NOT NULL
          AND so.created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')
          {$bfO['sql']}
    ");
    $svcStmt->execute($bfO['params']);
    $svcRow = $svcStmt->fetch();

    $expStmt = $db->prepare("
        SELECT COALESCE(SUM(amount),0) FROM cash_outs
        WHERE deleted_at IS NULL AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')
          {$bfC['sql']}
    ");
    $expStmt->execute($bfC['params']);
    $expenses = (float) $expStmt->fetchColumn();

    $revenue = (float) $row['revenue'] + (float) $svcRow['revenue'];
    $cogs = (float) $row['cogs'] + (float) $svcRow['cogs'];
    $gross = $revenue - $cogs;
    $net = $gross - $expenses;

    // 6-month trend (POS only, avoids cross-join complexity)
    $trendStmt = $db->prepare("
        SELECT DATE_FORMAT(s.created_at,'%Y-%m') AS month,
               SUM(si.unit_cost*si.quantity)     AS cogs,
               SUM(s.total)                      AS revenue
        FROM sale_items si
        INNER JOIN sales s ON s.id=si.sale_id
        WHERE s.status!='cancelled' AND s.deleted_at IS NULL
          AND s.created_at >= NOW()-INTERVAL 6 MONTH
          {$bf['sql']}
        GROUP BY DATE_FORMAT(s.created_at,'%Y-%m')
        ORDER BY month ASC
        LIMIT 6
    ");
    $trendStmt->execute($bf['params']);
    $trend = $trendStmt->fetchAll();

    return [
        'chart' => [
            'labels' => array_column($trend, 'month'),
            'datasets' => [
                ['label' => 'Ingresos', 'data' => array_map(fn($r) => round((float) $r['revenue'], 2), $trend)],
                ['label' => 'Margen Bruto', 'data' => array_map(fn($r) => round((float) $r['revenue'] - (float) $r['cogs'], 2), $trend)],
            ],
        ],
        'kpi' => [
            'revenue' => round($revenue, 2),
            'cogs' => round($cogs, 2),
            'gross_profit' => round($gross, 2),
            'gross_margin_pct' => $revenue > 0 ? round($gross / $revenue * 100, 2) : 0,
            'expenses' => round($expenses, 2),
            'net_profit' => round($net, 2),
            'net_margin_pct' => $revenue > 0 ? round($net / $revenue * 100, 2) : 0,
            'period' => date('Y-m'),
        ],
    ];
}

// ── WIDGET: Workshop Funnel ──────────────────────────────────
function widgetFunnel(PDO $db, ?int $branchId): array
{
    $bf = branchFilter($branchId, 'so');

    $stmt = $db->prepare("
        SELECT so.status,
               COUNT(*)                        AS cnt,
               COALESCE(SUM(so.total),0)       AS total_value,
               COALESCE(SUM(so.balance_due),0) AS pending_col
        FROM service_orders so
        WHERE so.deleted_at IS NULL
          AND so.status NOT IN ('delivered','cancelled')
          {$bf['sql']}
        GROUP BY so.status
        ORDER BY FIELD(so.status,'received','diagnosing','quoted','awaiting_approval','in_repair','repaired')
    ");
    $stmt->execute($bf['params']);
    $rows = $stmt->fetchAll();

    $labels = [
        'received' => 'Recibidos',
        'diagnosing' => 'Diagnosticando',
        'quoted' => 'Presupuestados',
        'awaiting_approval' => 'Esperando Aprobación',
        'in_repair' => 'En Reparación',
        'repaired' => 'Listos',
    ];

    $byStatus = [];
    $totalActive = 0;
    $totalValue = 0.0;
    foreach ($rows as $r) {
        $byStatus[$r['status']] = ['count' => (int) $r['cnt'], 'total_value' => round((float) $r['total_value'], 2), 'pending_collection' => round((float) $r['pending_col'], 2)];
        $totalActive += (int) $r['cnt'];
        $totalValue += (float) $r['total_value'];
    }

    $overdueStmt = $db->prepare("
        SELECT COUNT(*) FROM service_orders so
        WHERE so.deleted_at IS NULL AND so.status IN ('received','diagnosing')
          AND so.created_at < NOW()-INTERVAL 2 DAY {$bf['sql']}
    ");
    $overdueStmt->execute($bf['params']);

    return [
        'chart' => [
            'labels' => array_map(fn($r) => $labels[$r['status']] ?? $r['status'], $rows),
            'datasets' => [
                ['label' => 'Equipos', 'data' => array_map(fn($r) => (int) $r['cnt'], $rows)],
                ['label' => 'Valor ($)', 'data' => array_map(fn($r) => round((float) $r['total_value'], 2), $rows), 'yAxisID' => 'y1'],
            ],
        ],
        'kpi' => [
            'total_active' => $totalActive,
            'total_value' => round($totalValue, 2),
            'overdue_count' => (int) $overdueStmt->fetchColumn(),
            'by_status' => $byStatus,
        ],
    ];
}

// ── WIDGET: Top 5 Products ───────────────────────────────────
function widgetTopProducts(PDO $db, ?int $branchId): array
{
    $bf = branchFilter($branchId, 's');

    $stmt = $db->prepare("
        SELECT p.id, p.name, p.sku,
               COALESCE(c.name,'Sin Categoría')       AS category,
               SUM(si.quantity)                       AS total_qty,
               SUM(si.total)                          AS total_revenue,
               SUM(si.unit_cost*si.quantity)          AS total_cogs,
               SUM(si.total)-SUM(si.unit_cost*si.quantity) AS gross_margin,
               ROUND((SUM(si.total)-SUM(si.unit_cost*si.quantity))/NULLIF(SUM(si.total),0)*100,2) AS margin_pct
        FROM sale_items si
        INNER JOIN sales s    ON s.id=si.sale_id
        INNER JOIN products p ON p.id=si.product_id
        LEFT  JOIN categories c ON c.id=p.category_id
        WHERE s.status!='cancelled' AND s.deleted_at IS NULL
          AND si.product_id IS NOT NULL
          AND s.created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')
          {$bf['sql']}
        GROUP BY p.id,p.name,p.sku,c.name
        ORDER BY total_qty DESC
        LIMIT 10
    ");
    $stmt->execute($bf['params']);
    $all = $stmt->fetchAll();

    $byQty = array_slice($all, 0, 5);
    $byMargin = $all;
    usort($byMargin, fn($a, $b) => (float) $b['gross_margin'] <=> (float) $a['gross_margin']);
    $byMargin = array_slice($byMargin, 0, 5);

    $toChart = fn($rows, $key) => [
        'labels' => array_column($rows, 'name'),
        'datasets' => [['label' => $key === 'qty' ? 'Unidades' : 'Margen ($)', 'data' => array_map(fn($r) => round((float) $r[$key === 'qty' ? 'total_qty' : 'gross_margin'], 2), $rows)]],
    ];
    $toRow = fn($r) => [
        'id' => $r['id'],
        'name' => $r['name'],
        'sku' => $r['sku'],
        'category' => $r['category'],
        'total_qty' => round((float) $r['total_qty'], 2),
        'total_revenue' => round((float) $r['total_revenue'], 2),
        'gross_margin' => round((float) $r['gross_margin'], 2),
        'margin_pct' => (float) $r['margin_pct']
    ];

    return [
        'by_quantity' => ['chart' => $toChart($byQty, 'qty'), 'rows' => array_map($toRow, $byQty)],
        'by_margin' => ['chart' => $toChart($byMargin, 'margin'), 'rows' => array_map($toRow, $byMargin)],
    ];
}

// ── WIDGET: Cash Today ───────────────────────────────────────
function widgetCashToday(PDO $db, ?int $branchId): array
{
    $bf = branchFilter($branchId, 'cs');
    $bfCt = branchFilter($branchId, 'ct');

    $shiftStmt = $db->prepare("
        SELECT cs.id,cs.branch_id,b.name AS branch_name,cs.opened_by,
               cs.opening_fund,cs.expected_cash,cs.total_sales,
               cs.total_cash_in,cs.total_cash_out,cs.opened_at
        FROM cash_shifts cs INNER JOIN branches b ON b.id=cs.branch_id
        WHERE cs.status='open' {$bf['sql']} ORDER BY cs.id DESC
    ");
    $shiftStmt->execute($bf['params']);

    $methodStmt = $db->prepare("
        SELECT ct.method,
               COALESCE(SUM(CASE WHEN ct.amount>0 THEN ct.amount ELSE 0 END),0) AS total_in,
               COALESCE(SUM(CASE WHEN ct.amount<0 THEN ABS(ct.amount) ELSE 0 END),0) AS total_out
        FROM cash_transactions ct
        WHERE DATE(ct.created_at)=CURDATE() {$bfCt['sql']}
        GROUP BY ct.method ORDER BY total_in DESC
    ");
    $methodStmt->execute($bfCt['params']);
    $byMethod = $methodStmt->fetchAll();

    return [
        'chart' => [
            'type' => 'doughnut',
            'labels' => array_column($byMethod, 'method'),
            'datasets' => [['label' => 'Ingresos', 'data' => array_map(fn($r) => round((float) $r['total_in'], 2), $byMethod)]]
        ],
        'shifts' => $shiftStmt->fetchAll(),
        'by_method' => $byMethod,
    ];
}

// ── WIDGET: Low Stock Alert ──────────────────────────────────
function widgetLowStock(PDO $db): array
{
    $stmt = $db->prepare("
        SELECT p.id,p.sku,p.name,
               COALESCE(c.name,'Sin Categoría') AS category,
               p.stock,p.stock_min,
               COALESCE(s.name,'Sin Proveedor') AS supplier,
               (p.stock_min-p.stock) AS units_needed
        FROM products p
        LEFT JOIN categories c ON c.id=p.category_id
        LEFT JOIN suppliers  s ON s.id=p.supplier_id
        WHERE p.deleted_at IS NULL AND p.is_active=1
          AND p.stock_min>0 AND p.stock<=p.stock_min
        ORDER BY units_needed DESC
        LIMIT 20
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll();
    return [
        'count' => count($rows),
        'products' => array_map(fn($r) => [
            'id' => $r['id'],
            'sku' => $r['sku'],
            'name' => $r['name'],
            'category' => $r['category'],
            'supplier' => $r['supplier'],
            'stock' => round((float) $r['stock'], 4),
            'stock_min' => round((float) $r['stock_min'], 4),
            'units_needed' => round((float) $r['units_needed'], 4),
        ], $rows),
    ];
}
