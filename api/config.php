<?php
// ============================================================
// NeoCode POS — API Bootstrap / Configuration
// File    : api/config.php
// Version : 2.0.0
//
// Responsibilities:
//   - Load environment variables from ../.env
//   - Expose getConnection() : PDO (singleton)
//   - Handle CORS preflight and security headers
//   - Helpers: getMethod(), getParam(), getJsonInput(),
//              jsonResponse(), sanitize()
// ============================================================

// ── .env loader ─────────────────────────────────────────────
(function (): void{
    $envFile = __DIR__ . '/../.env';
    if (!file_exists($envFile))
        return;

    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '='))
            continue;

        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");

        if (!isset($_ENV[$k]) && !isset($_SERVER[$k])) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
    }
})();

// ── Database config ──────────────────────────────────────────
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'neocode_pos');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

// ── App config ───────────────────────────────────────────────
define('SESSION_TTL_MINUTES', (int) (getenv('SESSION_TTL_MINUTES') ?: 480));
define('MAX_FAILED_LOGINS', (int) (getenv('MAX_FAILED_LOGINS') ?: 5));
define('APP_ENV', getenv('APP_ENV') ?: 'production');

// ── PDO singleton ────────────────────────────────────────────
/** @var PDO|null */
$_pdoInstance = null;

function getConnection(): PDO
{
    global $_pdoInstance;
    if ($_pdoInstance !== null)
        return $_pdoInstance;

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $_pdoInstance = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
    ]);

    return $_pdoInstance;
}

// ── CORS ─────────────────────────────────────────────────────
(function (): void{
    $rawOrigins = getenv('CORS_ORIGINS') ?: 'http://localhost,http://127.0.0.1';
    $allowed = array_map('trim', explode(',', $rawOrigins));
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if (in_array($origin, $allowed, true) || APP_ENV === 'development') {
        header("Access-Control-Allow-Origin: {$origin}");
        header('Access-Control-Allow-Credentials: true');
    }

    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    header('Access-Control-Max-Age: 3600');

    // Security headers
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
})();

// ── Helpers ──────────────────────────────────────────────────

/** HTTP method of the current request. */
function getMethod(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/** Query-string parameter with basic trim. */
function getParam(string $key, mixed $default = null): mixed
{
    return isset($_GET[$key]) ? trim($_GET[$key]) : $default;
}

/** Decode JSON body. Terminates with 400 on malformed input. */
function getJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if (empty($raw))
        return [];

    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        jsonResponse(['success' => false, 'message' => 'Invalid JSON body'], 400);
    }

    return $data ?? [];
}

/**
 * Send JSON response and terminate execution.
 *
 * @param array $data
 * @param int   $status HTTP status code
 */
function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Basic string sanitization. Does NOT replace prepared statements. */
function sanitize(mixed $val): string
{
    return htmlspecialchars(trim((string) $val), ENT_QUOTES, 'UTF-8');
}

/** Client IP — prefers X-Forwarded-For behind trusted proxies. */
function clientIp(): string
{
    // Only trust X-Forwarded-For if behind a known proxy (simplification).
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($forwarded) {
        return trim(explode(',', $forwarded)[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
