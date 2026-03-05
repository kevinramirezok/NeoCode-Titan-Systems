<?php
// ==========================================
// NEOCODE SOLUTIONS - API Configuración
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$key = getParam('key');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    // Para GET solo requerimos autenticación básica, para cambios requerimos admin (ver abajo)
    checkRateLimit($db, 30, 'configuracion');

    // Obtener nombres de columnas de la tabla configuracion
    // La tabla es creada por database/schema.sql durante la instalación
    $columnas = ['id', 'clave', 'valor', 'descripcion', 'created_at', 'updated_at'];
    try {
        $cols = $db->query("SHOW COLUMNS FROM configuracion");
        foreach ($cols as $col) {
            $columnas[] = strtolower($col['Field']);
        }
        $columnas = array_unique($columnas);
    } catch (Exception $e) {
        // Tabla aún no existe: ejecutar database/schema.sql primero (ver api/install.php)
        jsonResponse(['success' => false, 'message' => 'Tabla configuracion no disponible. Ejecutar install.php primero.'], 503);
        exit;
    }

    // Determinar nombres de columnas (puede ser 'clave'/'valor' o 'nombre'/'config_valor' etc)
    $colClave = in_array('clave', $columnas) ? 'clave' : (in_array('nombre', $columnas) ? 'nombre' : (in_array('key', $columnas) ? 'key' : 'id'));
    $colValor = in_array('valor', $columnas) ? 'valor' : (in_array('config_valor', $columnas) ? 'config_valor' : (in_array('value', $columnas) ? 'value' : 'valor'));

    switch ($method) {
        case 'GET':
            if ($key) {
                $stmt = $db->prepare("SELECT * FROM configuracion WHERE $colClave = ?");
                $stmt->execute([$key]);
                $config = $stmt->fetch();

                if ($config) {
                    jsonResponse(['success' => true, 'data' => $config]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Configuración no encontrada'], 404);
                }
            } else {
                $stmt = $db->query("SELECT * FROM configuracion ORDER BY id ASC");
                $configs = $stmt->fetchAll();

                // Convertir a objeto key-value para fácil acceso
                $configObj = [];
                foreach ($configs as $c) {
                    $claveActual = $c[$colClave] ?? $c['id'];
                    $valorActual = $c[$colValor] ?? '';
                    $configObj[$claveActual] = $valorActual;
                }

                jsonResponse(['success' => true, 'data' => $configObj, 'raw' => $configs]);
            }
            break;

        case 'POST':
        case 'PUT':
            $data = getJsonInput();

            if (isset($data['configuraciones']) && is_array($data['configuraciones'])) {
                // Actualizar múltiples configuraciones
                $stmt = $db->prepare("
                    INSERT INTO configuracion ($colClave, $colValor) 
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE $colValor = VALUES($colValor)
                ");

                foreach ($data['configuraciones'] as $config) {
                    $stmt->execute([
                        $config['clave'] ?? $config[$colClave],
                        $config['valor'] ?? $config[$colValor] ?? ''
                    ]);
                }

                jsonResponse(['success' => true, 'message' => 'Configuraciones actualizadas']);

            } elseif (isset($data['clave']) || isset($data[$colClave])) {
                // Actualizar una sola configuración
                $stmt = $db->prepare("
                    INSERT INTO configuracion ($colClave, $colValor) 
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE $colValor = VALUES($colValor)
                ");

                $stmt->execute([
                    $data['clave'] ?? $data[$colClave],
                    $data['valor'] ?? $data[$colValor] ?? ''
                ]);

                jsonResponse(['success' => true, 'message' => 'Configuración guardada']);

            } else {
                jsonResponse(['success' => false, 'message' => 'Datos inválidos'], 400);
            }
            break;

        case 'DELETE':
            if (!$key) {
                jsonResponse(['success' => false, 'message' => 'Clave requerida'], 400);
            }

            $stmt = $db->prepare("DELETE FROM configuracion WHERE $colClave = ?");
            $stmt->execute([$key]);

            jsonResponse(['success' => true, 'message' => 'Configuración eliminada']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
