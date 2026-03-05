<?php
// ============================================================
// NeoCode POS — Print Controller
// File    : api/print.php   Version : 2.0.0
//
// Outputs raw HTML/CSS optimised for browser print dialog.
// DO NOT add Content-Type: application/json — this is HTML.
//
// ENDPOINTS
//   GET /print/sale/{id}     → 80mm thermal ticket for a sale
//   GET /print/service/{id}  → A4 service intake form + T&C
//   GET /print/quote/{id}    → A4 formal quote for quoted orders
//   GET /print/receipt/{id}  → 80mm receipt for a service payment
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

if (getMethod() !== 'GET') {
    http_response_code(405);
    exit('<h1>Method Not Allowed</h1>');
}

try {
    $db = getConnection();
    $session = requireAuth($db);

    $type = getParam('type', '');
    $id = (int) getParam('id', 0);

    if (!$type || !$id) {
        http_response_code(400);
        exit('<h1>Bad Request: type and id are required.</h1>');
    }

    // Load business settings (single query, keyed array)
    $settingsStmt = $db->query("SELECT key_name, value FROM settings");
    $settings = [];
    foreach ($settingsStmt->fetchAll() as $row) {
        $settings[$row['key_name']] = $row['value'];
    }

    match ($type) {
        'sale' => renderSale($db, $session, $id, $settings),
        'service' => renderService($db, $session, $id, $settings),
        'quote' => renderQuote($db, $session, $id, $settings),
        'receipt' => renderReceipt($db, $session, $id, $settings),
        default => (function () {
                http_response_code(404);
                exit('<h1>Unknown print type</h1>'); })(),
    };

} catch (PDOException $e) {
    error_log('[DB ERROR] print.php: ' . $e->getMessage());
    http_response_code(500);
    exit('<h1>Internal Server Error</h1>');
} catch (Throwable $e) {
    http_response_code(500);
    exit('<h1>' . htmlspecialchars($e->getMessage()) . '</h1>');
}

