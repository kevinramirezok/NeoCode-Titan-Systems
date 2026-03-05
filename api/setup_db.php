<?php
// ============================================================
// NeoCode POS — Database Setup Script
// File    : api/setup_db.php
// Version : 2.0.0
//
// PURPOSE:
//   Creates the database (if it doesn't exist) and runs the
//   full database/schema.sql against it.
//   Reads credentials from .env or falls back to environment
//   variables / hardcoded defaults for dev.
//
// USAGE:
//   CLI  : php api/setup_db.php
//   HTTP : http://host/api/setup_db.php?token=YOUR_SETUP_TOKEN
//
// SECURITY:
//   Set SETUP_TOKEN in .env to protect HTTP execution.
//   DISABLE or REMOVE this file after a successful install.
// ============================================================

define('SCHEMA_FILE', __DIR__ . '/../database/schema.sql');
define('SETUP_VER', '2.0.0');

// ---- Minimal .env loader (no dependencies required) --------
function loadEnv(string $path): void
{
    if (!file_exists($path))
        return;

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#'))
            continue;
        if (!str_contains($line, '='))
            continue;

        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val, " \t\n\r\0\x0B\"'");

        if (!isset($_ENV[$key]) && !isset($_SERVER[$key])) {
            putenv("{$key}={$val}");
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
}

loadEnv(__DIR__ . '/../.env');

// ---- Config from environment --------------------------------
$DB_HOST = getenv('DB_HOST') ?: '127.0.0.1';
$DB_PORT = getenv('DB_PORT') ?: '3306';
$DB_NAME = getenv('DB_NAME') ?: 'neocode_pos';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') ?: '';
$SETUP_TOKEN = getenv('SETUP_TOKEN') ?: '';

// ---- HTTP protection ----------------------------------------
$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    if ($SETUP_TOKEN !== '') {
        $received = $_GET['token'] ?? $_POST['token'] ?? '';
        if (!hash_equals($SETUP_TOKEN, $received)) {
            http_response_code(403);
            die(json_encode(['error' => 'Forbidden. Invalid setup token.']));
        }
    }
    header('Content-Type: text/plain; charset=utf-8');
}

// ---- Output helper ------------------------------------------
function out(string $msg, string $level = 'INFO'): void
{
    $prefix = match ($level) {
        'OK' => '[✓]',
        'FAIL' => '[✗]',
        'WARN' => '[!]',
        'HEAD' => '   ',
        default => '[i]',
    };
    echo ($prefix . ' ' . $msg . (php_sapi_name() === 'cli' ? PHP_EOL : "\n"));
}

// ============================================================
// STEP 0: Header
// ============================================================
out("=====================================================", 'HEAD');
out(" NeoCode POS — Setup Script v" . SETUP_VER, 'HEAD');
out("=====================================================", 'HEAD');
out("Host   : {$DB_HOST}:{$DB_PORT}");
out("DB Name: {$DB_NAME}");
out("");

// ============================================================
// STEP 1: Verify schema file
// ============================================================
if (!file_exists(SCHEMA_FILE)) {
    out("Schema file not found: " . SCHEMA_FILE, 'FAIL');
    out("Make sure database/schema.sql exists before running setup.", 'WARN');
    exit(1);
}
out("Schema file     : " . realpath(SCHEMA_FILE), 'OK');

// ============================================================
// STEP 2: Connect WITHOUT specifying a database, then CREATE it
// ============================================================
try {
    $dsn = "mysql:host={$DB_HOST};port={$DB_PORT};charset=utf8mb4";

    $rootPdo = new PDO($dsn, $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
    ]);

    out("Connection      : established", 'OK');

    // Safely quote the DB name (backticks, sanitized)
    $safeDbName = preg_replace('/[^a-zA-Z0-9_]/', '', $DB_NAME);
    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    out("Database        : `{$safeDbName}` ready", 'OK');

    $rootPdo->exec("USE `{$safeDbName}`");

} catch (PDOException $e) {
    out("Connection failed: " . $e->getMessage(), 'FAIL');
    out("Check DB_HOST, DB_PORT, DB_USER and DB_PASS in your .env file.", 'WARN');
    exit(1);
}

// ============================================================
// STEP 3: Parse and execute schema.sql
// ============================================================
out("");
out("Running schema migrations...", 'HEAD');

$sql = file_get_contents(SCHEMA_FILE);
if ($sql === false) {
    out("Cannot read " . SCHEMA_FILE, 'FAIL');
    exit(1);
}

// Strip block comments /* ... */ and line comments -- ...
$sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
$sql = preg_replace('/--[^\n]*\n?/', "\n", $sql);

// Split into individual statements
$statements = array_filter(
    array_map('trim', explode(';', $sql)),
    fn(string $s): bool => strlen($s) > 5
);

out("Statements found : " . count($statements));
out("");

// Disable FK checks for the session so tables can be created in any order
$rootPdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$rootPdo->exec("SET NAMES utf8mb4");

