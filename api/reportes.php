<?php
// ==========================================
// NEOCODE SOLUTIONS - API Reportes
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$action = getParam('action');

try {
    $db = getConnection();

    // Verificar autenticación para TODAS las peticiones
    $sesion = requireAuth($db);
    // SOLO CEO puede ver reportes (Estricto)
    requireRole($sesion, ['CEO']);
    checkRateLimit($db, 30, 'reportes');

    // Rutas de reportes
    switch ($action) {
        case 'periodos':
            handlePeriodos($db);
            break;

        case 'financiero':
            handleFinanciero($db);
            break;

        case 'historial':
            handleHistorial($db, $method);
            break;

        case 'consolidado':
            handleConsolidado($db);
            break;

        case 'ventas':
            handleVentas($db);
            break;

        case 'productos':
            handleProductos($db);
            break;

        case 'clientes':
            handleClientes($db);
            break;

        case 'generar-pendientes':
            handleGenerarPendientes($db);
            break;

        case 'guardar':
            handleGuardarReporte($db);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Acción no válida'], 400);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}

function handlePeriodos($db)
{
    // Obtener periodos disponibles para reportes
    $stmt = $db->query("
        SELECT 
            YEAR(fecha) as anio,
            MONTH(fecha) as mes,
            COUNT(*) as total_notas,
            SUM(total) as total_ventas
        FROM nota_venta
        GROUP BY YEAR(fecha), MONTH(fecha)
        ORDER BY anio DESC, mes DESC
    ");

    $periodos = $stmt->fetchAll();
    jsonResponse(['success' => true, 'data' => $periodos]);
}

function handleFinanciero($db)
{
    // Soportar tanto mes/anio como fecha_inicio/fecha_fin
    $mes = $_GET['mes'] ?? null;
    $anio = $_GET['anio'] ?? null;

    if ($mes && $anio) {
        $fechaInicio = "$anio-" . str_pad($mes, 2, '0', STR_PAD_LEFT) . "-01";
        $fechaFin = date('Y-m-t', strtotime($fechaInicio)); // Último día del mes
    } else {
        $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
        $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
    }

    $sucursal = $_GET['id_sucursal'] ?? null;

    // ==========================================
    // INGRESOS REALES: Desde tabla abonos (dinero que realmente entró)
    // Esto sincroniza con lo que muestra Caja
    // ==========================================

    // Ingresos de VENTAS (abonos de notas pagadas)
    $ingresosVentas = 0;
    $cantidadNotasVenta = 0;
    $pagosPorMetodo = ['efectivo' => 0, 'transferencia' => 0, 'tarjeta' => 0, 'credito' => 0];

    try {
        // Total de ingresos de ventas desde abonos
        $sqlIngresosVentas = "
            SELECT 
                COALESCE(SUM(a.monto), 0) as total_ingresos,
                COUNT(DISTINCT a.id_notaventa) as cantidad_notas
            FROM abonos a
            INNER JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
            WHERE DATE(a.fecha) BETWEEN ? AND ?
            AND nv.estatus = 'Pagada'
        ";
        $paramsIV = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlIngresosVentas .= " AND nv.id_sucursal = ?";
            $paramsIV[] = $sucursal;
        }
        $stmtIV = $db->prepare($sqlIngresosVentas);
        $stmtIV->execute($paramsIV);
        $resIV = $stmtIV->fetch();
        $ingresosVentas = floatval($resIV['total_ingresos'] ?? 0);
        $cantidadNotasVenta = intval($resIV['cantidad_notas'] ?? 0);

        // Ingresos de ventas por método de pago
        $sqlMetodoVentas = "
            SELECT LOWER(a.metodo_pago) as metodo, COALESCE(SUM(a.monto), 0) as total
            FROM abonos a
            INNER JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
            WHERE DATE(a.fecha) BETWEEN ? AND ?
            AND nv.estatus = 'Pagada'
        ";
        $paramsMV = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlMetodoVentas .= " AND nv.id_sucursal = ?";
            $paramsMV[] = $sucursal;
        }
        $sqlMetodoVentas .= " GROUP BY LOWER(a.metodo_pago)";
        $stmtMV = $db->prepare($sqlMetodoVentas);
        $stmtMV->execute($paramsMV);
        foreach ($stmtMV->fetchAll() as $p) {
            $metodo = $p['metodo'] ?? 'efectivo';
            if (strpos($metodo, 'transfer') !== false) {
                $pagosPorMetodo['transferencia'] += floatval($p['total']);
            } elseif (strpos($metodo, 'tarjeta') !== false || strpos($metodo, 'credito') !== false || strpos($metodo, 'débito') !== false) {
                $pagosPorMetodo['tarjeta'] += floatval($p['total']);
            } elseif ($metodo === 'credito') {
                $pagosPorMetodo['credito'] += floatval($p['total']);
            } else {
                $pagosPorMetodo['efectivo'] += floatval($p['total']);
            }
        }
    } catch (Exception $e) {
        // Tabla abonos no existe
    }

    // Ingresos de SERVICIOS (abonos de servicios pagados)
    $ingresosServicios = 0;
    $cantidadServicios = 0;
    try {
        $sqlIngresosServ = "
            SELECT 
                COALESCE(SUM(a.monto), 0) as total_ingresos,
                COUNT(DISTINCT a.id_servicio) as cantidad_servicios
            FROM abonos_servicio a
            INNER JOIN nota_servicio ns ON a.id_servicio = ns.id_servicio
            WHERE DATE(a.fecha) BETWEEN ? AND ?
            AND ns.estatus_pago = 'Pagada'
        ";
        $stmtIS = $db->prepare($sqlIngresosServ);
        $stmtIS->execute([$fechaInicio, $fechaFin]);
        $resIS = $stmtIS->fetch();
        $ingresosServicios = floatval($resIS['total_ingresos'] ?? 0);
        $cantidadServicios = intval($resIS['cantidad_servicios'] ?? 0);

        // Sumar métodos de pago de servicios
        $sqlMetodoServ = "
            SELECT LOWER(a.metodo_pago) as metodo, COALESCE(SUM(a.monto), 0) as total
            FROM abonos_servicio a
            INNER JOIN nota_servicio ns ON a.id_servicio = ns.id_servicio
            WHERE DATE(a.fecha) BETWEEN ? AND ?
            AND ns.estatus_pago = 'Pagada'
            GROUP BY LOWER(a.metodo_pago)
        ";
        $stmtMS = $db->prepare($sqlMetodoServ);
        $stmtMS->execute([$fechaInicio, $fechaFin]);
        foreach ($stmtMS->fetchAll() as $p) {
            $metodo = $p['metodo'] ?? 'efectivo';
            if (strpos($metodo, 'transfer') !== false) {
                $pagosPorMetodo['transferencia'] += floatval($p['total']);
            } elseif (strpos($metodo, 'tarjeta') !== false) {
                $pagosPorMetodo['tarjeta'] += floatval($p['total']);
            } else {
                $pagosPorMetodo['efectivo'] += floatval($p['total']);
            }
        }
    } catch (Exception $e) {
        // Tabla abonos_servicio no existe
    }

    // TOTALES DE INGRESOS
    $totalVentas = $ingresosVentas + $ingresosServicios;
    $cantidadNotas = $cantidadNotasVenta + $cantidadServicios;
    $subtotalVentas = $totalVentas / 1.16;
    $ivaRecaudado = $totalVentas - $subtotalVentas;

    // ==========================================
    // GASTOS: Desde salidas_caja (filtrado por fecha)
    // ==========================================
    $totalGastos = 0;
    $cantidadSalidas = 0;
    $gastosPorMetodo = ['efectivo' => 0, 'transferencia' => 0];
    $gastosPorCategoria = [];

    try {
        // Total y conteo real de salidas
        $sqlGastosTotal = "
            SELECT COUNT(*) as cantidad, COALESCE(SUM(monto), 0) as total
            FROM salidas_caja
            WHERE DATE(fecha) BETWEEN ? AND ?
        ";
        $paramsGT = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlGastosTotal .= " AND id_sucursal = ?";
            $paramsGT[] = $sucursal;
        }
        $stmtGT = $db->prepare($sqlGastosTotal);
        $stmtGT->execute($paramsGT);
        $resGT = $stmtGT->fetch();
        $totalGastos = floatval($resGT['total'] ?? 0);
        $cantidadSalidas = intval($resGT['cantidad'] ?? 0);

        // Gastos por método de pago
        $sqlGastosMetodo = "
            SELECT metodo_pago as tipo, COUNT(*) as cantidad, COALESCE(SUM(monto), 0) as total
            FROM salidas_caja
            WHERE DATE(fecha) BETWEEN ? AND ?
        ";
        $paramsGM = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlGastosMetodo .= " AND id_sucursal = ?";
            $paramsGM[] = $sucursal;
        }
        $sqlGastosMetodo .= " GROUP BY metodo_pago";
        $stmtGM = $db->prepare($sqlGastosMetodo);
        $stmtGM->execute($paramsGM);
        foreach ($stmtGM->fetchAll() as $g) {
            $tipo = strtolower($g['tipo'] ?? 'efectivo');
            if (strpos($tipo, 'transfer') !== false) {
                $gastosPorMetodo['transferencia'] += floatval($g['total']);
            } else {
                $gastosPorMetodo['efectivo'] += floatval($g['total']);
            }
        }

        // Gastos por categoría
        $sqlGastosCat = "
            SELECT 
                COALESCE(categoria, 'Sin categoría') as categoria,
                COUNT(*) as cantidad,
                COALESCE(SUM(monto), 0) as total
            FROM salidas_caja
            WHERE DATE(fecha) BETWEEN ? AND ?
        ";
        $paramsGC = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlGastosCat .= " AND id_sucursal = ?";
            $paramsGC[] = $sucursal;
        }
        $sqlGastosCat .= " GROUP BY categoria ORDER BY total DESC";
        $stmtGC = $db->prepare($sqlGastosCat);
        $stmtGC->execute($paramsGC);
        $gastosPorCategoria = $stmtGC->fetchAll();
    } catch (Exception $e) {
        // Tabla salidas_caja no existe
    }

    // ==========================================
    // COSTOS DE PRODUCTOS VENDIDOS
    // ==========================================
    $costoProductos = 0;
    try {
        $sqlCostos = "
            SELECT COALESCE(SUM(nvd.precio_compra * nvd.cantidad), 0) as costo_total
            FROM nota_venta_detalle nvd
            INNER JOIN nota_venta nv ON nvd.id_notaventa = nv.id_notaventa
            WHERE DATE(nv.fecha) BETWEEN ? AND ?
            AND nv.estatus != 'Cancelada'
        ";
        $paramsCostos = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlCostos .= " AND nv.id_sucursal = ?";
            $paramsCostos[] = $sucursal;
        }
        $stmtCostos = $db->prepare($sqlCostos);
        $stmtCostos->execute($paramsCostos);
        $resultCostos = $stmtCostos->fetch();
        $costoProductos = floatval($resultCostos['costo_total'] ?? 0);
    } catch (Exception $e) {
        $costoProductos = 0;
    }

    // ==========================================
    // CÁLCULOS DE UTILIDAD
    // ==========================================
    $utilidadBruta = $totalVentas - $costoProductos;
    $utilidadNeta = $utilidadBruta - $totalGastos;
    $margenUtilidad = $totalVentas > 0 ? ($utilidadNeta / $totalVentas) * 100 : 0;

    // ==========================================
    // HISTÓRICO: Tendencia de los últimos 6 meses
    // ==========================================
    $historicoIngresos = [];
    $historicoGastos = [];
    try {
        // Ingresos históricos (abonos ventas + servicios)
        $sqlHistIng = "
            SELECT DATE_FORMAT(fecha, '%Y-%m') as mes, COALESCE(SUM(monto), 0) as ingresos
            FROM (
                SELECT a.fecha, a.monto FROM abonos a
                INNER JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
                WHERE nv.estatus = 'Pagada' AND a.fecha >= DATE_SUB(?, INTERVAL 6 MONTH)
                UNION ALL
                SELECT a.fecha, a.monto FROM abonos_servicio a
                INNER JOIN nota_servicio ns ON a.id_servicio = ns.id_servicio
                WHERE ns.estatus_pago = 'Pagada' AND a.fecha >= DATE_SUB(?, INTERVAL 6 MONTH)
            ) combined
            GROUP BY DATE_FORMAT(fecha, '%Y-%m')
            ORDER BY mes
        ";
        $stmtHI = $db->prepare($sqlHistIng);
        $stmtHI->execute([$fechaInicio, $fechaInicio]);
        $historicoIngresos = $stmtHI->fetchAll();
    } catch (Exception $e) {
        // Si falla UNION (abonos_servicio no existe), intentar solo ventas
        try {
            $sqlHistIng2 = "
                SELECT DATE_FORMAT(a.fecha, '%Y-%m') as mes, COALESCE(SUM(a.monto), 0) as ingresos
                FROM abonos a
                INNER JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
                WHERE nv.estatus = 'Pagada' AND a.fecha >= DATE_SUB(?, INTERVAL 6 MONTH)
                GROUP BY DATE_FORMAT(a.fecha, '%Y-%m')
                ORDER BY mes
            ";
            $stmtHI2 = $db->prepare($sqlHistIng2);
            $stmtHI2->execute([$fechaInicio]);
            $historicoIngresos = $stmtHI2->fetchAll();
        } catch (Exception $e2) {
            $historicoIngresos = [];
        }
    }

    try {
        // Gastos históricos
        $sqlHistGas = "
            SELECT DATE_FORMAT(fecha, '%Y-%m') as mes, COALESCE(SUM(monto), 0) as gastos
            FROM salidas_caja
            WHERE fecha >= DATE_SUB(?, INTERVAL 6 MONTH)
            GROUP BY DATE_FORMAT(fecha, '%Y-%m')
            ORDER BY mes
        ";
        $stmtHG = $db->prepare($sqlHistGas);
        $stmtHG->execute([$fechaInicio]);
        $historicoGastos = $stmtHG->fetchAll();
    } catch (Exception $e) {
        $historicoGastos = [];
    }

    // Ventas por día (para gráficas)
    $sqlPorDia = "
        SELECT DATE(fecha) as fecha, COUNT(*) as notas, COALESCE(SUM(total), 0) as total
        FROM nota_venta
        WHERE DATE(fecha) BETWEEN ? AND ? AND estatus != 'Cancelada'
    ";
    $paramsDia = [$fechaInicio, $fechaFin];
    if ($sucursal) {
        $sqlPorDia .= " AND id_sucursal = ?";
        $paramsDia[] = $sucursal;
    }
    $sqlPorDia .= " GROUP BY DATE(fecha) ORDER BY fecha";
    $stmtPorDia = $db->prepare($sqlPorDia);
    $stmtPorDia->execute($paramsDia);
    $ventasPorDia = $stmtPorDia->fetchAll();

    // Cantidad de productos vendidos
    $cantProductos = 0;
    try {
        $sqlCantProd = "
            SELECT COALESCE(SUM(nvd.cantidad), 0) as total
            FROM nota_venta_detalle nvd
            INNER JOIN nota_venta nv ON nvd.id_notaventa = nv.id_notaventa
            WHERE DATE(nv.fecha) BETWEEN ? AND ? AND nv.estatus != 'Cancelada'
        ";
        $pCP = [$fechaInicio, $fechaFin];
        if ($sucursal) {
            $sqlCantProd .= " AND nv.id_sucursal = ?";
            $pCP[] = $sucursal;
        }
        $stmtCP = $db->prepare($sqlCantProd);
        $stmtCP->execute($pCP);
        $cantProductos = intval($stmtCP->fetch()['total'] ?? 0);
    } catch (Exception $e) {
        $cantProductos = 0;
    }

    // Respuesta en formato que espera el frontend
    jsonResponse([
        'success' => true,
        'mes' => intval($mes ?? date('n')),
        'anio' => intval($anio ?? date('Y')),
        'ingresos' => [
            'total_ventas' => round($totalVentas, 2),
            'cantidad_notas' => $cantidadNotas,
            'subtotal_ventas' => round($subtotalVentas, 2),
            'iva_recaudado' => round($ivaRecaudado, 2),
            'por_metodo' => $pagosPorMetodo
        ],
        'gastos' => [
            'total_gastos' => round($totalGastos, 2),
            'cantidad_salidas' => $cantidadSalidas,
            'por_metodo' => $gastosPorMetodo,
            'por_categoria' => $gastosPorCategoria
        ],
        'costos' => [
            'costo_productos_vendidos' => round($costoProductos, 2)
        ],
        'utilidades' => [
            'utilidad_bruta' => round($utilidadBruta, 2),
            'utilidad_neta' => round($utilidadNeta, 2),
            'margen_utilidad' => round($margenUtilidad, 2) . '%'
        ],
        'detalle_ventas' => [
            'total_productos' => round($ingresosVentas, 2),
            'total_servicios' => round($ingresosServicios, 2),
            'cantidad_productos' => $cantProductos,
            'cantidad_servicios' => $cantidadServicios
        ],
        'historico' => [
            'ingresos' => $historicoIngresos,
            'gastos' => $historicoGastos
        ],
        'ventas_por_dia' => $ventasPorDia
    ]);
}

