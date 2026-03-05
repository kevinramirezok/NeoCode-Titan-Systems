<?php
// ==========================================
// NEOCODE SOLUTIONS - Reporte Automático por Email
// Ejecutar con cron cada 2 días a las 21:00
// Comando cron: 0 21 */2 * * /usr/bin/php /home/neocodec/public_html/Sistemaneo/api/cron-reporte-diario.php
// ==========================================

// Configuración
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Incluir configuración de BD
require_once __DIR__ . '/config.php';

// Configuración de correo
$emailConfig = [
    'destinatario' => 'leonel@neocode.com.mx',
    'remitente' => 'sistema@neocode.com.mx',
    'nombreRemitente' => 'Neocode Solutions'
];

// Función para enviar correo usando mail() de PHP
function enviarCorreo($para, $asunto, $htmlBody, $remitente, $nombreRemitente) {
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=UTF-8\r\n";
    $headers .= "From: {$nombreRemitente} <{$remitente}>\r\n";
    $headers .= "Reply-To: {$remitente}\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();
    
    return mail($para, $asunto, $htmlBody, $headers);
}

// Función principal para generar el reporte
function generarReporte() {
    global $emailConfig;
    
    try {
        $db = getConnection();
        $hoy = date('Y-m-d');
        $ayer = date('Y-m-d', strtotime('-1 day'));
        $hace2Dias = date('Y-m-d', strtotime('-2 days'));
        
        // ========== VENTAS DE LOS ÚLTIMOS 2 DÍAS ==========
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as total_notas,
                COALESCE(SUM(total), 0) as total_ventas,
                COALESCE(SUM(CASE WHEN estatus = 'Pagada' THEN total ELSE 0 END), 0) as total_pagadas,
                COALESCE(SUM(CASE WHEN estatus IN ('Pendiente', 'Normal', 'Abonado') THEN total ELSE 0 END), 0) as total_pendientes,
                COUNT(CASE WHEN estatus = 'Pagada' THEN 1 END) as notas_pagadas,
                COUNT(CASE WHEN estatus IN ('Pendiente', 'Normal', 'Abonado') THEN 1 END) as notas_pendientes,
                COUNT(CASE WHEN estatus = 'Cancelada' THEN 1 END) as notas_canceladas
            FROM nota_venta 
            WHERE DATE(fecha) >= ?
        ");
        $stmt->execute([$hace2Dias]);
        $ventas = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ========== DETALLE DE NOTAS ==========
        $stmt = $db->prepare("
            SELECT nv.id_notaventa, nv.fecha, nv.total, nv.estatus, nv.tipo_pago,
                   CONCAT(c.nombre, ' ', c.apellido_p) as cliente
            FROM nota_venta nv
            LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente
            WHERE DATE(nv.fecha) >= ?
            ORDER BY nv.fecha DESC
            LIMIT 20
        ");
        $stmt->execute([$hace2Dias]);
        $notasDetalle = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // ========== INGRESOS POR MÉTODO DE PAGO ==========
        $stmt = $db->prepare("
            SELECT 
                COALESCE(SUM(CASE WHEN LOWER(tipo_pago) = 'efectivo' THEN total ELSE 0 END), 0) as efectivo,
                COALESCE(SUM(CASE WHEN LOWER(tipo_pago) IN ('transferencia', 'tarjeta') THEN total ELSE 0 END), 0) as transferencias
            FROM nota_venta 
            WHERE estatus = 'Pagada' AND DATE(fecha_pago) >= ?
        ");
        $stmt->execute([$hace2Dias]);
        $ingresos = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ========== SALIDAS/GASTOS ==========
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as cantidad,
                COALESCE(SUM(monto), 0) as total
            FROM salidas_caja 
            WHERE DATE(fecha) >= ?
        ");
        $stmt->execute([$hace2Dias]);
        $salidas = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Detalle de salidas
        $stmt = $db->prepare("
            SELECT concepto, monto, metodo_pago as tipo, fecha
            FROM salidas_caja 
            WHERE DATE(fecha) >= ?
            ORDER BY fecha DESC
            LIMIT 10
        ");
        $stmt->execute([$hace2Dias]);
        $salidasDetalle = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // ========== ABONOS RECIBIDOS ==========
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as cantidad,
                COALESCE(SUM(monto), 0) as total
            FROM abonos 
            WHERE DATE(fecha) >= ?
        ");
        $stmt->execute([$hace2Dias]);
        $abonos = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ========== CLIENTES NUEVOS ==========
        $stmt = $db->prepare("
            SELECT COUNT(*) as cantidad
            FROM clientes 
            WHERE DATE(created_at) >= ?
        ");
        $stmt->execute([$hace2Dias]);
        $clientesNuevos = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ========== PRODUCTOS CON STOCK BAJO ==========
        $stmt = $db->query("
            SELECT descripcion, existencia
            FROM productos 
            WHERE existencia <= 5 AND existencia > 0
            ORDER BY existencia ASC
            LIMIT 10
        ");
        $stockBajo = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // ========== PRODUCTOS SIN STOCK ==========
        $stmt = $db->query("
            SELECT COUNT(*) as cantidad
            FROM productos 
            WHERE existencia <= 0
        ");
        $sinStock = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // ========== RESUMEN FINANCIERO ==========
        $totalIngresos = floatval($ingresos['efectivo']) + floatval($ingresos['transferencias']);
        $totalSalidas = floatval($salidas['total']);
        $balance = $totalIngresos - $totalSalidas;
        
        // ========== GENERAR HTML DEL CORREO ==========
        $fechaReporte = date('d/m/Y H:i');
        $periodoInicio = date('d/m/Y', strtotime($hace2Dias));
        $periodoFin = date('d/m/Y');
        
        $html = "
<!DOCTYPE html>
<html>
<head>
    <meta charset='UTF-8'>
    <style>
        body { font-family: Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 20px; }
        .container { max-width: 700px; margin: 0 auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .header { background: linear-gradient(135deg, #2563eb 0%, #7c3aed 100%); color: white; padding: 30px; text-align: center; }
        .header h1 { margin: 0; font-size: 24px; }
        .header p { margin: 10px 0 0; opacity: 0.9; }
        .content { padding: 30px; }
        .section { margin-bottom: 30px; }
        .section-title { font-size: 18px; font-weight: bold; color: #333; border-bottom: 2px solid #2563eb; padding-bottom: 10px; margin-bottom: 15px; }
        .stats-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
        .stat-card { background: #f8fafc; border-radius: 8px; padding: 15px; text-align: center; }
        .stat-value { font-size: 28px; font-weight: bold; color: #2563eb; }
        .stat-value.success { color: #10b981; }
        .stat-value.danger { color: #ef4444; }
        .stat-value.warning { color: #f59e0b; }
        .stat-label { font-size: 12px; color: #666; margin-top: 5px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #eee; font-size: 13px; }
        th { background: #f1f5f9; font-weight: 600; color: #333; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #d1fae5; color: #059669; }
        .badge-warning { background: #fef3c7; color: #d97706; }
        .badge-danger { background: #fee2e2; color: #dc2626; }
        .footer { background: #f8fafc; padding: 20px; text-align: center; font-size: 12px; color: #666; }
        .balance-box { background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; border-radius: 10px; padding: 20px; text-align: center; margin-top: 20px; }
        .balance-box.negative { background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); }
        .balance-value { font-size: 36px; font-weight: bold; }
        .alert-box { background: #fef3c7; border-left: 4px solid #f59e0b; padding: 15px; border-radius: 0 8px 8px 0; margin-top: 15px; }
    </style>
</head>
<body>
    <div class='container'>
        <div class='header'>
            <h1>📊 Reporte de Actividad - Neocode Solutions</h1>
            <p>Período: {$periodoInicio} al {$periodoFin}</p>
        </div>
        
        <div class='content'>
            <!-- RESUMEN DE VENTAS -->
            <div class='section'>
                <div class='section-title'>🛒 Resumen de Ventas</div>
                <div class='stats-grid'>
                    <div class='stat-card'>
                        <div class='stat-value'>{$ventas['total_notas']}</div>
                        <div class='stat-label'>Notas Creadas</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value success'>\$" . number_format($ventas['total_ventas'], 2) . "</div>
                        <div class='stat-label'>Total Ventas</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value success'>{$ventas['notas_pagadas']}</div>
                        <div class='stat-label'>Notas Pagadas</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value warning'>{$ventas['notas_pendientes']}</div>
                        <div class='stat-label'>Notas Pendientes</div>
                    </div>
                </div>
            </div>
            
            <!-- INGRESOS Y SALIDAS -->
            <div class='section'>
                <div class='section-title'>💰 Flujo de Efectivo</div>
                <div class='stats-grid'>
                    <div class='stat-card'>
                        <div class='stat-value success'>\$" . number_format($ingresos['efectivo'], 2) . "</div>
                        <div class='stat-label'>💵 Efectivo Recibido</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value success'>\$" . number_format($ingresos['transferencias'], 2) . "</div>
                        <div class='stat-label'>🏦 Transferencias</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value danger'>\$" . number_format($salidas['total'], 2) . "</div>
                        <div class='stat-label'>📤 Salidas ({$salidas['cantidad']})</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value'>\$" . number_format($abonos['total'], 2) . "</div>
                        <div class='stat-label'>💳 Abonos ({$abonos['cantidad']})</div>
                    </div>
                </div>
                
                <div class='balance-box " . ($balance < 0 ? 'negative' : '') . "'>
                    <div style='font-size: 14px; opacity: 0.9;'>Balance del Período</div>
                    <div class='balance-value'>\$" . number_format($balance, 2) . "</div>
                    <div style='font-size: 12px; margin-top: 5px;'>Ingresos - Salidas</div>
                </div>
            </div>";
        
        // Detalle de notas si hay
        if (count($notasDetalle) > 0) {
            $html .= "
            <div class='section'>
                <div class='section-title'>📋 Últimas Notas de Venta</div>
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Cliente</th>
                            <th>Total</th>
                            <th>Estado</th>
                            <th>Pago</th>
                        </tr>
                    </thead>
                    <tbody>";
            
            foreach ($notasDetalle as $nota) {
                $badgeClass = 'badge-warning';
                if ($nota['estatus'] == 'Pagada') $badgeClass = 'badge-success';
                if ($nota['estatus'] == 'Cancelada') $badgeClass = 'badge-danger';
                
                $html .= "
                        <tr>
                            <td><strong>#{$nota['id_notaventa']}</strong></td>
                            <td>" . htmlspecialchars($nota['cliente'] ?: 'Sin cliente') . "</td>
                            <td>\$" . number_format($nota['total'], 2) . "</td>
                            <td><span class='badge {$badgeClass}'>{$nota['estatus']}</span></td>
                            <td>" . ($nota['tipo_pago'] ?: '-') . "</td>
                        </tr>";
            }
            
            $html .= "
                    </tbody>
                </table>
            </div>";
        }
        
        // Detalle de salidas si hay
        if (count($salidasDetalle) > 0) {
            $html .= "
            <div class='section'>
                <div class='section-title'>📤 Detalle de Salidas/Gastos</div>
                <table>
                    <thead>
                        <tr>
                            <th>Concepto</th>
                            <th>Monto</th>
                            <th>Tipo</th>
                            <th>Fecha</th>
                        </tr>
                    </thead>
                    <tbody>";
            
            foreach ($salidasDetalle as $salida) {
                $html .= "
                        <tr>
                            <td>" . htmlspecialchars($salida['concepto']) . "</td>
                            <td class='danger'>\$" . number_format($salida['monto'], 2) . "</td>
                            <td>" . ($salida['tipo'] ?: 'Efectivo') . "</td>
                            <td>" . date('d/m/Y', strtotime($salida['fecha'])) . "</td>
                        </tr>";
            }
            
            $html .= "
                    </tbody>
                </table>
            </div>";
        }
        
        // Alertas de stock
        if (count($stockBajo) > 0 || $sinStock['cantidad'] > 0) {
            $html .= "
            <div class='section'>
                <div class='section-title'>⚠️ Alertas de Inventario</div>
                <div class='alert-box'>
                    <strong>Atención:</strong> Hay <strong>{$sinStock['cantidad']}</strong> productos sin stock y <strong>" . count($stockBajo) . "</strong> con stock bajo.
                </div>";
            
            if (count($stockBajo) > 0) {
                $html .= "
                <table style='margin-top: 15px;'>
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Stock Actual</th>
                        </tr>
                    </thead>
                    <tbody>";
                
                foreach ($stockBajo as $prod) {
                    $html .= "
                        <tr>
                            <td>" . htmlspecialchars($prod['descripcion']) . "</td>
                            <td><span class='badge badge-warning'>{$prod['existencia']} unidades</span></td>
                        </tr>";
                }
                
                $html .= "
                    </tbody>
                </table>";
            }
            
            $html .= "
            </div>";
        }
        
        // Info adicional
        $html .= "
            <div class='section'>
                <div class='section-title'>📈 Estadísticas Adicionales</div>
                <div class='stats-grid'>
                    <div class='stat-card'>
                        <div class='stat-value'>{$clientesNuevos['cantidad']}</div>
                        <div class='stat-label'>👥 Clientes Nuevos</div>
                    </div>
                    <div class='stat-card'>
                        <div class='stat-value warning'>{$ventas['notas_canceladas']}</div>
                        <div class='stat-label'>❌ Notas Canceladas</div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class='footer'>
            <p><strong>Neocode Solutions</strong> - Sistema de Gestión Empresarial</p>
            <p>Reporte generado automáticamente el {$fechaReporte}</p>
            <p>📧 leonel@neocode.com.mx | 📞 33 5063 6628</p>
        </div>
    </div>
</body>
</html>";
        
        // Enviar correo
        $asunto = "📊 Reporte Neocode - {$periodoInicio} al {$periodoFin}";
        $enviado = enviarCorreo(
            $emailConfig['destinatario'],
            $asunto,
            $html,
            $emailConfig['remitente'],
            $emailConfig['nombreRemitente']
        );
        
        if ($enviado) {
            echo "[" . date('Y-m-d H:i:s') . "] ✅ Reporte enviado exitosamente a {$emailConfig['destinatario']}\n";
            
            // Registrar en log
            $logFile = __DIR__ . '/logs/reportes.log';
            $logDir = dirname($logFile);
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] Reporte enviado a {$emailConfig['destinatario']}\n", FILE_APPEND);
            
            return true;
        } else {
            echo "[" . date('Y-m-d H:i:s') . "] ❌ Error al enviar el reporte\n";
            return false;
        }
        
    } catch (Exception $e) {
        echo "[" . date('Y-m-d H:i:s') . "] ❌ Error: " . $e->getMessage() . "\n";
        return false;
    }
}

// Ejecutar
generarReporte();
?>
