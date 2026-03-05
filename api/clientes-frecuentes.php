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
            handleGuardarSeguimiento($db, $method, $sesion);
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
            c.id            AS id_cliente,
            c.first_name    AS nombre,
            c.last_name     AS apellido_p,
            c.phone         AS tel1,
            c.email         AS correo1,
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
            (SELECT created_at 
             FROM customer_follow_ups sc 
             WHERE sc.customer_id = c.id 
             ORDER BY created_at DESC 
             LIMIT 1) as ultimo_seguimiento
        FROM customers c
        INNER JOIN (
            -- VENTAS
            SELECT 
                customer_id,
                CONCAT('V', id) as transaccion_id,
                total as monto,
                created_at as fecha
            FROM sales
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND status = 'paid'
            AND deleted_at IS NULL
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                customer_id,
                CONCAT('S', id) as transaccion_id,
                total as monto,
                created_at as fecha
            FROM service_orders
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND payment_status = 'paid'
            AND deleted_at IS NULL
        ) transacciones ON c.id = transacciones.customer_id
        WHERE c.deleted_at IS NULL
        GROUP BY c.id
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
            c.id            AS id_cliente,
            c.first_name    AS nombre,
            c.last_name     AS apellido_p,
            c.phone         AS tel1,
            c.email         AS correo1,
            COUNT(DISTINCT transaccion_id) as total_compras,
            MAX(fecha) as ultima_compra,
            DATEDIFF(NOW(), MAX(fecha)) as dias_sin_comprar
        FROM customers c
        INNER JOIN (
            -- VENTAS
            SELECT 
                customer_id,
                CONCAT('V', id) as transaccion_id,
                created_at as fecha
            FROM sales
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND status = 'paid'
            AND deleted_at IS NULL
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                customer_id,
                CONCAT('S', id) as transaccion_id,
                created_at as fecha
            FROM service_orders
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND payment_status = 'paid'
            AND deleted_at IS NULL
        ) transacciones ON c.id = transacciones.customer_id
        WHERE c.deleted_at IS NULL
        GROUP BY c.id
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
function handleGuardarSeguimiento($db, $method, $sesion)
{
    if ($method !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

    $data = getJsonInput();
    $performedBy = $sesion['username'] ?? 'Sistema';

    // Normalize channel value to v2.0 ENUM (whatsapp|phone|email|in_person)
    $channelMap = [
        'whatsapp' => 'whatsapp', 'WhatsApp' => 'whatsapp',
        'phone'    => 'phone',    'Llamada'  => 'phone',
        'email'    => 'email',    'Email'    => 'email', 'Correo' => 'email',
        'in_person'=> 'in_person','Visita'   => 'in_person',
    ];
    $rawChannel = $data['channel'] ?? $data['tipo'] ?? 'WhatsApp';
    $channel    = $channelMap[$rawChannel] ?? 'whatsapp';

    $stmt = $db->prepare("
        INSERT INTO customer_follow_ups (customer_id, channel, notes, performed_by)
        VALUES (?, ?, ?, ?)
    ");

    $stmt->execute([
        $data['id_cliente'],
        $channel,
        $data['notas'] ?? '',
        $performedBy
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
        SELECT id, customer_id AS id_cliente, channel AS tipo_seguimiento,
               notes AS notas, performed_by AS realizado_por, created_at AS fecha_seguimiento
        FROM customer_follow_ups
        WHERE customer_id = ?
        ORDER BY created_at DESC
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
            c.id            AS id_cliente,
            c.first_name    AS nombre,
            c.last_name     AS apellido_p,
            c.phone         AS tel1,
            COUNT(DISTINCT transaccion_id) as total_compras,
            DATEDIFF(NOW(), MAX(fecha)) as dias_sin_comprar
        FROM customers c
        INNER JOIN (
            -- VENTAS
            SELECT 
                customer_id,
                CONCAT('V', id) as transaccion_id,
                created_at as fecha
            FROM sales
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND status = 'paid'
            AND deleted_at IS NULL
            
            UNION ALL
            
            -- SERVICIOS
            SELECT 
                customer_id,
                CONCAT('S', id) as transaccion_id,
                created_at as fecha
            FROM service_orders
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
            AND payment_status = 'paid'
            AND deleted_at IS NULL
        ) transacciones ON c.id = transacciones.customer_id
        WHERE c.deleted_at IS NULL
        GROUP BY c.id
        HAVING total_compras >= 5 AND dias_sin_comprar >= 14
    ");
    $inactivos = $stmt->fetchAll();

    if (count($inactivos) > 0) {
        $stmt = $db->prepare("
            INSERT INTO customer_notifications (type, payload)
            VALUES ('inactive_customers', ?)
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
        SELECT id, type AS tipo, payload AS datos, is_read AS visto,
               created_at AS fecha_generacion, read_at AS fecha_vista
        FROM customer_notifications
        WHERE is_read = 0
        ORDER BY created_at DESC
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
        UPDATE customer_notifications
        SET is_read = 1, read_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$id]);

    jsonResponse(['success' => true]);
}
