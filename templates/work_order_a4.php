<?php
// ============================================================
// Template: Work Order A4 — Service intake + Quote
// Variables injected from api/print.php:
//   $order     → service_order row (with customer, technician, branch)
//   $partRows  → service_order_parts rows
//   $laborRows → service_order_labor rows (quote only)
//   $settings  → company settings map
//   $docType   → 'service' | 'quote'
//   $docTitle  → display title string
//   $qrContent → URL-encoded QR payload
// ============================================================
$currency = $settings['currency'] ?? 'MXN';
$company = $settings['company_name'] ?? 'NeoCode Solutions';
$phone = $settings['phone'] ?? '';
$email = $settings['email'] ?? '';
$address = $settings['address'] ?? '';
$orderDate = date('d/m/Y H:i', strtotime($order['created_at']));
$printDate = date('d/m/Y H:i');
$isQuote = ($docType === 'quote');
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>
        <?= htmlspecialchars($docTitle) ?> —
        <?= htmlspecialchars($order['order_number']) ?>
    </title>
    <style>
        /* ── Reset ───────────────────────────────────── */
        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        /* ── Screen preview ──────────────────────────── */
        body {
            font-family: 'Helvetica Neue', Arial, sans-serif;
            font-size: 13px;
            background: #d1d5db;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 32px 16px;
            gap: 20px;
            color: #1f2937;
        }

        .actions {
            display: flex;
            gap: 12px;
            align-self: flex-start;
        }

        .btn {
            padding: 10px 22px;
            border: none;
            border-radius: 6px;
            font-size: 14px;
            cursor: pointer;
            font-family: inherit;
        }

        .btn-print {
            background: #1e3a5f;
            color: #fff;
        }

        .btn-print:hover {
            background: #162b47;
        }

        .btn-close {
            background: #6b7280;
            color: #fff;
        }

        .btn-close:hover {
            background: #4b5563;
        }

        /* ── A4 Paper ────────────────────────────────── */
        .page {
            width: 210mm;
            min-height: 297mm;
            background: #fff;
            padding: 18mm 18mm 14mm;
            box-shadow: 0 6px 32px rgba(0, 0, 0, .18);
            display: flex;
            flex-direction: column;
            gap: 0;
            position: relative;
        }

        /* ── Header ──────────────────────────────────── */
        .doc-header {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            border-bottom: 2.5px solid #1e3a5f;
            padding-bottom: 12px;
            margin-bottom: 14px;
        }

        .company h1 {
            font-size: 22px;
            color: #1e3a5f;
            font-weight: 800;
            letter-spacing: -0.5px;
        }

        .company p {
            font-size: 11px;
            color: #555;
            margin-top: 2px;
        }

        .doc-meta {
            text-align: right;
        }

        .doc-type {
            font-size: 20px;
            font-weight: 800;
            color: #1e3a5f;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .doc-meta .folio {
            font-size: 14px;
            font-weight: 700;
            margin-top: 4px;
        }

        .doc-meta .date {
            font-size: 11px;
            color: #555;
        }

        /* ── Sections ────────────────────────────────── */
        section {
            margin-bottom: 14px;
        }

        h2 {
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: .8px;
            color: #fff;
            background: #1e3a5f;
            padding: 4px 10px;
            border-radius: 3px;
            margin-bottom: 8px;
        }

        /* ── Info grid ───────────────────────────────── */
        .info-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 4px 24px;
        }

        .info-grid.cols3 {
            grid-template-columns: repeat(3, 1fr);
        }

        .field {
            display: flex;
            flex-direction: column;
            margin-bottom: 4px;
        }

        .field .lbl {
            font-size: 9.5px;
            color: #888;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .field .val {
            font-size: 12.5px;
            font-weight: 600;
            color: #111;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 2px;
            min-height: 18px;
        }

        .field .val.big {
            font-size: 14px;
        }

        /* ── Table ───────────────────────────────────── */
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.5px;
        }

        thead th {
            background: #f1f5f9;
            padding: 5px 8px;
            text-align: left;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #374151;
            border: 1px solid #d1d5db;
        }

        thead th.right {
            text-align: right;
        }

        tbody td {
            padding: 5px 8px;
            border: 1px solid #e5e7eb;
            vertical-align: top;
        }

        tbody td.right {
            text-align: right;
        }

        tbody tr:nth-child(even) td {
            background: #f9fafb;
        }

        tfoot td {
            padding: 5px 8px;
            font-weight: 700;
            border: 1px solid #d1d5db;
        }

        tfoot td.right {
            text-align: right;
        }

        .total-row td {
            background: #1e3a5f;
            color: #fff;
            font-size: 13.5px;
        }

        /* ── Issue / solution box ────────────────────── */
        .text-box {
            border: 1px solid #d1d5db;
            border-radius: 3px;
            padding: 8px 10px;
            min-height: 48px;
            font-size: 12px;
            background: #fafafa;
            white-space: pre-wrap;
            line-height: 1.5;
        }

        /* ── T&C ─────────────────────────────────────── */
        .tc {
            font-size: 9px;
            color: #555;
            line-height: 1.5;
            border: 1px solid #d1d5db;
            border-radius: 3px;
            padding: 8px 10px;
            background: #f9fafb;
            margin-top: 8px;
        }

        .tc strong {
            color: #111;
        }

        /* ── Signatures ──────────────────────────────── */
        .signatures {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            margin-top: 20px;
        }

        .sig-block {
            text-align: center;
        }

        .sig-line {
            border-bottom: 1.5px solid #111;
            margin-top: 40px;
            margin-bottom: 4px;
        }

        .sig-label {
            font-size: 10.5px;
            color: #555;
        }

        /* ── QR + Footer ─────────────────────────────── */
        .doc-footer {
            margin-top: auto;
            padding-top: 12px;
            border-top: 1.5px solid #e5e7eb;
            display: grid;
            grid-template-columns: auto 1fr;
            gap: 12px;
            align-items: end;
            font-size: 10px;
            color: #777;
        }

        .qr-wrap canvas {
            display: block;
        }

        .footer-text p {
            margin-bottom: 2px;
        }

        .footer-text strong {
            color: #111;
        }

        /* ── Status badge ────────────────────────────── */
        .badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .badge-quoted {
            background: #fef9c3;
            color: #854d0e;
        }

        .badge-service {
            background: #dcfce7;
            color: #166534;
        }

        .badge-delivered {
            background: #ede9fe;
            color: #5b21b6;
        }

        /* ── @media print ───────────────────────────── */
        @media print {
            body {
                background: none;
                padding: 0;
            }

            .actions {
                display: none !important;
            }

            .page {
                width: 210mm;
                min-height: 297mm;
                box-shadow: none;
                padding: 14mm 16mm 10mm;
            }

            @page {
                size: A4 portrait;
                margin: 0;
            }
        }
    </style>
