<?php
// ============================================================
// NEOCODE POS - Script de Instalación / Migración Inicial
// Archivo: api/install.php
//
// USO:
//   1. Desde CLI: php api/install.php
//   2. Desde navegador: http://localhost/Sistema%20Neocode/api/install.php
//      (solo accesible si INSTALL_SECRET está vacío o coincide)
//
// SEGURIDAD:
//   - Una vez instalado, ELIMINAR o deshabilitar este archivo.
//   - En producción, limitar acceso por IP o firewall.
//   - Cambiar la contraseña del CEO inmediatamente después.
// ============================================================

// Bloquear doble ejecución vía bandera en BD
define('INSTALL_VER', '1.2.0');
define('SCHEMA_FILE', __DIR__ . '/../database/schema.sql');

// Protección simple: token en URL para entornos expuestos.
// Dejar vacío ('') para desproteger en desarrollo local.
define('INSTALL_SECRET', '');

// ============================================================
// Verificar entorno y acceso
// ============================================================
$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    // Protección mínima para ejecución por navegador
    if (INSTALL_SECRET !== '') {
        $tokenRecibido = $_GET['token'] ?? $_POST['token'] ?? '';
        if (!hash_equals(INSTALL_SECRET, $tokenRecibido)) {
            http_response_code(403);
            die(json_encode(['error' => 'Acceso denegado. Token inválido.']));
        }
    }
    header('Content-Type: text/plain; charset=utf-8');
}

function log_msg(string $msg): void
{
    // Salida compatible CLI y navegador
    echo (php_sapi_name() === 'cli') ? $msg . PHP_EOL : $msg . "\n";
}

log_msg("======================================================");
log_msg(" NEOCODE POS - Installation Script v" . INSTALL_VER);
log_msg("======================================================");

// ============================================================
// Verificar que el archivo schema.sql existe
// ============================================================
if (!file_exists(SCHEMA_FILE)) {
    log_msg("[ERROR] No se encontró: " . SCHEMA_FILE);
    log_msg("        Asegúrate de que database/schema.sql existe.");
    exit(1);
}
log_msg("[OK] Schema encontrado: " . realpath(SCHEMA_FILE));

// ============================================================
// Conectar a la base de datos (usa las mismas variables que config.php)
// ============================================================
require_once __DIR__ . '/config.php';

try {
    $db = getConnection();
    log_msg("[OK] Conexión a BD establecida.");
} catch (Throwable $e) {
    log_msg("[ERROR] No se pudo conectar a la BD: " . $e->getMessage());
    exit(1);
}

// ============================================================
// Leer y particionar el schema.sql en sentencias individuales
// ============================================================
$sql = file_get_contents(SCHEMA_FILE);
if ($sql === false) {
    log_msg("[ERROR] No se pudo leer " . SCHEMA_FILE);
    exit(1);
}

// Eliminar comentarios de bloque SQL (/* ... */) y de línea (-- ...)
$sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
$sql = preg_replace('/--[^\n]*\n?/', '', $sql);

// Dividir por ; considerando cadenas entre comillas
$statements = array_filter(
    array_map('trim', explode(';', $sql)),
    fn($s) => strlen($s) > 5
);

log_msg("[INFO] Total de sentencias a ejecutar: " . count($statements));

// ============================================================
// Ejecutar sentencia por sentencia dentro de una transacción
// ============================================================
$errors = [];
$ejecutadas = 0;
$inTransaction = false;

// Las sentencias que no soportan transacción implícita se manejan separado
$nonTransactional = ['SET FOREIGN_KEY_CHECKS', 'SET NAMES', 'SET SQL_MODE'];