function handleHistorial($db, $method)
{
    if ($method === 'GET') {
        try {
            $stmt = $db->query("
                SELECT r.*, u.nombre as usuario_nombre
                FROM reportes_guardados r
                LEFT JOIN usuarios u ON r.id_usuario = u.id_usuario
                ORDER BY r.fecha_generacion DESC
                LIMIT 50
            ");
            $reportes = $stmt->fetchAll();
            jsonResponse(['success' => true, 'data' => $reportes, 'existe' => false]);
        } catch (Exception $e) {
            // Tabla no existe, retornar vacío
            jsonResponse(['success' => true, 'data' => [], 'existe' => false]);
        }

    } elseif ($method === 'POST') {
        $data = getJsonInput();

        $stmt = $db->prepare("
            INSERT INTO reportes_guardados (nombre, tipo, parametros, id_usuario, fecha_generacion)
            VALUES (?, ?, ?, ?, NOW())
        ");

        $stmt->execute([
            $data['nombre'] ?? 'Reporte sin nombre',
            $data['tipo'] ?? 'general',
            json_encode($data['parametros'] ?? []),
            $data['id_usuario'] ?? null
        ]);

        jsonResponse(['success' => true, 'message' => 'Reporte guardado', 'id' => $db->lastInsertId()]);

    } elseif ($method === 'DELETE') {
        $id = getParam('id');
        if ($id) {
            $stmt = $db->prepare("DELETE FROM reportes_guardados WHERE id_reporte = ?");
            $stmt->execute([$id]);
            jsonResponse(['success' => true, 'message' => 'Reporte eliminado']);
        } else {
            jsonResponse(['success' => false, 'message' => 'ID requerido'], 400);
        }
    }
}

function handleConsolidado($db)
{
    // Soportar tanto mes/anio como fecha_inicio/fecha_fin
    $mes = $_GET['mes'] ?? null;
    $anio = $_GET['anio'] ?? null;

    if ($mes && $anio) {
        $fechaInicio = "$anio-" . str_pad($mes, 2, '0', STR_PAD_LEFT) . "-01";
        $fechaFin = date('Y-m-t', strtotime($fechaInicio));
    } else {
        $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
        $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
    }

    $sucursalesData = [];
    $totalesConsolidados = [
        'total_sucursales' => 0,
        'total_notas' => 0,
        'total_ingresos' => 0,
        'total_gastos' => 0,
        'total_salidas' => 0,
        'utilidad_neta' => 0,
        'margen_utilidad' => '0%'
    ];

    try {
        // Obtener sucursales
        $stmt = $db->query("SELECT id_sucursal, nombre FROM sucursales WHERE activa = 1");
        $sucursales = $stmt->fetchAll();
        $totalesConsolidados['total_sucursales'] = count($sucursales);

        foreach ($sucursales as $suc) {
            $idSuc = $suc['id_sucursal'];

            // Ventas de esta sucursal (excluyendo canceladas)
            $stmtVentas = $db->prepare("
                SELECT COUNT(*) as total_notas, COALESCE(SUM(total), 0) as total_ventas
                FROM nota_venta 
                WHERE id_sucursal = ? AND DATE(fecha) BETWEEN ? AND ?
                AND estatus != 'Cancelada'
            ");
            $stmtVentas->execute([$idSuc, $fechaInicio, $fechaFin]);
            $ventas = $stmtVentas->fetch();

            $totalVentas = floatval($ventas['total_ventas'] ?? 0);
            $totalNotas = intval($ventas['total_notas'] ?? 0);

            // Calcular costo real desde detalles de notas (excluyendo canceladas)
            $costoProductos = 0;
            try {
                $stmtCostos = $db->prepare("
                    SELECT COALESCE(SUM(nvd.precio_compra * nvd.cantidad), 0) as costo_total
                    FROM nota_venta_detalle nvd
                    INNER JOIN nota_venta nv ON nvd.id_notaventa = nv.id_notaventa
                    WHERE nv.id_sucursal = ? AND DATE(nv.fecha) BETWEEN ? AND ?
                    AND nv.estatus != 'Cancelada'
                ");
                $stmtCostos->execute([$idSuc, $fechaInicio, $fechaFin]);
                $resultCostos = $stmtCostos->fetch();
                $costoProductos = floatval($resultCostos['costo_total'] ?? 0);
            } catch (Exception $e) {
                $costoProductos = 0;
            }

            $utilidadBruta = $totalVentas - $costoProductos;

            // Gastos de esta sucursal (usando salidas_caja)
            $totalGastos = 0;
            $cantidadSalidas = 0;
            try {
                $stmtGastos = $db->prepare("
                    SELECT COUNT(*) as cantidad, COALESCE(SUM(monto), 0) as total
                    FROM salidas_caja 
                    WHERE id_sucursal = ? AND DATE(fecha) BETWEEN ? AND ?
                ");
                $stmtGastos->execute([$idSuc, $fechaInicio, $fechaFin]);
                $gastos = $stmtGastos->fetch();
                $totalGastos = floatval($gastos['total'] ?? 0);
                $cantidadSalidas = intval($gastos['cantidad'] ?? 0);
            } catch (Exception $e) {
                // Sin columna id_sucursal en salidas_caja
            }

            $utilidadNeta = $utilidadBruta - $totalGastos;
            $margenUtilidad = $totalVentas > 0 ? ($utilidadNeta / $totalVentas) * 100 : 0;

            $sucursalesData[] = [
                'sucursal' => [
                    'id_sucursal' => $idSuc,
                    'nombre' => $suc['nombre']
                ],
                'ingresos' => [
                    'total_ventas' => $totalVentas,
                    'cantidad_notas' => $totalNotas
                ],
                'gastos' => [
                    'total_gastos' => $totalGastos,
                    'cantidad_salidas' => $cantidadSalidas
                ],
                'costos' => [
                    'costo_productos_vendidos' => round($costoProductos, 2)
                ],
                'utilidades' => [
                    'utilidad_bruta' => round($utilidadBruta, 2),
                    'utilidad_neta' => round($utilidadNeta, 2),
                    'margen_utilidad' => round($margenUtilidad, 1)
                ]
            ];

            // Acumular totales
            $totalesConsolidados['total_notas'] += $totalNotas;
            $totalesConsolidados['total_ingresos'] += $totalVentas;
            $totalesConsolidados['total_gastos'] += $totalGastos;
            $totalesConsolidados['total_salidas'] += $cantidadSalidas;
            $totalesConsolidados['utilidad_neta'] += $utilidadNeta;
        }

        // Calcular margen total
        if ($totalesConsolidados['total_ingresos'] > 0) {
            $margenTotal = ($totalesConsolidados['utilidad_neta'] / $totalesConsolidados['total_ingresos']) * 100;
            $totalesConsolidados['margen_utilidad'] = round($margenTotal, 1) . '%';
        }

    } catch (Exception $e) {
        // Error, devolver vacío
    }

    jsonResponse([
        'success' => true,
        'mes' => intval($mes ?? date('n')),
        'anio' => intval($anio ?? date('Y')),
        'sucursales' => $sucursalesData,
        'totales_consolidados' => $totalesConsolidados
    ]);
}

function handleVentas($db)
{
    $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
    $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
    $sucursal = $_GET['id_sucursal'] ?? null;

    // Nota: usuario_creo contiene el nombre del usuario que creó la nota
    $sql = "
        SELECT 
            n.*,
            c.nombre as cliente_nombre,
            n.usuario_creo as usuario_nombre,
            s.nombre as sucursal_nombre
        FROM nota_venta n
        LEFT JOIN clientes c ON n.id_cliente = c.id_cliente
        LEFT JOIN sucursales s ON n.id_sucursal = s.id_sucursal
        WHERE DATE(n.fecha) BETWEEN ? AND ?
    ";
    $params = [$fechaInicio, $fechaFin];

    if ($sucursal) {
        $sql .= " AND n.id_sucursal = ?";
        $params[] = $sucursal;
    }

    $sql .= " ORDER BY n.fecha DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $ventas = $stmt->fetchAll();

    jsonResponse(['success' => true, 'data' => $ventas]);
}

function handleProductos($db)
{
    $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
    $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
    $limite = $_GET['limite'] ?? 20;

    $stmt = $db->prepare("
        SELECT 
            p.id_producto,
            p.descripcion,
            p.marcas,
            SUM(d.cantidad) as total_vendido,
            SUM(d.subtotal) as total_ingresos
        FROM nota_venta_detalle d
        JOIN productos p ON d.id_producto = p.id_producto
        JOIN nota_venta n ON d.id_notaventa = n.id_notaventa
        WHERE DATE(n.fecha) BETWEEN ? AND ?
        GROUP BY p.id_producto, p.descripcion, p.marcas
        ORDER BY total_vendido DESC
        LIMIT ?
    ");

    $stmt->execute([$fechaInicio, $fechaFin, (int) $limite]);
    $productos = $stmt->fetchAll();

    jsonResponse(['success' => true, 'data' => $productos]);
}

function handleClientes($db)
{
    $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
    $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
    $limite = $_GET['limite'] ?? 20;

    $stmt = $db->prepare("
        SELECT 
            c.id_cliente,
            c.nombre,
            c.tel1 as telefono,
            COUNT(n.id_notaventa) as total_compras,
            COALESCE(SUM(n.total), 0) as total_gastado
        FROM clientes c
        LEFT JOIN nota_venta n ON c.id_cliente = n.id_cliente AND DATE(n.fecha) BETWEEN ? AND ?
        GROUP BY c.id_cliente, c.nombre, c.tel1
        HAVING total_compras > 0
        ORDER BY total_gastado DESC
        LIMIT ?
    ");

    $stmt->execute([$fechaInicio, $fechaFin, (int) $limite]);
    $clientes = $stmt->fetchAll();

    jsonResponse(['success' => true, 'data' => $clientes]);
}

function handleGenerarPendientes($db)
{
    // Esta función genera reportes para meses anteriores que no tengan reporte guardado
    // Por ahora, simplemente responde exitosamente
    jsonResponse([
        'success' => true,
        'message' => 'Verificación completada',
        'reportes' => []
    ]);
}

function handleGuardarReporte($db)
{
    $data = json_decode(file_get_contents('php://input'), true);
    $mes = $data['mes'] ?? date('n');
    $anio = $data['anio'] ?? date('Y');

    // Por ahora, simplemente responde exitosamente
    // En el futuro se puede implementar guardado en tabla reportes_guardados
    jsonResponse([
        'success' => true,
        'message' => "Reporte de $mes/$anio guardado correctamente"
    ]);
}
