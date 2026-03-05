<?php
// ============================================================
// NeoCode POS — Providers (Suppliers) API
// File    : api/providers.php
// Version : 2.0.0
//
// Route alias: proveedores.php (keep old .htaccess routes working)
//
// GET    /providers              → list suppliers, supports ?search=  (any auth)
// GET    /providers?id=N        → get supplier with linked products    (any auth)
// POST   /providers             → create supplier                      (ceo | admin)
// PUT    /providers?id=N        → update supplier                      (ceo | admin)
// DELETE /providers?id=N        → soft-delete supplier                 (ceo only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$id = (int) getParam('id', 0);
$search = trim(getParam('search', '') ?? '');

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'providers');

    switch ($method) {
        // ── GET ───────────────────────────────────────────────
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT s.id, s.name, s.contact, s.phone, s.email, s.address,
                           s.notes, s.is_active, s.created_at, s.updated_at,
                           COUNT(p.id) AS product_count
                    FROM suppliers s
                    LEFT JOIN products p ON p.supplier_id = s.id AND p.deleted_at IS NULL
                    WHERE s.id = ? AND s.deleted_at IS NULL
                    GROUP BY s.id
                ");
                $stmt->execute([$id]);
                $supplier = $stmt->fetch();

                if (!$supplier) {
                    jsonResponse(['success' => false, 'message' => 'Supplier not found'], 404);
                }
                jsonResponse(['success' => true, 'data' => $supplier]);
            }

            if ($search !== '') {
                $like = '%' . $search . '%';
                $stmt = $db->prepare("
                    SELECT s.id, s.name, s.contact, s.phone, s.email, s.is_active, s.created_at,
                           COUNT(p.id) AS product_count
                    FROM suppliers s
                    LEFT JOIN products p ON p.supplier_id = s.id AND p.deleted_at IS NULL
                    WHERE s.deleted_at IS NULL
                      AND (s.name LIKE ? OR s.contact LIKE ? OR s.email LIKE ?)
                    GROUP BY s.id
                    ORDER BY s.name ASC
                    LIMIT 100
                ");
                $stmt->execute([$like, $like, $like]);
            } else {
                $stmt = $db->query("
                    SELECT s.id, s.name, s.contact, s.phone, s.email, s.is_active, s.created_at,
                           COUNT(p.id) AS product_count
                    FROM suppliers s
                    LEFT JOIN products p ON p.supplier_id = s.id AND p.deleted_at IS NULL
                    WHERE s.deleted_at IS NULL
                    GROUP BY s.id
                    ORDER BY s.name ASC
                ");
            }

            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

        // ── POST (create) ─────────────────────────────────────
        case 'POST':
            requireRole($session, ['ceo', 'admin']);

            $data = getJsonInput();
            $name = trim($data['name'] ?? '');

            if ($name === '') {
                jsonResponse(['success' => false, 'message' => 'Supplier name is required'], 400);
            }

            $db->prepare("
                INSERT INTO suppliers (name, contact, phone, email, address, notes, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                        $name,
                        trim($data['contact'] ?? ''),
                        trim($data['phone'] ?? ''),
                        trim($data['email'] ?? ''),
                        trim($data['address'] ?? ''),
                        $data['notes'] ?? null,
                        isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
                    ]);

            $newId = (int) $db->lastInsertId();
            logAudit($db, 'SUPPLIER_CREATED', "Supplier '{$name}' created", 'suppliers', $newId, $session['user_id']);

            jsonResponse(['success' => true, 'message' => 'Supplier created', 'id' => $newId], 201);

        // ── PUT (update) ──────────────────────────────────────
        case 'PUT':
            requireRole($session, ['ceo', 'admin']);

            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Supplier ID required'], 400);

            $data = getJsonInput();
            $fields = [];
            $params = [];

            foreach (['name', 'contact', 'phone', 'email', 'address', 'notes'] as $col) {
                if (array_key_exists($col, $data)) {
                    $fields[] = "{$col} = ?";
                    $params[] = is_string($data[$col]) ? trim($data[$col]) : $data[$col];
                }
            }
            if (isset($data['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int) (bool) $data['is_active'];
            }

            if (empty($fields)) {
                jsonResponse(['success' => false, 'message' => 'No fields to update'], 400);
            }

            $params[] = $id;
            $db->prepare("UPDATE suppliers SET " . implode(', ', $fields) . " WHERE id = ? AND deleted_at IS NULL")
                ->execute($params);

            logAudit($db, 'SUPPLIER_UPDATED', "Supplier #{$id} updated", 'suppliers', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'Supplier updated']);

        // ── DELETE (soft) ─────────────────────────────────────
        case 'DELETE':
            requireCEO($session);

            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Supplier ID required'], 400);

            // Warn if supplier has active products (SET NULL on products.supplier_id via FK)
            $stmt = $db->prepare("SELECT COUNT(*) FROM products WHERE supplier_id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $productCount = (int) $stmt->fetchColumn();

            // Soft delete supplier — FK CASCADE will SET NULL on products.supplier_id
            $db->prepare("UPDATE suppliers SET deleted_at = NOW(), is_active = 0 WHERE id = ?")
                ->execute([$id]);

            logAudit(
                $db,
                'SUPPLIER_DELETED',
                "Supplier #{$id} soft-deleted. {$productCount} product(s) supplier_id set to NULL.",
                'suppliers',
                $id,
                $session['user_id']
            );

            jsonResponse([
                'success' => true,
                'message' => 'Supplier deleted' . ($productCount > 0 ? ". {$productCount} product(s) now have no supplier." : ''),
            ]);

        default:
            jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

} catch (PDOException $e) {
    error_log('[DB ERROR] providers.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
