<?php
// ==========================================
// NEOCODE SOLUTIONS - API Notas de Venta
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');
$action = getParam('action');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    checkRateLimit($db, 60, 'notas');

    // Acción especial: detalle
    if ($action === 'detalle' && $id) {
        $stmt = $db->prepare("
            SELECT nvd.*, p.descripcion as producto_descripcion
            FROM nota_venta_detalle nvd
            LEFT JOIN productos p ON nvd.id_producto = p.id_producto
            WHERE nvd.id_notaventa = ?
        ");
        $stmt->execute([$id]);
        $detalles = $stmt->fetchAll();
        jsonResponse(['success' => true, 'data' => $detalles]);
        exit;
    }

    switch ($method) {
        case 'GET':
            if ($id) {
                // Obtener nota con cliente
                $stmt = $db->prepare("
                    SELECT nv.*, c.nombre, c.apellido_p 
                    FROM nota_venta nv 
                    LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
                    WHERE nv.id_notaventa = ?
                ");
                $stmt->execute([$id]);
                $nota = $stmt->fetch();

                if ($nota) {
                    // Obtener detalles
                    $stmtDetalles = $db->prepare("
                        SELECT nvd.*, p.descripcion as producto_descripcion
                        FROM nota_venta_detalle nvd
                        LEFT JOIN productos p ON nvd.id_producto = p.id_producto
                        WHERE nvd.id_notaventa = ?
                    ");
                    $stmtDetalles->execute([$id]);
                    $nota['detalles'] = $stmtDetalles->fetchAll();

                    jsonResponse(['success' => true, 'data' => $nota]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Nota no encontrada'], 404);
                }
            } else {
                // Listar todas las notas
                $stmt = $db->query("
                    SELECT nv.*, c.nombre, c.apellido_p, CONCAT(IFNULL(c.nombre,''), ' ', IFNULL(c.apellido_p,'')) as cliente_nombre
                    FROM nota_venta nv 
                    LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
                    ORDER BY nv.id_notaventa DESC
                ");
                $notas = $stmt->fetchAll();
                jsonResponse(['success' => true, 'data' => $notas]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            $db->beginTransaction();

            try {
                // Crear nota
                $stmt = $db->prepare("
                    INSERT INTO nota_venta (id_cliente, subtotal, iva, total, descuento, tipo_pago, estatus, usuario_creo, saldo_pendiente)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $total = $data['total'] ?? 0;
                $stmt->execute([
                    $data['id_cliente'] ?? null,
                    $data['subtotal'] ?? 0,
                    $data['iva'] ?? 0,
                    $total,
                    $data['descuento'] ?? 0,
                    $data['tipo_pago'] ?? 'Pendiente',
                    $data['estatus'] ?? 'Normal',
                    $sesion['nombre'] ?? $sesion['username'] ?? 'Sistema',
                    $total
                ]);

                $notaId = $db->lastInsertId();

                // Insertar detalles y descontar existencia
                if (isset($data['items']) && is_array($data['items'])) {
                    foreach ($data['items'] as $item) {
                        // VALIDACIÓN DE STOCK: Verificar existencia disponible
                        if (!empty($item['id_producto'])) {
                            // Usar FOR UPDATE para bloquear el registro y prevenir race conditions
                            $stmtStock = $db->prepare("SELECT existencia, descripcion FROM productos WHERE id_producto = ? FOR UPDATE");
                            $stmtStock->execute([$item['id_producto']]);
                            $producto = $stmtStock->fetch();

                            if (!$producto) {
                                throw new Exception("Producto con ID {$item['id_producto']} no encontrado");
                            }

                            $stockDisponible = floatval($producto['existencia']);
                            $cantidadSolicitada = floatval($item['cantidad'] ?? 0);

                            if ($stockDisponible < $cantidadSolicitada) {
                                throw new Exception(
                                    "Stock insuficiente para: " . ($producto['descripcion'] ?? 'producto') .
                                    ". Disponible: $stockDisponible, Solicitado: $cantidadSolicitada"
                                );
                            }
                        }

                        $stmtDetalle = $db->prepare("
                            INSERT INTO nota_venta_detalle (id_notaventa, id_producto, cantidad, precio_venta, precio_compra, descripcion, subtotal, iva, total)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmtDetalle->execute([
                            $notaId,
                            $item['id_producto'] ?? null,
                            $item['cantidad'] ?? 1,
                            $item['precio_venta'] ?? 0,
                            $item['precio_compra'] ?? 0,
                            $item['descripcion'] ?? '',
                            $item['subtotal'] ?? 0,
                            $item['iva'] ?? 0,
                            $item['total'] ?? 0
                        ]);

                        // Descontar existencia (ya validamos que hay suficiente)
                        if (!empty($item['id_producto'])) {
                            $db->prepare("UPDATE productos SET existencia = existencia - ? WHERE id_producto = ?")
                                ->execute([$item['cantidad'], $item['id_producto']]);
                        }
                    }
                }

                $db->commit();
                jsonResponse(['success' => true, 'message' => 'Nota creada', 'id' => $notaId]);

            } catch (Exception $e) {
                $db->rollBack();
                throw $e;
            }
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            // Verificar si la nota está pagada
            $stmtCheck = $db->prepare("SELECT estatus FROM nota_venta WHERE id_notaventa = ?");
            $stmtCheck->execute([$id]);
            $notaActual = $stmtCheck->fetch();

            // RESTRICCIÓN: Solo LeonelRamirez puede eliminar notas pagadas o canceladas
            if ($notaActual && in_array($notaActual['estatus'], ['Pagada', 'Cancelada'])) {
                // SEGURIDAD: Verificar usando la sesión REAL del servidor, no datos del cliente
                $sesion = requireAuth($db);

                if (!isCEO($sesion)) {
                    jsonResponse([
                        'success' => false,
                        'message' => '⛔ Acción restringida. Solo el CEO puede eliminar notas pagadas o canceladas.',
                        'requiere_autorizacion' => true
                    ], 403);
                }
            }

            $db->beginTransaction();

            try {
                // Restaurar existencia
                $stmt = $db->prepare("SELECT id_producto, cantidad FROM nota_venta_detalle WHERE id_notaventa = ?");
                $stmt->execute([$id]);
                $items = $stmt->fetchAll();

                foreach ($items as $item) {
                    if ($item['id_producto']) {
                        $db->prepare("UPDATE productos SET existencia = existencia + ? WHERE id_producto = ?")
                            ->execute([$item['cantidad'], $item['id_producto']]);
                    }
                }

                $db->prepare("DELETE FROM nota_venta_detalle WHERE id_notaventa = ?")->execute([$id]);
                $db->prepare("DELETE FROM nota_venta WHERE id_notaventa = ?")->execute([$id]);

                $db->commit();
                jsonResponse(['success' => true, 'message' => 'Nota eliminada']);

            } catch (Exception $e) {
                $db->rollBack();
                throw $e;
            }
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
