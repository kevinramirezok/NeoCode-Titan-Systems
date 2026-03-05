<?php
// ============================================================
// Template: Ticket 80mm — Thermal Printer
// Variables injected from api/print.php:
//   $sale      → sale row
//   $lineItems → sale line items
//   $payRows   → payment rows
//   $settings  → key_name → value map
//   $qrContent → URL-encoded QR payload
// ============================================================
$currency = $settings['currency'] ?? 'MXN';
$company = $settings['company_name'] ?? 'NeoCode Solutions';
$phone = $settings['phone'] ?? '';
$email = $settings['email'] ?? '';
$address = $settings['address'] ?? '';
$taxRate = (float) ($settings['tax_rate'] ?? 0);
$saleDate = date('d/m/Y H:i', strtotime($sale['created_at']));
$printDate = date('d/m/Y H:i');
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket #
        <?= htmlspecialchars((string) $sale['id']) ?> —
        <?= htmlspecialchars($company) ?>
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
            font-family: 'Courier New', Courier, monospace;
            font-size: 12px;
            background: #e5e5e5;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 24px;
            gap: 16px;
        }

        .actions {
            display: flex;
            gap: 12px;
        }

        .btn {
            padding: 10px 20px;
            background: #1e3a5f;
            color: #fff;
            border: none;
            border-radius: 6px;
            font-size: 14px;
            cursor: pointer;
            font-family: inherit;
        }

        .btn:hover {
            background: #162b47;
        }

        .btn-close {
            background: #6b7280;
        }

        .btn-close:hover {
            background: #4b5563;
        }

        /* ── Ticket paper ────────────────────────────── */
        .ticket {
            width: 80mm;
            background: #fff;
            padding: 6mm 5mm;
            box-shadow: 0 4px 24px rgba(0, 0, 0, .18);
            border-radius: 4px;
            color: #111;
            line-height: 1.45;
        }

        .ticket h1 {
            font-size: 15px;
            text-align: center;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 2px;
        }

        .ticket .subtitle {
            text-align: center;
            font-size: 10px;
            color: #555;
            margin-bottom: 8px;
        }

        .divider {
            border: none;
            border-top: 1px dashed #aaa;
            margin: 5px 0;
        }

        .divider-s {
            border: none;
            border-top: 1px solid #000;
            margin: 5px 0;
        }

        .row {
            display: flex;
            justify-content: space-between;
            font-size: 11px;
            margin-bottom: 1px;
        }

        .row .label {
            color: #444;
        }

        .row .value {
            font-weight: bold;
        }

        .items-header {
            display: grid;
            grid-template-columns: 1fr auto auto auto;
            gap: 0 4px;
            font-size: 10px;
            color: #555;
            text-transform: uppercase;
            letter-spacing: .5px;
            padding-bottom: 3px;
        }

        .item-row {
            display: grid;
            grid-template-columns: 1fr auto auto auto;
            gap: 0 4px;
            font-size: 11px;
            padding: 2px 0;
            border-bottom: 1px dotted #ddd;
            align-items: start;
        }

        .item-row .desc {
            grid-column: 1 / -1;
            font-size: 10.5px;
        }

        .item-row .sub {
            grid-column: 1 / -1;
            display: grid;
            grid-template-columns: auto auto auto auto;
            justify-content: end;
            gap: 0 4px;
            font-size: 11px;
        }

        .totals {
            margin-top: 6px;
        }

        .total-grand {
            font-size: 15px;
            font-weight: bold;
            text-align: right;
            margin-top: 4px;
        }

        .payment-row {
            font-size: 11px;
            margin-bottom: 1px;
        }

        .method-badge {
            display: inline-block;
            background: #1e3a5f;
            color: #fff;
            border-radius: 2px;
            padding: 0 4px;
            font-size: 10px;
            text-transform: uppercase;
        }

        .footer {
            text-align: center;
            font-size: 10px;
            color: #555;
            margin-top: 8px;
        }

        .footer strong {
            color: #111;
        }

        .qr-wrap {
            text-align: center;
            margin-top: 8px;
        }

        .qr-wrap img {
            max-width: 50mm;
        }

        .qr-note {
            font-size: 9px;
            color: #666;
            margin-top: 3px;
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

            .ticket {
                width: 80mm;
                box-shadow: none;
                border-radius: 0;
                padding: 3mm 4mm;
                page-break-after: avoid;
            }

            @page {
                size: 80mm auto;
                margin: 0;
            }
        }
    </style>
</head>