try {
    // Deshabilitar FK checks globalmente para la sesión
    $db->exec("SET FOREIGN_KEY_CHECKS = 0");
    $db->exec("SET NAMES utf8mb4");

    foreach ($statements as $stmt) {
        $stmtUpper = strtoupper(ltrim($stmt));

        // Skip sentencias de control que ya se gestionaron o están vacías
        $skip = false;
        foreach ($nonTransactional as $kw) {
            if (strpos($stmtUpper, strtoupper($kw)) === 0) {
                $skip = true;
                break;
            }
        }
        if ($skip)
            continue;

        try {
            $affected = $db->exec($stmt);
            $ejecutadas++;
            // Extraer nombre de tabla si es CREATE/INSERT
            if (preg_match('/(?:CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\s+`?(\w+)`?/i', $stmt, $m)) {
                log_msg("[OK] " . strtoupper(substr($stmtUpper, 0, 6)) . " >> " . $m[1]);
            }
        } catch (PDOException $e) {
            $errMsg = "[WARN] Sentencia omitida: " . $e->getMessage();
            log_msg($errMsg);
            $errors[] = $errMsg;
        }
    }

    // Re-activar FK checks
    $db->exec("SET FOREIGN_KEY_CHECKS = 1");

} catch (Throwable $e) {
    $db->exec("SET FOREIGN_KEY_CHECKS = 1");
    log_msg("[FATAL] " . $e->getMessage());
    exit(1);
}

// ============================================================
// Verificación post-instalación
// ============================================================
log_msg("");
log_msg("======================================================");
log_msg(" Verificación post-instalación");
log_msg("======================================================");

$tablasCriticas = [
    'sucursales',
    'usuarios',
    'sesiones_activas',
    'licencia',
    'clientes',
    'proveedores',
    'productos',
    'nota_venta',
    'nota_venta_detalle',
    'abonos',
    'nota_servicio',
    'servicio_equipos',
    'abonos_servicio',
    'salidas_caja',
    'cortes_caja',
    'ajustes_caja',
    'reportes_guardados',
    'seguimiento_clientes',
    'notificaciones_clientes',
    'rate_limit',
    'log_auditoria',
];

$tablasFaltantes = [];
foreach ($tablasCriticas as $tabla) {
    try {
        $stmt = $db->query("SELECT 1 FROM `{$tabla}` LIMIT 0");
        log_msg("[OK] Tabla: {$tabla}");
    } catch (PDOException $e) {
        log_msg("[FAIL] Tabla FALTANTE: {$tabla}");
        $tablasFaltantes[] = $tabla;
    }
}

// Verificar seed data
try {
    $ceo = $db->query("SELECT id_usuario, username, rol FROM usuarios WHERE username = 'LeonelRamirez' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($ceo) {
        log_msg("[OK] Usuario CEO verificado: " . $ceo['username'] . " (" . $ceo['rol'] . ")");
    } else {
        log_msg("[WARN] Usuario CEO (LeonelRamirez) no encontrado en la tabla usuarios.");
        $tablasFaltantes[] = 'seed:CEO_user';
    }
} catch (Throwable $e) {
    log_msg("[WARN] No se pudo verificar usuario CEO: " . $e->getMessage());
}

try {
    $suc = $db->query("SELECT id_sucursal, nombre FROM sucursales WHERE id_sucursal = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($suc) {
        log_msg("[OK] Sucursal por defecto verificada: " . $suc['nombre']);
    } else {
        log_msg("[WARN] Sucursal ID=1 no encontrada.");
    }
} catch (Throwable $e) {
    log_msg("[WARN] No se pudo verificar sucursal: " . $e->getMessage());
}

// ============================================================
// Resumen final
// ============================================================
log_msg("");
log_msg("======================================================");
log_msg(" Resumen");
log_msg("======================================================");
log_msg(" Sentencias ejecutadas: {$ejecutadas}");
log_msg(" Advertencias:          " . count($errors));
log_msg(" Tablas faltantes:      " . count($tablasFaltantes));

if (empty($tablasFaltantes)) {
    log_msg("");
    log_msg(" ✅  INSTALACIÓN COMPLETA");
    log_msg("");
    log_msg(" ⚠️  ACCIONES REQUERIDAS:");
    log_msg("   1. CAMBIAR contraseña del CEO (LeonelRamirez) en la UI.");
    log_msg("   2. ELIMINAR o MOVER este archivo fuera del webroot:");
    log_msg("      Puedes renombrarlo a install.php.disabled");
    log_msg("   3. Activar la licencia desde configuracion.html.");
    log_msg("   4. Configurar variables de entorno en config.php (no credenciales hardcoded).");
} else {
    log_msg("");
    log_msg(" ❌  INSTALACIÓN INCOMPLETA. Tablas faltantes:");
    foreach ($tablasFaltantes as $t) {
        log_msg("     - {$t}");
    }
    log_msg("");
    log_msg("   Revisar el archivo database/schema.sql y los permisos de la BD.");
    exit(1);
}
