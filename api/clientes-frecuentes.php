<?php
// ==========================================
// NEOCODE SOLUTIONS - API Clientes Frecuentes
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$action = getParam('action');

try {
    $db = getConnection();
    $sesion = requireAuth($db);
    checkRateLimit($db, 60, 'clientes_frecuentes');

    switch ($action) {
        case 'top-clientes':
            handleTopClientes($db);
            break;

        case 'clientes-inactivos':
            handleClientesInactivos($db);
            break;

        case 'guardar-seguimiento':
            handleGuardarSeguimiento($db, $method);
            break;

        case 'historial-seguimiento':
            handleHistorialSeguimiento($db);
            break;

        case 'generar-notificacion':
            handleGenerarNotificacion($db);
            break;

        case 'notificaciones':
            handleNotificaciones($db);
            break;

        case 'marcar-visto':
            handleMarcarVisto($db, $method);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Acción no válida'], 400);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

// ==========================================
// TOP CLIENTES (VIP, FRECUENTES, RECURRENTES)
// ==========================================
function handleTopClientes($db)
{
    $dias = $_GET['dias'] ?? 30;

    // Calcular estadísticas COMBINANDO ventas Y servicios
    $sql = "
        SELECT 
            c.id_cliente,
            c.nombre,
            c.apellido_p,
            c.tel1,
            c.correo1,
            COUNT(DISTINCT transaccion_id) as total_compras,
            COALESCE(SUM(monto), 0) as total_gastado,
            MAX(fecha) as ultima_compra,
            DATEDIFF(NOW(), MAX(fecha)) as dias_sin_comprar,
            CASE 
                WHEN COUNT(DISTINCT transaccion_id) >= 5 THEN 'VIP'
                WHEN COUNT(DISTINCT transaccion_id) >= 3 THEN 'Frecuente'
                WHEN COUNT(DISTINCT transaccion_id) >= 2 THEN 'Recurrente'
                ELSE 'Normal'
            END as categoria,
            (SELECT fecha_seguimiento 
             FROM seguimiento_clientes sc 
             WHERE sc.id_cliente = c.id_cliente 
             ORDER BY fecha_seguimiento DESC 
             LIMIT 1) as ultimo_seguimiento
        FROM clientes c
        INNER JOIN (
            -- VENTAS
            SELECT 
                id_cliente,
                CONCAT('V', id_notaventa) as transaccion_id,
                total as monto,
                fecha
            FROM nota_venta
            WHERE fecha >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND estatus = 'Pagada'
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                id_cliente,
                CONCAT('S', id_servicio) as transaccion_id,
                total as monto,
                fecha_recepcion as fecha
            FROM nota_servicio
            WHERE fecha_recepcion >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND estatus_pago = 'Pagada'
        ) transacciones ON c.id_cliente = transacciones.id_cliente
        GROUP BY c.id_cliente
        HAVING total_compras >= 2
        ORDER BY total_compras DESC, total_gastado DESC
        LIMIT 20
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute([$dias, $dias]); // Pasamos $dias dos veces (para cada query del UNION)
    $clientes = $stmt->fetchAll();

    // Agregar icono de categoría
    foreach ($clientes as &$cliente) {
        switch ($cliente['categoria']) {
            case 'VIP':
                $cliente['icono'] = '🥇';
                $cliente['badge_class'] = 'bg-warning text-dark';
                break;
            case 'Frecuente':
                $cliente['icono'] = '🥈';
                $cliente['badge_class'] = 'bg-info';
                break;
            case 'Recurrente':
                $cliente['icono'] = '🥉';
                $cliente['badge_class'] = 'bg-secondary';
                break;
            default:
                $cliente['icono'] = '👤';
                $cliente['badge_class'] = 'bg-light text-dark';
        }
    }

    jsonResponse(['success' => true, 'data' => $clientes]);
}

// ==========================================
// CLIENTES INACTIVOS (para alertas)
// ==========================================
function handleClientesInactivos($db)
{
    // Clientes VIP que no han comprado/usado servicios en 14+ días
    $sql = "
        SELECT 
            c.id_cliente,
            c.nombre,
            c.apellido_p,
            c.tel1,
            c.correo1,
            COUNT(DISTINCT transaccion_id) as total_compras,
            MAX(fecha) as ultima_compra,
            DATEDIFF(NOW(), MAX(fecha)) as dias_sin_comprar
        FROM clientes c
        INNER JOIN (
            -- VENTAS
            SELECT 
                id_cliente,
                CONCAT('V', id_notaventa) as transaccion_id,
                fecha
            FROM nota_venta
            WHERE fecha >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND estatus = 'Pagada'
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                id_cliente,
                CONCAT('S', id_servicio) as transaccion_id,
                fecha_recepcion as fecha
            FROM nota_servicio
            WHERE fecha_recepcion >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND estatus_pago = 'Pagada'
        ) transacciones ON c.id_cliente = transacciones.id_cliente
        GROUP BY c.id_cliente
        HAVING total_compras >= 5
        AND dias_sin_comprar >= 14
        ORDER BY dias_sin_comprar DESC
        LIMIT 10
    ";

    $stmt = $db->query($sql);
    $clientes = $stmt->fetchAll();

    jsonResponse(['success' => true, 'data' => $clientes]);
}

// ==========================================
// GUARDAR SEGUIMIENTO
// ==========================================
function handleGuardarSeguimiento($db, $method)
{
    if ($method !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $data = getJsonInput();
    $usuario = $_SESSION['usuario'] ?? 'Sistema';

    $stmt = $db->prepare("
        INSERT INTO seguimiento_clientes (id_cliente, tipo_seguimiento, notas, realizado_por)
        VALUES (?, ?, ?, ?)
    ");

    $stmt->execute([
        $data['id_cliente'],
        $data['tipo'] ?? 'WhatsApp',
        $data['notas'] ?? '',
        $usuario
    ]);

    jsonResponse(['success' => true, 'id' => $db->lastInsertId()]);
}

// ==========================================
// HISTORIAL DE SEGUIMIENTO
// ==========================================
function handleHistorialSeguimiento($db)
{
    $idCliente = getParam('id_cliente');

    if (!$idCliente) {
        jsonResponse(['success' => false, 'message' => 'ID de cliente requerido'], 400);
    }

    $stmt = $db->prepare("
        SELECT * FROM seguimiento_clientes
        WHERE id_cliente = ?
        ORDER BY fecha_seguimiento DESC
        LIMIT 10
    ");
    $stmt->execute([$idCliente]);
    $seguimientos = $stmt->fetchAll();

    jsonResponse(['success' => true, 'data' => $seguimientos]);
}

// ==========================================
// GENERAR NOTIFICACIÓN SEMANAL
// ==========================================
function handleGenerarNotificacion($db)
{
    // Obtener clientes inactivos (tanto en ventas como servicios)
    $stmt = $db->query("
        SELECT 
            c.id_cliente,
            c.nombre,
            c.apellido_p,
            c.tel1,
            COUNT(DISTINCT transaccion_id) as total_compras,
            DATEDIFF(NOW(), MAX(fecha)) as dias_sin_comprar
        FROM clientes c
        INNER JOIN (
            -- VENTAS
            SELECT 
                id_cliente,
                CONCAT('V', id_notaventa) as transaccion_id,
                fecha
            FROM nota_venta
            WHERE fecha >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND estatus = 'Pagada'
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                id_cliente,
                CONCAT('S', id_servicio) as transaccion_id,
                fecha_recepcion as fecha
            FROM nota_servicio
            WHERE fecha_recepcion >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND estatus_pago = 'Pagada'
        ) transacciones ON c.id_cliente = transacciones.id_cliente
        GROUP BY c.id_cliente
        HAVING total_compras >= 5 AND dias_sin_comprar >= 14
    ");
    $inactivos = $stmt->fetchAll();

    if (count($inactivos) > 0) {
        $stmt = $db->prepare("
            INSERT INTO notificaciones_clientes (tipo, datos)
            VALUES ('clientes_inactivos', ?)
        ");
        $stmt->execute([json_encode($inactivos)]);

        jsonResponse(['success' => true, 'generadas' => count($inactivos), 'id' => $db->lastInsertId()]);
    } else {
        jsonResponse(['success' => true, 'generadas' => 0, 'message' => 'No hay clientes inactivos']);
    }
}

// ==========================================
// OBTENER NOTIFICACIONES NO VISTAS
// ==========================================
function handleNotificaciones($db)
{
    $stmt = $db->query("
        SELECT * FROM notificaciones_clientes
        WHERE visto = 0
        ORDER BY fecha_generacion DESC
        LIMIT 10
    ");
    $notificaciones = $stmt->fetchAll();

    foreach ($notificaciones as &$n) {
        $n['datos'] = json_decode($n['datos'], true);
    }

    jsonResponse(['success' => true, 'data' => $notificaciones]);
}

// ==========================================
// MARCAR NOTIFICACIÓN COMO VISTA
// ==========================================
function handleMarcarVisto($db, $method)
{
    if ($method !== 'PUT') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $id = getParam('id');

    $stmt = $db->prepare("
        UPDATE notificaciones_clientes
        SET visto = 1, fecha_vista = NOW()
        WHERE id_notificacion = ?
    ");
    $stmt->execute([$id]);

    jsonResponse(['success' => true]);
}
