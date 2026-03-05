<?php
// ==========================================
// NEOCODE SOLUTIONS - API Usuarios
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

// ========================================
// USUARIO CEO PROTEGIDO - NO SE PUEDE ELIMINAR
// ========================================
define('CEO_USERNAME', 'LeonelRamirez');
// NOTA DE SEGURIDAD: La contraseña NO se guarda aquí por seguridad
// La contraseña hasheada ya está en la base de datos
// Para cambiar la contraseña del CEO, usa la función de cambio de contraseña en el perfil
define('CEO_NOMBRE', 'Leonel Ramirez');
define('CEO_EMAIL', 'leonel@neocode.com.mx');
define('CEO_ROL', 'CEO');

// Función para asegurar que el usuario CEO siempre exista
function asegurarUsuarioCEO($db)
{
    $stmt = $db->prepare("SELECT id_usuario FROM usuarios WHERE username = ?");
    $stmt->execute([CEO_USERNAME]);
    $usuario = $stmt->fetch();

    if (!$usuario) {
        // NOTA: Si el CEO no existe, debe crearse manualmente desde phpMyAdmin
        // con una contraseña segura que solo tú conozcas
        error_log('ADVERTENCIA: Usuario CEO no existe en la base de datos');
        return null;
    }
    return $usuario['id_usuario'];
}

// FUNCIÓN ELIMINADA POR SEGURIDAD - resetearUsuarios()
// Esta función era peligrosa porque eliminaba todos los usuarios
// Si necesitas resetear usuarios, hazlo manualmente desde phpMyAdmin

$method = getMethod();
$action = getParam('action');

