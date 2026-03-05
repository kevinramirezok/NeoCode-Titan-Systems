<?php
// ============================================================
// NeoCode POS — Service Items API
// File    : api/service_items.php
// Version : 2.0.0
//
// Manages parts (service_order_parts) and labor (service_order_labor)
// for an existing service order.
//
// After every add/update/delete: recalculates order total.
// Parts can only be added/edited when order is NOT in terminal state.
// Parts cannot be removed if already 'installed' (stock was deducted).
//
// ── PARTS ENDPOINTS ─────────────────────────────────────────
// GET    /service_items?order_id=N&type=parts   → list parts
// POST   /service_items?type=parts              → add part
// PUT    /service_items?id=N&type=parts         → update part
// DELETE /service_items?id=N&type=parts         → remove part
//
// ── LABOR ENDPOINTS ─────────────────────────────────────────
// GET    /service_items?order_id=N&type=labor   → list labor
// POST   /service_items?type=labor              → add labor item
// PUT    /service_items?id=N&type=labor         → update labor item
// DELETE /service_items?id=N&type=labor         → remove labor item
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

// Also load the recalculateOrderTotal helper from service_orders
require_once __DIR__ . '/service_orders.php';

$method = getMethod();
$type = getParam('type', 'parts');     // 'parts' | 'labor'
$id = (int) getParam('id', 0);       // item id (for PUT/DELETE)
$orderId = (int) getParam('order_id', 0); // for GET list

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'service_items');

    if (!in_array($type, ['parts', 'labor'], true)) {
        jsonResponse(['success' => false, 'message' => 'type must be "parts" or "labor"'], 400);
    }

    match ($method) {
        'GET' => handleGet($db, $orderId, $type),
        'POST' => handleAdd($db, $session, $type),
        'PUT' => handleUpdate($db, $session, $id, $type),
        'DELETE' => handleRemove($db, $session, $id, $type),
        default => jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405),
    };

} catch (PDOException $e) {
    error_log('[DB ERROR] service_items.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// Shared: verify order is editable and return it
// ============================================================
function getEditableOrder(PDO $db, int $orderId): array
{
    $stmt = $db->prepare("SELECT * FROM service_orders WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
    }

    if (in_array($order['status'], ['delivered', 'cancelled'], true)) {
        jsonResponse([
            'success' => false,
            'message' => "Service order is {$order['status']}. Items cannot be modified.",
        ], 422);
    }

    return $order;
}

// ============================================================
// GET parts or labor list for an order
// ============================================================
function handleGet(PDO $db, int $orderId, string $type): never
{
    if (!$orderId)
        jsonResponse(['success' => false, 'message' => 'order_id is required'], 400);

    if ($type === 'parts') {
        $stmt = $db->prepare("
            SELECT sop.id, sop.product_id,
                   p.name AS product_name, p.sku, p.stock AS product_stock,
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
    } else {
        $stmt = $db->prepare("
            SELECT id, description, technician, hours,
                   unit_price, quantity, line_total, created_at
            FROM service_order_labor
            WHERE service_order_id = ?
            ORDER BY id ASC
        ");
    }

    $stmt->execute([$orderId]);
    jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
}

// ============================================================
// ADD part or labor item
// ============================================================
function handleAdd(PDO $db, array $session, string $type): never
{
    $data = getJsonInput();
    $orderId = (int) ($data['order_id'] ?? 0);

    if (!$orderId)
        jsonResponse(['success' => false, 'message' => 'order_id is required'], 400);

    getEditableOrder($db, $orderId); // validates order exists and is editable

    $db->beginTransaction();
    try {
        if ($type === 'parts') {
            $newId = addPart($db, $orderId, $data, $session);
        } else {
            $newId = addLabor($db, $orderId, $data);
        }

        // Recalculate order total
        recalculateOrderTotal($db, $orderId);

        $db->commit();

        jsonResponse([
            'success' => true,
            'message' => ucfirst($type) . ' item added',
            'id' => $newId,
        ], 201);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ── Add a spare part ─────────────────────────────────────────
function addPart(PDO $db, int $orderId, array $data, array $session): int
{
    // Validate product exists if product_id given
    $productId = isset($data['product_id']) && $data['product_id'] !== ''
        ? (int) $data['product_id'] : null;

    if ($productId) {
        $prodStmt = $db->prepare("SELECT id, unit_cost, unit_price FROM products WHERE id = ? AND deleted_at IS NULL");
        $prodStmt->execute([$productId]);
        $product = $prodStmt->fetch();

        if (!$product) {
            jsonResponse(['success' => false, 'message' => "Product #{$productId} not found in catalog"], 404);
        }

        // Default costs from catalog if not provided
        $data['unit_cost'] = $data['unit_cost'] ?? $product['unit_cost'];
        $data['unit_price'] = $data['unit_price'] ?? $product['unit_price'];
    }

    $qty = max(0.0001, (float) ($data['quantity'] ?? 1));
    $unitCost = (float) ($data['unit_cost'] ?? 0);
    $unitPrice = (float) ($data['unit_price'] ?? 0);
    $lineTotal = round($qty * $unitPrice, 2);

    $db->prepare("
        INSERT INTO service_order_parts
            (service_order_id, product_id,
             device_type, device_brand, device_model, device_serial,
             device_color, device_condition, accessories,
             reported_issue, diagnosis, solution,
             description, quantity, unit_cost, unit_price, line_total,
             item_status, priority)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
    ")->execute([
                $orderId,
                $productId,
                $data['device_type'] ?? 'Other',
                $data['device_brand'] ?? null,
                $data['device_model'] ?? null,
                $data['device_serial'] ?? null,
                $data['device_color'] ?? null,
                $data['device_condition'] ?? 'Off',
                $data['accessories'] ?? null,
                $data['reported_issue'] ?? '',
                $data['diagnosis'] ?? null,
                $data['solution'] ?? null,
                $data['description'] ?? ($product['name'] ?? 'Part'),
                number_format($qty, 4, '.', ''),
                number_format($unitCost, 2, '.', ''),
                number_format($unitPrice, 2, '.', ''),
                number_format($lineTotal, 2, '.', ''),
                (int) ($data['priority'] ?? 1),
            ]);

    return (int) $db->lastInsertId();
}

// ── Add a labor item ──────────────────────────────────────────
function addLabor(PDO $db, int $orderId, array $data): int
{
    $description = trim($data['description'] ?? '');
    if ($description === '') {
        jsonResponse(['success' => false, 'message' => 'Labor description is required'], 400);
    }

    $qty = max(0.01, (float) ($data['quantity'] ?? 1));
    $unitPrice = (float) ($data['unit_price'] ?? 0);
    $lineTotal = round($qty * $unitPrice, 2);

    $db->prepare("
        INSERT INTO service_order_labor
            (service_order_id, description, technician, hours, unit_price, quantity, line_total)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ")->execute([
                $orderId,
                $description,
                $data['technician'] ?? null,
                isset($data['hours']) ? (float) $data['hours'] : null,
                number_format($unitPrice, 2, '.', ''),
                number_format($qty, 2, '.', ''),
                number_format($lineTotal, 2, '.', ''),
            ]);

    return (int) $db->lastInsertId();
}

// ============================================================
// UPDATE part or labor item
// ============================================================
function handleUpdate(PDO $db, array $session, int $id, string $type): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Item ID required'], 400);

    $data = getJsonInput();

    // Fetch item to get its order_id
    $table = $type === 'parts' ? 'service_order_parts' : 'service_order_labor';
    $itemStmt = $db->prepare("SELECT * FROM {$table} WHERE id = ?");
    $itemStmt->execute([$id]);
    $item = $itemStmt->fetch();

    if (!$item) {
        jsonResponse(['success' => false, 'message' => ucfirst($type) . ' item not found'], 404);
    }

    // Installed parts cannot be edited (they're tied to stock movements)
    if ($type === 'parts' && $item['item_status'] === 'installed') {
        jsonResponse([
            'success' => false,
            'message' => 'Cannot edit an installed part (stock already deducted). Cancel the order to return stock.',
        ], 422);
    }

    getEditableOrder($db, (int) $item['service_order_id']);

    $db->beginTransaction();
    try {
        if ($type === 'parts') {
            updatePart($db, $id, $item, $data);
        } else {
            updateLabor($db, $id, $item, $data);
        }

        recalculateOrderTotal($db, (int) $item['service_order_id']);
        $db->commit();

        jsonResponse(['success' => true, 'message' => ucfirst($type) . ' item updated']);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

function updatePart(PDO $db, int $id, array $item, array $data): void
{
    $qty = isset($data['quantity']) ? max(0.0001, (float) $data['quantity']) : (float) $item['quantity'];
    $unitCost = isset($data['unit_cost']) ? (float) $data['unit_cost'] : (float) $item['unit_cost'];
    $unitPrice = isset($data['unit_price']) ? (float) $data['unit_price'] : (float) $item['unit_price'];
    $lineTotal = round($qty * $unitPrice, 2);

    $fields = [
        'quantity   = ?',
        'unit_cost  = ?',
        'unit_price = ?',
        'line_total = ?',
    ];
    $params = [
        number_format($qty, 4, '.', ''),
        number_format($unitCost, 2, '.', ''),
        number_format($unitPrice, 2, '.', ''),
        number_format($lineTotal, 2, '.', ''),
    ];

    $stringCols = [
        'device_type',
        'device_brand',
        'device_model',
        'device_serial',
        'device_color',
        'device_condition',
        'accessories',
        'reported_issue',
        'diagnosis',
        'solution',
        'description',
        'item_status',
    ];
    foreach ($stringCols as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $params[] = $data[$col];
        }
    }
    if (isset($data['priority'])) {
        $fields[] = 'priority = ?';
        $params[] = (int) $data['priority'];
    }

    $params[] = $id;
    $db->prepare("UPDATE service_order_parts SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($params);
}

function updateLabor(PDO $db, int $id, array $item, array $data): void
{
    $qty = isset($data['quantity']) ? max(0.01, (float) $data['quantity']) : (float) $item['quantity'];
    $unitPrice = isset($data['unit_price']) ? (float) $data['unit_price'] : (float) $item['unit_price'];
    $lineTotal = round($qty * $unitPrice, 2);

    $fields = ['quantity = ?', 'unit_price = ?', 'line_total = ?'];
    $params = [
        number_format($qty, 2, '.', ''),
        number_format($unitPrice, 2, '.', ''),
        number_format($lineTotal, 2, '.', ''),
    ];

    foreach (['description', 'technician'] as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $params[] = $data[$col];
        }
    }
    if (isset($data['hours'])) {
        $fields[] = 'hours = ?';
        $params[] = (float) $data['hours'];
    }

    $params[] = $id;
    $db->prepare("UPDATE service_order_labor SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($params);
}

// ============================================================
// REMOVE part or labor item
// ============================================================
function handleRemove(PDO $db, array $session, int $id, string $type): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Item ID required'], 400);

    $table = $type === 'parts' ? 'service_order_parts' : 'service_order_labor';
    $itemStmt = $db->prepare("SELECT * FROM {$table} WHERE id = ?");
    $itemStmt->execute([$id]);
    $item = $itemStmt->fetch();

    if (!$item) {
        jsonResponse(['success' => false, 'message' => ucfirst($type) . ' item not found'], 404);
    }

    if ($type === 'parts' && $item['item_status'] === 'installed') {
        jsonResponse([
            'success' => false,
            'message' => 'Cannot remove an installed part. Cancel the order to return stock, then retry.',
        ], 422);
    }

    getEditableOrder($db, (int) $item['service_order_id']);

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        recalculateOrderTotal($db, (int) $item['service_order_id']);
        $db->commit();

        jsonResponse(['success' => true, 'message' => ucfirst($type) . ' item removed']);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}
