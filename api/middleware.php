<?php
// ============================================================
// NeoCode POS — Auth Middleware
// File    : api/middleware.php
// Version : 2.0.0
//
// Functions exposed:
//   requireAuth(PDO)         → array (session payload) or 401
//   requireRole(array, PDO)  → void or 403
//   requireCEO(array)        → void or 403
//   checkRateLimit(PDO, int, string) → void or 429
//   logAudit(PDO, string, string|null, string|null, int|null) → void
//
// Token resolution order:
//   1. HttpOnly Cookie "neocode_session"   (preferred — XSS-safe)
//   2. Authorization: Bearer <token>       (fallback for non-browser clients)
//
// Session expiry: SESSION_TTL_MINUTES (default 480 min) enforced
//   against active_sessions.last_activity_at.
// ============================================================

// ── Token extraction ─────────────────────────────────────────

function resolveToken(): string
{
    // 1. HttpOnly cookie (XSS-resistant)
    if (!empty($_COOKIE['neocode_session'])) {
        return trim($_COOKIE['neocode_session']);
    }

    // 2. Authorization header (mobile / API clients)
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? (getallheaders()['Authorization'] ?? '');

    if (str_starts_with($header, 'Bearer ')) {
        return trim(substr($header, 7));
    }

    return '';
}

// ── requireAuth ──────────────────────────────────────────────

/**
 * Validate the session token and return the session payload.
 * Terminates with 401 if invalid or expired.
 *
 * Returned array keys:
 *   session_id, user_id, name, username, role, branch_id, branch_name, token
 */
function requireAuth(PDO $db): array
{
    $token = resolveToken();

    if (empty($token)) {
        jsonResponse(['success' => false, 'message' => 'Authentication required'], 401);
    }

    // TTL threshold
    $ttlSeconds = SESSION_TTL_MINUTES * 60;

    $stmt = $db->prepare("
        SELECT
            s.id            AS session_id,
            s.token,
            s.user_id,
            u.name,
            u.username,
            u.role,
            u.branch_id,
            b.name          AS branch_name,
            s.last_activity_at
        FROM active_sessions s
        INNER JOIN users  u ON u.id         = s.user_id
        INNER JOIN branches b ON b.id       = u.branch_id
        WHERE s.token      = ?
          AND s.is_active  = 1
          AND u.status     = 'active'
          AND u.deleted_at IS NULL
          AND TIMESTAMPDIFF(SECOND, s.last_activity_at, NOW()) < ?
    ");
    $stmt->execute([$token, $ttlSeconds]);
    $session = $stmt->fetch();

    if (!$session) {
        // Invalidate the cookie proactively (prevents stale cookie loops)
        _expireSessionCookie();
        jsonResponse(['success' => false, 'message' => 'Session expired or invalid'], 401);
    }

    // Slide the expiry window
    $db->prepare("UPDATE active_sessions SET last_activity_at = NOW() WHERE id = ?")
        ->execute([$session['session_id']]);

    return $session;
}

// ── Role guards ──────────────────────────────────────────────

/**
 * Require one of the allowed roles.
 * @param array    $session   Result of requireAuth()
 * @param string[] $roles     e.g. ['ceo','admin']
 */
function requireRole(array $session, array $roles): void
{
    if (!in_array($session['role'], $roles, true)) {
        jsonResponse([
            'success' => false,
            'message' => 'Insufficient permissions',
            'required_roles' => $roles,
        ], 403);
    }
}

/**
 * Shorthand: only the CEO role is allowed.
 */
function requireCEO(array $session): void
{
    requireRole($session, ['ceo']);
}

// ── Rate limiting ─────────────────────────────────────────────

/**
 * Check request rate for the current IP in the given context.
 * Purges records older than $windowSeconds before counting.
 *
 * @param PDO    $db
 * @param int    $maxRequests  Max allowed hits in the window
 * @param string $context      Logical context label (e.g. 'login', 'api')
 * @param int    $windowSeconds
 */
function checkRateLimit(
    PDO $db,
    int $maxRequests = 60,
    string $context = 'api',
    int $windowSeconds = 60
): void {
    $ip = clientIp();
    $now = time();
    $min = $now - $windowSeconds;

    // Purge stale records
    $db->prepare("DELETE FROM rate_limits WHERE context = ? AND hit_at < ?")
        ->execute([$context, $min]);

    // Count current hits
    $count = (int) $db->prepare("
        SELECT COUNT(*) FROM rate_limits
        WHERE ip_address = ? AND context = ? AND hit_at >= ?
    ")->execute([$ip, $context, $min])
        ? $db->query("SELECT FOUND_ROWS()")->fetchColumn()
        : 0;

    // Re-query for accuracy (execute() returns bool, not count)
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM rate_limits
        WHERE ip_address = ? AND context = ? AND hit_at >= ?
    ");
    $stmt->execute([$ip, $context, $min]);
    $count = (int) $stmt->fetchColumn();

    if ($count >= $maxRequests) {
        header('Retry-After: ' . $windowSeconds);
        jsonResponse([
            'success' => false,
            'message' => "Too many requests. Try again in {$windowSeconds}s.",
        ], 429);
    }

    // Record this hit
    $db->prepare("INSERT INTO rate_limits (ip_address, context, hit_at) VALUES (?, ?, ?)")
        ->execute([$ip, $context, $now]);
}

/**
 * Stricter rate limit for login endpoint: 10 attempts / 5 min.
 */
function checkLoginRateLimit(PDO $db): void
{
    checkRateLimit($db, 10, 'login', 300);
}

// ── Audit log ─────────────────────────────────────────────────

/**
 * Write an immutable audit record.
 *
 * @param PDO         $db
 * @param string      $action      EVENT constant: 'LOGIN_OK', 'SALE_CREATED', ...
 * @param string|null $details     Human-readable or JSON string
 * @param string|null $entityType  Table name: 'users', 'sales', ...
 * @param int|null    $entityId    PK of the affected row
 * @param int|null    $userId      users.id (null for anonymous events)
 */
function logAudit(
    PDO $db,
    string $action,
    ?string $details = null,
    ?string $entityType = null,
    ?int $entityId = null,
    ?int $userId = null
): void {
    try {
        $db->prepare("
            INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, details, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
                    $userId,
                    $action,
                    $entityType,
                    $entityId,
                    $details,
                    clientIp(),
                    substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
                ]);
    } catch (Throwable) {
        // Audit failure must never crash the main request
        error_log("[AUDIT FAIL] action={$action} details={$details}");
    }
}

// ── Cookie helpers ────────────────────────────────────────────

/**
 * Set the HttpOnly session cookie.
 * SameSite=Lax works for same-domain frontends.
 * Switch to SameSite=None; Secure for cross-domain HTTPS.
 */
function setSessionCookie(string $token): void
{
    $ttl = SESSION_TTL_MINUTES * 60;

    setcookie('neocode_session', $token, [
        'expires' => time() + $ttl,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']),   // HTTPS in production
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Clear the session cookie on logout / expiry. */
function _expireSessionCookie(): void
{
    setcookie('neocode_session', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
