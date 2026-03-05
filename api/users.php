<?php
// ============================================================
// NeoCode POS — Users API
// File    : api/users.php  (route alias: api/usuarios.php)
// Version : 2.0.0
//
// Public endpoints  (no auth required):
//   POST  ?action=login     → handleLogin()
//   POST  ?action=logout    → handleLogout()
//   GET   ?action=verify    → handleVerify()
//
// Protected endpoints (requireAuth):
//   GET   /                         → list users   (any role)
//   GET   ?id=N                     → get user     (any role)
//   POST  /                         → create user  (ceo only)
//   PUT   ?id=N                     → update user  (ceo only)
//   DELETE?id=N                     → soft-delete  (ceo only)
//   GET   ?action=sessions          → list sessions (ceo only)
//   DELETE?action=sessions&id=N     → kill session  (ceo only)
//   PUT   ?action=unlock&id=N       → unlock account (ceo only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

// ── CEO protection constant ──────────────────────────────────
define('CEO_USERNAME', 'LeonelRamirez');

// ── Router ───────────────────────────────────────────────────
$method = getMethod();
$action = getParam('action', '');
$id = (int) getParam('id', 0);

try {
    $db = getConnection();

    // ── Public routes ────────────────────────────────────────
    match (true) {
        $action === 'login' => (function () use ($db): never{
                checkLoginRateLimit($db);
                handleLogin($db); })(),
        $action === 'logout' => handleLogout($db),
        $action === 'verify' => handleVerify($db),
        default => null,
    };

    // ── Protected routes ─────────────────────────────────────
    $session = requireAuth($db);
    checkRateLimit($db, 60, 'users');

    match (true) {
        $action === 'sessions' => handleSessions($db, $session, $method, $id),
        $action === 'unlock' && $id => handleUnlock($db, $session, $id),
        $action === 'change-password' => handleChangePassword($db, $session),
        default => handleCrud($db, $session, $method, $id),
    };

} catch (PDOException $e) {
    // Never leak SQL details to the client
    error_log('[DB ERROR] users.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Database error'], 500);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ============================================================
