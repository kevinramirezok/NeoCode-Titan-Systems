<?php
// ============================================================
// NeoCode POS — Sales API
// File    : api/sales.php
// Version : 2.0.0
//
// ──────────────────────────────────────────────────────────
// INVARIANTS
// ──────────────────────────────────────────────────────────
// • Creating a sale requires an open cash_shift in the same branch.
// • Stock deducted atomically via SELECT … FOR UPDATE.
// • Every payment event writes to: payments + cash_transactions.
// • Cancelling a sale returns stock (stock_movement=return).
// • from-service endpoint creates a sale from a repaired order
//   and advances it to delivered inside one transaction.
//
// ──────────────────────────────────────────────────────────
// ENDPOINTS
// ──────────────────────────────────────────────────────────
// GET    /sales                   → paginated list (filters: status, branch, date)
// GET    /sales?id=N              → single sale + items + payments
// POST   /sales                   → create POS sale (deducts stock)
// POST   /sales?action=from_service → create sale from repaired service order
// PUT    /sales?id=N&action=pay   → add payment (supports multi-payment)
// DELETE /sales?id=N              → cancel sale (returns stock, CEO only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$id = (int) getParam('id', 0);
$action = getParam('action', '');

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 90, 'sales');

    match (true) {
        $method === 'GET' => handleGet($db, $session, $id),
        $method === 'POST' && $action === 'from_service'
        => handleFromService($db, $session),
        $method === 'POST' => handleCreate($db, $session),
        $method === 'PUT' && $action === 'pay' => handlePayment($db, $session, $id),
        $method === 'DELETE' => handleCancel($db, $session, $id),
        default => jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405),
    };

} catch (PDOException $e) {
    error_log('[DB ERROR] sales.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// GET (list or single)
// ============================================================
function handleGet(PDO $db, array $session, int $id): never
{
    if ($id) {
        $stmt = $db->prepare("
            SELECT s.id, s.branch_id, b.name AS branch_name,
                   s.cash_shift_id, s.customer_id,
                   CONCAT_WS(' ', c.first_name, c.last_name) AS customer_name,
                   s.service_order_id,
                   s.subtotal, s.tax_amount, s.discount, s.total,
                   s.amount_paid, s.balance_due, s.status,
                   s.created_by, s.paid_by, s.notes,
                   s.created_at, s.updated_at, s.paid_at
            FROM sales s
            INNER JOIN branches b ON b.id = s.branch_id
            LEFT  JOIN customers c ON c.id = s.customer_id
            WHERE s.id = ? AND s.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $sale = $stmt->fetch();

        if (!$sale)
            jsonResponse(['success' => false, 'message' => 'Sale not found'], 404);

        // Line items
        $itemsStmt = $db->prepare("
            SELECT si.id, si.product_id, p.name AS product_name, p.sku,
                   si.description, si.quantity, si.unit_cost, si.unit_price,
                   si.subtotal, si.tax_amount, si.total
            FROM sale_items si
            LEFT JOIN products p ON p.id = si.product_id
            WHERE si.sale_id = ?
        ");
        $itemsStmt->execute([$id]);
        $sale['items'] = $itemsStmt->fetchAll();

        // Payments
        $payStmt = $db->prepare("
            SELECT id, amount, method, reference, registered_by, notes, created_at
            FROM payments WHERE sale_id = ? ORDER BY id ASC
        ");
        $payStmt->execute([$id]);
        $sale['payments'] = $payStmt->fetchAll();

        jsonResponse(['success' => true, 'data' => $sale]);
    }

    // ── List ──────────────────────────────────────────────────
    $where = ['s.deleted_at IS NULL'];
    $params = [];

    $status = getParam('status', '');
    $branchId = (int) getParam('branch_id', 0);
    $shiftId = (int) getParam('cash_shift_id', 0);
    $dateFrom = getParam('date_from', '');
    $dateTo = getParam('date_to', '');
    $search = trim(getParam('search', '') ?? '');
    $page = max(1, (int) getParam('page', 1));
    $limit = min(100, max(1, (int) getParam('limit', 30)));
    $offset = ($page - 1) * $limit;

    if ($status) {
        $where[] = 's.status = ?';
        $params[] = $status;
    }
    if ($branchId) {
        $where[] = 's.branch_id = ?';
        $params[] = $branchId;
    }
    if ($shiftId) {
        $where[] = 's.cash_shift_id = ?';
        $params[] = $shiftId;
    }
    if ($dateFrom) {
        $where[] = 's.created_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo) {
        $where[] = 's.created_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }
    if ($search) {
        $like = '%' . $search . '%';
        $where[] = "(c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ? OR s.id LIKE ?)";
        $params = array_merge($params, [$like, $like, $like, $like]);
    }

    $whereSQL = implode(' AND ', $where);

    $countStmt = $db->prepare("
        SELECT COUNT(*) FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE {$whereSQL}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;

    $listStmt = $db->prepare("
        SELECT s.id, s.branch_id, b.name AS branch_name, s.cash_shift_id,
               s.customer_id, CONCAT_WS(' ', c.first_name, c.last_name) AS customer_name,
               s.service_order_id, s.subtotal, s.total, s.amount_paid, s.balance_due,
               s.status, s.created_by, s.created_at, s.paid_at
        FROM sales s
        INNER JOIN branches b ON b.id = s.branch_id
        LEFT  JOIN customers c ON c.id = s.customer_id
        WHERE {$whereSQL}
        ORDER BY s.id DESC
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
// CREATE (POS sale)
// ============================================================
function handleCreate(PDO $db, array $session): never
{
    $data = getJsonInput();
    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);
    $items = $data['items'] ?? [];

    if (empty($items)) {
        jsonResponse(['success' => false, 'message' => 'At least one item is required'], 400);
    }

    // Require open shift in this branch
    $shiftId = requireOpenShift($db, $branchId);

    $db->beginTransaction();
    try {
        // Build line items + calculate totals
        $lineItems = [];
        $subtotal = 0.00;
        $taxTotal = 0.00;
        $saleTotal = 0.00;

        foreach ($items as $item) {
            $productId = isset($item['product_id']) && $item['product_id'] ? (int) $item['product_id'] : null;
            $qty = max(0.0001, (float) ($item['quantity'] ?? 1));
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $taxRate = (float) ($item['tax_rate'] ?? 0); // e.g. 0.16 for 16%
            $lineSubtotal = round($qty * $unitPrice, 2);
            $lineTax = round($lineSubtotal * $taxRate, 2);
            $lineTotal = $lineSubtotal + $lineTax;

            $description = trim($item['description'] ?? '');
            $unitCost = 0.00;

            if ($productId) {
                // Validate + lock product
                $prodStmt = $db->prepare("SELECT * FROM products WHERE id = ? AND deleted_at IS NULL AND is_active = 1 FOR UPDATE");
                $prodStmt->execute([$productId]);
                $product = $prodStmt->fetch();

                if (!$product) {
                    $db->rollBack();
                    jsonResponse(['success' => false, 'message' => "Product #{$productId} not found or inactive"], 404);
                }

                $stockBefore = (float) $product['stock'];
                $stockAfter = $stockBefore - $qty;
                if ($stockAfter < 0) {
                    $db->rollBack();
                    jsonResponse([
                        'success' => false,
                        'message' => "Insufficient stock for '{$product['name']}'. Available: {$stockBefore}, requested: {$qty}",
                    ], 422);
                }

                $db->prepare("UPDATE products SET stock = ? WHERE id = ?")
                    ->execute([$stockAfter, $productId]);

                $unitCost = (float) $product['unit_cost'];
                $description = $description ?: $product['name'];
                $unitPrice = $unitPrice ?: (float) $product['unit_price'];
                $lineSubtotal = round($qty * $unitPrice, 2);
                $lineTax = round($lineSubtotal * $taxRate, 2);
                $lineTotal = $lineSubtotal + $lineTax;

                $lineItems[] = [
                    'product_id' => $productId,
                    'description' => $description,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'unit_price' => $unitPrice,
                    'subtotal' => $lineSubtotal,
                    'tax_amount' => $lineTax,
                    'total' => $lineTotal,
                    // For stock movement (done below after sale_id known)
                    '_stock_before' => $stockBefore,
                    '_stock_after' => $stockAfter,
                    '_branch_id' => $branchId,
                ];
            } else {
                // Ad-hoc non-inventory line
                $lineItems[] = [
                    'product_id' => null,
                    'description' => $description ?: 'Service / ad-hoc item',
                    'quantity' => $qty,
                    'unit_cost' => 0.00,
                    'unit_price' => $unitPrice,
                    'subtotal' => $lineSubtotal,
                    'tax_amount' => $lineTax,
                    'total' => $lineTotal,
                ];
            }

            $subtotal += $lineSubtotal;
            $taxTotal += $lineTax;
            $saleTotal += $lineTotal;
        }

        $discount = (float) ($data['discount'] ?? 0);
        $saleTotal = max(0.00, $saleTotal - $discount);

        // Insert sale header
        $db->prepare("
            INSERT INTO sales
                (branch_id, cash_shift_id, customer_id, service_order_id,
                 subtotal, tax_amount, discount, total, amount_paid, balance_due,
                 status, created_by, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, 'pending', ?, ?)
        ")->execute([
                    $branchId,
                    $shiftId,
                    ($data['customer_id'] ?? null) ?: null,
                    ($data['service_order_id'] ?? null) ?: null,
                    round($subtotal, 2),
                    round($taxTotal, 2),
                    round($discount, 2),
                    round($saleTotal, 2),
                    round($saleTotal, 2),
                    $session['username'],
                    $data['notes'] ?? null,
                ]);

        $saleId = (int) $db->lastInsertId();

        // Insert line items + stock movements
        $insertItem = $db->prepare("
            INSERT INTO sale_items (sale_id, product_id, description, quantity, unit_cost, unit_price, subtotal, tax_amount, total)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insertMov = $db->prepare("
            INSERT INTO stock_movements
                (product_id, branch_id, movement_type, quantity, stock_before, stock_after,
                 reference_type, reference_id, notes, created_by)
            VALUES (?, ?, 'sale', ?, ?, ?, 'sales', ?, ?, ?)
        ");

        foreach ($lineItems as $li) {
            $insertItem->execute([
                $saleId,
                $li['product_id'],
                $li['description'],
                number_format((float) $li['quantity'], 4, '.', ''),
                number_format((float) $li['unit_cost'], 2, '.', ''),
                number_format((float) $li['unit_price'], 2, '.', ''),
                number_format((float) $li['subtotal'], 2, '.', ''),
                number_format((float) $li['tax_amount'], 2, '.', ''),
                number_format((float) $li['total'], 2, '.', ''),
            ]);

            if ($li['product_id'] && isset($li['_stock_before'])) {
                $insertMov->execute([
                    $li['product_id'],
                    $li['_branch_id'],
                    number_format(-(float) $li['quantity'], 4, '.', ''),
                    number_format((float) $li['_stock_before'], 4, '.', ''),
                    number_format((float) $li['_stock_after'], 4, '.', ''),
                    $saleId,
                    "Sold on sale #{$saleId}",
                    $session['username'],
                ]);
            }
        }

        // Process initial payments if provided
        $amountPaid = 0.00;
        if (!empty($data['payments'])) {
            $amountPaid = processPayments($db, $session, $saleId, $saleTotal, $branchId, $shiftId, $data['payments']);
        }

        // Finalise sale status
        $status = 'pending';
        $paidAt = null;
        $balanceDue = max(0.00, round($saleTotal - $amountPaid, 2));
        if ($amountPaid >= $saleTotal) {
            $status = 'paid';
            $paidAt = 'NOW()';
        } elseif ($amountPaid > 0) {
            $status = 'partial';
        }

        $db->prepare("
            UPDATE sales
            SET amount_paid = ?, balance_due = ?, status = ?"
            . ($paidAt ? ", paid_at = NOW(), paid_by = ?" : "")
            . " WHERE id = ?
        ")->execute(
                $paidAt
                ? [round($amountPaid, 2), $balanceDue, $status, $session['username'], $saleId]
                : [round($amountPaid, 2), $balanceDue, $status, $saleId]
            );

        // Update shift totals
        updateShiftTotals($db, $shiftId);

        $db->commit();

        logAudit($db, 'SALE_CREATED', "Sale #{$saleId} created. Total={$saleTotal}, Paid={$amountPaid}", 'sales', $saleId, $session['user_id']);

        jsonResponse([
            'success' => true,
            'message' => 'Sale created',
            'id' => $saleId,
            'total' => round($saleTotal, 2),
            'amount_paid' => round($amountPaid, 2),
            'balance_due' => $balanceDue,
            'status' => $status,
        ], 201);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// FROM SERVICE ORDER (creates sale + delivers repair in one shot)
// POST /sales?action=from_service
// Body: { service_order_id, payments: [...] }
// ============================================================
function handleFromService(PDO $db, array $session): never
{
    $data = getJsonInput();
    $orderId = (int) ($data['service_order_id'] ?? 0);

    if (!$orderId)
        jsonResponse(['success' => false, 'message' => 'service_order_id is required'], 400);

    $db->beginTransaction();
    try {
        // Lock service order
        $soStmt = $db->prepare("SELECT * FROM service_orders WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $soStmt->execute([$orderId]);
        $order = $soStmt->fetch();

        if (!$order) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Service order not found'], 404);
        }

        if ($order['status'] !== 'repaired') {
            $db->rollBack();
            jsonResponse([
                'success' => false,
                'message' => "Service order must be in 'repaired' status. Current: '{$order['status']}'",
            ], 422);
        }

        $branchId = (int) $order['branch_id'];
        $shiftId = requireOpenShift($db, $branchId);
        $total = (float) $order['total'];

        // Create sale header (no stock items — parts already deducted in service flow)
        $db->prepare("
            INSERT INTO sales
                (branch_id, cash_shift_id, customer_id, service_order_id,
                 subtotal, total, amount_paid, balance_due, status, created_by, notes)
            VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, 'pending', ?, ?)
        ")->execute([
                    $branchId,
                    $shiftId,
                    $order['customer_id'],
                    $orderId,
                    $total,
                    $total,
                    $total,
                    $session['username'],
                    $data['notes'] ?? "Payment for service order #{$orderId}",
                ]);

        $saleId = (int) $db->lastInsertId();

        // Process payments
        $amountPaid = 0.00;
        if (!empty($data['payments'])) {
            $amountPaid = processPayments($db, $session, $saleId, $total, $branchId, $shiftId, $data['payments']);
        }

        $balanceDue = max(0.00, round($total - $amountPaid, 2));
        $status = $amountPaid >= $total ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');

        $db->prepare("
            UPDATE sales
            SET amount_paid = ?, balance_due = ?, status = ?"
            . ($status === 'paid' ? ", paid_at = NOW(), paid_by = ?" : "")
            . " WHERE id = ?
        ")->execute(
                $status === 'paid'
                ? [round($amountPaid, 2), $balanceDue, $status, $session['username'], $saleId]
                : [round($amountPaid, 2), $balanceDue, $status, $saleId]
            );

        // Update service_order: payment status + transition to delivered + write history
        $paymentStatus = $status === 'paid' ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');
        $db->prepare("
            UPDATE service_orders
            SET status = 'delivered', payment_status = ?,
                amount_paid = ?, balance_due = ?,
                paid_by = ?, delivered_at = NOW(), paid_at = ?
            WHERE id = ?
        ")->execute([
                    $paymentStatus,
                    round($amountPaid, 2),
                    $balanceDue,
                    $session['username'],
                    $status === 'paid' ? date('Y-m-d H:i:s') : null,
                    $orderId,
                ]);

        // Write service_order_history
        $db->prepare("
            INSERT INTO service_order_history
                (service_order_id, from_status, to_status, user_id, changed_by, notes)
            VALUES (?, 'repaired', 'delivered', ?, ?, ?)
        ")->execute([
                    $orderId,
                    $session['user_id'],
                    $session['username'],
                    "Delivered via sale #{$saleId}. Paid: {$amountPaid}/{$total}",
                ]);

        updateShiftTotals($db, $shiftId);
        $db->commit();

        logAudit(
            $db,
            'SERVICE_ORDER_DELIVERED',
            "Order #{$orderId} delivered via sale #{$saleId}. Paid={$amountPaid}/{$total}",
            'service_orders',
            $orderId,
            $session['user_id']
        );

        jsonResponse([
            'success' => true,
            'message' => 'Service order delivered and sale created',
            'sale_id' => $saleId,
            'service_order_id' => $orderId,
            'total' => round($total, 2),
            'amount_paid' => round($amountPaid, 2),
            'balance_due' => $balanceDue,
            'status' => $status,
        ], 201);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// ADD PAYMENT to existing sale (multi-payment support)
// PUT /sales?id=N&action=pay
// Body: { payments: [{method, amount, reference?, notes?}] }
// ============================================================
function handlePayment(PDO $db, array $session, int $id): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Sale ID required'], 400);

    $data = getJsonInput();
    $payList = $data['payments'] ?? [];
    if (empty($payList))
        jsonResponse(['success' => false, 'message' => '"payments" array is required'], 400);

    $db->beginTransaction();
    try {
        $lockStmt = $db->prepare("SELECT * FROM sales WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $lockStmt->execute([$id]);
        $sale = $lockStmt->fetch();

        if (!$sale) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Sale not found'], 404);
        }
        if ($sale['status'] === 'paid') {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Sale is already fully paid'], 409);
        }
        if ($sale['status'] === 'cancelled') {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Cannot pay a cancelled sale'], 409);
        }

        $branchId = (int) $sale['branch_id'];
        $shiftId = $sale['cash_shift_id'] ? (int) $sale['cash_shift_id'] : requireOpenShift($db, $branchId);

        $added = processPayments($db, $session, $id, (float) $sale['total'], $branchId, $shiftId, $payList);
        $newPaid = round((float) $sale['amount_paid'] + $added, 2);
        $balance = max(0.00, round((float) $sale['total'] - $newPaid, 2));
        $status = $newPaid >= (float) $sale['total'] ? 'paid' : 'partial';

        $db->prepare("
            UPDATE sales
            SET amount_paid = ?, balance_due = ?, status = ?"
            . ($status === 'paid' ? ", paid_at = NOW(), paid_by = ?" : "")
            . " WHERE id = ?
        ")->execute(
                $status === 'paid'
                ? [$newPaid, $balance, $status, $session['username'], $id]
                : [$newPaid, $balance, $status, $id]
            );

        updateShiftTotals($db, $shiftId);
        $db->commit();

        logAudit($db, 'SALE_PAYMENT', "Payment on sale #{$id}. Added={$added}, Total paid={$newPaid}", 'sales', $id, $session['user_id']);

        jsonResponse([
            'success' => true,
            'message' => 'Payment recorded',
            'amount_added' => $added,
            'amount_paid' => $newPaid,
            'balance_due' => $balance,
            'status' => $status,
        ]);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// CANCEL (CEO only — returns stock)
// ============================================================
function handleCancel(PDO $db, array $session, int $id): never
{
    requireCEO($session);
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Sale ID required'], 400);

    $db->beginTransaction();
    try {
        $lockStmt = $db->prepare("SELECT * FROM sales WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $lockStmt->execute([$id]);
        $sale = $lockStmt->fetch();

        if (!$sale) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Sale not found'], 404);
        }
        if ($sale['status'] === 'cancelled') {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Sale is already cancelled'], 409);
        }

        // Return stock for catalog products
        $itemsStmt = $db->prepare("
            SELECT si.product_id, si.quantity, p.stock
            FROM sale_items si
            INNER JOIN products p ON p.id = si.product_id
            WHERE si.sale_id = ? AND si.product_id IS NOT NULL
        ");
        $itemsStmt->execute([$id]);
        $items = $itemsStmt->fetchAll();

        $insertMov = $db->prepare("
            INSERT INTO stock_movements
                (product_id, branch_id, movement_type, quantity, stock_before, stock_after,
                 reference_type, reference_id, notes, created_by)
            VALUES (?, ?, 'return', ?, ?, ?, 'sales', ?, ?, ?)
        ");

        foreach ($items as $item) {
            $lockProd = $db->prepare("SELECT stock FROM products WHERE id = ? FOR UPDATE");
            $lockProd->execute([$item['product_id']]);
            $prod = $lockProd->fetch();

            $stockBefore = (float) $prod['stock'];
            $qty = (float) $item['quantity'];
            $stockAfter = $stockBefore + $qty;

            $db->prepare("UPDATE products SET stock = ? WHERE id = ?")->execute([$stockAfter, $item['product_id']]);
            $insertMov->execute([
                $item['product_id'],
                $sale['branch_id'],
                number_format($qty, 4, '.', ''),
                number_format($stockBefore, 4, '.', ''),
                number_format($stockAfter, 4, '.', ''),
                $id,
                "Stock returned — sale #{$id} cancelled",
                $session['username'],
            ]);
        }

        $db->prepare("UPDATE sales SET status = 'cancelled', deleted_at = NOW() WHERE id = ?")->execute([$id]);

        if ($sale['cash_shift_id']) {
            updateShiftTotals($db, (int) $sale['cash_shift_id']);
        }

        $db->commit();
        logAudit($db, 'SALE_CANCELLED', "Sale #{$id} cancelled by CEO", 'sales', $id, $session['user_id']);
        jsonResponse(['success' => true, 'message' => 'Sale cancelled and stock returned']);

    } catch (Throwable $e) {
        if ($db->inTransaction())
            $db->rollBack();
        throw $e;
    }
}

// ============================================================
// INTERNAL: process payment list, writes payments + cash_transactions
// Returns total amount added in this call.
// MUST run inside an open transaction.
// ============================================================
function processPayments(
    PDO $db,
    array $session,
    int $saleId,
    float $saleTotal,
    int $branchId,
    ?int $shiftId,
    array $payList
): float {
    $insertPay = $db->prepare("
        INSERT INTO payments (sale_id, amount, method, reference, registered_by, notes)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $insertTx = $db->prepare("
        INSERT INTO cash_transactions
            (branch_id, cash_shift_id, transaction_type, amount, method,
             reference_type, reference_id, description, registered_by)
        VALUES (?, ?, 'sale_payment', ?, ?, 'sales', ?, ?, ?)
    ");

    $added = 0.00;
    foreach ($payList as $p) {
        $amount = round((float) ($p['amount'] ?? 0), 2);
        if ($amount <= 0)
            continue;

        $method = $p['method'] ?? 'cash';
        $reference = $p['reference'] ?? null;
        $notes = $p['notes'] ?? null;

        $insertPay->execute([$saleId, $amount, $method, $reference, $session['username'], $notes]);
        $insertTx->execute([
            $branchId,
            $shiftId,
            $amount,
            $method,
            $saleId,
            "Sale #{$saleId} — {$method}",
            $session['username'],
        ]);

        $added += $amount;
    }

    return $added;
}

// ============================================================
// INTERNAL: get open shift for branch or 404
// ============================================================
function requireOpenShift(PDO $db, int $branchId): ?int
{
    $stmt = $db->prepare("SELECT id FROM cash_shifts WHERE branch_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$branchId]);
    $shift = $stmt->fetch();

    if (!$shift) {
        jsonResponse([
            'success' => false,
            'message' => 'No open cash shift for this branch. Open a shift before recording sales.',
        ], 409);
    }

    return (int) $shift['id'];
}

// ============================================================
// INTERNAL: recalculate shift totals from cash_transactions
// ============================================================
function updateShiftTotals(PDO $db, int $shiftId): void
{
    $stmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN transaction_type = 'sale_payment' THEN amount ELSE 0 END), 0) AS total_sales,
            COALESCE(SUM(CASE WHEN amount > 0 AND method = 'cash' THEN amount ELSE 0 END), 0) AS total_cash_in,
            COALESCE(SUM(CASE WHEN transaction_type = 'cash_out' THEN ABS(amount) ELSE 0 END), 0) AS total_cash_out,
            COALESCE(SUM(CASE WHEN method = 'cash' AND amount > 0 THEN amount ELSE 0 END), 0) AS cash_income
        FROM cash_transactions
        WHERE cash_shift_id = ?
    ");
    $stmt->execute([$shiftId]);
    $totals = $stmt->fetch();

    // expected_cash = opening_fund + cash_income - cash_out
    $db->prepare("
        UPDATE cash_shifts
        SET total_sales    = ?,
            total_cash_in  = ?,
            total_cash_out = ?,
            expected_cash  = opening_fund + ? - ?
        WHERE id = ?
    ")->execute([
                $totals['total_sales'],
                $totals['total_cash_in'],
                $totals['total_cash_out'],
                $totals['cash_income'],
                $totals['total_cash_out'],
                $shiftId,
            ]);
}
