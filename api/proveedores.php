<?php
// ==========================================
// NEOCODE SOLUTIONS - API Proveedores
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    checkRateLimit($db, 60, 'proveedores');

    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM proveedores WHERE id_proveedor = ?");
                $stmt->execute([$id]);
                $proveedor = $stmt->fetch();

                if ($proveedor) {
                    jsonResponse(['success' => true, 'data' => $proveedor]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Proveedor no encontrado'], 404);
                }
            } else {
                // Búsqueda opcional
                $search = $_GET['search'] ?? null;

                if ($search) {
                    $stmt = $db->prepare("
                        SELECT * FROM proveedores 
                        WHERE nombre LIKE ? OR razon_social LIKE ? OR telefono LIKE ?
                        ORDER BY id_proveedor DESC
                    ");
                    $searchTerm = "%$search%";
                    $stmt->execute([$searchTerm, $searchTerm, $searchTerm]);
                } else {
                    $stmt = $db->query("SELECT * FROM proveedores ORDER BY id_proveedor DESC");
                }

                $proveedores = $stmt->fetchAll();
                jsonResponse(['success' => true, 'data' => $proveedores]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            $stmt = $db->prepare("
                INSERT INTO proveedores (nombre, razon_social, rfc, direccion, colonia, estado, municipio, cp, contacto, telefono, celular, correo, banco, cuenta, clabe, notas)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $data['nombre'] ?? '',
                $data['razon_social'] ?? $data['empresa'] ?? '',
                $data['rfc'] ?? '',
                $data['direccion'] ?? '',
                $data['colonia'] ?? '',
                $data['estado'] ?? '',
                $data['municipio'] ?? '',
                $data['cp'] ?? '',
                $data['contacto'] ?? '',
                $data['telefono'] ?? '',
                $data['celular'] ?? '',
                $data['correo'] ?? $data['email'] ?? '',
                $data['banco'] ?? '',
                $data['cuenta'] ?? '',
                $data['clabe'] ?? '',
                $data['notas'] ?? ''
            ]);

            jsonResponse(['success' => true, 'message' => 'Proveedor creado', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            $stmt = $db->prepare("
                UPDATE proveedores SET 
                    nombre = ?, razon_social = ?, rfc = ?, direccion = ?, colonia = ?, estado = ?, municipio = ?, cp = ?, contacto = ?, telefono = ?, celular = ?, correo = ?, banco = ?, cuenta = ?, clabe = ?, notas = ?
                WHERE id_proveedor = ?
            ");

            $stmt->execute([
                $data['nombre'] ?? '',
                $data['razon_social'] ?? $data['empresa'] ?? '',
                $data['rfc'] ?? '',
                $data['direccion'] ?? '',
                $data['colonia'] ?? '',
                $data['estado'] ?? '',
                $data['municipio'] ?? '',
                $data['cp'] ?? '',
                $data['contacto'] ?? '',
                $data['telefono'] ?? '',
                $data['celular'] ?? '',
                $data['correo'] ?? $data['email'] ?? '',
                $data['banco'] ?? '',
                $data['cuenta'] ?? '',
                $data['clabe'] ?? '',
                $data['notas'] ?? '',
                $id
            ]);

            jsonResponse(['success' => true, 'message' => 'Proveedor actualizado']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            // Verificar si tiene productos asociados
            $stmtCheck = $db->prepare("SELECT COUNT(*) as total FROM productos WHERE id_proveedor = ?");
            $stmtCheck->execute([$id]);
            $result = $stmtCheck->fetch();

            if ($result['total'] > 0) {
                jsonResponse(['success' => false, 'message' => 'No se puede eliminar: tiene productos asociados'], 400);
            }

            $stmt = $db->prepare("DELETE FROM proveedores WHERE id_proveedor = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Proveedor eliminado']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