// LOGIN
// ============================================================
function handleLogin(PDO $db): never
{
    if (getMethod() !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

    $data = getJsonInput();
    $username = trim($data['username'] ?? $data['usuario'] ?? '');
    $password = $data['password'] ?? '';

    if ($username === '' || $password === '') {
        jsonResponse(['success' => false, 'message' => 'Username and password are required'], 400);
    }

    // ── Fetch user ───────────────────────────────────────────
    $stmt = $db->prepare("
        SELECT
            u.id, u.name, u.username, u.email,
            u.password_hash, u.role, u.status,
            u.failed_logins, u.branch_id,
            b.name AS branch_name
        FROM users u
        INNER JOIN branches b ON b.id = u.branch_id
        WHERE u.username   = ?
          AND u.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    // ── User not found — generic message (no enumeration) ────
    if (!$user) {
        logAudit($db, 'LOGIN_FAIL', "Unknown username: {$username}");
        jsonResponse(['success' => false, 'message' => 'Invalid credentials'], 401);
    }

    // ── Account locked guard ─────────────────────────────────
    if ($user['status'] === 'locked') {
        logAudit($db, 'LOGIN_BLOCKED', "Locked account login attempt: {$username}", 'users', $user['id'], $user['id']);
        jsonResponse([
            'success' => false,
            'message' => 'Account locked due to multiple failed login attempts. Contact an administrator.',
        ], 403);
    }

    if ($user['status'] === 'inactive') {
        jsonResponse(['success' => false, 'message' => 'Account is inactive. Contact an administrator.'], 403);
    }

    // ── Password verification ─────────────────────────────────
    if (!password_verify($password, $user['password_hash'])) {
        $newFailCount = $user['failed_logins'] + 1;
        $newStatus = $newFailCount >= MAX_FAILED_LOGINS ? 'locked' : $user['status'];

        $db->prepare("
            UPDATE users
            SET failed_logins = ?,
                status        = ?
            WHERE id = ?
        ")->execute([$newFailCount, $newStatus, $user['id']]);

        logAudit(
            $db,
            'LOGIN_FAIL',
            "Wrong password (attempt {$newFailCount}/" . MAX_FAILED_LOGINS . ")" .
            ($newStatus === 'locked' ? ' → ACCOUNT LOCKED' : ''),
            'users',
            $user['id'],
            $user['id']
        );

        $message = $newStatus === 'locked'
            ? 'Account locked after multiple failed attempts. Contact an administrator.'
            : 'Invalid credentials';

        jsonResponse(['success' => false, 'message' => $message], 401);
    }

    // ── Rehash if cost factor changed (transparent upgrade) ───
    if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
        $fresh = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
            ->execute([$fresh, $user['id']]);
    }

    // ── Reset failed logins + record last login ───────────────
    $ip = clientIp();
    $db->prepare("
        UPDATE users
        SET failed_logins  = 0,
            status         = 'active',
            last_login_at  = NOW(),
            last_login_ip  = ?
        WHERE id = ?
    ")->execute([$ip, $user['id']]);

    // ── Invalidate previous sessions for this user (single-session policy) ──
    // Comment out the line below to allow concurrent sessions.
    $db->prepare("UPDATE active_sessions SET is_active = 0 WHERE user_id = ? AND is_active = 1")
        ->execute([$user['id']]);

    // ── Create new session ────────────────────────────────────
    $token = bin2hex(random_bytes(64)); // 128-char hex token
    $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);

    $db->prepare("
        INSERT INTO active_sessions
            (user_id, token, ip_address, user_agent, started_at, last_activity_at, is_active)
        VALUES (?, ?, ?, ?, NOW(), NOW(), 1)
    ")->execute([$user['id'], $token, $ip, $userAgent]);

    // ── Set httpOnly cookie ───────────────────────────────────
    setSessionCookie($token);

    // ── Audit log ─────────────────────────────────────────────
    logAudit($db, 'LOGIN_OK', "Successful login from {$ip}", 'users', $user['id'], $user['id']);

    // ── Response (NO password_hash in payload) ────────────────
    jsonResponse([
        'success' => true,
        'message' => 'Login successful',
        'token' => $token,          // Also returned for Bearer-header clients (mobile/SPA)
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
            'branch_id' => $user['branch_id'],
            'branch_name' => $user['branch_name'],
        ],
    ]);
}

// ============================================================
// LOGOUT
// ============================================================
function handleLogout(PDO $db): never
{
    $token = resolveToken();

    if ($token !== '') {
        $db->prepare("UPDATE active_sessions SET is_active = 0 WHERE token = ?")
            ->execute([$token]);
    }

    _expireSessionCookie();
    logAudit($db, 'LOGOUT', 'User logged out');

    jsonResponse(['success' => true, 'message' => 'Logged out successfully']);
}

// ============================================================
// VERIFY (used by frontend on page load to check session)
// ============================================================
function handleVerify(PDO $db): never
{
    $token = resolveToken();

    if ($token === '') {
        jsonResponse(['success' => false, 'valid' => false, 'message' => 'No session token'], 401);
    }

    $ttl = SESSION_TTL_MINUTES * 60;

    $stmt = $db->prepare("
        SELECT
            u.id, u.name, u.username, u.role,
            u.branch_id, b.name AS branch_name,
            s.last_activity_at
        FROM active_sessions s
        INNER JOIN users    u ON u.id   = s.user_id
        INNER JOIN branches b ON b.id   = u.branch_id
        WHERE s.token      = ?
          AND s.is_active  = 1
          AND u.status     = 'active'
          AND u.deleted_at IS NULL
          AND TIMESTAMPDIFF(SECOND, s.last_activity_at, NOW()) < ?
    ");
    $stmt->execute([$token, $ttl]);
    $user = $stmt->fetch();

    if (!$user) {
        _expireSessionCookie();
        jsonResponse(['success' => false, 'valid' => false, 'message' => 'Session expired'], 401);
    }

    // Slide TTL
    $db->prepare("UPDATE active_sessions SET last_activity_at = NOW() WHERE token = ?")
        ->execute([$token]);

    jsonResponse([
        'success' => true,
        'valid' => true,
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'username' => $user['username'],
            'role' => $user['role'],
            'branch_id' => $user['branch_id'],
            'branch_name' => $user['branch_name'],
        ],
    ]);
}

// ============================================================
// CRUD (list / get / create / update / soft-delete)
// ============================================================
function handleCrud(PDO $db, array $session, string $method, int $id): never
{
    if ($method !== 'GET') {
        requireCEO($session);
    }

    switch ($method) {
        // ── GET ───────────────────────────────────────────────
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT u.id, u.name, u.username, u.email, u.role, u.status,
                           u.branch_id, b.name AS branch_name, u.last_login_at, u.created_at
                    FROM users u
                    INNER JOIN branches b ON b.id = u.branch_id
                    WHERE u.id = ? AND u.deleted_at IS NULL
                ");
                $stmt->execute([$id]);
                $user = $stmt->fetch();

                if (!$user) {
                    jsonResponse(['success' => false, 'message' => 'User not found'], 404);
                }
                jsonResponse(['success' => true, 'data' => $user]);
            }

            $stmt = $db->query("
                SELECT u.id, u.name, u.username, u.email, u.role, u.status,
                       u.branch_id, b.name AS branch_name, u.last_login_at, u.created_at
                FROM users u
                INNER JOIN branches b ON b.id = u.branch_id
                WHERE u.deleted_at IS NULL
                ORDER BY u.id ASC
            ");
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

        // ── POST (create) ─────────────────────────────────────
        case 'POST':
            $data = getJsonInput();

            $newUsername = trim($data['username'] ?? $data['usuario'] ?? '');
            $newPassword = $data['password'] ?? '';

            if ($newUsername === '' || $newPassword === '') {
                jsonResponse(['success' => false, 'message' => 'username and password are required'], 400);
            }

            // Duplicate check
            $exists = $db->prepare("SELECT id FROM users WHERE username = ?");
            $exists->execute([$newUsername]);
            if ($exists->fetch()) {
                jsonResponse(['success' => false, 'message' => 'Username already exists'], 409);
            }

            $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);

            $db->prepare("
                INSERT INTO users (branch_id, name, username, email, password_hash, role, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ")->execute([
                        (int) ($data['branch_id'] ?? 1),
                        trim($data['name'] ?? $data['nombre'] ?? ''),
                        $newUsername,
                        trim($data['email'] ?? ''),
                        $hash,
                        $data['role'] ?? $data['rol'] ?? 'seller',
                    ]);

            $newId = (int) $db->lastInsertId();
            logAudit($db, 'USER_CREATED', "User {$newUsername} created", 'users', $newId, $session['user_id']);

            jsonResponse(['success' => true, 'message' => 'User created', 'id' => $newId], 201);

        // ── PUT (update) ──────────────────────────────────────
        case 'PUT':
            if (!$id)
                jsonResponse(['success' => false, 'message' => 'User ID required'], 400);

            $data = getJsonInput();
            $fields = [];
            $params = [];

            if (isset($data['name']) || isset($data['nombre'])) {
                $fields[] = 'name = ?';
                $params[] = trim($data['name'] ?? $data['nombre']);
            }
            if (isset($data['email'])) {
                $fields[] = 'email = ?';
                $params[] = trim($data['email']);
            }
            if (isset($data['role']) || isset($data['rol'])) {
                $fields[] = 'role = ?';
                $params[] = $data['role'] ?? $data['rol'];
            }
            if (isset($data['branch_id'])) {
                $fields[] = 'branch_id = ?';
                $params[] = (int) $data['branch_id'];
            }
            if (isset($data['status'])) {
                $fields[] = 'status = ?';
                $params[] = $data['status'];
            }
            if (!empty($data['password'])) {
                $fields[] = 'password_hash = ?';
                $params[] = password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]);
                $fields[] = 'failed_logins = 0';
            }

            if (empty($fields)) {
                jsonResponse(['success' => false, 'message' => 'No fields to update'], 400);
            }

            $params[] = $id;
            $db->prepare("UPDATE users SET " . implode(', ', $fields) . " WHERE id = ? AND deleted_at IS NULL")
                ->execute($params);

            logAudit($db, 'USER_UPDATED', "User #{$id} updated", 'users', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'User updated']);

        // ── DELETE (soft-delete) ──────────────────────────────
        case 'DELETE':
            if (!$id)
                jsonResponse(['success' => false, 'message' => 'User ID required'], 400);

            // CEO is permanently protected
            $target = $db->prepare("SELECT username, role FROM users WHERE id = ?");
            $target->execute([$id]);
            $targetUser = $target->fetch();

            if (!$targetUser) {
                jsonResponse(['success' => false, 'message' => 'User not found'], 404);
            }

            if ($targetUser['username'] === CEO_USERNAME || $targetUser['role'] === 'ceo') {
                jsonResponse([
                    'success' => false,
                    'message' => 'The CEO account cannot be deleted. It is protected by the system.',
                ], 403);
            }

            // Soft delete + kill active sessions
            $db->prepare("UPDATE users SET deleted_at = NOW() WHERE id = ?")
                ->execute([$id]);
            $db->prepare("UPDATE active_sessions SET is_active = 0 WHERE user_id = ?")
                ->execute([$id]);

            logAudit($db, 'USER_DELETED', "User #{$id} soft-deleted", 'users', $id, $session['user_id']);
            jsonResponse(['success' => true, 'message' => 'User deleted']);

        default:
            jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }
}

