<?php
// ==========================================
// NEOCODE SOLUTIONS - API Sesiones
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');
$action = getParam('action');

try {
    $db = getConnection();

    // La acción 'actividad' no requiere autenticación completa
    if ($action !== 'actividad') {
        $sesion = requireAuth($db);
        // Solo CEO puede ver/cerrar sesiones (Estricto)
        requireRole($sesion, ['CEO']);
    }
    checkRateLimit($db, 60, 'sesiones');

    // Acción especial: actualizar actividad
    if ($action === 'actividad' && $method === 'PUT') {
        $headers = getallheaders();
        $token = $headers['Authorization'] ?? '';
        $token = str_replace('Bearer ', '', $token);

        if ($token) {
            $stmt = $db->prepare("UPDATE sesiones_activas SET ultima_actividad = NOW() WHERE token = ? AND activa = 1");
            $stmt->execute([$token]);
        }
        jsonResponse(['success' => true, 'message' => 'Actividad actualizada']);
        exit;
    }

    switch ($method) {
        case 'GET':
            // Listar sesiones activas
            $stmt = $db->query("
                SELECT id_sesion, id_usuario, username, nombre, rol, ip_address, user_agent, fecha_inicio, ultima_actividad, activa
                FROM sesiones_activas
                WHERE activa = 1
                ORDER BY fecha_inicio DESC
            ");
            $sesiones = $stmt->fetchAll();
            jsonResponse(['success' => true, 'data' => $sesiones]);
            break;

        case 'POST':
            // Crear nueva sesión (normalmente se hace desde usuarios.php login)
            $data = getJsonInput();

            $stmt = $db->prepare("
                INSERT INTO sesiones_activas (id_usuario, username, nombre, rol, token, ip_address, user_agent, fecha_inicio, ultima_actividad, activa)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)
            ");

            $token = bin2hex(random_bytes(32));
            $stmt->execute([
                $data['id_usuario'],
                $data['username'] ?? '',
                $data['nombre'] ?? '',
                $data['rol'] ?? '',
                $token,
                $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'
            ]);

            jsonResponse(['success' => true, 'message' => 'Sesión creada', 'id' => $db->lastInsertId(), 'token' => $token]);
            break;

        case 'DELETE':
            if ($id) {
                // Cerrar sesión específica
                $stmt = $db->prepare("UPDATE sesiones_activas SET activa = 0 WHERE id_sesion = ?");
                $stmt->execute([$id]);
                jsonResponse(['success' => true, 'message' => 'Sesión cerrada']);
            } else {
                // Cerrar todas las sesiones
                $db->query("UPDATE sesiones_activas SET activa = 0 WHERE activa = 1");
                jsonResponse(['success' => true, 'message' => 'Todas las sesiones cerradas']);
            }
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
