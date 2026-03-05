<?php
// ==========================================
// NEOCODE SOLUTIONS - API Caja / Pagos
// ==========================================
require_once 'config.php';
require_once 'middleware.php';

$method = getMethod();
$action = getParam('action');
$id = getParam('id');

try {
    $db = getConnection();

    // Verificar autenticación (GET permitido sin auth para consultas)
    if ($method !== 'GET') {
        $sesion = requireAuth($db);
        checkRateLimit($db, 60, 'caja');
    } else {
        $sesion = null; // Para GET, sesion puede ser null
    }

    // ========== FUNCIONES ESPECIALES CEO - SOLO Administradores ==========

    // ELIMINAR NOTA COMPLETAMENTE (Solo CEO)
    if ($action === 'eliminar-nota' && $id && $method === 'DELETE') {
        // Verificar que sea CEO/Admin
        requireCEO($sesion);

        // Log de auditoría
        logAuditoria($db, 'ELIMINAR_NOTA', "Nota ID: $id eliminada permanentemente", $sesion['id_usuario']);

        // Eliminar abonos asociados primero
        $db->prepare("DELETE FROM abonos WHERE id_notaventa = ?")->execute([$id]);

        // Eliminar la nota
        $db->prepare("DELETE FROM nota_venta WHERE id_notaventa = ?")->execute([$id]);

        jsonResponse(['success' => true, 'message' => 'Nota eliminada permanentemente']);
        exit;
    }

    // REVERTIR PAGO - Cambiar nota pagada a pendiente (Solo CEO)
    if ($action === 'revertir-pago' && $id && $method === 'PUT') {
        // Verificar que sea CEO/Admin
        requireCEO($sesion);

        // Log de auditoría
        logAuditoria($db, 'REVERTIR_PAGO', "Pago de nota ID: $id revertido", $sesion['id_usuario']);

        // Eliminar abonos de esta nota
        $db->prepare("DELETE FROM abonos WHERE id_notaventa = ?")->execute([$id]);

        // Revertir a pendiente
        $db->prepare("UPDATE nota_venta SET estatus = 'Pendiente', tipo_pago = NULL, usuario_pago = NULL, fecha_pago = NULL, total_abonado = 0, saldo_pendiente = total WHERE id_notaventa = ?")->execute([$id]);

        jsonResponse(['success' => true, 'message' => 'Pago revertido. Nota regresada a Pendiente']);
        exit;
    }

    // LIMPIAR NOTAS CANCELADAS (Solo CEO)
    if ($action === 'limpiar-canceladas' && $method === 'DELETE') {
        // Verificar que sea CEO/Admin
        requireCEO($sesion);

        // Contar cuantas hay
        $stmt = $db->query("SELECT COUNT(*) as total FROM nota_venta WHERE estatus = 'Cancelada'");
        $total = $stmt->fetch()['total'];

        // Log de auditoría
        logAuditoria($db, 'LIMPIAR_CANCELADAS', "Eliminadas $total notas canceladas", $sesion['id_usuario']);

        // Eliminar abonos de notas canceladas
        $db->query("DELETE FROM abonos WHERE id_notaventa IN (SELECT id_notaventa FROM nota_venta WHERE estatus = 'Cancelada')");

        // Eliminar notas canceladas
        $db->query("DELETE FROM nota_venta WHERE estatus = 'Cancelada'");

        jsonResponse(['success' => true, 'message' => "Se eliminaron $total notas canceladas"]);
        exit;
    }


    // === RUTAS ESPECIALES ===

    // Notas pendientes
    if ($action === 'pendientes') {
        $stmt = $db->query("
            SELECT nv.*, c.nombre, c.apellido_p 
            FROM nota_venta nv 
            LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
            WHERE nv.estatus IN ('Pendiente', 'Normal', 'Abonado') 
            ORDER BY nv.id_notaventa DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        exit;
    }

    // ========== NOTAS DE SERVICIO EN CAJA ==========

    // Servicios pendientes de pago
    if ($action === 'pendientes-servicio') {
        $stmt = $db->query("
            SELECT ns.id_servicio, ns.fecha_recepcion as fecha, ns.estatus, ns.total,
                   ns.tipo_pago, ns.total_abonado, ns.saldo_pendiente, ns.estatus_pago,
                   ns.usuario_recibe as usuario_creo,
                   c.nombre, c.apellido_p,
                   (SELECT GROUP_CONCAT(tipo_equipo SEPARATOR ', ') FROM servicio_equipos WHERE id_servicio = ns.id_servicio) as equipos_desc
            FROM nota_servicio ns
            LEFT JOIN clientes c ON ns.id_cliente = c.id_cliente
            WHERE ns.estatus IN ('Reparado', 'Entregado') 
              AND (ns.estatus_pago IS NULL OR ns.estatus_pago != 'Pagada')
            ORDER BY ns.id_servicio DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        exit;
    }

    // Servicios pagados
    if ($action === 'pagadas-servicio') {
        $stmt = $db->query("
            SELECT ns.id_servicio, ns.fecha_recepcion as fecha, ns.estatus, ns.total,
                   ns.tipo_pago, ns.usuario_pago, ns.fecha_pago, ns.total_abonado, ns.saldo_pendiente, ns.estatus_pago,
                   ns.usuario_recibe as usuario_creo,
                   c.nombre, c.apellido_p,
                   (SELECT GROUP_CONCAT(tipo_equipo SEPARATOR ', ') FROM servicio_equipos WHERE id_servicio = ns.id_servicio) as equipos_desc
            FROM nota_servicio ns
            LEFT JOIN clientes c ON ns.id_cliente = c.id_cliente
            WHERE ns.estatus_pago = 'Pagada'
            ORDER BY ns.id_servicio DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        exit;
    }

    // Pagar nota de servicio
    if ($action === 'pagar-servicio' && $id && $method === 'PUT') {
        $data = getJsonInput();
        $tipoPago = $data['tipo_pago'] ?? 'Efectivo';
        $usuarioPago = $sesion['nombre'] ?? $sesion['username'] ?? 'Sistema';
        $montoAbono = floatval($data['monto_abono'] ?? 0);
        $esAbono = $data['es_abono'] ?? false;

        if ($esAbono) {
            // Obtener datos actuales
            $stmt = $db->prepare("SELECT total, total_abonado, saldo_pendiente FROM nota_servicio WHERE id_servicio = ?");
            $stmt->execute([$id]);
            $nota = $stmt->fetch();

            $totalNota = floatval($nota['total'] ?? 0);
            $abonadoAnterior = floatval($nota['total_abonado'] ?? 0);
            $nuevoTotalAbonado = $abonadoAnterior + $montoAbono;
            $nuevoSaldoPendiente = $totalNota - $nuevoTotalAbonado;
            $nuevoEstatus = $nuevoSaldoPendiente <= 0 ? 'Pagada' : 'Abonado';

            // Registrar abono
            $db->prepare("INSERT INTO abonos_servicio (id_servicio, monto, metodo_pago, usuario, observaciones) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $montoAbono, $tipoPago, $usuarioPago, "Abono de $" . number_format($montoAbono, 2)]);

            // Actualizar nota
            $db->prepare("UPDATE nota_servicio SET estatus_pago = ?, tipo_pago = ?, total_abonado = ?, saldo_pendiente = ?, usuario_pago = ?, fecha_pago = IF(? = 'Pagada', NOW(), fecha_pago) WHERE id_servicio = ?")
                ->execute([$nuevoEstatus, $tipoPago, $nuevoTotalAbonado, $nuevoSaldoPendiente, $usuarioPago, $nuevoEstatus, $id]);

            jsonResponse([
                'success' => true,
                'message' => $nuevoEstatus === 'Pagada' ? 'Servicio pagado completamente' : 'Abono registrado',
                'data' => [
                    'total_abonado' => $nuevoTotalAbonado,
                    'saldo_pendiente' => $nuevoSaldoPendiente,
                    'estatus' => $nuevoEstatus
                ]
            ]);
        } else {
            // Pago completo
            $stmt = $db->prepare("SELECT total FROM nota_servicio WHERE id_servicio = ?");
            $stmt->execute([$id]);
            $nota = $stmt->fetch();
            $totalNota = floatval($nota['total'] ?? 0);

            // Registrar abono
            $db->prepare("INSERT INTO abonos_servicio (id_servicio, monto, metodo_pago, usuario, observaciones) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $totalNota, $tipoPago, $usuarioPago, 'Pago completo']);

            // Actualizar nota
            $db->prepare("UPDATE nota_servicio SET estatus_pago = 'Pagada', tipo_pago = ?, usuario_pago = ?, fecha_pago = NOW(), total_abonado = ?, saldo_pendiente = 0 WHERE id_servicio = ?")
                ->execute([$tipoPago, $usuarioPago, $totalNota, $id]);

            jsonResponse(['success' => true, 'message' => 'Servicio marcado como pagado']);
        }
        exit;
    }

    // Abonos de servicio
    if ($action === 'abonos-servicio') {
        if ($method === 'GET' && $id) {
            $stmt = $db->prepare("SELECT * FROM abonos_servicio WHERE id_servicio = ? ORDER BY fecha DESC");
            $stmt->execute([$id]);
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        }
        exit;
    }

    // Notas pagadas
    if ($action === 'pagadas') {
        $stmt = $db->query("
            SELECT nv.*, c.nombre, c.apellido_p 
            FROM nota_venta nv 
            LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
            WHERE nv.estatus = 'Pagada' 
            ORDER BY nv.id_notaventa DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        exit;
    }

    // Pagar nota
    if ($action === 'pagar' && $id && $method === 'PUT') {
        $data = getJsonInput();
        $tipoPago = $data['tipo_pago'] ?? 'Efectivo';
        $usuarioPago = $sesion['nombre'] ?? $sesion['username'] ?? 'Sistema';
        $montoAbono = floatval($data['monto_abono'] ?? 0);
        $esAbono = $data['es_abono'] ?? false;

        if ($esAbono) {
            // Obtener datos actuales de la nota
            $stmt = $db->prepare("SELECT total, total_abonado, saldo_pendiente FROM nota_venta WHERE id_notaventa = ?");
            $stmt->execute([$id]);
            $nota = $stmt->fetch();

            $totalNota = floatval($nota['total'] ?? 0);
            $abonadoAnterior = floatval($nota['total_abonado'] ?? 0);
            $nuevoTotalAbonado = $abonadoAnterior + $montoAbono;
            $nuevoSaldoPendiente = $totalNota - $nuevoTotalAbonado;
            $nuevoEstatus = $nuevoSaldoPendiente <= 0 ? 'Pagada' : 'Abonado';

            // Registrar abono
            $db->prepare("INSERT INTO abonos (id_notaventa, monto, metodo_pago, usuario, observaciones) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $montoAbono, $tipoPago, $usuarioPago, "Abono de $" . number_format($montoAbono, 2)]);

            // Actualizar nota
            $db->prepare("UPDATE nota_venta SET estatus = ?, tipo_pago = ?, total_abonado = ?, saldo_pendiente = ?, usuario_pago = ?, fecha_pago = IF(? = 'Pagada', NOW(), fecha_pago) WHERE id_notaventa = ?")
                ->execute([$nuevoEstatus, $tipoPago, $nuevoTotalAbonado, $nuevoSaldoPendiente, $usuarioPago, $nuevoEstatus, $id]);

            jsonResponse([
                'success' => true,
                'message' => $nuevoEstatus === 'Pagada' ? 'Nota pagada completamente' : 'Abono registrado',
                'data' => [
                    'total_abonado' => $nuevoTotalAbonado,
                    'saldo_pendiente' => $nuevoSaldoPendiente,
                    'estatus' => $nuevoEstatus
                ]
            ]);
        } else {
            // Pago completo
            $stmt = $db->prepare("SELECT total FROM nota_venta WHERE id_notaventa = ?");
            $stmt->execute([$id]);
            $nota = $stmt->fetch();
            $totalNota = floatval($nota['total'] ?? 0);

            // Registrar abono
            $db->prepare("INSERT INTO abonos (id_notaventa, monto, metodo_pago, usuario, observaciones) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $totalNota, $tipoPago, $usuarioPago, 'Pago completo']);

            // Actualizar nota
            $db->prepare("UPDATE nota_venta SET estatus = 'Pagada', tipo_pago = ?, usuario_pago = ?, fecha_pago = NOW(), total_abonado = ?, saldo_pendiente = 0 WHERE id_notaventa = ?")
                ->execute([$tipoPago, $usuarioPago, $totalNota, $id]);

            jsonResponse(['success' => true, 'message' => 'Nota marcada como pagada']);
        }
        exit;
    }

    // Cancelar nota - SOLO CEO
    if ($action === 'cancelar' && $id && $method === 'PUT') {
        // Verificar autenticación si no se hizo antes
        if (!$sesion) {
            $sesion = requireAuth($db);
        }

        // SEGURIDAD: Verificar que sea CEO usando la sesión REAL del servidor
        if (!isCEO($sesion)) {
            jsonResponse([
                'success' => false,
                'message' => '⛔ Acción restringida. Solo el CEO puede cancelar notas.',
                'requiere_autorizacion' => true
            ], 403);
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

            // Cambiar estatus a cancelada
            $db->prepare("UPDATE nota_venta SET estatus = 'Cancelada' WHERE id_notaventa = ?")->execute([$id]);

            $db->commit();
            jsonResponse(['success' => true, 'message' => 'Nota cancelada y stock restaurado']);

        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
        exit;
    }


    // ========== AJUSTE MANUAL DE CAJA - SOLO CEO ==========
    if ($action === 'ajuste-manual' && $method === 'POST') {
        // Verificar autenticación si no se hizo antes
        if (!$sesion) {
            $sesion = requireAuth($db);
        }

        // SEGURIDAD: Verificar que sea CEO usando la sesión REAL del servidor
        if (!isCEO($sesion)) {
            jsonResponse(['success' => false, 'message' => 'Acceso denegado. Solo el CEO puede realizar ajustes.'], 403);
        }

        $data = getJsonInput();
        $nuevoEfectivo = isset($data['nuevo_efectivo']) ? $data['nuevo_efectivo'] : null;
        $nuevoTransferencias = isset($data['nuevo_transferencias']) ? $data['nuevo_transferencias'] : null;
        $motivo = $data['motivo'] ?? '';
        $stmt = $db->prepare("INSERT INTO ajustes_caja (ajuste_efectivo, ajuste_transferencias, motivo, usuario) VALUES (?, ?, ?, ?)");
        $stmt->execute([$nuevoEfectivo, $nuevoTransferencias, $motivo, $sesion['username']]);
        jsonResponse(['success' => true, 'message' => 'Ajuste realizado', 'data' => ['efectivo' => $nuevoEfectivo, 'transferencias' => $nuevoTransferencias]]);
        exit;
    }

    if ($action === 'reiniciar-ajustes' && $method === 'POST') {
        // Verificar autenticación si no se hizo antes
        if (!$sesion) {
            $sesion = requireAuth($db);
        }

        // SEGURIDAD: Verificar que sea CEO usando la sesión REAL del servidor
        if (!isCEO($sesion)) {
            jsonResponse(['success' => false, 'message' => 'Acceso denegado'], 403);
        }

        $db->exec("DELETE FROM ajustes_caja");
        jsonResponse(['success' => true, 'message' => 'Ajustes reiniciados']);
        exit;
    }

    if ($action === 'obtener-ajuste') {
        try {
            $stmt = $db->query("SELECT * FROM ajustes_caja ORDER BY id DESC LIMIT 1");
            $ajuste = $stmt->fetch();
        } catch (Exception $e) {
            $ajuste = null;
        }
        jsonResponse(['success' => true, 'data' => $ajuste ?: null]);
        exit;
    }

    // Resumen de pagos por método (Efectivo vs Transferencias)
    if ($action === 'resumen-pagos') {

        // 1. INGRESOS EFECTIVO
        // Sumar abonos de VENTAS en Efectivo (SOLO PAGADAS)
        $stmt = $db->query("
            SELECT COALESCE(SUM(a.monto), 0) as total 
            FROM abonos a
            JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
            WHERE LOWER(a.metodo_pago) = 'efectivo' AND nv.estatus = 'Pagada'
        ");
        $abonosVentasEfectivo = floatval($stmt->fetch()['total']);

        // Sumar abonos de SERVICIOS en Efectivo (SOLO PAGADAS)
        $stmt = $db->query("
            SELECT COALESCE(SUM(a.monto), 0) as total 
            FROM abonos_servicio a
            JOIN nota_servicio ns ON a.id_servicio = ns.id_servicio
            WHERE LOWER(a.metodo_pago) = 'efectivo' AND ns.estatus_pago = 'Pagada'
        ");
        $abonosServiciosEfectivo = floatval($stmt->fetch()['total']);

        // TOTAL EFECTIVO = Abonos Ventas + Abonos Servicios
        $ingresosEfectivo = $abonosVentasEfectivo + $abonosServiciosEfectivo;


        // 2. INGRESOS TRANSFERENCIAS / TARJETAS
        // Sumar abonos de VENTAS en Transferencia (SOLO PAGADAS)
        $stmt = $db->query("
            SELECT COALESCE(SUM(a.monto), 0) as total 
            FROM abonos a
            JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa
            WHERE LOWER(a.metodo_pago) IN ('transferencia', 'tarjeta', 'tarjeta de crédito', 'tarjeta de débito') 
            AND nv.estatus = 'Pagada'
        ");
        $abonosVentasTransf = floatval($stmt->fetch()['total']);

        // Sumar abonos de SERVICIOS en Transferencia (SOLO PAGADAS)
        $stmt = $db->query("
            SELECT COALESCE(SUM(a.monto), 0) as total 
            FROM abonos_servicio a
            JOIN nota_servicio ns ON a.id_servicio = ns.id_servicio
            WHERE LOWER(a.metodo_pago) IN ('transferencia', 'tarjeta', 'tarjeta de crédito', 'tarjeta de débito')
            AND ns.estatus_pago = 'Pagada'
        ");
        $abonosServiciosTransf = floatval($stmt->fetch()['total']);

        $ingresosTransferencias = $abonosVentasTransf + $abonosServiciosTransf;

        // 3. SALIDAS
        // Salidas en Efectivo
        $stmt = $db->query("
            SELECT COALESCE(SUM(monto), 0) as total
            FROM salidas_caja 
            WHERE LOWER(metodo_pago) = 'efectivo' 
               OR metodo_pago IS NULL 
               OR metodo_pago = ''
        ");
        $salidasEfectivo = floatval($stmt->fetch()['total']);

        // Salidas en Transferencias
        $stmt = $db->query("
            SELECT COALESCE(SUM(monto), 0) as total
            FROM salidas_caja 
            WHERE LOWER(metodo_pago) IN ('transferencia', 'tarjeta', 'tarjeta de crédito', 'tarjeta de débito')
        ");
        $salidasTransferencias = floatval($stmt->fetch()['total']);

        jsonResponse([
            'success' => true,
            'ingresos_efectivo' => $ingresosEfectivo,
            'salidas_efectivo' => $salidasEfectivo,
            'ingresos_transferencias' => $ingresosTransferencias,
            'salidas_transferencias' => $salidasTransferencias
        ]);
        exit;
    }

    // Abonos
    if ($action === 'abonos') {
        if ($method === 'GET') {
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM abonos WHERE id_notaventa = ? ORDER BY fecha DESC");
                $stmt->execute([$id]);
            } else {
                $stmt = $db->query("SELECT a.*, nv.total as nota_total FROM abonos a LEFT JOIN nota_venta nv ON a.id_notaventa = nv.id_notaventa ORDER BY a.fecha DESC LIMIT 100");
            }
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        }
        exit;
    }

    // Cortes de caja
    if ($action === 'cortes') {
        if ($method === 'GET') {
            $stmt = $db->query("SELECT * FROM cortes_caja ORDER BY fecha_fin DESC LIMIT 50");
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $data = getJsonInput();
            $stmt = $db->prepare("INSERT INTO cortes_caja (fecha_inicio, fecha_fin, total_ventas, total_efectivo, total_transferencias, total_salidas, fondo_caja, total_final, usuario, observaciones) VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $data['fecha_inicio'] ?? date('Y-m-d 00:00:00'),
                $data['total_ventas'] ?? 0,
                $data['total_efectivo'] ?? 0,
                $data['total_transferencias'] ?? 0,
                $data['total_salidas'] ?? 0,
                $data['fondo_caja'] ?? 0,
                $data['total_final'] ?? 0,
                $data['usuario'] ?? 'Sistema',
                $data['observaciones'] ?? ''
            ]);
            jsonResponse(['success' => true, 'message' => 'Corte registrado', 'id' => $db->lastInsertId()]);
        }
        exit;
    }

    // Notas canceladas
    if ($action === 'canceladas') {
        $stmt = $db->query("
            SELECT nv.*, c.nombre, c.apellido_p 
            FROM nota_venta nv 
            LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
            WHERE nv.estatus = 'Cancelada' 
            ORDER BY nv.id_notaventa DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
        exit;
    }

    // === CRUD DE PAGOS (si no es acción especial) ===
    switch ($method) {
        case 'GET':
            $stmt = $db->query("
                SELECT nv.*, c.nombre, c.apellido_p 
                FROM nota_venta nv 
                LEFT JOIN clientes c ON nv.id_cliente = c.id_cliente 
                ORDER BY nv.id_notaventa DESC
                LIMIT 100
            ");
            jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Método no permitido'], 405);
    }

} catch (Exception $e) {
    jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
}
