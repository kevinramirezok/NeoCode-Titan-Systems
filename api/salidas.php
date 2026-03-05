<?php
// ==========================================
// NEOCODE SOLUTIONS - API Salidas/Gastos
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    checkRateLimit($db, 60, 'salidas');

    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT * FROM salidas_caja WHERE id_salida = ?
                ");
                $stmt->execute([$id]);
                $salida = $stmt->fetch();

                if ($salida) {
                    jsonResponse(['success' => true, 'data' => $salida]);
                } else {
                    jsonResponse(['success' => false, 'message' => 'Salida no encontrada'], 404);
                }
            } else {
                // Filtros opcionales
                $fecha = $_GET['fecha'] ?? null;
                $sucursal = $_GET['id_sucursal'] ?? null;
                $metodo = $_GET['metodo_pago'] ?? null;

                $sql = "SELECT * FROM salidas_caja WHERE 1=1";
                $params = [];

                if ($fecha) {
                    $sql .= " AND DATE(fecha) = ?";
                    $params[] = $fecha;
                }

                if ($sucursal) {
                    $sql .= " AND id_sucursal = ?";
                    $params[] = $sucursal;
                }

                if ($metodo) {
                    $sql .= " AND metodo_pago = ?";
                    $params[] = $metodo;
                }

                $sql .= " ORDER BY id_salida DESC";

                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $salidas = $stmt->fetchAll();

                // Asegurar que devuelve el usuario
                foreach ($salidas as &$s) {
                    if (empty($s['usuario']))
                        $s['usuario'] = '-';
                }

                jsonResponse(['success' => true, 'data' => $salidas]);
            }
            break;

        case 'POST':
            $data = getJsonInput();

            // Método de pago
            $metodoPago = $data['metodo_pago'] ?? $data['tipo'] ?? 'Efectivo';

            // Construir concepto con categoría si viene
            $concepto = $data['concepto'] ?? '';
            $categoria = $data['categoria'] ?? '';

            // Descripción
            $descripcion = $data['descripcion'] ?? $data['notas'] ?? '';

            // Usuario que crea la salida
            $usuario = $sesion['nombre'] ?? $sesion['username'] ?? 'Sistema';

            $stmt = $db->prepare("
                INSERT INTO salidas_caja (concepto, categoria, descripcion, monto, metodo_pago, id_sucursal, usuario)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $concepto,
                $categoria,
                $descripcion,
                $data['monto'] ?? 0,
                $metodoPago,
                $data['id_sucursal'] ?? 1,
                $usuario
            ]);

            jsonResponse(['success' => true, 'message' => 'Salida registrada', 'id' => $db->lastInsertId()]);
            break;

        case 'PUT':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            $data = getJsonInput();

            // RESTRICCIÓN: Solo CEO puede modificar salidas
            // SEGURIDAD: Verificar usando la sesión REAL del servidor
            if (!isCEO($sesion)) {
                jsonResponse([
                    'success' => false,
                    'message' => '⛔ Acción restringida. Solo el CEO puede modificar salidas.',
                    'requiere_autorizacion' => true
                ], 403);
            }

            $stmt = $db->prepare("
                UPDATE salidas_caja SET 
                    concepto = ?, categoria = ?, descripcion = ?, monto = ?, metodo_pago = ?
                WHERE id_salida = ?
            ");

            $stmt->execute([
                $data['concepto'] ?? '',
                $data['categoria'] ?? '',
                $data['descripcion'] ?? '',
                $data['monto'] ?? 0,
                $data['metodo_pago'] ?? 'Efectivo',
                $id
            ]);

            jsonResponse(['success' => true, 'message' => 'Salida actualizada']);
            break;

        case 'DELETE':
            if (!$id) {
                jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
            }

            // RESTRICCIÓN: Solo CEO puede eliminar salidas
            // SEGURIDAD: Verificar usando la sesión REAL del servidor
            if (!isCEO($sesion)) {
                jsonResponse([
                    'success' => false,
                    'message' => '⛔ Acción restringida. Solo el CEO puede eliminar salidas.',
                    'requiere_autorizacion' => true
                ], 403);
            }

            $stmt = $db->prepare("DELETE FROM salidas_caja WHERE id_salida = ?");
            $stmt->execute([$id]);

            jsonResponse(['success' => true, 'message' => 'Salida eliminada']);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