// ============================================================
// SESSIONS (CEO-only session dashboard)
// ============================================================
function handleSessions(PDO $db, array $session, string $method, int $id): never
{
    requireCEO($session);

    if ($method === 'GET') {
        $stmt = $db->query("
            SELECT s.id, s.user_id, u.username, u.name, u.role,
                   s.ip_address, s.started_at, s.last_activity_at, s.is_active
            FROM active_sessions s
            INNER JOIN users u ON u.id = s.user_id
            WHERE s.is_active = 1
            ORDER BY s.last_activity_at DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }

    if ($method === 'DELETE') {
        if (!$id)
            jsonResponse(['success' => false, 'message' => 'Session ID required'], 400);

        $db->prepare("UPDATE active_sessions SET is_active = 0 WHERE id = ?")
            ->execute([$id]);

        logAudit($db, 'SESSION_KILLED', "Session #{$id} terminated by CEO", 'active_sessions', $id, $session['user_id']);
        jsonResponse(['success' => true, 'message' => 'Session terminated']);
    }

    jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
}

// ============================================================
// UNLOCK account (CEO resets failed_logins and status)
// ============================================================
function handleUnlock(PDO $db, array $session, int $id): never
{
    requireCEO($session);

    $db->prepare("
        UPDATE users
        SET failed_logins = 0,
            status        = 'active'
        WHERE id = ?
    ")->execute([$id]);

    logAudit($db, 'ACCOUNT_UNLOCKED', "User #{$id} unlocked by CEO", 'users', $id, $session['user_id']);
    jsonResponse(['success' => true, 'message' => 'Account unlocked']);
}

// ============================================================
// CHANGE PASSWORD (self-service or CEO)
// ============================================================
function handleChangePassword(PDO $db, array $session): never
{
    if (getMethod() !== 'PUT') {
        jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
    }

    $data = getJsonInput();
    $currentPass = $data['current_password'] ?? '';
    $newPass = $data['new_password'] ?? '';
    $targetId = (int) ($data['user_id'] ?? $session['user_id']);

    // Only CEO can change another user's password; others can only change their own
    if ($targetId !== $session['user_id']) {
        requireCEO($session);
    }

    if (strlen($newPass) < 8) {
        jsonResponse(['success' => false, 'message' => 'New password must be at least 8 characters'], 422);
    }

    // Fetch current hash
    $stmt = $db->prepare("SELECT password_hash FROM users WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$targetId]);
    $row = $stmt->fetch();

    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'User not found'], 404);
    }

    // Self-service: must verify current password
    if ($targetId === $session['user_id'] && !password_verify($currentPass, $row['password_hash'])) {
        jsonResponse(['success' => false, 'message' => 'Current password is incorrect'], 401);
    }

    $newHash = password_hash($newPass, PASSWORD_BCRYPT, ['cost' => 12]);

    $db->prepare("UPDATE users SET password_hash = ?, failed_logins = 0 WHERE id = ?")
        ->execute([$newHash, $targetId]);

    // Invalidate all sessions for security (force re-login)
    $db->prepare("UPDATE active_sessions SET is_active = 0 WHERE user_id = ?")
        ->execute([$targetId]);

    _expireSessionCookie();

    logAudit($db, 'PASSWORD_CHANGED', "Password changed for user #{$targetId}", 'users', $targetId, $session['user_id']);
    jsonResponse(['success' => true, 'message' => 'Password changed. Please log in again.']);
}
