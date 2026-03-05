<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once 'config.php';
require_once 'middleware.php';

try {
    $db = getConnection();
    $usuario = requireAuth($db);

    if (!$usuario) {
        throw new Exception('Token invalido o expirado');
    }

    $method = $_SERVER['REQUEST_METHOD'];
    $action = isset($_GET['action']) ? $_GET['action'] : '';
    $id = isset($_GET['id']) ? intval($_GET['id']) : null;

    // ==========================================
    // GET: LISTAR Y DETALLES
    // ==========================================
    if ($method === 'GET') {

        // 1. ESTADÍSTICAS
        if ($action === 'estadisticas') {
            $stats = [
                'recibidos' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='Recibido'")->fetchColumn(),
                'revisando' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='Revisando'")->fetchColumn(),
                'cotizados' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='Cotizado'")->fetchColumn(),
                'no_confirmado' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='No Confirmado'")->fetchColumn(),
                'reparados' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='Reparado'")->fetchColumn(),
                'entregados' => $db->query("SELECT COUNT(*) FROM nota_servicio WHERE estatus='Entregado'")->fetchColumn()
            ];
            echo json_encode(['success' => true, 'data' => $stats]);
            exit;
        }

        // 2. DETALLE DE UNA NOTA
        if ($id) {
            $stmt = $db->prepare("
                SELECT ns.*, 
                       c.nombre, c.apellido_p, c.tel1 as telefono, c.correo1 as email,
                       CONCAT(IFNULL(c.nombre,''), ' ', IFNULL(c.apellido_p,'')) as cliente_nombre
                FROM nota_servicio ns 
                LEFT JOIN clientes c ON ns.id_cliente = c.id_cliente 
                WHERE ns.id_servicio = ?
            ");
            $stmt->execute([$id]);
            $nota = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($nota) {
                // Obtener equipos
                $stmtEq = $db->prepare("SELECT * FROM servicio_equipos WHERE id_servicio = ?");
                $stmtEq->execute([$id]);
                $nota['equipos'] = $stmtEq->fetchAll(PDO::FETCH_ASSOC);

                echo json_encode(['success' => true, 'data' => $nota]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Nota no encontrada']);
            }
            exit;
        }

        // 3. LISTADO GENERAL
        $condiciones = [];
        $params = [];

        if (isset($_GET['canceladas']) && $_GET['canceladas'] == '1') {
            $condiciones[] = "ns.estatus = 'Cancelado'";
        } else {
            $condiciones[] = "ns.estatus != 'Cancelado'";
            if (isset($_GET['estatus']) && !empty($_GET['estatus'])) {
                $condiciones[] = "ns.estatus = ?";
                $params[] = $_GET['estatus'];
            }
        }

        // Filtro por rango de fechas
        if (isset($_GET['fecha_desde']) && !empty($_GET['fecha_desde'])) {
            $condiciones[] = "DATE(ns.fecha_recepcion) >= ?";
            $params[] = $_GET['fecha_desde'];
        }
        if (isset($_GET['fecha_hasta']) && !empty($_GET['fecha_hasta'])) {
            $condiciones[] = "DATE(ns.fecha_recepcion) <= ?";
            $params[] = $_GET['fecha_hasta'];
        }

        // Filtro de búsqueda (Nombre o ID)
        if (isset($_GET['q']) && !empty($_GET['q'])) {
            $busqueda = trim($_GET['q']);
            if (is_numeric($busqueda)) {
                $condiciones[] = "ns.id_servicio = ?";
                $params[] = $busqueda;
            } else {
                $condiciones[] = "(c.nombre LIKE ? OR c.apellido_p LIKE ? OR CONCAT(IFNULL(c.nombre,''), ' ', IFNULL(c.apellido_p,'')) LIKE ?)";
                $term = "%$busqueda%";
                $params[] = $term;
                $params[] = $term;
                $params[] = $term;
            }
        }

        $whereClause = "WHERE " . implode(' AND ', $condiciones);

        $sql = "
            SELECT ns.id_servicio, ns.estatus, ns.fecha_recepcion, ns.total, ns.id_cliente,
                   c.nombre, c.apellido_p, c.tel1 as telefono,
                   CONCAT(IFNULL(c.nombre,''), ' ', IFNULL(c.apellido_p,'')) as cliente_nombre,
                   (SELECT tipo_equipo FROM servicio_equipos WHERE id_servicio = ns.id_servicio LIMIT 1) as tipo_equipo,
                   (SELECT modelo FROM servicio_equipos WHERE id_servicio = ns.id_servicio LIMIT 1) as modelo,
                   (SELECT descripcion_falla FROM servicio_equipos WHERE id_servicio = ns.id_servicio LIMIT 1) as falla_principal,
                   (SELECT COUNT(*) FROM servicio_equipos WHERE id_servicio = ns.id_servicio) as total_equipos,
                   ns.usuario_recibe,
                   ns.proveedor_externo,
                   ns.estatus_externo
            FROM nota_servicio ns 
            LEFT JOIN clientes c ON ns.id_cliente = c.id_cliente 
            $whereClause
            ORDER BY ns.id_servicio DESC
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $notas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Limpieza de nulos
        foreach ($notas as &$n) {
            if (!$n['cliente_nombre'])
                $n['cliente_nombre'] = 'Cliente #' . $n['id_cliente'];
            if (!$n['total'])
                $n['total'] = 0;
            if (!$n['tipo_equipo'])
                $n['tipo_equipo'] = 'Equipo';
            if (!$n['falla_principal'])
                $n['falla_principal'] = 'Sin detalles';
        }

        echo json_encode(['success' => true, 'data' => $notas]);
        exit;
    }

    // ==========================================
    // POST: CREAR Y ACCIONES
    // ==========================================
    // 3. ACTUALIZAR NOTA Y EQUIPOS
    if ($method === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Datos inválidos']);
            exit;
        }

        // Datos de la nota de servicio
        $id_servicio = isset($_GET['id']) ? intval($_GET['id']) : (isset($input['id_servicio']) ? intval($input['id_servicio']) : null);
        $estatus_nota = $input['estatus'] ?? null;
        $total_nota = isset($input['total']) ? floatval($input['total']) : null;
        $notas_tecnico = $input['notas_tecnico'] ?? null;

        // Datos de los equipos (Array)
        $equipos = $input['equipos'] ?? [];

        if (!$id_servicio) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID de Servicio requerido']);
            exit;
        }

        $db->beginTransaction();

        try {
            // 1. Actualizar Nota de Servicio
            $fieldsToUpdate = [];
            $params = [];

            if ($estatus_nota) {
                $fieldsToUpdate[] = "estatus = ?";
                $params[] = $estatus_nota;

                // Si el estatus es Entregado, actualizamos fecha_entrega si no existe
                if ($estatus_nota === 'Entregado') {
                    $fieldsToUpdate[] = "fecha_entrega = NOW()";
                }
            }

            if (!is_null($total_nota)) {
                $fieldsToUpdate[] = "total = ?";
                $params[] = $total_nota;
            }

            if (!is_null($notas_tecnico)) {
                $fieldsToUpdate[] = "notas_tecnico = ?";
                $params[] = $notas_tecnico;
            }

            if (!empty($fieldsToUpdate)) {
                $sql = "UPDATE nota_servicio SET " . implode(', ', $fieldsToUpdate) . " WHERE id_servicio = ?";
                $params[] = $id_servicio;
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
            }

            // 2. Actualizar Equipos Individuales
            if (!empty($equipos)) {
                $stmtUpdateEq = $db->prepare("
                    UPDATE servicio_equipos SET 
                        tipo_equipo = ?,
                        marca = ?,
                        modelo = ?,
                        serie = ?,
                        color = ?,
                        estado_equipo = ?,
                        descripcion_falla = ?,
                        accesorios = ?,
                        diagnostico = ?, 
                        solucion = ?, 
                        costo_reparacion = ?, 
                        costo_refacciones = ?,
                        estatus = ?
                    WHERE id_equipo = ? AND id_servicio = ?
                ");

                foreach ($equipos as $eq) {
                    // Asegurar que solo se actualicen equipos de este servicio
                    $stmtUpdateEq->execute([
                        $eq['tipo_equipo'] ?? 'Otro',
                        $eq['marca'] ?? '',
                        $eq['modelo'] ?? '',
                        $eq['serie'] ?? '',
                        $eq['color'] ?? '',
                        $eq['estado_equipo'] ?? 'Apagado',
                        $eq['descripcion_falla'] ?? '',
                        $eq['accesorios'] ?? '',
                        $eq['diagnostico'] ?? '',
                        $eq['solucion'] ?? '',
                        $eq['costo_reparacion'] ?? 0,
                        $eq['costo_refacciones'] ?? 0,
                        $eq['estatus'] ?? 'Pendiente',
                        $eq['id_equipo'],
                        $id_servicio
                    ]);
                }
            }

            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Actualización exitosa']);

        } catch (Exception $e) {
            $db->rollBack();
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Error al actualizar: ' . $e->getMessage()]);
        }
        exit;
    }

    // ==========================================
    // PATCH: ACTUALIZAR PROVEEDOR EXTERNO
    // ==========================================
    if ($method === 'PATCH') {
        $input = json_decode(file_get_contents('php://input'), true);
        $id_servicio = isset($_GET['id']) ? intval($_GET['id']) : null;

        if (!$id_servicio || !$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Datos inválidos']);
            exit;
        }

        $proveedor = $input['proveedor_externo'] ?? null; // null = en negocio
        $estatus_ext = $input['estatus_externo'] ?? null;  // 'por_enviar', 'con_proveedor', null

        $stmt = $db->prepare("
            UPDATE nota_servicio 
            SET proveedor_externo = ?, estatus_externo = ?
            WHERE id_servicio = ?
        ");
        $stmt->execute([$proveedor, $estatus_ext, $id_servicio]);

        echo json_encode(['success' => true, 'message' => 'Proveedor externo actualizado']);
        exit;
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);

        // Cambio de Estatus
        if ($action === 'cambiar-estatus') {
            if (!$id)
                throw new Exception('ID requerido');
            $nuevoEstatus = $input['estatus'];

            $stmt = $db->prepare("UPDATE nota_servicio SET estatus = ? WHERE id_servicio = ?");
            $stmt->execute([$nuevoEstatus, $id]);

            // Si cambia a "Reparado", inicializar campos de pago para que aparezca en Caja
            if ($nuevoEstatus === 'Reparado') {
                try {
                    $stmtTotal = $db->prepare("SELECT total FROM nota_servicio WHERE id_servicio = ?");
                    $stmtTotal->execute([$id]);
                    $nota = $stmtTotal->fetch();
                    $total = floatval($nota['total'] ?? 0);

                    $db->prepare("UPDATE nota_servicio SET estatus_pago = CASE WHEN estatus_pago = 'Pagada' THEN 'Pagada' ELSE 'Pendiente' END, saldo_pendiente = CASE WHEN estatus_pago = 'Pagada' THEN 0 ELSE ? END WHERE id_servicio = ?")
                        ->execute([$total, $id]);
                } catch (Exception $e) {
                    // Las columnas de pago pueden no existir aún
                }
            }

            echo json_encode(['success' => true, 'message' => 'Estatus actualizado']);
            exit;
        }

        if ($action === 'update-nota') {
            if (!$id) {
                // Intentar sacar ID del body si no está en URL
                $idServicio = isset($input['id_servicio']) ? intval($input['id_servicio']) : null;
                if (!$idServicio)
                    throw new Exception('ID de Servicio requerido para actualizar');
            } else {
                $idServicio = $id;
            }

            $estatus_nota = $input['estatus'] ?? null;
            $total_nota = isset($input['total']) ? floatval($input['total']) : null;
            $notas_tecnico = $input['notas_tecnico'] ?? null;
            $equipos = $input['equipos'] ?? [];

            $db->beginTransaction();

            try {
                $fieldsToUpdate = [];
                $params = [];

                if ($estatus_nota) {
                    $fieldsToUpdate[] = "estatus = ?";
                    $params[] = $estatus_nota;
                    if ($estatus_nota === 'Entregado') {
                        $fieldsToUpdate[] = "fecha_entrega = NOW()";
                    }
                }

                if (!is_null($total_nota)) {
                    $fieldsToUpdate[] = "total = ?";
                    $params[] = $total_nota;
                }

                if (!is_null($notas_tecnico)) {
                    $fieldsToUpdate[] = "notas_tecnico = ?";
                    $params[] = $notas_tecnico;
                }

                if (!empty($fieldsToUpdate)) {
                    $sql = "UPDATE nota_servicio SET " . implode(', ', $fieldsToUpdate) . " WHERE id_servicio = ?";
                    $params[] = $idServicio;
                    $stmt = $db->prepare($sql);
                    $stmt->execute($params);
                }

                // Actualizar Equipos
                if (!empty($equipos)) {
                    $stmtUpdateEq = $db->prepare("
                        UPDATE servicio_equipos SET 
                            tipo_equipo = ?, marca = ?, modelo = ?, serie = ?, color = ?, 
                            estado_equipo = ?, descripcion_falla = ?, accesorios = ?, 
                            diagnostico = ?, solucion = ?, costo_reparacion = ?, 
                            costo_refacciones = ?, estatus = ?
                        WHERE id_equipo = ? AND id_servicio = ?
                    ");

                    foreach ($equipos as $eq) {
                        $stmtUpdateEq->execute([
                            $eq['tipo_equipo'] ?? 'Otro',
                            $eq['marca'] ?? '',
                            $eq['modelo'] ?? '',
                            $eq['serie'] ?? '',
                            $eq['color'] ?? '',
                            $eq['estado_equipo'] ?? 'Apagado',
                            $eq['descripcion_falla'] ?? '',
                            $eq['accesorios'] ?? '',
                            $eq['diagnostico'] ?? '',
                            $eq['solucion'] ?? '',
                            0, // Costo reparacion (MO) 0
                            $eq['costo_refacciones'] ?? 0,
                            $eq['estatus'] ?? 'Pendiente',
                            $eq['id_equipo'],
                            $idServicio
                        ]);
                    }
                }

                $db->commit();
                echo json_encode(['success' => true, 'message' => 'Nota actualizada correctamente (POST)']);
            } catch (Exception $e) {
                $db->rollBack();
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Error al actualizar: ' . $e->getMessage()]);
            }
            exit;
        }

        // CREAR NUEVA NOTA
        if (empty($input['id_cliente']))
            throw new Exception('Cliente requerido');

        $db->beginTransaction();

        try {
            // 1. Insertar Nota
            $stmt = $db->prepare("INSERT INTO nota_servicio (id_cliente, estatus, usuario_recibe, fecha_recepcion) VALUES (?, 'Recibido', ?, NOW())");
            $usuarioNombre = isset($usuario['nombre']) ? $usuario['nombre'] : 'Sistema';
            $stmt->execute([$input['id_cliente'], $usuarioNombre]);
            $idServicio = $db->lastInsertId();

            // 2. Insertar Equipos
            $equipos = isset($input['equipos']) ? $input['equipos'] : [$input];

            $stmtEq = $db->prepare("INSERT INTO servicio_equipos (id_servicio, tipo_equipo, marca, modelo, color, serie, estado_equipo, descripcion_falla, accesorios) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

            foreach ($equipos as $eq) {
                $stmtEq->execute([
                    $idServicio,
                    $eq['tipo_equipo'] ?? 'Otro',
                    $eq['marca'] ?? '',
                    $eq['modelo'] ?? '',
                    $eq['color'] ?? '',
                    $eq['serie'] ?? '',
                    $eq['estado_equipo'] ?? 'Apagado',
                    $eq['descripcion_falla'] ?? '',
                    $eq['accesorios'] ?? ''
                ]);
            }

            $db->commit();
            echo json_encode(['success' => true, 'id_servicio' => $idServicio, 'message' => 'Nota creada']);

        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
        exit;
    }

    // El bloque PUT anterior ya maneja todas las actualizaciones.
    // Fin del script


} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
