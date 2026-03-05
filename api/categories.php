<?php
// ============================================================
// NeoCode POS — Categories API
// File    : api/categories.php
// Version : 2.0.0
//
// GET    /categories         → list categories with product count  (any auth)
// GET    /categories?id=N   → get single category                 (any auth)
// POST   /categories        → create category                     (ceo | admin)
// PUT    /categories?id=N   → update category                     (ceo | admin)
// DELETE /categories?id=N   → soft-delete category                (ceo only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$id = (int) getParam('id', 0);

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'categories');

    switch ($method) {
        // ── GET ───────────────────────────────────────────────
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT c.id, c.name, c.description, c.is_active, c.created_at, c.updated_at,
                           COUNT(p.id) AS product_count
                    FROM categories c
                    LEFT JOIN products p ON p.category_id = c.id AND p.deleted_at IS NULL
                    WHERE c.id = ? AND c.deleted_at IS NULL
                    GROUP BY c.id
                ");
                $stmt->execute([$id]);
                $cat = $stmt->fetch();

                if (!$cat) {
                    jsonResponse(['success' => false, 'message' => 'Category not found'], 404);
                }
                jsonResponse(['success' => true, 'data' => $cat]);
            }

            $stmt = $db->query("
                SELECT c.id, c.name, c.description, c.is_active, c.created_at,
                       COUNT(p.id) AS product_count
                FROM categories c
                LEFT JOIN products p ON p.category_id = c.id AND p.deleted_at IS NULL
                WHERE c.deleted_at IS NULL
                GROUP BY c.id
                ORDER BY c.name ASC
            ");
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

        // ── POST (create) ─────────────────────────────────────
        case 'POST':
            requireRole($session, ['ceo', 'admin']);

            $data = getJsonInput();
            $name = trim($data['name'] ?? '');

            if ($name === '') {
                jsonResponse(['success' => false, 'message' => 'Category name is required'], 400);
            }

            // Duplicate check (including soft-deleted — force unique names)
            $dup = $db->prepare("SELECT id FROM categories WHERE name = ?");
            $dup->execute([$name]);
            if ($dup->fetch()) {
                jsonResponse(['success' => false, 'message' => 'Category name already exists'], 409);
            }

            $db->prepare("
                INSERT INTO categories (name, description, is_active)
                VALUES (?, ?, ?)
            ")->execute([
                        $name,
                        trim($data['description'] ?? ''),
                        isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
                    ]);

            $newId = (int) $db->lastInsertId();
            logAudit($db, 'CATEGORY_CREATED', "Category '{$name}' created", 'categories', $newId, $session['user_id']);

            jsonResponse(['success' => true, 'message' => 'Category created', 'id' => $newId], 201);

        // ── PUT (update) ──────────────────────────────────────
        case 'PUT':
            requireRole($session, ['ceo', 'admin']);

            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Category ID required'], 400);

            $data = getJsonInput();
            $fields = [];
            $params = [];

            if (isset($data['name'])) {
                $fields[] = 'name = ?';
                $params[] = trim($data['name']);
            }
            if (isset($data['description'])) {
                $fields[] = 'description = ?';
                $params[] = trim($data['description']);
            }
            if (isset($data['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int) (bool) $data['is_active'];
            }

            if (empty($fields)) {
                jsonResponse(['success' => false, 'message' => 'No fields to update'], 400);
            }

            $params[] = $id;
            $db->prepare("UPDATE categories SET " . implode(', ', $fields) . " WHERE id = ? AND deleted_at IS NULL")
                ->execute($params);

            logAudit($db, 'CATEGORY_UPDATED', "Category #{$id} updated", 'categories', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'Category updated']);

        // ── DELETE (soft) ─────────────────────────────────────
        case 'DELETE':
            requireCEO($session);

            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Category ID required'], 400);

            // Check for active products in this category
            $stmt = $db->prepare("SELECT COUNT(*) FROM products WHERE category_id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $productCount = (int) $stmt->fetchColumn();

            if ($productCount > 0) {
                jsonResponse([
                    'success' => false,
                    'message' => "Cannot delete: {$productCount} active product(s) use this category. Reassign them first.",
                ], 409);
            }

            $db->prepare("UPDATE categories SET deleted_at = NOW(), is_active = 0 WHERE id = ?")
                ->execute([$id]);

            logAudit($db, 'CATEGORY_DELETED', "Category #{$id} soft-deleted", 'categories', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'Category deleted']);

        default:
            jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

} catch (PDOException $e) {
    error_log('[DB ERROR] categories.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
