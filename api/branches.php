<?php
// ============================================================
// NeoCode POS — Branches API
// File    : api/branches.php
// Version : 2.0.0
//
// GET    /branches         → list active branches     (any auth)
// GET    /branches?id=N    → get single branch        (any auth)
// POST   /branches         → create branch            (ceo only)
// PUT    /branches?id=N    → update branch            (ceo only)
// DELETE /branches?id=N    → soft-delete branch       (ceo only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$id = (int) getParam('id', 0);

try {
    $db = getConnection();
    $session = requireAuth($db);

    checkRateLimit($db, 60, 'branches');

    // All mutating operations are CEO only
    if ($method !== 'GET') {
        requireCEO($session);
    }

    switch ($method) {
        // ── GET ───────────────────────────────────────────────
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT id, name, address, phone, is_active, created_at, updated_at
                    FROM branches
                    WHERE id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$id]);
                $branch = $stmt->fetch();

                if (!$branch) {
                    jsonResponse(['success' => false, 'message' => 'Branch not found'], 404);
                }
                jsonResponse(['success' => true, 'data' => $branch]);
            }

            $stmt = $db->query("
                SELECT id, name, address, phone, is_active, created_at, updated_at
                FROM branches
                WHERE deleted_at IS NULL
                ORDER BY id ASC
            ");
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

        // ── POST (create) ─────────────────────────────────────
        case 'POST':
            $data = getJsonInput();
            $name = trim($data['name'] ?? '');

            if ($name === '') {
                jsonResponse(['success' => false, 'message' => 'Branch name is required'], 400);
            }

            // Duplicate name check
            $dup = $db->prepare("SELECT id FROM branches WHERE name = ? AND deleted_at IS NULL");
            $dup->execute([$name]);
            if ($dup->fetch()) {
                jsonResponse(['success' => false, 'message' => 'A branch with this name already exists'], 409);
            }

            $db->prepare("
                INSERT INTO branches (name, address, phone, is_active)
                VALUES (?, ?, ?, ?)
            ")->execute([
                        $name,
                        trim($data['address'] ?? ''),
                        trim($data['phone'] ?? ''),
                        isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
                    ]);

            $newId = (int) $db->lastInsertId();
            logAudit($db, 'BRANCH_CREATED', "Branch '{$name}' created", 'branches', $newId, $session['user_id']);

            jsonResponse(['success' => true, 'message' => 'Branch created', 'id' => $newId], 201);

        // ── PUT (update) ──────────────────────────────────────
        case 'PUT':
            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Branch ID required'], 400);

            $data = getJsonInput();
            $fields = [];
            $params = [];

            if (isset($data['name'])) {
                $fields[] = 'name = ?';
                $params[] = trim($data['name']);
            }
            if (isset($data['address'])) {
                $fields[] = 'address = ?';
                $params[] = trim($data['address']);
            }
            if (isset($data['phone'])) {
                $fields[] = 'phone = ?';
                $params[] = trim($data['phone']);
            }
            if (isset($data['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int) (bool) $data['is_active'];
            }

            if (empty($fields)) {
                jsonResponse(['success' => false, 'message' => 'No fields to update'], 400);
            }

            $params[] = $id;
            $db->prepare("UPDATE branches SET " . implode(', ', $fields) . " WHERE id = ? AND deleted_at IS NULL")
                ->execute($params);

            logAudit($db, 'BRANCH_UPDATED', "Branch #{$id} updated", 'branches', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'Branch updated']);

        // ── DELETE (soft) ─────────────────────────────────────
        case 'DELETE':
            if (!$id)
                jsonResponse(['success' => false, 'message' => 'Branch ID required'], 400);

            // Protect the root branch (Matriz, id=1)
            if ($id === 1) {
                jsonResponse([
                    'success' => false,
                    'message' => 'The root branch (id=1) cannot be deleted.',
                ], 403);
            }

            // Check if branch still has active users
            $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE branch_id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() > 0) {
                jsonResponse([
                    'success' => false,
                    'message' => 'Cannot delete a branch that still has active users. Reassign them first.',
                ], 409);
            }

            $db->prepare("UPDATE branches SET deleted_at = NOW(), is_active = 0 WHERE id = ?")
                ->execute([$id]);

            logAudit($db, 'BRANCH_DELETED', "Branch #{$id} soft-deleted", 'branches', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'Branch deleted']);

        default:
            jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

} catch (PDOException $e) {
    error_log('[DB ERROR] branches.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
