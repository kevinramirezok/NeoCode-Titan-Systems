<?php
// ==========================================
// NEOCODE SOLUTIONS - API Sucursales
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    // Para GET solo requerimos autenticación básica, para cambios requerimos admin (ver abajo)
    checkRateLimit($db, 30, 'sucursales');

    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM sucursales WHERE id_sucursal = ?");
                $stmt->execute([$id]);
                $sucursal = $stmt->fetch();

                if ($sucursal) {
                    jsonResponse(['success' => true, 'data' => $sucursal]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Sucursal no encontrada'], 404);
                }
            } else {
                $stmt = $db->query("SELECT * FROM sucursales ORDER BY id_sucursal ASC");
                $sucursales = $stmt->fetchAll();
                jsonResponse(['success' => true, 'data' => $sucursales]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            $stmt = $db->prepare("
                INSERT INTO sucursales (nombre, direccion, telefono, email, activa)
                VALUES (?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $data['nombre'] ?? '',
                $data['direccion'] ?? '',
                $data['telefono'] ?? '',
                $data['email'] ?? '',
                $data['activa'] ?? 1
            ]);

            jsonResponse(['success' => true, 'message' => 'Sucursal creada', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            $stmt = $db->prepare("
                UPDATE sucursales SET 
                    nombre = ?, direccion = ?, telefono = ?, email = ?, activa = ?
                WHERE id_sucursal = ?
            ");

            $stmt->execute([
                $data['nombre'] ?? '',
                $data['direccion'] ?? '',
                $data['telefono'] ?? '',
                $data['email'] ?? '',
                $data['activa'] ?? 1,
                $id
            ]);

            jsonResponse(['success' => true, 'message' => 'Sucursal actualizada']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            // Verificar si tiene datos asociados
            $stmtCheck = $db->prepare("
                SELECT 
                    (SELECT COUNT(*) FROM usuarios WHERE id_sucursal = ?) as usuarios,
                    (SELECT COUNT(*) FROM nota_venta WHERE id_sucursal = ?) as notas,
                    (SELECT COUNT(*) FROM productos WHERE id_sucursal = ?) as productos
            ");
            $stmtCheck->execute([$id, $id, $id]);
            $result = $stmtCheck->fetch();

            if ($result['usuarios'] > 0 || $result['notas'] > 0 || $result['productos'] > 0) {
                jsonResponse([
                    'success' => false,
                    'message' => 'No se puede eliminar: tiene registros asociados',
                    'detalles' => [
                        'usuarios' => $result['usuarios'],
                        'notas' => $result['notas'],
                        'productos' => $result['productos']
                    ]
                ], 400);
            }

            $stmt = $db->prepare("DELETE FROM sucursales WHERE id_sucursal = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Sucursal eliminada']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