// ============================================================
// RENDER: 80mm Thermal Ticket for a Sale
// ============================================================
function renderSale(PDO $db, array $session, int $id, array $settings): never
{
    $sale = fetchSale($db, $id);
    if (!$sale) {
        http_response_code(404);
        exit('<h1>Sale not found</h1>');
    }

    $items = $db->prepare("
        SELECT si.description, si.quantity, si.unit_price, si.subtotal, si.tax_amount, si.total
        FROM sale_items si WHERE si.sale_id = ? ORDER BY si.id ASC
    ");
    $items->execute([$id]);
    $lineItems = $items->fetchAll();

    $payments = $db->prepare("
        SELECT method, amount, reference, created_at FROM payments WHERE sale_id = ? ORDER BY id ASC
    ");
    $payments->execute([$id]);
    $payRows = $payments->fetchAll();

    // QR content: URL to check sale status (or plain ID)
    $qrContent = urlencode("VENTA #{$id} - {$settings['company_name']} - {$sale['created_at']}");

    ob_start();
    require __DIR__ . '/../templates/ticket_80mm.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// ============================================================
// RENDER: A4 Service Order Intake (Remito de Ingreso)
// ============================================================
function renderService(PDO $db, array $session, int $id, array $settings): never
{
    $order = fetchServiceOrder($db, $id);
    if (!$order) {
        http_response_code(404);
        exit('<h1>Service order not found</h1>');
    }

    $parts = $db->prepare("
        SELECT device_type, device_brand, device_model, device_serial,
               device_color, device_condition, accessories,
               reported_issue, description, quantity, unit_price
        FROM service_order_parts WHERE service_order_id = ? ORDER BY id ASC
    ");
    $parts->execute([$id]);
    $partRows = $parts->fetchAll();

    $qrContent = urlencode("SERVICIO {$order['order_number']} - {$settings['company_name']}");

    $docTitle = 'Remito de Ingreso';
    $docType = 'service';
    ob_start();
    require __DIR__ . '/../templates/work_order_a4.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// ============================================================
// RENDER: A4 Formal Quote
// ============================================================
function renderQuote(PDO $db, array $session, int $id, array $settings): never
{
    $order = fetchServiceOrder($db, $id);
    if (!$order) {
        http_response_code(404);
        exit('<h1>Order not found</h1>');
    }

    if (!in_array($order['status'], ['quoted', 'awaiting_approval'], true)) {
        http_response_code(422);
        exit('<h1>Order must be in "quoted" or "awaiting_approval" status to print a quote.</h1>');
    }

    $parts = $db->prepare("
        SELECT description, quantity, unit_price, line_total FROM service_order_parts
        WHERE service_order_id = ? ORDER BY id ASC
    ");
    $parts->execute([$id]);
    $partRows = $parts->fetchAll();

    $labor = $db->prepare("
        SELECT description, technician, hours, quantity, unit_price, line_total
        FROM service_order_labor WHERE service_order_id = ? ORDER BY id ASC
    ");
    $labor->execute([$id]);
    $laborRows = $labor->fetchAll();

    $qrContent = urlencode("PRESUPUESTO {$order['order_number']} - {$settings['company_name']}");

    $docTitle = 'Presupuesto';
    $docType = 'quote';
    ob_start();
    require __DIR__ . '/../templates/work_order_a4.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// ============================================================
// RENDER: 80mm Receipt for service payment
// ============================================================
function renderReceipt(PDO $db, array $session, int $id, array $settings): never
{
    // $id = service_order id
    $order = fetchServiceOrder($db, $id);
    if (!$order) {
        http_response_code(404);
        exit('<h1>Order not found</h1>');
    }

    $payments = $db->prepare("
        SELECT method, amount, reference, registered_by, created_at
        FROM service_payments WHERE service_order_id = ? ORDER BY id ASC
    ");
    $payments->execute([$id]);
    $payRows = $payments->fetchAll();

    // Adapt to ticket template variables
    $sale = [
        'id' => "SRV-{$id}",
        'created_at' => $order['created_at'],
        'customer' => $order['customer'],
        'status' => $order['payment_status'],
        'total' => $order['total'],
        'amount_paid' => $order['amount_paid'],
        'balance_due' => $order['balance_due'],
        'notes' => $order['notes'],
        'created_by' => $order['received_by'],
    ];
    $lineItems = [['description' => "Servicio {$order['order_number']}", 'quantity' => 1, 'unit_price' => $order['total'], 'total' => $order['total'], 'subtotal' => $order['total'], 'tax_amount' => 0]];
    $qrContent = urlencode("RECIBO {$order['order_number']} - {$settings['company_name']}");

    ob_start();
    require __DIR__ . '/../templates/ticket_80mm.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// ============================================================
// DB helpers
// ============================================================
function fetchSale(PDO $db, int $id): array|false
{
    $stmt = $db->prepare("
        SELECT s.id, s.total, s.subtotal, s.discount, s.tax_amount,
               s.amount_paid, s.balance_due, s.status, s.notes,
               s.created_by, s.created_at,
               CONCAT_WS(' ', c.first_name, c.last_name) AS customer,
               c.phone AS customer_phone,
               b.name AS branch_name, b.id AS branch_id
        FROM sales s
        INNER JOIN branches b ON b.id = s.branch_id
        LEFT  JOIN customers c ON c.id = s.customer_id
        WHERE s.id = ? AND s.deleted_at IS NULL
    ");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function fetchServiceOrder(PDO $db, int $id): array|false
{
    $stmt = $db->prepare("
        SELECT so.id, so.order_number, so.status, so.payment_status,
               so.total, so.amount_paid, so.balance_due, so.notes,
               so.external_provider, so.received_by, so.created_at, so.delivered_at,
               CONCAT_WS(' ', c.first_name, c.last_name) AS customer,
               c.phone AS customer_phone,
               c.email AS customer_email,
               u.name AS technician,
               b.name AS branch_name, b.id AS branch_id
        FROM service_orders so
        INNER JOIN branches b ON b.id = so.branch_id
        LEFT  JOIN customers c ON c.id = so.customer_id
        LEFT  JOIN users u ON u.id = so.technician_id
        WHERE so.id = ? AND so.deleted_at IS NULL
    ");
    $stmt->execute([$id]);
    return $stmt->fetch();
}
