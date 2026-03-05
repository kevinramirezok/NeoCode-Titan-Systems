<?php
// ============================================================
// NeoCode POS — Products / Inventory API
// File    : api/products.php
// Version : 2.0.0
//
// Every stock-modifying operation records a row in stock_movements.
// Stock reads / writes use SELECT … FOR UPDATE inside transactions
// to prevent race conditions.
//
// GET    /products                   → paginated list, ?search=, ?category_id=, ?low_stock=1
// GET    /products?id=N              → single product + movement history (last 20)
// POST   /products                   → create product (ceo | admin)
// PUT    /products?id=N              → update product (ceo | admin)
// PUT    /products?id=N&action=stock → adjust stock only (ceo | admin | manager)
// DELETE /products?id=N              → soft-delete (ceo only)
// GET    /products?action=movements&id=N → full stock movement history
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

    checkRateLimit($db, 90, 'products');

    // ── Routing ──────────────────────────────────────────────
    if ($action === 'movements' && $method === 'GET') {
        handleMovements($db, $session, $id);
    }

    switch ($method) {
        case 'GET':
            handleGet($db, $session, $id);
            break;
        case 'POST':
            handleCreate($db, $session);
            break;
        case 'PUT':
            handleUpdate($db, $session, $id, $action);
            break;
        case 'DELETE':
            handleDelete($db, $session, $id);
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

} catch (PDOException $e) {
    error_log('[DB ERROR] products.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// GET (list or single product)
// ============================================================
function handleGet(PDO $db, array $session, int $id): never
{
    if ($id) {
        $stmt = $db->prepare("
            SELECT p.id, p.sku, p.name, p.brand,
                   p.category_id, c.name AS category_name,
                   p.supplier_id, s.name AS supplier_name,
                   p.unit_cost, p.unit_price, p.stock, p.stock_min,
                   p.is_active, p.created_at, p.updated_at,
                   (p.stock <= p.stock_min AND p.stock_min > 0) AS is_low_stock
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            LEFT JOIN suppliers  s ON s.id = p.supplier_id
            WHERE p.id = ? AND p.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $product = $stmt->fetch();

        if (!$product) {
            jsonResponse(['success' => false, 'message' => 'Product not found'], 404);
        }

        // Last 20 stock movements for this product
        $mvStmt = $db->prepare("
            SELECT id, movement_type, quantity, stock_before, stock_after,
                   reference_type, reference_id, notes, created_by, created_at
            FROM stock_movements
            WHERE product_id = ?
            ORDER BY id DESC
            LIMIT 20
        ");
        $mvStmt->execute([$id]);
        $product['stock_movements'] = $mvStmt->fetchAll();

        jsonResponse(['success' => true, 'data' => $product]);
    }

    // ── Build list query with optional filters ────────────────
    $where = ['p.deleted_at IS NULL'];
    $params = [];

    $search = trim(getParam('search', '') ?? '');
    $categoryId = (int) getParam('category_id', 0);
    $supplierId = (int) getParam('supplier_id', 0);
    $lowStock = getParam('low_stock', null);
    $onlyActive = getParam('active', '1');
    $page = max(1, (int) getParam('page', 1));
    $limit = min(200, max(1, (int) getParam('limit', 50)));
    $offset = ($page - 1) * $limit;

    if ($search !== '') {
        $like = '%' . $search . '%';
        $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.brand LIKE ?)';
        $params = array_merge($params, [$like, $like, $like]);
    }
    if ($categoryId) {
        $where[] = 'p.category_id = ?';
        $params[] = $categoryId;
    }
    if ($supplierId) {
        $where[] = 'p.supplier_id = ?';
        $params[] = $supplierId;
    }
    if ($lowStock !== null) {
        $where[] = 'p.stock <= p.stock_min AND p.stock_min > 0';
    }
    if ($onlyActive === '1') {
        $where[] = 'p.is_active = 1';
    }

    $whereSQL = implode(' AND ', $where);

    // Count total for pagination
    $countStmt = $db->prepare("
        SELECT COUNT(*) FROM products p WHERE {$whereSQL}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    // Fetch page
    $params[] = $limit;
    $params[] = $offset;

    $listStmt = $db->prepare("
        SELECT p.id, p.sku, p.name, p.brand,
               p.category_id, c.name AS category_name,
               p.supplier_id, s.name AS supplier_name,
               p.unit_cost, p.unit_price, p.stock, p.stock_min,
               p.is_active, p.updated_at,
               (p.stock <= p.stock_min AND p.stock_min > 0) AS is_low_stock
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        LEFT JOIN suppliers  s ON s.id = p.supplier_id
        WHERE {$whereSQL}
        ORDER BY p.name ASC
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
// CREATE product
// ============================================================
function handleCreate(PDO $db, array $session): never
{
    requireRole($session, ['ceo', 'admin']);

    $data = getJsonInput();

    $name = trim($data['name'] ?? '');
    if ($name === '') {
        jsonResponse(['success' => false, 'message' => 'Product name is required'], 400);
    }

    $sku = trim($data['sku'] ?? '') ?: null;
    if ($sku !== null) {
        $skuCheck = $db->prepare("SELECT id FROM products WHERE sku = ?");
        $skuCheck->execute([$sku]);
        if ($skuCheck->fetch()) {
            jsonResponse(['success' => false, 'message' => "SKU '{$sku}' already exists"], 409);
        }
    }

    $unitCost = (float) ($data['unit_cost'] ?? 0);
    $unitPrice = (float) ($data['unit_price'] ?? 0);
    $stock = (float) ($data['stock'] ?? 0);
    $stockMin = (float) ($data['stock_min'] ?? 0);
    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);

    $db->beginTransaction();
    try {
        $db->prepare("
            INSERT INTO products
                (supplier_id, category_id, sku, name, brand, unit_cost, unit_price, stock, stock_min, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
                    ($data['supplier_id'] ?? null) ?: null,
                    ($data['category_id'] ?? null) ?: null,
                    $sku,
                    $name,
                    trim($data['brand'] ?? '') ?: null,
                    $unitCost,
                    $unitPrice,
                    $stock,
                    $stockMin,
                    isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
                ]);

        $productId = (int) $db->lastInsertId();

        // Record initial stock movement (only if stock > 0)
        if ($stock != 0) {
            recordStockMovement($db, [
                'product_id' => $productId,
                'branch_id' => $branchId,
                'movement_type' => 'initial',
                'quantity' => $stock,
                'stock_before' => 0,
                'stock_after' => $stock,
                'reference_type' => 'products',
                'reference_id' => $productId,
                'notes' => "Initial stock on product creation",
                'created_by' => $session['username'],
            ]);
        }

        $db->commit();

        logAudit(
            $db,
            'PRODUCT_CREATED',
            "Product '{$name}' (id={$productId}) created, initial stock={$stock}",
            'products',
            $productId,
            $session['user_id']
        );

        jsonResponse([
            'success' => true,
            'message' => 'Product created',
            'id' => $productId,
        ], 201);

    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// ============================================================
// UPDATE product (fields or stock-only)
// ============================================================
function handleUpdate(PDO $db, array $session, int $id, ?string $action): never
{
    requireRole($session, ['ceo', 'admin', 'manager']);

    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Product ID required'], 400);

    // ── Stock-only adjustment ─────────────────────────────────
    if ($action === 'stock') {
        $data = getJsonInput();

        $newStock = isset($data['stock']) ? (float) $data['stock'] : null;
        $adjustQty = isset($data['adjust_qty']) ? (float) $data['adjust_qty'] : null;
        $movementType = $data['movement_type'] ?? 'adjustment';
        $notes = $data['notes'] ?? null;
        $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);

        if ($newStock === null && $adjustQty === null) {
            jsonResponse(['success' => false, 'message' => 'Provide either stock (absolute) or adjust_qty (delta)'], 400);
        }

        $db->beginTransaction();
        try {
            // Lock row for atomic update
            $lockStmt = $db->prepare("SELECT stock FROM products WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->execute([$id]);
            $row = $lockStmt->fetch();

            if (!$row) {
                $db->rollBack();
                jsonResponse(['success' => false, 'message' => 'Product not found'], 404);
            }

            $stockBefore = (float) $row['stock'];

            if ($newStock !== null) {
                $stockAfter = $newStock;
                $qty = $stockAfter - $stockBefore;
            } else {
                $qty = $adjustQty;
                $stockAfter = $stockBefore + $qty;
            }

            if ($stockAfter < 0) {
                $db->rollBack();
                jsonResponse(['success' => false, 'message' => 'Resulting stock cannot be negative'], 422);
            }

            $db->prepare("UPDATE products SET stock = ? WHERE id = ?")
                ->execute([$stockAfter, $id]);

            recordStockMovement($db, [
                'product_id' => $id,
                'branch_id' => $branchId,
                'movement_type' => $movementType,
                'quantity' => $qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'reference_type' => $data['reference_type'] ?? 'products',
                'reference_id' => $data['reference_id'] ?? $id,
                'notes' => $notes,
                'created_by' => $session['username'],
            ]);

            $db->commit();

            logAudit(
                $db,
                'STOCK_ADJUSTED',
                "Product #{$id}: {$stockBefore} → {$stockAfter} ({$movementType})",
                'products',
                $id,
                $session['user_id']
            );

            jsonResponse([
                'success' => true,
                'message' => 'Stock updated',
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
            ]);

        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // ── Full product update ───────────────────────────────────
    // Only ceo and admin can change pricing/details
    requireRole($session, ['ceo', 'admin']);

    $data = getJsonInput();
    $fields = [];
    $params = [];

    $simpleFields = ['sku', 'name', 'brand'];
    foreach ($simpleFields as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $params[] = trim((string) $data[$col]) ?: null;
        }
    }
    $intFields = ['supplier_id', 'category_id'];
    foreach ($intFields as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $params[] = ($data[$col] !== null && $data[$col] !== '') ? (int) $data[$col] : null;
        }
    }
    $decimalFields = ['unit_cost', 'unit_price', 'stock_min'];
    foreach ($decimalFields as $col) {
        if (array_key_exists($col, $data)) {
            $fields[] = "{$col} = ?";
            $params[] = number_format((float) $data[$col], 4, '.', '');
        }
    }
    if (isset($data['is_active'])) {
        $fields[] = 'is_active = ?';
        $params[] = (int) (bool) $data['is_active'];
    }

    // If stock is being changed as part of a full update, handle via stock movement
    $stockChanged = array_key_exists('stock', $data);
    $branchId = (int) ($data['branch_id'] ?? $session['branch_id'] ?? 1);

    if (empty($fields) && !$stockChanged) {
        jsonResponse(['success' => false, 'message' => 'No fields to update'], 400);
    }

    $db->beginTransaction();
    try {
        // Lock for atomic stock change detection
        $lockStmt = $db->prepare("SELECT stock FROM products WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $lockStmt->execute([$id]);
        $row = $lockStmt->fetch();

        if (!$row) {
            $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Product not found'], 404);
        }

        if (!empty($fields)) {
            $params[] = $id;
            $db->prepare("UPDATE products SET " . implode(', ', $fields) . " WHERE id = ? AND deleted_at IS NULL")
                ->execute($params);
        }

        if ($stockChanged) {
            $stockBefore = (float) $row['stock'];
            $stockAfter = (float) $data['stock'];
            $qty = $stockAfter - $stockBefore;

            if ($stockAfter < 0) {
                $db->rollBack();
                jsonResponse(['success' => false, 'message' => 'Stock cannot be negative'], 422);
            }

            $db->prepare("UPDATE products SET stock = ? WHERE id = ?")
                ->execute([$stockAfter, $id]);

            if ($qty != 0) {
                recordStockMovement($db, [
                    'product_id' => $id,
                    'branch_id' => $branchId,
                    'movement_type' => 'purchase',
                    'quantity' => $qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reference_type' => 'products',
                    'reference_id' => $id,
                    'notes' => $data['notes'] ?? 'Stock updated via product edit',
                    'created_by' => $session['username'],
                ]);
            }
        }

        $db->commit();

        logAudit($db, 'PRODUCT_UPDATED', "Product #{$id} updated", 'products', $id, $session['user_id']);
        jsonResponse(['success' => true, 'message' => 'Product updated']);

    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// ============================================================
// DELETE (soft)
// ============================================================
function handleDelete(PDO $db, array $session, int $id): never
{
    requireCEO($session);

    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Product ID required'], 400);

    // Check if product appears in any open sale_items or service_order_parts
    $saleCheck = $db->prepare("
        SELECT COUNT(*) FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        WHERE si.product_id = ? AND s.status NOT IN ('paid','cancelled') AND s.deleted_at IS NULL
    ");
    $saleCheck->execute([$id]);
    if ((int) $saleCheck->fetchColumn() > 0) {
        jsonResponse([
            'success' => false,
            'message' => 'Product is linked to open sales. Close or cancel them before deleting.',
        ], 409);
    }

    $db->prepare("UPDATE products SET deleted_at = NOW(), is_active = 0 WHERE id = ?")
        ->execute([$id]);

    logAudit($db, 'PRODUCT_DELETED', "Product #{$id} soft-deleted", 'products', $id, $session['user_id']);
    jsonResponse(['success' => true, 'message' => 'Product deleted']);
}

// ============================================================
// MOVEMENTS (full history for a product)
// ============================================================
function handleMovements(PDO $db, array $session, int $id): never
{
    if (!$id)
        jsonResponse(['success' => false, 'message' => 'Product ID required'], 400);

    $page = max(1, (int) getParam('page', 1));
    $limit = min(200, max(1, (int) getParam('limit', 50)));
    $offset = ($page - 1) * $limit;

    $countStmt = $db->prepare("SELECT COUNT(*) FROM stock_movements WHERE product_id = ?");
    $countStmt->execute([$id]);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT id, movement_type, quantity, stock_before, stock_after,
               reference_type, reference_id, notes, created_by, created_at
        FROM stock_movements
        WHERE product_id = ?
        ORDER BY id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([$id, $limit, $offset]);

    jsonResponse([
        'success' => true,
        'product_id' => $id,
        'data' => $stmt->fetchAll(),
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => (int) ceil($total / $limit),
        ],
    ]);
}

// ============================================================
// Internal helper: insert one stock_movements row
// Call INSIDE an open transaction.
// ============================================================
function recordStockMovement(PDO $db, array $m): void
{
    $db->prepare("
        INSERT INTO stock_movements
            (product_id, branch_id, movement_type, quantity,
             stock_before, stock_after, reference_type, reference_id,
             notes, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
                $m['product_id'],
                $m['branch_id'],
                $m['movement_type'],
                number_format((float) $m['quantity'], 4, '.', ''),
                number_format((float) $m['stock_before'], 4, '.', ''),
                number_format((float) $m['stock_after'], 4, '.', ''),
                $m['reference_type'] ?? null,
                $m['reference_id'] ?? null,
                $m['notes'] ?? null,
                $m['created_by'] ?? null,
            ]);
}