$executed = 0;
$warnings = [];

// Non-transactional control statements (no need to re-execute)
$skipPrefixes = ['SET FOREIGN_KEY_CHECKS', 'SET NAMES', 'SET SQL_MODE'];

foreach ($statements as $stmt) {
    $upper = strtoupper(ltrim($stmt));

    $skip = false;
    foreach ($skipPrefixes as $prefix) {
        if (str_starts_with($upper, strtoupper($prefix))) {
            $skip = true;
            break;
        }
    }
    if ($skip)
        continue;

    try {
        $rootPdo->exec($stmt);
        $executed++;

        // Print entity name if detectable
        if (preg_match('/(?:CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\s+`?(\w+)`?/i', $stmt, $m)) {
            $verb = str_starts_with($upper, 'CREATE') ? 'CREATE TABLE' : 'INSERT SEED ';
            out(str_pad($verb, 13) . ' → ' . $m[1], 'OK');
        }
    } catch (PDOException $e) {
        $msg = "[SKIP] " . substr(trim($stmt), 0, 80) . "… → " . $e->getMessage();
        out($msg, 'WARN');
        $warnings[] = $msg;
    }
}

$rootPdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// ============================================================
// STEP 4: Post-install verification
// ============================================================
out("");
out("=====================================================", 'HEAD');
out(" Post-install verification", 'HEAD');
out("=====================================================", 'HEAD');

$criticalTables = [
    'branches',
    'users',
    'active_sessions',
    'licenses',
    'settings',
    'suppliers',
    'customers',
    'products',
    'sales',
    'sale_items',
    'payments',
    'service_orders',
    'service_order_parts',
    'service_order_labor',
    'service_payments',
    'cash_outs',
    'cash_adjustments',
    'cash_cuts',
    'customer_follow_ups',
    'customer_notifications',
    'saved_reports',
    'audit_logs',
    'rate_limits',
];

$missing = [];
foreach ($criticalTables as $table) {
    try {
        $rootPdo->query("SELECT 1 FROM `{$table}` LIMIT 0");
        out(str_pad($table, 30), 'OK');
    } catch (PDOException $e) {
        out(str_pad($table, 30) . ' ← MISSING', 'FAIL');
        $missing[] = $table;
    }
}

// Verify CEO user
out("");
try {
    $ceo = $rootPdo->query("SELECT id, username, role, status FROM users WHERE username = 'LeonelRamirez' LIMIT 1")->fetch();
    if ($ceo) {
        out("CEO user: {$ceo['username']} (role={$ceo['role']}, status={$ceo['status']})", 'OK');
    } else {
        out("CEO user not found — check seed data in schema.sql", 'WARN');
        $missing[] = 'seed:ceo_user';
    }
} catch (PDOException $e) {
    out("Could not verify CEO user: " . $e->getMessage(), 'WARN');
}

// Verify branch
try {
    $branch = $rootPdo->query("SELECT id, name FROM branches WHERE id = 1 LIMIT 1")->fetch();
    if ($branch) {
        out("Default branch  : {$branch['name']} (id={$branch['id']})", 'OK');
    } else {
        out("Default branch (id=1) not found — check seed data", 'WARN');
    }
} catch (PDOException $e) {
    out("Could not verify branch: " . $e->getMessage(), 'WARN');
}

// Verify settings
try {
    $settingsCount = $rootPdo->query("SELECT COUNT(*) FROM settings")->fetchColumn();
    out("Settings rows   : {$settingsCount}", 'OK');
} catch (PDOException $e) {
    out("Could not query settings: " . $e->getMessage(), 'WARN');
}

// ============================================================
// STEP 5: Summary
// ============================================================
out("");
out("=====================================================", 'HEAD');
out(" Summary", 'HEAD');
out("=====================================================", 'HEAD');
out("Statements executed : {$executed}");
out("Warnings            : " . count($warnings));
out("Missing tables      : " . count($missing));

if (empty($missing)) {
    out("");
    out("✅  SETUP COMPLETE — NeoCode POS is ready.", 'OK');
    out("");
    out("⚠️  REQUIRED NEXT STEPS:", 'WARN');
    out("  1. Change CEO password:  UPDATE users SET password_hash=? WHERE username='LeonelRamirez'");
    out("     Generate hash:  php -r \"echo password_hash('YourPass', PASSWORD_BCRYPT, ['cost'=>12]);\"");
    out("  2. Activate license from the admin UI.");
    out("  3. REMOVE or RENAME this file:  mv api/setup_db.php api/setup_db.php.done");
    out("  4. Set SETUP_TOKEN in .env to protect any future re-runs.");
    exit(0);
} else {
    out("");
    out("❌  SETUP INCOMPLETE. Check errors above.", 'FAIL');
    out("Missing tables:", 'WARN');
    foreach ($missing as $t) {
        out("   - {$t}", 'WARN');
    }
    out("Verify database/schema.sql and DB user permissions.", 'WARN');
    exit(1);
}