<body>

    <div class="actions no-print">
        <button class="btn" onclick="window.print()">🖨️ Imprimir</button>
        <button class="btn btn-close" onclick="window.close()">✕ Cerrar</button>
    </div>

    <div class="ticket" id="ticket">

        <!-- ── Header ──────────────────────────────── -->
        <h1>
            <?= htmlspecialchars($company) ?>
        </h1>
        <?php if ($address): ?>
            <p class="subtitle">
                <?= htmlspecialchars($address) ?>
            </p>
        <?php endif ?>
        <?php if ($phone): ?>
            <p class="subtitle">Tel:
                <?= htmlspecialchars($phone) ?>
            </p>
        <?php endif ?>
        <?php if ($email): ?>
            <p class="subtitle">
                <?= htmlspecialchars($email) ?>
            </p>
        <?php endif ?>

        <hr class="divider">

        <div class="row"><span class="label">Folio</span><span class="value">#
                <?= htmlspecialchars((string) $sale['id']) ?>
            </span></div>
        <div class="row"><span class="label">Fecha</span><span>
                <?= $saleDate ?>
            </span></div>
        <?php if (!empty($sale['customer'])): ?>
            <div class="row"><span class="label">Cliente</span><span>
                    <?= htmlspecialchars($sale['customer']) ?>
                </span></div>
        <?php endif ?>
        <?php if (!empty($sale['customer_phone'])): ?>
            <div class="row"><span class="label">Tel.</span><span>
                    <?= htmlspecialchars($sale['customer_phone']) ?>
                </span></div>
        <?php endif ?>
        <div class="row"><span class="label">Atendió</span><span>
                <?= htmlspecialchars($sale['created_by'] ?? '-') ?>
            </span></div>

        <hr class="divider">

        <!-- ── Line Items ──────────────────────────── -->
        <div class="items-header">
            <span>Descripción</span><span>Cant</span><span>P.Unit</span><span>Total</span>
        </div>

        <?php foreach ($lineItems as $li): ?>
            <div class="item-row">
                <span class="desc">
                    <?= htmlspecialchars($li['description']) ?>
                </span>
                <div class="sub">
                    <span>
                        <?= number_format((float) $li['quantity'], 0) ?>
                    </span>
                    <span>
                        <?= number_format((float) $li['unit_price'], 2) ?>
                    </span>
                    <span></span>
                    <span><strong>
                            <?= number_format((float) $li['total'], 2) ?>
                        </strong></span>
                </div>
            </div>
        <?php endforeach ?>

        <!-- ── Totals ──────────────────────────────── -->
        <hr class="divider">
        <div class="totals">
            <?php if ((float) ($sale['discount'] ?? 0) > 0): ?>
                <div class="row"><span>Subtotal</span><span>
                        <?= number_format((float) $sale['subtotal'], 2) ?>
                        <?= $currency ?>
                    </span></div>
                <div class="row"><span>Descuento</span><span>-
                        <?= number_format((float) $sale['discount'], 2) ?>
                        <?= $currency ?>
                    </span></div>
            <?php endif ?>
            <?php if ((float) ($sale['tax_amount'] ?? 0) > 0): ?>
                <div class="row"><span>IVA (
                        <?= $taxRate ?>%)
                    </span><span>
                        <?= number_format((float) $sale['tax_amount'], 2) ?>
                        <?= $currency ?>
                    </span></div>
            <?php endif ?>
        </div>
        <hr class="divider-s">
        <div class="total-grand">TOTAL:
            <?= number_format((float) $sale['total'], 2) ?>
            <?= $currency ?>
        </div>

        <?php if ((float) ($sale['balance_due'] ?? 0) > 0): ?>
            <div class="row" style="margin-top:4px;color:#c00;font-weight:bold">
                <span>Saldo pendiente</span><span>
                    <?= number_format((float) $sale['balance_due'], 2) ?>
                    <?= $currency ?>
                </span>
            </div>
        <?php endif ?>

        <!-- ── Payments ────────────────────────────── -->
        <?php if (!empty($payRows)): ?>
            <hr class="divider">
            <div style="font-size:10px;color:#555;text-transform:uppercase;margin-bottom:4px">Forma de Pago</div>
            <?php foreach ($payRows as $p): ?>
                <div class="payment-row">
                    <span class="method-badge">
                        <?= htmlspecialchars($p['method']) ?>
                    </span>
                    <?php if (!empty($p['reference'])): ?><span style="color:#555"> Ref:
                            <?= htmlspecialchars($p['reference']) ?>
                        </span>
                    <?php endif ?>
                    <span style="float:right;font-weight:bold">
                        <?= number_format((float) $p['amount'], 2) ?>
                        <?= $currency ?>
                    </span>
                </div>
            <?php endforeach ?>
        <?php endif ?>

        <!-- ── QR ──────────────────────────────────── -->
        <hr class="divider">
        <div class="qr-wrap">
            <div id="qrcode"></div>
            <p class="qr-note">Escanea para verificar tu comprobante</p>
        </div>

        <!-- ── Footer ──────────────────────────────── -->
        <hr class="divider">
        <div class="footer">
            <p>Impreso:
                <?= $printDate ?>
            </p>
            <p style="margin-top:4px"><strong>¡Gracias por su preferencia!</strong></p>
            <?php if ($phone): ?>
                <p>Garantías y consultas:
                    <?= htmlspecialchars($phone) ?>
                </p>
            <?php endif ?>
        </div>

    </div><!-- /ticket -->

    <!-- QRious: QR generator liviano (< 5 KB, sin dependencias) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrious/4.0.2/qrious.min.js"
        integrity="sha512-FX5ZMtOBXW7zj1dlFnJ3kXF7EvJCCJnp5D1nBdV5oHOVBnhkHBZJXfklH9/KCCTu6KZa7kCmP2P3cMFX5Q=="
        crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <script>
        (function () {
            var qr = new QRious({
                element: document.createElement('canvas'),
                value: decodeURIComponent('<?= $qrContent ?>'),
                size: 150,
                level: 'M',
                background: 'white',
                foreground: '#1e3a5f',
            });
            document.getElementById('qrcode').appendChild(qr.element);
        })();
        // Auto-print after QR renders
        window.addEventListener('load', function () {
            setTimeout(function () { window.print(); }, 600);
        });
    </script>
</body>

</html>