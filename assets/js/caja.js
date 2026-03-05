/**
 * NeoCode POS — Módulo Caja  v1.0.0 — Slice 9
 * assets/js/caja.js
 *
 * ✓ API.caja.* + API.ventas.* (api.js v3)
 * ✓ Gestión de turno (apertura / cierre con diferencia en tiempo real)
 * ✓ Cobro multi-método (split payment) para ventas y servicios
 * ✓ Salidas de caja (cash_out)
 * ✓ Sin alert() / confirm() nativos
 * ✓ Auth.checkSession + Auth.requireRole
 * Requiere: api.js, auth.js, Bootstrap 5
 */
const Caja = (() => {
    'use strict';

    // ── Estado ──────────────────────────────────────────────────
    let turnoActivo = null;
    let ventasPendientes = [], ventasPagadas = [], ventasCanceladas = [];
    let serviciosPendientes = [], serviciosPagados = [], salidas = [];
    let ventaEnCobro = null;   // { id, tipo, total, pagado, balance }
    let pagosModal = [];
    let _confirmCallback = null;

    let bsAbrirTurno, bsCerrarTurno, bsPago, bsSalida, bsConfirm;

    // ── Helpers ─────────────────────────────────────────────────
    const fmt = n => '$' + parseFloat(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const txt = (id, v) => { const e = document.getElementById(id); if (e) e.textContent = v; };
    const qs = id => document.getElementById(id);
    const fdate = iso => iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '—';

    function confirmar(msg, cb) {
        const el = qs('cajaCfmBody');
        if (el) el.textContent = msg;
        _confirmCallback = cb;
        bsConfirm?.show();
    }

    function spin(id, cols) {
        const e = qs(id);
        if (e) e.innerHTML = `<tr><td colspan="${cols}" class="text-center py-3"><span class="spinner-border spinner-border-sm me-2"></span>Cargando...</td></tr>`;
    }

    function empty(id, cols, msg = 'Sin registros') {
        const e = qs(id);
        if (e) e.innerHTML = `<tr><td colspan="${cols}" class="text-center text-muted py-4"><i class="bi bi-inbox fs-4 d-block mb-1"></i>${msg}</td></tr>`;
    }

    function badgesPago(payments) {
        if (!payments?.length) return '<span class="text-muted small">—</span>';
        return payments.map(p => `<span class="badge bg-secondary me-1">${p.payment_method}: ${fmt(p.amount)}</span>`).join('');
    }

    // ── Init ────────────────────────────────────────────────────
    async function init() {
        const user = await Auth.checkSession();
        if (!user) return;
        Auth.requireRole('admin', 'cajero', 'ceo', 'gerente');
        Auth.initUserUI();

        const m = id => { const el = qs(id); return el ? new bootstrap.Modal(el) : null; };
        bsAbrirTurno = m('modalAbrirTurno');
        bsCerrarTurno = m('modalCerrarTurno');
        bsPago = m('modalPago');
        bsSalida = m('modalSalida');
        bsConfirm = m('modalConfirmCaja');

        qs('cajaBtnConfirmar')?.addEventListener('click', () => {
            bsConfirm?.hide();
            if (typeof _confirmCallback === 'function') _confirmCallback();
            _confirmCallback = null;
        });

        qs('btnConfirmarApertura')?.addEventListener('click', confirmarAbrirTurno);
        qs('efectivoCierre')?.addEventListener('input', calcularDiferenciaCierre);
        qs('btnConfirmarCierre')?.addEventListener('click', confirmarCerrarTurno);
        qs('btnGuardarSalida')?.addEventListener('click', guardarSalida);
        qs('btnAgregarPago')?.addEventListener('click', agregarFilaPago);
        qs('btnConfirmarPago')?.addEventListener('click', confirmarPago);
        qs('btnFiltrarFecha')?.addEventListener('click', filtrarPorFecha);
        qs('btnLimpiarFecha')?.addEventListener('click', limpiarFiltros);

        _startClock();
        await cargarTodo();
    }

    async function cargarTodo() {
        await cargarResumen();
        await Promise.all([cargarVentas(), cargarServiciosPendientes(),
        cargarServiciosPagados(), cargarSalidas(), cargarCierres()]);
    }

    // ── Reloj ───────────────────────────────────────────────────
    function _startClock() {
        const tick = () => {
            const d = new Date();
            txt('headerDate', d.toLocaleDateString('es-MX', { weekday: 'short', year: 'numeric', month: 'long', day: 'numeric' }));
            txt('headerTime', d.toLocaleTimeString('es-MX'));
        };
        tick(); setInterval(tick, 1000);
    }

    // ── Resumen ─────────────────────────────────────────────────
    async function cargarResumen() {
        try {
            const res = await API.caja.summary();
            if (!res?.success) return;
            turnoActivo = res.data?.current_shift || null;
            renderBanner(turnoActivo);
            renderCards(res.data?.by_method || {});
        } catch (e) {
            showToast('Error al cargar resumen de caja', 'error');
        }
    }

    function renderBanner(turno) {
        const banner = qs('bannerTurno');
        const btnA = qs('btnAbrirTurno'), btnC = qs('btnCerrarTurno');
        if (!banner) return;
        if (turno?.status === 'open') {
            banner.className = 'alert alert-success d-flex align-items-center gap-3 mb-3 py-2';
            banner.innerHTML = `<i class="bi bi-check-circle-fill fs-4"></i>
        <div class="flex-grow-1"><strong>Turno Abierto</strong> — desde ${fdate(turno.opened_at)}
        <span class="ms-3 badge bg-success">Efectivo esperado: ${fmt(turno.expected_cash || 0)}</span></div>`;
            btnA?.classList.add('d-none'); btnC?.classList.remove('d-none');
        } else {
            banner.className = 'alert alert-warning d-flex align-items-center gap-3 mb-3 py-2';
            banner.innerHTML = `<i class="bi bi-exclamation-triangle-fill fs-4"></i>
        <div class="flex-grow-1"><strong>Sin turno activo</strong> — Abre un turno para registrar ventas.</div>`;
            btnA?.classList.remove('d-none'); btnC?.classList.add('d-none');
        }
    }

    function renderCards(bm) {
        const get = (...keys) => keys.reduce((a, k) => a + (bm[k] || {}), {});
        const ef = bm['efectivo'] || bm['Efectivo'] || {};
        const tr = bm['transferencia'] || bm['Transferencia'] || {};
        const ta = bm['tarjeta'] || bm['Tarjeta'] || {};
        const netoEf = (ef.total_in || 0) - (ef.total_out || 0);
        const netoTr = (tr.total_in || 0) - (tr.total_out || 0) + (ta.total_in || 0) - (ta.total_out || 0);
        txt('totalEfectivo', fmt(netoEf));
        txt('ingresosEfectivo', fmt(ef.total_in || 0) + ' ingresos');
        txt('salidasEfectivoCaja', fmt(ef.total_out || 0) + ' salidas');
        txt('totalTransferencias', fmt(netoTr));
        txt('ingresosTransferencias', fmt((tr.total_in || 0) + (ta.total_in || 0)) + ' ingresos');
        txt('salidasTransferenciasCaja', fmt((tr.total_out || 0) + (ta.total_out || 0)) + ' salidas');
        txt('totalCajaGeneral', fmt(netoEf + netoTr));
    }

    // ── Apertura de Turno ────────────────────────────────────────
    function abrirModalAbrirTurno() {
        const el = qs('efectivoInicial'); if (el) el.value = '';
        bsAbrirTurno?.show();
    }

    async function confirmarAbrirTurno() {
        const cash = parseFloat(qs('efectivoInicial')?.value || 0);
        const notes = qs('notasApertura')?.value?.trim() || '';
        try {
            const res = await API.caja.open({ opening_cash: cash, notes });
            if (res?.success) {
                bsAbrirTurno?.hide();
                showToast('✅ Turno abierto con ' + fmt(cash), 'success');
                await cargarTodo();
            } else {
                showToast('Error: ' + (res?.message || 'No se pudo abrir turno'), 'error');
            }
        } catch { showToast('Error de conexión', 'error'); }
    }

    // ── Cierre de Turno ──────────────────────────────────────────
    function abrirModalCerrarTurno() {
        if (!turnoActivo) { showToast('No hay turno activo', 'warning'); return; }
        txt('cierreEfectivoEsperado', fmt(turnoActivo.expected_cash || 0));
        const el = qs('efectivoCierre'); if (el) el.value = '';
        txt('diferenciaCierre', '$0.00');
        bsCerrarTurno?.show();
    }

    function calcularDiferenciaCierre() {
        const actual = parseFloat(qs('efectivoCierre')?.value || 0);
        const esp = parseFloat(turnoActivo?.expected_cash || 0);
        const diff = actual - esp;
        const el = qs('diferenciaCierre');
        if (el) {
            el.textContent = (diff >= 0 ? '+' : '') + fmt(diff);
            el.className = diff < 0 ? 'text-danger fw-bold' : 'text-success fw-bold';
        }
    }

    async function confirmarCerrarTurno() {
        if (!turnoActivo) return;
        const cash = parseFloat(qs('efectivoCierre')?.value || 0);
        const notes = qs('notasCierre')?.value?.trim() || '';
        confirmar(`¿Cerrar turno con ${fmt(cash)} en efectivo físico? Esta acción no puede revertirse.`, async () => {
            try {
                const res = await API.caja.close(turnoActivo.id, { closing_cash: cash, notes });
                if (res?.success) {
                    bsCerrarTurno?.hide();
                    showToast('Turno cerrado correctamente', 'success');
                    turnoActivo = null;
                    await cargarTodo();
                } else {
                    showToast('Error: ' + (res?.message || ''), 'error');
                }
            } catch { showToast('Error de conexión', 'error'); }
        });
    }

    // ── Ventas (Pendientes / Pagadas / Canceladas) ───────────────
    async function cargarVentas() {
        spin('listaPendientes', 9); spin('listaPagadas', 10); spin('listaCanceladas', 8);
        try {
            const res = await API.ventas.list();
            if (!res?.success) { showToast('Error al cargar ventas', 'error'); return; }
            const todas = res.data || [];
            ventasPendientes = todas.filter(v => v.status === 'pending');
            ventasPagadas = todas.filter(v => v.status === 'paid');
            ventasCanceladas = todas.filter(v => v.status === 'cancelled');
            renderPendientes(ventasPendientes);
            renderPagadas(ventasPagadas);
            renderCanceladas(ventasCanceladas);
            _actualizarContadores();
        } catch (e) {
            console.error('[Caja] cargarVentas:', e);
            showToast('Error al cargar ventas', 'error');
        }
    }

    function renderPendientes(notas) {
        if (!notas.length) { empty('listaPendientes', 9, 'No hay ventas pendientes'); txt('totalPendientes', '$0.00'); return; }
        let tot = 0;
        document.getElementById('listaPendientes').innerHTML = notas.map(n => {
            const bal = parseFloat(n.balance_due ?? n.total ?? 0);
            const paid = parseFloat(n.amount_paid || 0);
            tot += bal;
            return `<tr>
        <td><strong>#${n.id}</strong></td>
        <td>${fdate(n.created_at)}</td>
        <td>${n.customer_name || '—'}</td>
        <td>${fmt(n.subtotal)}</td>
        <td>${fmt(n.tax_amount || 0)}</td>
        <td><div class="fw-bold">${fmt(n.total)}</div>${paid > 0 ? `<small class="text-success">Abonado: ${fmt(paid)}</small><br><small class="text-danger fw-bold">Resta: ${fmt(bal)}</small>` : ''}</td>
        <td>${badgesPago(n.payments)}</td>
        <td><small class="text-muted">${n.created_by || '—'}</small></td>
        <td>
          <button class="btn btn-sm btn-success me-1" onclick="Caja.abrirModalPago(${n.id},'venta',${n.total},${paid},${bal})">
            <i class="bi bi-cash-coin me-1"></i>Cobrar</button>
          <button class="btn btn-sm btn-outline-danger" onclick="Caja.cancelarVenta(${n.id})" title="Cancelar">
            <i class="bi bi-x-circle"></i></button>
        </td></tr>`;
        }).join('');
        txt('totalPendientes', fmt(tot));
    }

    function renderPagadas(notas) {
        if (!notas.length) { empty('listaPagadas', 10, 'No hay ventas pagadas'); txt('totalPagadas', '$0.00'); return; }
        let tot = 0;
        document.getElementById('listaPagadas').innerHTML = notas.map(n => {
            tot += parseFloat(n.total || 0);
            return `<tr>
        <td><strong>#${n.id}</strong></td>
        <td>${fdate(n.created_at)}</td>
        <td>${n.customer_name || '—'}</td>
        <td>${fmt(n.subtotal)}</td>
        <td>${fmt(n.tax_amount || 0)}</td>
        <td class="fw-bold text-success">${fmt(n.total)}</td>
        <td>${badgesPago(n.payments)}</td>
        <td><small class="text-muted">${n.created_by || '—'}</small></td>
        <td><small class="text-primary">${n.collected_by || '—'}</small></td>
        <td><span class="badge bg-success">Pagada</span>
          <button class="btn btn-sm btn-outline-secondary ms-1" onclick="Caja.imprimirRecibo(${n.id},'sale')" title="Imprimir"><i class="bi bi-printer"></i></button>
        </td></tr>`;
        }).join('');
        txt('totalPagadas', fmt(tot));
    }

    function renderCanceladas(notas) {
        if (!notas.length) { empty('listaCanceladas', 8, 'No hay ventas canceladas'); txt('totalCanceladas', '$0.00'); return; }
        let tot = 0;
        document.getElementById('listaCanceladas').innerHTML = notas.map(n => {
            tot += parseFloat(n.total || 0);
            return `<tr>
        <td><strong>#${n.id}</strong></td>
        <td>${fdate(n.created_at)}</td>
        <td>${n.customer_name || '—'}</td>
        <td>${fmt(n.subtotal)}</td>
        <td>${fmt(n.tax_amount || 0)}</td>
        <td class="text-decoration-line-through">${fmt(n.total)}</td>
        <td>${badgesPago(n.payments)}</td>
        <td><span class="badge bg-danger">Cancelada</span></td></tr>`;
        }).join('');
        txt('totalCanceladas', fmt(tot));
    }

    function _actualizarContadores() {
        txt('contPendientes', ventasPendientes.length);
        txt('contPagadas', ventasPagadas.length);
        txt('contCanceladas', ventasCanceladas.length);
        txt('badgePendientes', ventasPendientes.length);
        txt('badgePagadas', ventasPagadas.length);
        txt('badgeCanceladas', ventasCanceladas.length);
    }

    // ── Modal de Cobro (Split Payment) ───────────────────────────
    function abrirModalPago(id, tipo, total, pagado = 0, balance = null) {
        ventaEnCobro = { id, tipo, total: +total, pagado: +pagado, balance: balance !== null ? +balance : +total - +pagado };
        pagosModal = [{ metodo: 'Efectivo', monto: ventaEnCobro.balance }];

        txt('pagoNotaId', id);
        txt('pagoTipoLabel', tipo === 'servicio' ? 'Orden de Servicio' : 'Nota de Venta');
        txt('pagoTotalNota', fmt(ventaEnCobro.total));
        txt('pagoAbonado', fmt(ventaEnCobro.pagado));
        txt('pagoSaldo', fmt(ventaEnCobro.balance));

        renderFilasPago();
        bsPago?.show();
    }

    function renderFilasPago() {
        const c = qs('listaPagosModal'); if (!c) return;
        c.innerHTML = pagosModal.map((p, i) => `
      <div class="row g-2 mb-2 align-items-center">
        <div class="col-5">
          <select class="form-select form-select-sm" onchange="Caja._setPagoMetodo(${i},this.value)">
            ${['Efectivo', 'Transferencia', 'Tarjeta', 'Crédito'].map(m => `<option value="${m}"${p.metodo === m ? ' selected' : ''}>${m}</option>`).join('')}
          </select>
        </div>
        <div class="col-5">
          <div class="input-group input-group-sm">
            <span class="input-group-text">$</span>
            <input type="number" step="0.01" min="0" class="form-control" value="${(+p.monto).toFixed(2)}"
              oninput="Caja._setPagoMonto(${i},this.value)">
          </div>
        </div>
        <div class="col-2">
          ${pagosModal.length > 1 ? `<button class="btn btn-sm btn-outline-danger w-100" onclick="Caja._rmPago(${i})"><i class="bi bi-trash"></i></button>` : ''}
        </div>
      </div>`).join('');
        _refreshResumenPago();
    }

    function agregarFilaPago() { pagosModal.push({ metodo: 'Efectivo', monto: 0 }); renderFilasPago(); }
    function _setPagoMetodo(i, v) { pagosModal[i].metodo = v; _refreshResumenPago(); }
    function _setPagoMonto(i, v) { pagosModal[i].monto = parseFloat(v) || 0; _refreshResumenPago(); }
    function _rmPago(i) { pagosModal.splice(i, 1); renderFilasPago(); }

    function _refreshResumenPago() {
        const totalP = pagosModal.reduce((s, p) => s + (+p.monto || 0), 0);
        const saldo = ventaEnCobro?.balance || 0;
        const diff = totalP - saldo;
        txt('pagoTotalIngresado', fmt(totalP));
        const el = qs('pagoDiferencia');
        if (el) { el.textContent = (diff >= 0 ? '+' : '') + fmt(diff); el.className = diff < -0.01 ? 'text-danger fw-bold' : 'text-success fw-bold'; }
        const btn = qs('btnConfirmarPago'); if (btn) btn.disabled = totalP < saldo - 0.01;
    }

    async function confirmarPago() {
        if (!ventaEnCobro) return;
        const payments = pagosModal.filter(p => p.monto > 0).map(p => ({ payment_method: p.metodo, amount: +p.monto.toFixed(2) }));
        if (!payments.length) { showToast('Agrega al menos un pago', 'warning'); return; }

        const btn = qs('btnConfirmarPago');
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Procesando...'; }

        try {
            const res = ventaEnCobro.tipo === 'servicio'
                ? await API.ventas.fromService(ventaEnCobro.id, { payments })
                : await API.ventas.pay(ventaEnCobro.id, { payments });

            if (res?.success) {
                bsPago?.hide();
                const saleId = res.data?.sale_id || res.data?.id || ventaEnCobro.id;
                showToast('✅ Cobro registrado', 'success');
                API.print.open(ventaEnCobro.tipo === 'servicio' ? 'receipt' : 'sale', saleId);
                ventaEnCobro = null; pagosModal = [];
                await cargarTodo();
            } else {
                showToast('Error: ' + (res?.message || 'No se pudo procesar'), 'error');
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Confirmar Cobro'; }
            }
        } catch (e) {
            console.error('[Caja] confirmarPago:', e);
            showToast('Error de conexión', 'error');
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Confirmar Cobro'; }
        }
    }

    // ── Cancelar Venta ───────────────────────────────────────────
    function cancelarVenta(id) {
        confirmar(`¿Cancelar la Venta #${id}? El stock será devuelto.`, async () => {
            try {
                const res = await API.ventas.cancel(id);
                if (res?.success) { showToast(`Venta #${id} cancelada`, 'success'); await cargarTodo(); }
                else showToast('Error: ' + (res?.message || ''), 'error');
            } catch { showToast('Error de conexión', 'error'); }
        });
    }

    // ── Servicios ────────────────────────────────────────────────
    async function cargarServiciosPendientes() {
        spin('listaServiciosPendientes', 9);
        try {
            const res = await API.taller.list({ status: 'repaired', limit: 100 });
            serviciosPendientes = res?.data || [];
            _renderServPendientes(serviciosPendientes);
            txt('badgeServicios', serviciosPendientes.length);
        } catch (e) { console.error('[Caja] serviciosPendientes:', e); }
    }

    async function cargarServiciosPagados() {
        spin('listaServiciosPagadas', 9);
        try {
            const res = await API.taller.list({ status: 'delivered', limit: 100 });
            serviciosPagados = res?.data || [];
            _renderServPagados(serviciosPagados);
        } catch (e) { console.error('[Caja] serviciosPagados:', e); }
    }

    function _renderServPendientes(items) {
        if (!items.length) { empty('listaServiciosPendientes', 9, 'No hay servicios listos para cobro'); return; }
        document.getElementById('listaServiciosPendientes').innerHTML = items.map(o => `
      <tr>
        <td><strong>#${o.id}</strong></td>
        <td>${fdate(o.created_at)}</td>
        <td>${o.customer_name || '—'}</td>
        <td><small>${o.equipment_description || '—'}</small></td>
        <td><span class="badge bg-success">Reparado</span></td>
        <td>${fmt(o.total)}</td>
        <td>${fmt(o.amount_paid || 0)}</td>
        <td class="${parseFloat(o.balance_due || 0) > 0 ? 'text-danger fw-bold' : 'text-muted'}">${fmt(o.balance_due || o.total)}</td>
        <td><button class="btn btn-sm btn-success" onclick="Caja.abrirModalPago(${o.id},'servicio',${o.total},${o.amount_paid || 0},${o.balance_due || o.total})">
          <i class="bi bi-cash-coin me-1"></i>Cobrar</button></td>
      </tr>`).join('');
    }

    function _renderServPagados(items) {
        if (!items.length) { empty('listaServiciosPagadas', 9, 'No hay servicios cobrados'); return; }
        document.getElementById('listaServiciosPagadas').innerHTML = items.map(o => `
      <tr>
        <td><strong>#${o.id}</strong></td>
        <td>${fdate(o.created_at)}</td>
        <td>${o.customer_name || '—'}</td>
        <td><small>${o.equipment_description || '—'}</small></td>
        <td><span class="badge bg-dark">Entregado</span></td>
        <td class="fw-bold text-success">${fmt(o.total)}</td>
        <td>${o.technician_name || '—'}</td>
        <td>${o.collected_by || '—'}</td>
        <td><button class="btn btn-sm btn-outline-secondary" onclick="Caja.imprimirRecibo(${o.sale_id || o.id},'receipt')">
          <i class="bi bi-printer"></i></button></td>
      </tr>`).join('');
    }

    // ── Salidas ──────────────────────────────────────────────────
    async function cargarSalidas() {
        spin('listaSalidas', 9);
        try {
            const res = await API.caja.transactions();
            salidas = (res?.data || []).filter(t => (t.type || t.transaction_type) === 'cash_out');
            _renderSalidas(salidas);
        } catch (e) { console.error('[Caja] salidas:', e); }
    }

    function _renderSalidas(items) {
        if (!items.length) { empty('listaSalidas', 9, 'No hay salidas registradas'); txt('totalSalidasTab', '$0.00'); return; }
        let tot = 0;
        document.getElementById('listaSalidas').innerHTML = items.map(s => {
            tot += parseFloat(s.amount || 0);
            return `<tr>
        <td>${s.id}</td>
        <td>${fdate(s.created_at)}</td>
        <td>${s.concept || s.description || '—'}</td>
        <td>${s.category || '—'}</td>
        <td><small>${s.notes || '—'}</small></td>
        <td><span class="badge bg-secondary">${s.payment_method || '—'}</span></td>
        <td><small>${s.created_by || s.cashier_name || '—'}</small></td>
        <td class="text-danger fw-bold">${fmt(s.amount)}</td>
        <td></td></tr>`;
        }).join('');
        txt('totalSalidasTab', fmt(tot));
        txt('totalSalidas', fmt(tot));
        txt('contSalidas', items.length);
    }

    function abrirModalSalida() {
        if (!turnoActivo) { showToast('Abre un turno antes de registrar salidas', 'warning'); return; }
        qs('formSalida')?.reset();
        bsSalida?.show();
    }

    async function guardarSalida() {
        const concepto = qs('conceptoSalida')?.value?.trim();
        const categoria = qs('categoriaSalida')?.value;
        const notas = qs('descripcionSalida')?.value?.trim() || '';
        const monto = parseFloat(qs('montoSalida')?.value || 0);
        const metodo = qs('metodoSalida')?.value || 'Efectivo';

        if (!concepto) { showToast('El concepto es obligatorio', 'warning'); return; }
        if (monto <= 0) { showToast('Monto debe ser mayor a cero', 'warning'); return; }

        try {
            const res = await API.caja.cashOut({ concept: concepto, category: categoria, notes: notas, amount: monto, payment_method: metodo });
            if (res?.success) {
                bsSalida?.hide();
                showToast('Salida de ' + fmt(monto) + ' registrada', 'success');
                await cargarSalidas(); await cargarResumen();
            } else showToast('Error: ' + (res?.message || ''), 'error');
        } catch { showToast('Error de conexión', 'error'); }
    }

    // ── Cierres (Historial) ──────────────────────────────────────
    async function cargarCierres() {
        spin('listaCortes', 10);
        try {
            const res = await API.caja.shifts();
            const cierres = (res?.data || []).filter(s => s.status === 'closed');
            if (!cierres.length) { empty('listaCortes', 10, 'No hay cortes registrados'); return; }
            document.getElementById('listaCortes').innerHTML = cierres.map(c => {
                const diff = parseFloat(c.closing_cash || 0) - parseFloat(c.expected_cash || 0);
                return `<tr>
          <td>${c.id}</td>
          <td>${fdate(c.closed_at)}</td>
          <td><small>${fdate(c.opened_at)} → ${fdate(c.closed_at)}</small></td>
          <td>${c.opened_by || '—'}</td>
          <td>—</td>
          <td>${fmt(c.total_cash || 0)}</td>
          <td>${fmt(c.total_transfer || 0)}</td>
          <td>—</td>
          <td>${fmt(c.total_out || 0)}</td>
          <td><div class="fw-bold">${fmt(c.expected_cash || 0)}</div>
            <small class="${diff < 0 ? 'text-danger' : 'text-success'}">${diff >= 0 ? '+' : ''}${fmt(diff)}</small></td>
        </tr>`;
            }).join('');
        } catch (e) { empty('listaCortes', 10, 'Error al cargar historial'); }
    }

    // ── Filtros ──────────────────────────────────────────────────
    function filtrarPorFecha() {
        const desde = qs('fechaDesde')?.value, hasta = qs('fechaHasta')?.value;
        const f = arr => arr.filter(n => {
            const d = (n.created_at || '').slice(0, 10);
            return (!desde || d >= desde) && (!hasta || d <= hasta);
        });
        renderPendientes(f(ventasPendientes));
        renderPagadas(f(ventasPagadas));
        renderCanceladas(f(ventasCanceladas));
    }

    function limpiarFiltros() {
        const d = qs('fechaDesde'), h = qs('fechaHasta');
        if (d) d.value = ''; if (h) h.value = new Date().toISOString().slice(0, 10);
        renderPendientes(ventasPendientes); renderPagadas(ventasPagadas); renderCanceladas(ventasCanceladas);
    }

    // ── Impresión ────────────────────────────────────────────────
    function imprimirRecibo(id, tipo = 'sale') { API.print.open(tipo, id); }

    // ── Boot ─────────────────────────────────────────────────────
    document.addEventListener('DOMContentLoaded', init);

    return {
        abrirModalAbrirTurno, abrirModalCerrarTurno,
        abrirModalPago, agregarFilaPago,
        _setPagoMetodo, _setPagoMonto, _rmPago,
        cancelarVenta, imprimirRecibo,
        abrirModalSalida,
        filtrarPorFecha, limpiarFiltros,
    };
})();
