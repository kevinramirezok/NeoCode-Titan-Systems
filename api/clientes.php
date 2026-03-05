<?php
// ==========================================
// NEOCODE SOLUTIONS - API Clientes
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    checkRateLimit($db, 60, 'clientes');

    switch ($method) {
        case 'GET':
            if ($id) {
                // Obtener un cliente específico
                $stmt = $db->prepare("SELECT * FROM clientes WHERE id_cliente = ?");
                $stmt->execute([$id]);
                $cliente = $stmt->fetch();

                if ($cliente) {
                    jsonResponse(['success' => true, 'data' => $cliente]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Cliente no encontrado'], 404);
                }
            } else {
                // Obtener todos los clientes con filtros
                $buscar = getParam('buscar', '');
                $tipo = getParam('tipo', '');

                $sql = "SELECT * FROM clientes WHERE 1=1";
                $params = [];

                if ($buscar) {
                    $sql .= " AND (nombre LIKE ? OR apellido_p LIKE ? OR tel1 LIKE ? OR rfc LIKE ?)";
                    $buscar = "%$buscar%";
                    $params = array_merge($params, [$buscar, $buscar, $buscar, $buscar]);
                }

                if ($tipo) {
                    $sql .= " AND tipo = ?";
                    $params[] = $tipo;
                }

                $sql .= " ORDER BY id_cliente DESC";

                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $clientes = $stmt->fetchAll();

                jsonResponse(['success' => true, 'data' => $clientes]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            $stmt = $db->prepare("
                INSERT INTO clientes (tipo, nombre, apellido_p, apellido_m, tel1, cel1, correo1, rfc, direccion, id_sucursal)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $data['tipo'] ?? 'Física',
                $data['nombre'] ?? '',
                $data['apellido_p'] ?? '',
                $data['apellido_m'] ?? '',
                $data['tel1'] ?? '',
                $data['cel1'] ?? '',
                $data['correo1'] ?? '',
                $data['rfc'] ?? '',
                $data['direccion'] ?? '',
                $data['id_sucursal'] ?? 1
            ]);

            jsonResponse(['success' => true, 'message' => 'Cliente creado', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            $stmt = $db->prepare("
                UPDATE clientes SET 
                    tipo = ?, nombre = ?, apellido_p = ?, apellido_m = ?, 
                    tel1 = ?, cel1 = ?, correo1 = ?, rfc = ?, direccion = ?
                WHERE id_cliente = ?
            ");

            $stmt->execute([
                $data['tipo'] ?? 'Física',
                $data['nombre'] ?? '',
                $data['apellido_p'] ?? '',
                $data['apellido_m'] ?? '',
                $data['tel1'] ?? '',
                $data['cel1'] ?? '',
                $data['correo1'] ?? '',
                $data['rfc'] ?? '',
                $data['direccion'] ?? '',
                $id
            ]);

            jsonResponse(['success' => true, 'message' => 'Cliente actualizado']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $stmt = $db->prepare("DELETE FROM clientes WHERE id_cliente = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Cliente eliminado']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
