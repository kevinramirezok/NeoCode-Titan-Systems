/**
 * NeoCode POS — Módulo Ventas  v1.0.0 — Slice 9
 * assets/js/ventas.js
 *
 * ✓ API.ventas.create() con split payment
 * ✓ Buscador autocomplete de clientes y productos
 * ✓ Carrito dinámico con precio de compra referencial
 * ✓ Cálculo: subtotal, IVA 16%, Ret. ISR 1.25%, descuento
 * ✓ POST /sales → window.open recibo automático
 * ✓ Sin alert() / confirm() nativos
 * ✓ Auth.checkSession + Auth.requireRole
 * Requiere: api.js, auth.js, Bootstrap 5
 */
const Ventas = (() => {
    'use strict';

    // ── Estado ──────────────────────────────────────────────────
    let carrito = [];           // { descripcion, cantidad, precio_venta, precio_compra, producto_id }
    let todosClientes = [];
    let todosProductos = [];
    let todasNotas = [];
    let pagosForm = [];         // split-payment del formulario de creación
    let notaEnDetalle = null;   // nota activa en el modal de detalle
    let _confirmCallback = null;

    let clienteTimeout = null, productoTimeout = null;
    let bsDetalle, bsConfirm;

    // ── Helpers ─────────────────────────────────────────────────
    const fmt = n => '$' + parseFloat(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const txt = (id, v) => { const e = document.getElementById(id); if (e) e.textContent = v; };
    const qs = id => document.getElementById(id);
    const val = id => qs(id)?.value ?? '';

    function confirmar(msg, cb) {
        const el = qs('ventasCfmBody'); if (el) el.textContent = msg;
        _confirmCallback = cb; bsConfirm?.show();
    }

    // ── Init ────────────────────────────────────────────────────
    async function init() {
        const user = await Auth.checkSession();
        if (!user) return;
        Auth.requireRole('admin', 'cajero', 'ceo', 'vendedor', 'gerente');
        Auth.initUserUI();

        bsDetalle = _m('modalVerNota');
        bsConfirm = _m('modalConfirmVentas');

        qs('ventasBtnConfirmar')?.addEventListener('click', () => {
            bsConfirm?.hide();
            if (typeof _confirmCallback === 'function') _confirmCallback();
            _confirmCallback = null;
        });

        // Buscadores
        qs('buscarCliente')?.addEventListener('input', _onBuscarCliente);
        qs('buscarProducto')?.addEventListener('input', _onBuscarProducto);

        // Cierre de dropdowns al clic fuera
        document.addEventListener('click', e => {
            if (!e.target.closest('#buscarCliente') && !e.target.closest('#resultadosClientes'))
                _hideDropdown('resultadosClientes');
            if (!e.target.closest('#buscarProducto') && !e.target.closest('#resultadosProductos'))
                _hideDropdown('resultadosProductos');
        });

        // Impuestos/descuento
        qs('checkIva')?.addEventListener('change', calcularTotales);
        qs('checkRetencion')?.addEventListener('change', calcularTotales);
        qs('descuento')?.addEventListener('input', calcularTotales);

        // Agregar servicio manual
        qs('btnAgregarManual')?.addEventListener('click', agregarItemManual);

        // Split payment en form
        qs('btnAgregarPagoForm')?.addEventListener('click', agregarPagoForm);

        // Submit nota
        qs('formNota')?.addEventListener('submit', e => { e.preventDefault(); crearNota(); });

        // Filtros de la lista
        qs('btnBuscarNotas')?.addEventListener('click', () => cargarNotas());
        qs('btnLimpiarFiltros')?.addEventListener('click', limpiarFiltros);

        // Establecer fecha hasta = hoy
        const hoy = new Date().toISOString().slice(0, 10);
        const fh = qs('fechaHasta'); if (fh) fh.value = hoy;

        // Agregar primer pago por defecto
        pagosForm = [{ metodo: 'Efectivo', monto: 0 }];
        renderPagosForm();

        await Promise.all([cargarClientes(), cargarProductos(), cargarNotas()]);
    }

    function _m(id) { const el = qs(id); return el ? new bootstrap.Modal(el) : null; }

    // ── Clientes (autocomplete) ──────────────────────────────────
    async function cargarClientes() {
        try {
            const res = await apiRequest('/clientes', { method: 'GET' });
            todosClientes = res?.data || (Array.isArray(res) ? res : []);
        } catch (e) { console.error('[Ventas] cargarClientes:', e); }
    }

    function _onBuscarCliente(e) {
        clearTimeout(clienteTimeout);
        const q = e.target.value.trim().toLowerCase();
        if (q.length < 2) { _hideDropdown('resultadosClientes'); return; }
        clienteTimeout = setTimeout(() => {
            const r = todosClientes.filter(c => {
                const n = `${c.nombre || ''} ${c.apellido_p || ''} ${c.apellido_m || ''}`.toLowerCase();
                return n.includes(q) || (c.tel1 || '').includes(q) || (c.rfc || '').toLowerCase().includes(q);
            }).slice(0, 10);
            _showClienteDropdown(r);
        }, 300);
    }

    function _showClienteDropdown(lista) {
        const c = qs('resultadosClientes'); if (!c) return;
        if (!lista.length) {
            c.innerHTML = '<div class="list-group-item text-muted small">Sin resultados</div>';
        } else {
            c.innerHTML = lista.map(cl => `
        <a href="#" class="list-group-item list-group-item-action py-2"
          onclick="Ventas.seleccionarCliente(${cl.id_cliente},'${_esc(cl.nombre + ' ' + (cl.apellido_p || ''))}','${cl.tel1 || ''}','${cl.rfc || ''}');return false;">
          <div class="d-flex justify-content-between">
            <strong>${cl.nombre} ${cl.apellido_p || ''} ${cl.apellido_m || ''}</strong>
            <small class="text-muted">${cl.tel1 || ''}</small>
          </div>
          ${cl.rfc ? `<small class="text-muted">RFC: ${cl.rfc}</small>` : ''}
        </a>`).join('');
        }
        c.style.display = 'block';
    }

    function seleccionarCliente(id, nombre, tel, rfc) {
        const hid = qs('clienteId'); if (hid) hid.value = id;
        const inp = qs('buscarCliente'); if (inp) inp.value = '';
        _hideDropdown('resultadosClientes');
        txt('nombreClienteSeleccionado', nombre);
        txt('infoClienteSeleccionado', tel ? `Tel: ${tel}` : (rfc ? `RFC: ${rfc}` : ''));
        const div = qs('clienteSeleccionado'); if (div) div.style.display = 'block';
    }

    function limpiarCliente() {
        const hid = qs('clienteId'); if (hid) hid.value = '';
        const inp = qs('buscarCliente'); if (inp) inp.value = '';
        const div = qs('clienteSeleccionado'); if (div) div.style.display = 'none';
    }

    // ── Productos (autocomplete) ─────────────────────────────────
    async function cargarProductos() {
        try {
            const res = await apiRequest('/products?limit=500', { method: 'GET' });
            todosProductos = res?.data || (Array.isArray(res) ? res : []);
        } catch (e) { console.error('[Ventas] cargarProductos:', e); }
    }

    function _onBuscarProducto(e) {
        clearTimeout(productoTimeout);
        const q = e.target.value.trim().toLowerCase();
        if (q.length < 2) { _hideDropdown('resultadosProductos'); return; }
        productoTimeout = setTimeout(() => {
            const r = todosProductos.filter(p =>
                (p.name || p.nombre || '').toLowerCase().includes(q) ||
                (p.sku || '').toLowerCase().includes(q)
            ).slice(0, 10);
            _showProductoDropdown(r);
        }, 300);
    }

    function _showProductoDropdown(lista) {
        const c = qs('resultadosProductos'); if (!c) return;
        if (!lista.length) {
            c.innerHTML = '<div class="list-group-item text-muted small">Sin resultados</div>';
        } else {
            c.innerHTML = lista.map(p => `
        <a href="#" class="list-group-item list-group-item-action py-2"
          onclick="Ventas.seleccionarProducto(${p.id},'${_esc(p.name || p.nombre || '')}',${p.unit_price || p.precio_venta || 0},${p.unit_cost || p.precio_compra || 0},${p.stock || 0});return false;">
          <div class="d-flex justify-content-between">
            <span>${p.name || p.nombre}</span>
            <strong class="text-success">${fmt(p.unit_price || p.precio_venta || 0)}</strong>
          </div>
          <small class="text-muted">SKU: ${p.sku || '—'} · Stock: ${p.stock || 0}</small>
        </a>`).join('');
        }
        c.style.display = 'block';
    }

    function seleccionarProducto(id, nombre, precioVenta, precioCompra, stock) {
        const inp = qs('buscarProducto'); if (inp) inp.value = '';
        _hideDropdown('resultadosProductos');

        // Verificar si ya existe en carrito
        const idx = carrito.findIndex(i => i.producto_id === id);
        if (idx >= 0) {
            carrito[idx].cantidad++;
        } else {
            carrito.push({ producto_id: id, descripcion: nombre, cantidad: 1, precio_venta: +precioVenta, precio_compra: +precioCompra });
        }
        renderCarrito();
        calcularTotales();
    }

    // ── Agregar Item Manual ──────────────────────────────────────
    function agregarItemManual() {
        const desc = qs('servicioDescripcion')?.value?.trim();
        const cant = parseFloat(qs('servicioCantidad')?.value || 1);
        const precio = parseFloat(qs('servicioPrecio')?.value || 0);

        if (!desc) { showToast('La descripción es obligatoria', 'warning'); return; }
        if (precio <= 0) { showToast('El precio debe ser mayor a cero', 'warning'); return; }

        carrito.push({ producto_id: null, descripcion: desc, cantidad: cant, precio_venta: precio, precio_compra: 0 });

        // Limpiar campos manuales
        ['servicioDescripcion', 'servicioCantidad', 'servicioPrecio'].forEach(id => {
            const el = qs(id); if (el) el.value = id === 'servicioCantidad' ? 1 : '';
        });

        renderCarrito();
        calcularTotales();
    }

    // ── Carrito ──────────────────────────────────────────────────
    function renderCarrito() {
        const tbody = qs('itemsNota'); if (!tbody) return;
        if (!carrito.length) {
            tbody.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-4">
        <i class="bi bi-cart-x fs-1 d-block mb-2"></i>No hay productos o servicios agregados</td></tr>`;
            return;
        }
        tbody.innerHTML = carrito.map((item, i) => `
      <tr>
        <td>${item.descripcion}</td>
        <td>
          <input type="number" min="1" step="0.01" class="form-control form-control-sm" style="width:70px"
            value="${item.cantidad}" oninput="Ventas._updateCantidad(${i},this.value)">
        </td>
        <td>${fmt(item.precio_venta)}</td>
        <td class="text-muted small">${item.precio_compra > 0 ? fmt(item.precio_compra) : '—'}</td>
        <td>${fmt(item.cantidad * item.precio_venta)}</td>
        <td>
          <button class="btn btn-sm btn-outline-danger" onclick="Ventas._removeItem(${i})">
            <i class="bi bi-trash"></i></button>
        </td>
      </tr>`).join('');
    }

    function _updateCantidad(i, v) {
        const n = parseFloat(v); if (n > 0) carrito[i].cantidad = n;
        renderCarrito(); calcularTotales();
    }

    function _removeItem(i) {
        carrito.splice(i, 1);
        renderCarrito(); calcularTotales();
    }

    // ── Totales ──────────────────────────────────────────────────
    function calcularTotales() {
        let subtotal = carrito.reduce((s, it) => s + it.cantidad * it.precio_venta, 0);
        const desc = parseFloat(val('descuento')) || 0;
        const base = subtotal - desc;
        const conIva = qs('checkIva')?.checked;
        const conRet = qs('checkRetencion')?.checked;
        const iva = conIva ? base * 0.16 : 0;
        const ret = conRet ? base * 0.0125 : 0;
        const total = base + iva - ret;

        // hidden fields
        _setVal('subtotal', subtotal.toFixed(2));
        _setVal('ivaValor', iva.toFixed(2));
        _setVal('total', total.toFixed(2));

        // display
        txt('displaySubtotal', fmt(subtotal));
        txt('displayIva', fmt(iva));
        txt('displayDescuento', '-' + fmt(desc));
        txt('displayTotal', fmt(total));
        const rr = qs('rowRetencion');
        if (rr) rr.style.display = ret > 0 ? '' : 'none';
        if (ret > 0) txt('displayIsr', '-' + fmt(ret));

        // Actualizar monto del primer pago si solo hay uno y es 0
        if (pagosForm.length === 1 && pagosForm[0].monto === 0) {
            pagosForm[0].monto = total;
            renderPagosForm();
        } else {
            _refreshResumenPagosForm();
        }
    }

    function _setVal(id, v) { const e = qs(id); if (e) e.value = v; }

    // ── Split Payment (form) ─────────────────────────────────────
    function renderPagosForm() {
        const c = qs('listaPagosForm'); if (!c) return;
        c.innerHTML = pagosForm.map((p, i) => `
      <div class="row g-2 mb-2 align-items-center">
        <div class="col-5">
          <select class="form-select form-select-sm" onchange="Ventas._setFormPagoMetodo(${i},this.value)">
            ${['Efectivo', 'Transferencia', 'Tarjeta', 'Crédito'].map(m => `<option value="${m}"${p.metodo === m ? ' selected' : ''}>${m}</option>`).join('')}
          </select>
        </div>
        <div class="col-5">
          <div class="input-group input-group-sm">
            <span class="input-group-text">$</span>
            <input type="number" step="0.01" min="0" class="form-control" value="${(+p.monto).toFixed(2)}"
              oninput="Ventas._setFormPagoMonto(${i},this.value)">
          </div>
        </div>
        <div class="col-2">
          ${pagosForm.length > 1
                ? `<button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="Ventas._rmFormPago(${i})"><i class="bi bi-trash"></i></button>`
                : ''}
        </div>
      </div>`).join('');
        _refreshResumenPagosForm();
    }

    function agregarPagoForm() { pagosForm.push({ metodo: 'Efectivo', monto: 0 }); renderPagosForm(); }
    function _setFormPagoMetodo(i, v) { pagosForm[i].metodo = v; }
    function _setFormPagoMonto(i, v) { pagosForm[i].monto = parseFloat(v) || 0; _refreshResumenPagosForm(); }
    function _rmFormPago(i) { pagosForm.splice(i, 1); renderPagosForm(); }

    function _refreshResumenPagosForm() {
        const totalP = pagosForm.reduce((s, p) => s + (+p.monto || 0), 0);
        const total = parseFloat(val('total')) || 0;
        const diff = totalP - total;
        const el = qs('pagoValidacionMsg');
        if (el) {
            if (Math.abs(diff) < 0.02) {
                el.textContent = '✓ Pagos cubiertos';
                el.className = 'text-success small';
            } else if (diff < 0) {
                el.textContent = `Faltan ${fmt(-diff)} por cubrir`;
                el.className = 'text-danger small';
            } else {
                el.textContent = `Cambio / excedente: ${fmt(diff)}`;
                el.className = 'text-warning small';
            }
        }
    }

    // ── Crear Nota ───────────────────────────────────────────────
    async function crearNota() {
        const clienteId = qs('clienteId')?.value || null;
        if (!carrito.length) { showToast('Agrega al menos un producto o servicio', 'warning'); return; }

        const payments = pagosForm.filter(p => p.monto > 0).map(p => ({ payment_method: p.metodo, amount: +p.monto.toFixed(2) }));
        if (!payments.length) { showToast('Agrega al menos un método de pago', 'warning'); return; }

        const total = parseFloat(val('total'));
        const totalPagos = payments.reduce((s, p) => s + p.amount, 0);
        if (totalPagos < total - 0.02) { showToast('Los pagos no cubren el total de la nota', 'warning'); return; }

        const items = carrito.map(it => ({
            product_id: it.producto_id || null,
            description: it.descripcion,
            quantity: it.cantidad,
            unit_price: it.precio_venta,
            unit_cost: it.precio_compra || 0,
        }));

        const btn = qs('btnCrearNota');
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Creando...'; }

        try {
            const payload = {
                customer_id: clienteId ? parseInt(clienteId) : null,
                items,
                payments,
                discount: parseFloat(val('descuento')) || 0,
                tax_rate: qs('checkIva')?.checked ? 0.16 : 0,
                apply_retention: qs('checkRetencion')?.checked || false,
            };

            const res = await API.ventas.create(payload);

            if (res?.success) {
                const id = res.data?.id || res.data?.sale_id;
                showToast('✅ Nota #' + id + ' creada correctamente', 'success');
                API.print.open('sale', id);
                _resetForm();
                await cargarNotas();
            } else {
                showToast('Error: ' + (res?.message || 'No se pudo crear la nota'), 'error');
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-receipt me-1"></i>Crear Nota y Enviar a Caja'; }
            }
        } catch (e) {
            console.error('[Ventas] crearNota:', e);
            showToast('Error de conexión', 'error');
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-receipt me-1"></i>Crear Nota y Enviar a Caja'; }
        }
    }

    function _resetForm() {
        carrito = [];
        renderCarrito();
        calcularTotales();
        limpiarCliente();
        pagosForm = [{ metodo: 'Efectivo', monto: 0 }];
        renderPagosForm();
        const f = qs('formNota'); if (f) f.reset();
        const btn = qs('btnCrearNota');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-receipt me-1"></i>Crear Nota y Enviar a Caja'; }
    }

    // ── Listar Notas ─────────────────────────────────────────────
    async function cargarNotas(params = {}) {
        const tbody = qs('listaNotas');
        if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-center py-3"><span class="spinner-border spinner-border-sm me-2"></span>Cargando...</td></tr>`;

        try {
            const res = await API.ventas.list();
            todasNotas = res?.data || [];
            _filtrarYRenderNotas();
        } catch (e) {
            console.error('[Ventas] cargarNotas:', e);
            if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger">Error al cargar notas</td></tr>`;
        }
    }

    function _filtrarYRenderNotas() {
        const desde = val('fechaDesde');
        const hasta = val('fechaHasta');
        const estatus = val('filtroEstatus');

        let filtradas = todasNotas.filter(n => {
            const f = (n.created_at || '').slice(0, 10);
            if (desde && f < desde) return false;
            if (hasta && f > hasta) return false;
            if (estatus && n.status !== estatus.toLowerCase()) return false;
            return true;
        });

        _renderListaNotas(filtradas);
        _renderResumen(filtradas);
    }

    function _renderListaNotas(notas) {
        const tbody = qs('listaNotas'); if (!tbody) return;
        if (!notas.length) {
            tbody.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4"><i class="bi bi-inbox"></i> No hay notas</td></tr>`;
            txt('totalFiltrado', '$0.00');
            return;
        }
        const fdate = iso => iso ? new Date(iso).toLocaleDateString('es-MX') : '—';
        let tot = 0;
        tbody.innerHTML = notas.map(n => {
            tot += parseFloat(n.total || 0);
            const badge = n.status === 'paid' ? 'bg-success' : n.status === 'cancelled' ? 'bg-danger' : 'bg-warning text-dark';
            const label = n.status === 'paid' ? 'Pagada' : n.status === 'cancelled' ? 'Cancelada' : 'Pendiente';
            return `<tr>
        <td><strong>#${n.id}</strong></td>
        <td>${fdate(n.created_at)}</td>
        <td>${n.customer_name || '<span class="text-muted">—</span>'}</td>
        <td class="fw-bold">${fmt(n.total)}</td>
        <td><small class="text-muted">${n.created_by || '—'}</small></td>
        <td><span class="badge ${badge}">${label}</span></td>
        <td>
          <button class="btn btn-sm btn-outline-primary me-1" onclick="Ventas.verDetalle(${n.id})" title="Ver detalle">
            <i class="bi bi-eye"></i></button>
          <button class="btn btn-sm btn-outline-secondary" onclick="Ventas.imprimirNota(${n.id})" title="Imprimir">
            <i class="bi bi-printer"></i></button>
        </td></tr>`;
        }).join('');
        txt('totalFiltrado', fmt(tot));
    }

    function _renderResumen(notas) {
        txt('resumenPendientes', notas.filter(n => n.status === 'pending').length);
        txt('resumenPagadas', notas.filter(n => n.status === 'paid').length);
        txt('resumenCanceladas', notas.filter(n => n.status === 'cancelled').length);
    }

    function filtrarNotas() { _filtrarYRenderNotas(); }

    function limpiarFiltros() {
        const hoy = new Date().toISOString().slice(0, 10);
        const fd = qs('fechaDesde'), fh = qs('fechaHasta'), fe = qs('filtroEstatus');
        if (fd) fd.value = ''; if (fh) fh.value = hoy; if (fe) fe.value = '';
        _filtrarYRenderNotas();
    }

    // ── Detalle de Nota ──────────────────────────────────────────
    async function verDetalle(id) {
        const body = qs('modalVerNotaBody');
        if (body) body.innerHTML = '<div class="text-center py-4"><span class="spinner-border"></span></div>';
        bsDetalle?.show();

        try {
            const res = await API.ventas.get(id);
            if (!res?.success) { showToast('Error al cargar nota', 'error'); return; }
            notaEnDetalle = res.data;
            _renderDetalle(res.data);
        } catch (e) {
            console.error('[Ventas] verDetalle:', e);
            showToast('Error de conexión', 'error');
        }
    }

    function _renderDetalle(n) {
        txt('modalNotaId', n.id);
        txt('modalNotaCliente', n.customer_name || '—');
        txt('modalNotaFecha', new Date(n.created_at).toLocaleString('es-MX'));
        txt('modalNotaEstatus', n.status === 'paid' ? 'Pagada' : n.status === 'cancelled' ? 'Cancelada' : 'Pendiente');

        // Items
        const tbody = qs('modalNotaItems');
        if (tbody) {
            tbody.innerHTML = (n.items || []).map(it => `
        <tr>
          <td>${it.description || it.product_name || '—'}</td>
          <td class="text-center">${it.quantity}</td>
          <td class="text-end">${fmt(it.unit_price)}</td>
          <td class="text-end text-muted">${it.unit_cost > 0 ? fmt(it.unit_cost) : '—'}</td>
          <td class="text-end">${fmt(it.line_total || it.quantity * it.unit_price)}</td>
        </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted">Sin items</td></tr>';
        }

        // Totales
        txt('modalNotaSubtotal', fmt(n.subtotal));
        txt('modalNotaIva', fmt(n.tax_amount || 0));
        txt('modalNotaDescuento', '-' + fmt(n.discount || 0));
        txt('modalNotaTotal', fmt(n.total));

        // Pagos
        const pagosEl = qs('modalNotaPagos');
        if (pagosEl && n.payments?.length) {
            pagosEl.innerHTML = n.payments.map(p => `
        <div class="d-flex justify-content-between">
          <span>${p.payment_method}:</span>
          <strong>${fmt(p.amount)}</strong>
        </div>`).join('');
        }
    }

    function imprimirNota(id) { API.print.open('sale', id); }

    function imprimirNotaActual() {
        if (notaEnDetalle) API.print.open('sale', notaEnDetalle.id);
    }

    // ── Utils ────────────────────────────────────────────────────
    function _esc(s) { return (s || '').replace(/'/g, "\\'"); }
    function _hideDropdown(id) { const e = qs(id); if (e) e.style.display = 'none'; }

    // ── Boot ─────────────────────────────────────────────────────
    document.addEventListener('DOMContentLoaded', init);

    return {
        // Clientes
        seleccionarCliente, limpiarCliente,
        // Productos
        seleccionarProducto,
        // Carrito
        _updateCantidad, _removeItem,
        agregarItemManual,
        // Split payment form
        agregarPagoForm, _setFormPagoMetodo, _setFormPagoMonto, _rmFormPago,
        // Nota
        crearNota,
        // Lista
        filtrarNotas, limpiarFiltros,
        // Detalle
        verDetalle, imprimirNota, imprimirNotaActual,
    };
})();
