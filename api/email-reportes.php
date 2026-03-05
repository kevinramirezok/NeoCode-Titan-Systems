<?php
// ==========================================
// NEOCODE SOLUTIONS - API Envío de Reportes (PROTEGIDO)
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$action = getParam('action');

try {
    $db = getConnection();
    
    // Todas las acciones requieren autenticación de admin
    $sesion = requireAuth($db);
    requireCEO($sesion);
    checkRateLimit($db, 10, 'email-reportes');
    
    // Enviar reporte manualmente
    if ($action === 'enviar' && $method === 'POST') {
        // Log de auditoría
        logAuditoria($db, 'ENVIAR_REPORTE', 'Envío manual de reporte por email', $sesion['id_usuario']);
        
        // Incluir y ejecutar el script de reporte
        ob_start();
        include __DIR__ . '/cron-reporte-diario.php';
        $output = ob_get_clean();
        
        if (strpos($output, '✅') !== false) {
            jsonResponse([
                'success' => true,
                'message' => 'Reporte enviado correctamente a leonel@neocode.com.mx'
            ]);
        } else {
            jsonResponse([
                'success' => false,
                'message' => 'Error al enviar el reporte',
                'detalle' => $output
            ], 500);
        }
        exit;
    }
    
    // Ver configuración del cron
    if ($action === 'config') {
        jsonResponse([
            'success' => true,
            'configuracion' => [
                'frecuencia' => 'Cada 2 días',
                'hora' => '21:00 (9:00 PM)',
                'zona_horaria' => 'America/Mexico_City',
                'destinatario' => 'leonel@neocode.com.mx',
                'cron_command' => '0 21 */2 * * /usr/bin/php /home/neocodec/public_html/Sistemaneo/api/cron-reporte-diario.php'
            ]
        ]);
        exit;
    }
    
    // Ver historial de reportes enviados
    if ($action === 'historial') {
        $logFile = __DIR__ . '/logs/reportes.log';
        $historial = [];
        
        if (file_exists($logFile)) {
            $lineas = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $historial = array_slice(array_reverse($lineas), 0, 20); // Últimos 20
        }
        
        jsonResponse([
            'success' => true,
            'historial' => $historial
        ]);
        exit;
    }
    
    jsonResponse([
        'success' => false,
        'message' => 'Acción no válida',
        'acciones_disponibles' => [
            'enviar' => 'POST - Envía el reporte ahora',
            'config' => 'GET - Ver configuración del cron',
            'historial' => 'GET - Ver historial de reportes enviados'
        ]
    ], 400);
    
} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
?>