</head>

<body>

    <div class="actions">
        <button class="btn btn-print" onclick="window.print()">🖨️ Imprimir</button>
        <button class="btn btn-close" onclick="window.close()">✕ Cerrar</button>
    </div>

    <div class="page">

        <!-- ── HEADER ───────────────────────────────── -->
        <div class="doc-header">
            <div class="company">
                <h1>
                    <?= htmlspecialchars($company) ?>
                </h1>
                <?php if ($address): ?>
                    <p>
                        <?= htmlspecialchars($address) ?>
                    </p>
                <?php endif ?>
                <?php if ($phone): ?>
                    <p>Tel:
                        <?= htmlspecialchars($phone) ?>
                    </p>
                <?php endif ?>
                <?php if ($email): ?>
                    <p>
                        <?= htmlspecialchars($email) ?>
                    </p>
                <?php endif ?>
            </div>
            <div class="doc-meta">
                <div class="doc-type">
                    <?= htmlspecialchars($docTitle) ?>
                </div>
                <div class="folio">
                    <?= htmlspecialchars($order['order_number']) ?>
                </div>
                <div class="date">
                    <?= $orderDate ?>
                </div>
                <div style="margin-top:6px">
                    <?php
                    $badgeClass = match ($order['status']) {
                        'quoted', 'awaiting_approval' => 'badge-quoted',
                        'delivered' => 'badge-delivered',
                        default => 'badge-service',
                    };
                    $statusLabels = [
                        'received' => 'Recibido',
                        'diagnosing' => 'Diagnosticando',
                        'quoted' => 'Presupuestado',
                        'awaiting_approval' => 'Esperando Aprobación',
                        'in_repair' => 'En Reparación',
                        'repaired' => 'Reparado',
                        'delivered' => 'Entregado',
                        'cancelled' => 'Cancelado',
                    ];
                    ?>
                    <span class="badge <?= $badgeClass ?>">
                        <?= $statusLabels[$order['status']] ?? $order['status'] ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- ── CLIENT DATA ──────────────────────────── -->
        <section>
            <h2>Datos del Cliente</h2>
            <div class="info-grid">
                <div class="field"><span class="lbl">Nombre</span><span class="val big">
                        <?= htmlspecialchars($order['customer'] ?: '—') ?>
                    </span></div>
                <div class="field"><span class="lbl">Teléfono</span><span class="val">
                        <?= htmlspecialchars($order['customer_phone'] ?: '—') ?>
                    </span></div>
                <div class="field"><span class="lbl">Email</span><span class="val">
                        <?= htmlspecialchars($order['customer_email'] ?: '—') ?>
                    </span></div>
                <div class="field"><span class="lbl">Sucursal</span><span class="val">
                        <?= htmlspecialchars($order['branch_name']) ?>
                    </span></div>
            </div>
        </section>

        <?php if (!$isQuote): ?>
            <!-- ── EQUIPMENT ────────────────────────────── -->
            <?php foreach ($partRows as $idx => $part): ?>
                <section>
                    <h2>Equipo
                        <?= count($partRows) > 1 ? ' ' . ($idx + 1) : '' ?>
                    </h2>
                    <div class="info-grid cols3">
                        <div class="field"><span class="lbl">Tipo</span><span class="val">
                                <?= htmlspecialchars($part['device_type'] ?: '—') ?>
                            </span></div>
                        <div class="field"><span class="lbl">Marca</span><span class="val">
                                <?= htmlspecialchars($part['device_brand'] ?: '—') ?>
                            </span></div>
                        <div class="field"><span class="lbl">Modelo</span><span class="val">
                                <?= htmlspecialchars($part['device_model'] ?: '—') ?>
                            </span></div>
                        <div class="field"><span class="lbl">N/S</span><span class="val">
                                <?= htmlspecialchars($part['device_serial'] ?: '—') ?>
                            </span></div>
                        <div class="field"><span class="lbl">Color</span><span class="val">
                                <?= htmlspecialchars($part['device_color'] ?: '—') ?>
                            </span></div>
                        <div class="field"><span class="lbl">Estado físico</span><span class="val">
                                <?= htmlspecialchars($part['device_condition'] ?: '—') ?>
                            </span></div>
                    </div>
                    <?php if (!empty($part['accessories'])): ?>
                        <div class="field" style="margin-top:6px"><span class="lbl">Accesorios incluidos</span><span class="val">
                                <?= htmlspecialchars($part['accessories']) ?>
                            </span></div>
                    <?php endif ?>
                    <div class="field" style="margin-top:8px">
                        <span class="lbl">Falla reportada por el cliente</span>
                        <div class="text-box">
                            <?= htmlspecialchars($part['reported_issue']) ?>
                        </div>
                    </div>
                </section>
            <?php endforeach ?>

            <!-- ── TECH & ASSIGNMENT ─────────────────────── -->
            <section>
                <h2>Asignación</h2>
                <div class="info-grid">
                    <div class="field"><span class="lbl">Técnico asignado</span><span class="val">
                            <?= htmlspecialchars($order['technician'] ?: '—') ?>
                        </span></div>
                    <div class="field"><span class="lbl">Recibió</span><span class="val">
                            <?= htmlspecialchars($order['received_by'] ?: '—') ?>
                        </span></div>
                </div>
            </section>

        <?php else: /* QUOTE */ ?>
            <!-- ── QUOTE ITEMS TABLE ─────────────────────── -->
            <section>
                <h2>Detalle del Presupuesto</h2>
                <table>
                    <thead>
                        <tr>
                            <th style="width:50%">Descripción</th>
                            <th class="right">Cant.</th>
                            <th class="right">Precio Unit.</th>
                            <th class="right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($partRows as $p): ?>
                            <tr>
                                <td>
                                    <?= htmlspecialchars($p['description']) ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $p['quantity'], 2) ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $p['unit_price'], 2) ?>
                                    <?= $currency ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $p['line_total'], 2) ?>
                                    <?= $currency ?>
                                </td>
                            </tr>
                        <?php endforeach ?>
                        <?php foreach (($laborRows ?? []) as $l): ?>
                            <tr>
                                <td>
                                    <?= htmlspecialchars($l['description']) ?>
                                    <?= $l['hours'] ? " ({$l['hours']} h)" : '' ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $l['quantity'], 2) ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $l['unit_price'], 2) ?>
                                    <?= $currency ?>
                                </td>
                                <td class="right">
                                    <?= number_format((float) $l['line_total'], 2) ?>
                                    <?= $currency ?>
                                </td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                    <tfoot>
                        <tr class="total-row">
                            <td colspan="3">TOTAL PRESUPUESTADO</td>
                            <td class="right">
                                <?= number_format((float) $order['total'], 2) ?>
                                <?= $currency ?>
                            </td>
                        </tr>
                    </tfoot>
                </table>
                <p style="font-size:10px;color:#888;margin-top:6px">Presupuesto válido por 15 días calendario desde la fecha
                    de emisión.</p>
            </section>
        <?php endif ?>

        <!-- ── NOTES ─────────────────────────────────── -->
        <?php if (!empty($order['notes'])): ?>
            <section>
                <h2>Observaciones</h2>
                <div class="text-box">
                    <?= htmlspecialchars($order['notes']) ?>
                </div>
            </section>
        <?php endif ?>

        <!-- ── T&C (service only) ────────────────────── -->
        <?php if (!$isQuote): ?>
            <section>
                <h2>Términos y Condiciones</h2>
                <div class="tc">
                    <strong>1. DIAGNÓSTICO.</strong> El diagnóstico es gratuito solo si el servicio es autorizado. En caso
                    contrario, se cobrará según tarifas vigentes.<br>
                    <strong>2. GARANTÍA.</strong> Los servicios de reparación cuentan con garantía de 30 días en mano de
                    obra. Las refacciones tienen garantía de fábrica.<br>
                    <strong>3. TIEMPO DE ENTREGA.</strong> Los plazos son estimados. El cliente será notificado ante
                    cualquier variación.
                    <?= htmlspecialchars($company) ?> no se responsabiliza por retrasos causados por disponibilidad de
                    piezas.<br>
                    <strong>4. RESGUARDO.</strong> El equipo se resguarda hasta 30 días naturales posteriores a la
                    notificación de servicio completado. Pasado este plazo,
                    <?= htmlspecialchars($company) ?> podrá cobrar almacenaje.<br>
                    <strong>5. DATOS.</strong>
                    <?= htmlspecialchars($company) ?> no se responsabiliza por pérdida de datos. Se recomienda realizar
                    respaldo previo al ingreso.<br>
                    <strong>6. DAÑOS PREVIOS.</strong> El estado físico declarado en este documento es el acordado al
                    momento de la recepción. Daños no declarados no son responsabilidad del taller.<br>
                    Al dejar su equipo, el cliente acepta los presentes términos y condiciones.
                </div>
            </section>
        <?php endif ?>

        <!-- ── SIGNATURES ────────────────────────────── -->
        <div class="signatures">
            <div class="sig-block">
                <div class="sig-line"></div>
                <div class="sig-label">Firma del Cliente</div>
                <div class="sig-label" style="margin-top:4px">
                    <?= htmlspecialchars($order['customer'] ?: '') ?>
                </div>
            </div>
            <div class="sig-block">
                <div class="sig-line"></div>
                <div class="sig-label">Autorizado por
                    <?= htmlspecialchars($company) ?>
                </div>
                <div class="sig-label" style="margin-top:4px">
                    <?= htmlspecialchars($order['received_by'] ?: '') ?>
                </div>
            </div>
        </div>

        <!-- ── FOOTER + QR ───────────────────────────── -->
        <div class="doc-footer">
            <div class="qr-wrap">
                <div id="qrcode"></div>
                <div style="font-size:9px;color:#aaa;margin-top:3px;text-align:center">Consultar estado</div>
            </div>
            <div class="footer-text">
                <p><strong>
                        <?= htmlspecialchars($company) ?>
                    </strong></p>
                <?php if ($phone): ?>
                    <p>Tel:
                        <?= htmlspecialchars($phone) ?>
                    </p>
                <?php endif ?>
                <?php if ($email): ?>
                    <p>
                        <?= htmlspecialchars($email) ?>
                    </p>
                <?php endif ?>
                <p style="margin-top:4px;color:#aaa">Documento generado el
                    <?= $printDate ?>
                </p>
            </div>
        </div>

    </div><!-- /page -->

    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrious/4.0.2/qrious.min.js"
        integrity="sha512-FX5ZMtOBXW7zj1dlFnJ3kXF7EvJCCJnp5D1nBdV5oHOVBnhkHBZJXfklH9/KCCTu6KZa7kCmP2P3cMFX5Q=="
        crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <script>
        (function () {
            var qr = new QRious({
                element: document.createElement('canvas'),
                value: decodeURIComponent('<?= $qrContent ?>'),
                size: 80,
                level: 'M',
                background: 'white',
                foreground: '#1e3a5f',
            });
            document.getElementById('qrcode').appendChild(qr.element);
        })();
        window.addEventListener('load', function () {
            setTimeout(function () { window.print(); }, 700);
        });
    </script>
</body>

</html>