try {
    $db = getConnection();

    // Asegurar que el usuario CEO siempre exista
    asegurarUsuarioCEO($db);

    // ENDPOINT RESET ELIMINADO POR SEGURIDAD - Era peligroso en producción
    // Si necesitas resetear usuarios, hazlo directamente desde phpMyAdmin o consola SQL

    // Acciones que NO requieren autenticación
    $publicActions = ['login', 'verificar'];

    // Acciones especiales
    if ($action === 'login') {
        // Rate limiting estricto para login (5 intentos por minuto)
        checkLoginRateLimit($db);
        handleLogin($db);
        exit;
    }

    if ($action === 'logout') {
        handleLogout($db);
        exit;
    }

    if ($action === 'verificar') {
        handleVerificar($db);
        exit;
    }

    if ($action === 'sesiones') {
        // Requiere autenticación y rol CEO estricto
        $sesion = requireAuth($db);
        requireRole($sesion, ['CEO']);
        handleSesiones($db, $method);
        exit;
    }

    // CRUD normal de usuarios - requiere autenticación
    $sesion = requireAuth($db);

    // Solo CEO puede crear/editar/eliminar usuarios (Estricto)
    if ($method !== 'GET') {
        requireRole($sesion, ['CEO']);
    }

    checkRateLimit($db, 30, 'usuarios');
    $id = getParam('id');

    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT id_usuario, nombre, username, email, rol, id_sucursal, activo, created_at
                    FROM usuarios WHERE id_usuario = ?
                ");
                $stmt->execute([$id]);
                $usuario = $stmt->fetch();

                if ($usuario) {
                    jsonResponse(['success' => true, 'data' => $usuario]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Usuario no encontrado'], 404);
                }
            } else {
                $stmt = $db->query("
                    SELECT id_usuario, nombre, username, email, rol, id_sucursal, activo, created_at
                    FROM usuarios ORDER BY id_usuario DESC
                ");
                $usuarios = $stmt->fetchAll();
                jsonResponse(['success' => true, 'data' => $usuarios]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            // Verificar si el usuario ya existe
            $stmtCheck = $db->prepare("SELECT id_usuario FROM usuarios WHERE username = ?");
            $stmtCheck->execute([$data['usuario'] ?? $data['username']]);
            if ($stmtCheck->fetch()) {
                jsonResponse(['success' => false, 'message' => 'El usuario ya existe'], 400);
            }

            // Hashear contraseña
            $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);

            $stmt = $db->prepare("
                INSERT INTO usuarios (nombre, username, password, email, rol, id_sucursal, activo)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $data['nombre'] ?? '',
                $data['usuario'] ?? $data['username'],
                $passwordHash,
                $data['email'] ?? '',
                $data['rol'] ?? 'vendedor',
                $data['id_sucursal'] ?? 1,
                $data['activo'] ?? 1
            ]);

            jsonResponse(['success' => true, 'message' => 'Usuario creado', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            // Construir query dinámicamente
            $fields = [];
            $params = [];

            if (isset($data['nombre'])) {
                $fields[] = "nombre = ?";
                $params[] = $data['nombre'];
            }
            if (isset($data['email'])) {
                $fields[] = "email = ?";
                $params[] = $data['email'];
            }
            if (isset($data['rol'])) {
                $fields[] = "rol = ?";
                $params[] = $data['rol'];
            }
            if (isset($data['id_sucursal'])) {
                $fields[] = "id_sucursal = ?";
                $params[] = $data['id_sucursal'];
            }
            if (isset($data['activo'])) {
                $fields[] = "activo = ?";
                $params[] = $data['activo'];
            }
            if (isset($data['password']) && !empty($data['password'])) {
                $fields[] = "password = ?";
                $params[] = password_hash($data['password'], PASSWORD_DEFAULT);
            }

            if (empty($fields)) {
                jsonResponse(['success' => false, 'message' => 'No hay campos para actualizar'], 400);
            }

            $params[] = $id;
            $sql = "UPDATE usuarios SET " . implode(", ", $fields) . " WHERE id_usuario = ?";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            jsonResponse(['success' => true, 'message' => 'Usuario actualizado']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            // Verificar si es el usuario CEO (protegido)
            $stmtCheck = $db->prepare("SELECT username, rol FROM usuarios WHERE id_usuario = ?");
            $stmtCheck->execute([$id]);
            $usuarioEliminar = $stmtCheck->fetch();

            if ($usuarioEliminar && ($usuarioEliminar['username'] === CEO_USERNAME || $usuarioEliminar['rol'] === 'CEO')) {
                jsonResponse(['success' => false, 'message' => '⚠️ El usuario CEO no puede ser eliminado. Este usuario está protegido por el sistema.'], 403);
            }

            $stmt = $db->prepare("DELETE FROM usuarios WHERE id_usuario = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Usuario eliminado']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

function handleLogin($db)
{
    if (getMethod() !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $data = getJsonInput();

    // Aceptar tanto 'usuario' como 'username'
    $username = $data['usuario'] ?? $data['username'] ?? '';
    $password = $data['password'] ?? '';

    if (empty($username) || empty($password)) {
        jsonResponse(['success' => false, 'message' => 'Usuario y contraseña requeridos'], 400);
    }

    $stmt = $db->prepare("
        SELECT u.*, s.nombre as sucursal_nombre
        FROM usuarios u
        LEFT JOIN sucursales s ON u.id_sucursal = s.id_sucursal
        WHERE u.username = ? AND u.activo = 1
    ");
    $stmt->execute([$username]);
    $usuario = $stmt->fetch();

    if (!$usuario) {
        // Log de intento fallido
        logAuditoria($db, 'LOGIN_FALLIDO', "Usuario no encontrado: $username", null);
        jsonResponse(['success' => false, 'message' => 'Usuario no encontrado'], 401);
    }

    // Verificar password - soporta hash bcrypt ($2a$, $2b$, $2y$) y texto plano
    $passDB = $usuario['password'];
    $esHashBcrypt = (preg_match('/^\$2[aby]\$/', $passDB) === 1);

    if ($esHashBcrypt) {
        // Password hasheado con bcrypt (cualquier variante)
        $passwordValido = password_verify($password, $passDB);
    } else {
        // Password en texto plano (migración)
        $passwordValido = ($passDB === $password);

        // Si es correcto, actualizar a hash
        if ($passwordValido) {
            $nuevoHash = password_hash($password, PASSWORD_DEFAULT);
            $stmtUpdate = $db->prepare("UPDATE usuarios SET password = ? WHERE id_usuario = ?");
            $stmtUpdate->execute([$nuevoHash, $usuario['id_usuario']]);
        }
    }

    if (!$passwordValido) {
        // Log de intento fallido
        logAuditoria($db, 'LOGIN_FALLIDO', "Contraseña incorrecta para: $username", $usuario['id_usuario']);
        jsonResponse(['success' => false, 'message' => 'Contraseña incorrecta'], 401);
    }

    // =====================================================
    // REGISTRO DE IP PARA AUDITORÍA
    // Todos los usuarios pueden conectarse desde cualquier lugar
    // La seguridad se garantiza mediante tokens, sesiones y rate limiting
    // =====================================================
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    // Generar token de sesión
    $token = bin2hex(random_bytes(32));

    // Registrar sesión
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

    // Log de login exitoso
    logAuditoria($db, 'LOGIN_EXITOSO', "Login exitoso desde IP: $ip", $usuario['id_usuario']);

    $stmtSesion = $db->prepare("
        INSERT INTO sesiones_activas (id_usuario, username, nombre, rol, token, ip_address, user_agent, fecha_inicio, ultima_actividad, activa)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)
    ");
    $stmtSesion->execute([$usuario['id_usuario'], $usuario['username'], $usuario['nombre'], $usuario['rol'], $token, $ip, $userAgent]);

    // No enviar password en la respuesta
    unset($usuario['password']);

    jsonResponse([
        'success' => true,
        'message' => 'Login exitoso',
        'token' => $token,
        'user' => $usuario
    ]);
}

function handleLogout($db)
{
    if (getMethod() !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $headers = getallheaders();
    $token = $headers['Authorization'] ?? '';
    $token = str_replace('Bearer ', '', $token);

    if ($token) {
        $stmt = $db->prepare("UPDATE sesiones_activas SET activa = 0 WHERE token = ?");
        $stmt->execute([$token]);
    }

    jsonResponse(['success' => true, 'message' => 'Sesión cerrada']);
}

function handleSesiones($db, $method)
{
    switch ($method) {
        case 'GET':
            $stmt = $db->query("
                SELECT s.id_sesion, s.id_usuario, s.username, s.nombre, s.rol, s.token, s.ip_address, s.user_agent, s.fecha_inicio, s.ultima_actividad, s.activa
                FROM sesiones_activas s
                WHERE s.activa = 1
                ORDER BY s.fecha_inicio DESC
            ");
            $sesiones = $stmt->fetchAll();
            jsonResponse(['success' => true, 'data' => $sesiones]);
            break;

        case 'DELETE':
            $id = getParam('id');
            if ($id) {
                $stmt = $db->prepare("UPDATE sesiones_activas SET activa = 0 WHERE id_sesion = ?");
                $stmt->execute([$id]);
                jsonResponse(['success' => true, 'message' => 'Sesión terminada']);
            } else {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }
}

function handleVerificar($db)
{
    $headers = getallheaders();
    $token = $headers['Authorization'] ?? '';
    $token = str_replace('Bearer ', '', $token);

    if (empty($token)) {
        jsonResponse(['success' => false, 'message' => 'Token requerido'], 401);
    }

    $stmt = $db->prepare("
        SELECT s.*, u.id_usuario, u.nombre, u.username, u.rol, u.id_sucursal
        FROM sesiones_activas s
        JOIN usuarios u ON s.id_usuario = u.id_usuario
        WHERE s.token = ? AND s.activa = 1 AND u.activo = 1
    ");
    $stmt->execute([$token]);
    $sesion = $stmt->fetch();

    if ($sesion) {
        // Actualizar última actividad
        $db->prepare("UPDATE sesiones_activas SET ultima_actividad = NOW() WHERE token = ?")->execute([$token]);

        jsonResponse([
            'success' => true,
            'valid' => true,
            'user' => [
                'id_usuario' => $sesion['id_usuario'],
                'nombre' => $sesion['nombre'],
                'usuario' => $sesion['username'],
                'rol' => $sesion['rol'],
                'id_sucursal' => $sesion['id_sucursal']
            ]
        ]);
    } else {
        jsonResponse(['success' => false, 'valid' => false, 'message' => 'Sesión inválida'], 401);
    }
}
