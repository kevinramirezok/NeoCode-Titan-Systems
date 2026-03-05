<?php
// ==========================================
// NEOCODE SOLUTIONS - API Productos
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    checkRateLimit($db, 30, 'productos');

    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM productos WHERE id_producto = ?");
                $stmt->execute([$id]);
                $producto = $stmt->fetch();

                if ($producto) {
                    jsonResponse(['success' => true, 'data' => $producto]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Producto no encontrado'], 404);
                }
            } else {
                $stmt = $db->query("SELECT * FROM productos ORDER BY id_producto DESC");
                $productos = $stmt->fetchAll();
                jsonResponse(['success' => true, 'data' => $productos]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            $stmt = $db->prepare("
                INSERT INTO productos (descripcion, marcas, modelo, productotipo, precio_venta, costo_compra, existencia, id_proveedor, id_sucursal)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $data['descripcion'] ?? '',
                $data['marcas'] ?? '',
                $data['modelo'] ?? '',
                $data['productotipo'] ?? '',
                $data['precio_venta'] ?? 0,
                $data['costo_compra'] ?? 0,
                $data['existencia'] ?? 0,
                $data['id_proveedor'] ?? null,
                $data['id_sucursal'] ?? 1
            ]);

            jsonResponse(['success' => true, 'message' => 'Producto creado', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            $stmt = $db->prepare("
                UPDATE productos SET 
                    descripcion = ?, marcas = ?, modelo = ?, productotipo = ?,
                    precio_venta = ?, costo_compra = ?, existencia = ?, id_proveedor = ?
                WHERE id_producto = ?
            ");

            $stmt->execute([
                $data['descripcion'] ?? '',
                $data['marcas'] ?? '',
                $data['modelo'] ?? '',
                $data['productotipo'] ?? '',
                $data['precio_venta'] ?? 0,
                $data['costo_compra'] ?? 0,
                $data['existencia'] ?? 0,
                $data['id_proveedor'] ?? null,
                $id
            ]);

            jsonResponse(['success' => true, 'message' => 'Producto actualizado']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $stmt = $db->prepare("DELETE FROM productos WHERE id_producto = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Producto eliminado']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
