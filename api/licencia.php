<?php
// ==========================================
// NEOCODE SOLUTIONS - API Licencias (PROTEGIDO)
// ==========================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/middleware.php';

$method = getMethod();
$action = getParam('action');

try {
    $db = getConnection();

    // La verificación de licencia es pública, las demás acciones requieren auth
    if ($action !== 'verificar' && $action !== 'info') {
        $sesion = requireAuth($db);
        requireCEO($sesion); // Solo admin puede activar licencias
        checkRateLimit($db, 10, 'licencia');
    }

    // Garantizar que existe el registro singleton con ID 1
    // (El schema.sql ya lo crea; esto es fallback defensivo)
    $db->exec("INSERT IGNORE INTO licencia (id, clave_licencia, empresa, max_usuarios, activa, plan) VALUES (1, '', 'Sin Licencia', 2, 0, 'Basic')");

    switch ($action) {
        case 'activar':
            handleActivar($db);
            break;

        case 'verificar':
            handleVerificar($db);
            break;

        case 'info':
            handleInfo($db);
            break;

        default:
            // CRUD básico de licencias
            handleCrud($db, $method);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

function handleActivar($db)
{
    if (getMethod() !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $data = getJsonInput();

    if (empty($data['clave'])) {
        jsonResponse(['success' => false, 'message' => 'Clave de activación requerida'], 400);
    }

    $clave = strtoupper(trim($data['clave']));

    // ==========================================
    // PLANES DE LICENCIA - NEOCODE SOLUTIONS
    // USO INTERNO SOLAMENTE
    // ==========================================

    $planesValidos = [
        // EMPLEADOS - 5 usuarios (1 clave)
        'NEOCODE-EMPLEADOS-2026' => ['plan' => 'Empleados', 'max_usuarios' => 5, 'duracion' => '+10 years'],

        // GERENTE - 3 usuarios (1 clave)
        'NEOCODE-GERENTE-2026' => ['plan' => 'Gerente', 'max_usuarios' => 3, 'duracion' => '+10 years'],

        // CEO - Máximo acceso (3 claves)
        'NEOCODE-CEO-MASTER' => ['plan' => 'CEO', 'max_usuarios' => 999, 'duracion' => '+99 years'],
        'NEOCODE-CEO-LEONEL' => ['plan' => 'CEO', 'max_usuarios' => 999, 'duracion' => '+99 years'],
        'NEOCODE-CEO-ADMIN' => ['plan' => 'CEO', 'max_usuarios' => 999, 'duracion' => '+99 years'],
    ];

    // Buscar la licencia actual
    $stmt = $db->query("SELECT * FROM licencia WHERE id = 1");
    $licencia = $stmt->fetch();

    if (!$licencia) {
        // Crear registro si no existe
        $db->exec("INSERT INTO licencia (id, clave_licencia, empresa, max_usuarios, activa, plan) VALUES (1, '', '', 2, 0, 'Basic')");
        $licencia = ['clave_licencia' => '', 'activa' => 0];
    }

    // Verificar si la clave es válida
    if (isset($planesValidos[$clave])) {
        $planInfo = $planesValidos[$clave];
        $fechaActivacion = date('Y-m-d H:i:s');
        $fechaExpiracion = date('Y-m-d H:i:s', strtotime($planInfo['duracion']));

        $stmtUpdate = $db->prepare("
            UPDATE licencia SET 
                clave_licencia = ?,
                plan = ?,
                max_usuarios = ?,
                fecha_activacion = ?,
                fecha_expiracion = ?,
                activa = 1
            WHERE id = 1
        ");

        $stmtUpdate->execute([$clave, $planInfo['plan'], $planInfo['max_usuarios'], $fechaActivacion, $fechaExpiracion]);

        jsonResponse([
            'success' => true,
            'message' => 'Licencia ' . $planInfo['plan'] . ' activada exitosamente',
            'data' => [
                'clave' => substr($clave, 0, 12) . '****',
                'plan' => $planInfo['plan'],
                'max_usuarios' => $planInfo['max_usuarios'],
                'fecha_activacion' => $fechaActivacion,
                'fecha_expiracion' => $fechaExpiracion
            ]
        ]);
    } else {
        jsonResponse(['success' => false, 'message' => 'Clave de activación inválida o no reconocida'], 400);
    }
}

function handleVerificar($db)
{
    // Verificar si hay una licencia activa
    $stmt = $db->query("
        SELECT * FROM licencia 
        WHERE id = 1 AND activa = 1 
        AND (fecha_expiracion IS NULL OR fecha_expiracion > NOW())
    ");
    $licencia = $stmt->fetch();

    if ($licencia) {
        $diasRestantes = null;
        if ($licencia['fecha_expiracion']) {
            $expiracion = new DateTime($licencia['fecha_expiracion']);
            $hoy = new DateTime();
            $diff = $hoy->diff($expiracion);
            $diasRestantes = $diff->invert ? 0 : $diff->days;
        }

        jsonResponse([
            'success' => true,
            'activa' => true,
            'data' => [
                'empresa' => $licencia['empresa'],
                'fecha_activacion' => $licencia['fecha_activacion'],
                'fecha_expiracion' => $licencia['fecha_expiracion'],
                'dias_restantes' => $diasRestantes,
                'max_usuarios' => $licencia['max_usuarios']
            ]
        ]);
    } else {
        jsonResponse([
            'success' => true,
            'activa' => false,
            'message' => 'No hay licencia activa'
        ]);
    }
}

function handleInfo($db)
{
    $stmt = $db->query("SELECT * FROM licencia WHERE id = 1 AND activa = 1");
    $licencia = $stmt->fetch();

    if ($licencia) {
        // No mostrar la clave completa por seguridad
        $clave = $licencia['clave_licencia'] ?? '';
        $claveOculta = strlen($clave) > 8 ? substr($clave, 0, 4) . '****' . substr($clave, -4) : '****';
        $licencia['clave_licencia'] = $claveOculta;

        jsonResponse(['success' => true, 'data' => $licencia]);
    } else {
        jsonResponse(['success' => false, 'message' => 'No hay licencia activa'], 404);
    }
}

function handleCrud($db, $method)
{
    $id = getParam('id');

    switch ($method) {
        case 'GET':
            $stmt = $db->query("SELECT * FROM licencia WHERE id = 1");
            $licencia = $stmt->fetch();

            if ($licencia) {
                jsonResponse(['success' => true, 'data' => $licencia]);
            } else {
                jsonResponse(['success' => false, 'message' => 'Licencia no encontrada'], 404);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            // Actualizar o crear la licencia
            $stmt = $db->prepare("
                INSERT INTO licencia (id, clave_licencia, empresa, max_usuarios, activa)
                VALUES (1, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    clave_licencia = VALUES(clave_licencia),
                    empresa = VALUES(empresa),
                    max_usuarios = VALUES(max_usuarios),
                    activa = VALUES(activa)
            ");

            $stmt->execute([
                $data['clave_licencia'] ?? $data['clave'] ?? '',
                $data['empresa'] ?? 'Neocode Solutions',
                $data['max_usuarios'] ?? 10,
                $data['activa'] ?? 1
            ]);

            jsonResponse([
                'success' => true,
                'message' => 'Licencia guardada'
            ]);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }
}
