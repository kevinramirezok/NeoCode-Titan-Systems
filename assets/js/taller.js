/**
 * NeoCode POS — Taller Module  v2.0.0 — Slice 8
 * assets/js/taller.js
 *
 * Directivas arquitectónicas:
 *   ✓ Usa exclusivamente API.taller.* (api.js v3)
 *   ✓ Impresión via API.print.open('service', id) — sin buildPrintHTML en JS
 *   ✓ Items (partes + labor) como Tabs dentro del modal de detalle
 *   ✓ Sin alert() / confirm() — showToast() + Bootstrap Modal para confirmaciones
 *   ✓ State machine replicada en JS para UX inmediata; backend valida
 *   ✓ Error 422 → toast con allowed[] transliterados al español
 *
 * Requiere: api.js (API, showToast), auth.js (Auth)
 */
(() => {
  'use strict';

  // ─────────────────────────────────────────────────────────────
  // 1. STATE MACHINE
  // ─────────────────────────────────────────────────────────────
  const STATUS_LABELS = {
    received: 'Recibido',
    diagnosing: 'Revisando',
    quoted: 'Cotizado',
    awaiting_approval: 'Esperando Confirmación',
    in_repair: 'En Reparación',
    repaired: 'Reparado',
    delivered: 'Entregado',
    cancelled: 'Cancelado',
  };

  const STATUS_BADGE = {
    received: 'bg-secondary',
    diagnosing: 'bg-info text-dark',
    quoted: 'bg-warning text-dark',
    awaiting_approval: 'bg-danger bg-opacity-75',
    in_repair: 'bg-primary',
    repaired: 'bg-success',
    delivered: 'bg-dark',
    cancelled: 'bg-danger',
  };

  // Transiciones permitidas por el backend (réplica local para UX)
  const STATUS_TRANSITIONS = {
    received: ['diagnosing', 'cancelled'],
    diagnosing: ['quoted', 'in_repair', 'cancelled'],
    quoted: ['awaiting_approval', 'in_repair', 'cancelled'],
    awaiting_approval: ['in_repair', 'cancelled'],
    in_repair: ['repaired', 'cancelled'],
    repaired: ['delivered'],
    delivered: [],
    cancelled: [],
  };

  // ─────────────────────────────────────────────────────────────
  // 2. ESTADO LOCAL
  // ─────────────────────────────────────────────────────────────
  let currentOrder = null;   // orden activa en el modal de detalle
  let currentPage = 1;
  let clientesCache = [];     // cache de clientes para autocomplete
  let contadorEquipos = 0;
  let _confirmCallback = null;   // callback del modal de confirmación

  // Instancias Bootstrap (inicializadas en init())
  let bsModalDetalle = null;
  let bsModalEstatus = null;
  let bsModalConfirm = null;

  // ─────────────────────────────────────────────────────────────
  // 3. HELPERS UI
  // ─────────────────────────────────────────────────────────────
  const fmt = n => '$' + parseFloat(n || 0).toFixed(2);

  function statusBadge(status, { clickable = false, id = 0 } = {}) {
    const label = STATUS_LABELS[status] || status;
    const cls = STATUS_BADGE[status] || 'bg-secondary';
    if (clickable && id) {
      return `<span class="badge ${cls}" style="cursor:pointer"
                        onclick="Taller.abrirModalEstatus(${id},'${status}')"
                        title="Cambiar estatus">
                        ${label} <i class="bi bi-pencil-fill ms-1" style="font-size:.65rem"></i>
                    </span>`;
    }
    return `<span class="badge ${cls}">${label}</span>`;
  }

  /**
   * Modal de confirmación Bootstrap — reemplaza confirm() nativo.
   * @param {string}   msg       Mensaje a mostrar
   * @param {Function} onConfirm Callback si el usuario confirma
   */
  function confirmar(msg, onConfirm) {
    const el = document.getElementById('modalConfirmBody');
    if (el) el.textContent = msg;
    _confirmCallback = onConfirm;
    bsModalConfirm?.show();
  }

  // ─────────────────────────────────────────────────────────────
  // 4. INICIALIZACIÓN
  // ─────────────────────────────────────────────────────────────
  async function init() {
    // Seguridad
    const user = await Auth.checkSession();
    if (!user) return;
    Auth.requireRole('admin', 'technician', 'ceo', 'cajero');
    Auth.initUserUI();

    // Instanciar Bootstrap Modals
    const elDetalle = document.getElementById('modalDetalle');
    const elEstatus = document.getElementById('modalCambiarEstatus');
    const elConfirm = document.getElementById('modalConfirmacion');
    if (elDetalle) bsModalDetalle = new bootstrap.Modal(elDetalle);
    if (elEstatus) bsModalEstatus = new bootstrap.Modal(elEstatus);
    if (elConfirm) bsModalConfirm = new bootstrap.Modal(elConfirm);

    // Botón confirmación
    document.getElementById('btnConfirmarAccion')?.addEventListener('click', () => {
      bsModalConfirm?.hide();
      if (typeof _confirmCallback === 'function') _confirmCallback();
      _confirmCallback = null;
    });

    // Botón abrir en Caja (solo si orden está "repaired")
    document.getElementById('btnAbrirEnCaja')?.addEventListener('click', () => {
      if (currentOrder) window.location.href = `pages-caja.html?service_id=${currentOrder.id}`;
    });

    // Filtros y búsqueda
    document.getElementById('btnFiltrar')?.addEventListener('click', () => { currentPage = 1; loadOrders(); });
    document.getElementById('btnLimpiarFiltros')?.addEventListener('click', limpiarFiltros);
    document.getElementById('filtroBusqueda')?.addEventListener('keydown', e => {
      if (e.key === 'Enter') { currentPage = 1; loadOrders(); }
    });

    // Tab "Lista" recarga
    document.getElementById('lista-tab')?.addEventListener('click', loadOrders);
    // Tab "Nueva" inicia el form
    document.getElementById('nuevo-tab')?.addEventListener('click', () => {
      if (clientesCache.length === 0) cargarClientes();
      if (contadorEquipos === 0) agregarEquipoForm();
    });

    // Form nueva orden
    document.getElementById('formNuevo')?.addEventListener('submit', e => { e.preventDefault(); createOrder(); });
    document.getElementById('btnAgregarEquipo')?.addEventListener('click', agregarEquipoForm);
    initBuscadorCliente();

    // Form nueva parte (dentro del tab Partes del modal de detalle)
    document.getElementById('formAddPart')?.addEventListener('submit', e => { e.preventDefault(); addPart(); });
    document.getElementById('formAddLabor')?.addEventListener('submit', e => { e.preventDefault(); addLabor(); });

    // Buscador de productos en el tab Partes
    document.getElementById('inputBuscarProducto')?.addEventListener('input', debounce(buscarProductos, 300));

    // Guardar cabecera editable
    document.getElementById('btnGuardarCabecera')?.addEventListener('click', saveCabecera);

    // Imprimir — usa el endpoint del Slice 6
    document.getElementById('btnImprimir')?.addEventListener('click', () => {
      if (currentOrder) API.print.open('service', currentOrder.id);
    });

    // Carga inicial
    await Promise.all([loadOrders(), loadStats()]);
  }

  // ─────────────────────────────────────────────────────────────
  // 5. LISTA DE ÓRDENES
  // ─────────────────────────────────────────────────────────────
  async function loadOrders() {
    const tbody = document.getElementById('tablaServicios');
    if (tbody) {
      tbody.innerHTML = `<tr><td colspan="9" class="text-center py-3">
                <span class="spinner-border spinner-border-sm me-2"></span>Cargando...</td></tr>`;
    }

    const params = {
      status: document.getElementById('filtroEstatus')?.value || null,
      date_from: document.getElementById('filtroFechaDesde')?.value || null,
      date_to: document.getElementById('filtroFechaHasta')?.value || null,
      search: document.getElementById('filtroBusqueda')?.value?.trim() || null,
      page: currentPage,
      limit: 30,
    };

    // Tab "Canceladas" fuerza el filtro
    if (document.getElementById('canceladas-tab')?.classList.contains('active')) {
      params.status = 'cancelled';
    }

    try {
      const res = await API.taller.list(params);
      if (!res?.success) {
        if (tbody) tbody.innerHTML = `<tr><td colspan="9" class="text-center text-danger py-3">
                    <i class="bi bi-exclamation-triangle me-2"></i>${res?.message || 'Error al cargar órdenes'}</td></tr>`;
        return;
      }
      renderOrdersTable(res.data || [], tbody);
      renderPagination(res.pagination);
    } catch (e) {
      console.error('[Taller] loadOrders:', e);
      if (tbody) tbody.innerHTML = `<tr><td colspan="9" class="text-center text-danger py-3">Error de conexión</td></tr>`;
    }
  }

  function renderOrdersTable(orders, tbody) {
    if (!tbody) return;
    if (!orders.length) {
      tbody.innerHTML = `<tr><td colspan="9" class="text-center text-muted py-5">
                <i class="bi bi-inbox display-6 d-block mb-2"></i>No hay órdenes registradas</td></tr>`;
      return;
    }
    tbody.innerHTML = orders.map(o => `
            <tr>
              <td><strong>#${o.id}</strong>${o.order_number ? `<br><small class="text-muted">${o.order_number}</small>` : ''}</td>
              <td>${new Date(o.created_at).toLocaleDateString('es-MX')}</td>
              <td><small>${o.received_by || '—'}</small></td>
              <td>${o.customer_name || '<span class="text-muted">Sin cliente</span>'}
                  ${o.customer_phone ? `<br><small class="text-muted">${o.customer_phone}</small>` : ''}</td>
              <td>${o.technician_name || '<span class="text-muted small">Sin asignar</span>'}</td>
              <td class="text-end">
                ${fmt(o.total)}
                ${parseFloat(o.balance_due) > 0 ? `<br><small class="text-danger fw-bold">Saldo: ${fmt(o.balance_due)}</small>` : ''}
              </td>
              <td>${statusBadge(o.status, { clickable: true, id: o.id })}</td>
              <td>${renderBadgeExterno(o.id, o.external_provider, o.external_status)}</td>
              <td>
                <button class="btn btn-sm btn-outline-primary me-1" onclick="Taller.verDetalle(${o.id})" title="Ver / Editar">
                  <i class="bi bi-pencil-square"></i>
                </button>
                ${!['cancelled', 'delivered'].includes(o.status) ? `
                <button class="btn btn-sm btn-outline-danger" onclick="Taller.solicitarCancelacion(${o.id})" title="Cancelar orden">
                  <i class="bi bi-x-circle"></i>
                </button>` : ''}
              </td>
            </tr>`).join('');
  }

  function renderPagination(p) {
    const el = document.getElementById('paginacion');
    if (!el || !p || p.total_pages <= 1) { if (el) el.innerHTML = ''; return; }
    el.innerHTML = `
            <nav aria-label="Paginación">
              <ul class="pagination pagination-sm mb-0">
                <li class="page-item ${p.page <= 1 ? 'disabled' : ''}">
                  <button class="page-link" onclick="Taller.irPagina(${p.page - 1})"><i class="bi bi-chevron-left"></i></button>
                </li>
                <li class="page-item disabled"><span class="page-link">${p.page} / ${p.total_pages}</span></li>
                <li class="page-item ${p.page >= p.total_pages ? 'disabled' : ''}">
                  <button class="page-link" onclick="Taller.irPagina(${p.page + 1})"><i class="bi bi-chevron-right"></i></button>
                </li>
              </ul>
            </nav>`;
  }

  // ─────────────────────────────────────────────────────────────
  // 6. ESTADÍSTICAS
  // ─────────────────────────────────────────────────────────────
  const STAT_IDS = {
    received: 'stRecibidos',
    diagnosing: 'stRevisando',
    quoted: 'stCotizados',
    in_repair: 'stEnReparacion',
    repaired: 'stReparados',
    delivered: 'stEntregados',
  };

  async function loadStats() {
    try {
      const results = await Promise.all(
        Object.keys(STAT_IDS).map(s => API.taller.list({ status: s, limit: 1 }).catch(() => null))
      );
      Object.keys(STAT_IDS).forEach((s, i) => {
        const el = document.getElementById(STAT_IDS[s]);
        if (el && results[i]?.pagination) el.textContent = results[i].pagination.total;
      });
    } catch (e) {
      console.error('[Taller] loadStats:', e);
    }
  }

  // ─────────────────────────────────────────────────────────────
  // 7. DETALLE DE ORDEN (modal con Offcanvas/Tabs)
  // ─────────────────────────────────────────────────────────────
  async function verDetalle(id) {
    const area = document.getElementById('areaDetalleOrden');
    if (area) area.innerHTML = `<div class="text-center py-5"><span class="spinner-border"></span></div>`;
    bsModalDetalle?.show();

    try {
      const res = await API.taller.get(id);
      if (!res?.success) {
        showToast(`Error cargando orden: ${res?.message || 'desconocido'}`, 'error');
        return;
      }
      currentOrder = res.data;
      renderDetalleOrden(res.data);
    } catch (e) {
      console.error('[Taller] verDetalle:', e);
      showToast('Error de conexión al cargar la orden', 'error');
    }
  }

  function renderDetalleOrden(data) {
    const area = document.getElementById('areaDetalleOrden');
    if (!area) return;

    const parts = data.parts || [];
    const labor = data.labor || [];
    const history = data.history || [];

    const total = parseFloat(data.total || 0);
    const paid = parseFloat(data.amount_paid || 0);
    const balance = parseFloat(data.balance_due || 0);

    area.innerHTML = `
          <!-- Cabecera de la orden -->
          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label small fw-bold text-muted">CLIENTE</label>
              <div class="fw-bold">${data.customer_name || 'Sin cliente'}</div>
              <div class="text-muted small">${data.customer_phone || ''}</div>
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-bold text-muted">TÉCNICO</label>
              <select id="editTecnico" class="form-select form-select-sm">
                <option value="">Sin asignar</option>
              </select>
            </div>
            <div class="col-md-3 text-end">
              <div class="small text-muted">${new Date(data.created_at).toLocaleString('es-MX')}</div>
              <div class="mt-1">${statusBadge(data.status)}</div>
            </div>
            <div class="col-12">
              <label class="form-label small fw-bold text-muted">NOTAS INTERNAS</label>
              <textarea id="editNotas" class="form-control form-control-sm" rows="2">${data.notes || ''}</textarea>
            </div>
            <div class="col-12">
              <button class="btn btn-sm btn-outline-primary" id="btnGuardarCabecera">
                <i class="bi bi-floppy me-1"></i>Guardar cambios
              </button>
              ${data.status === 'repaired' ? `
              <button class="btn btn-sm btn-success ms-2" id="btnAbrirEnCaja">
                <i class="bi bi-cash-register me-1"></i>Pasar a Caja
              </button>` : ''}
            </div>
          </div>

          <!-- Resumen financiero -->
          <div class="row g-2 mb-3">
            <div class="col-4">
              <div class="rounded p-2 bg-light text-center">
                <div class="small text-muted">Total</div>
                <div class="fs-5 fw-bold text-success" id="detTotal">${fmt(total)}</div>
              </div>
            </div>
            <div class="col-4">
              <div class="rounded p-2 bg-light text-center">
                <div class="small text-muted">Pagado</div>
                <div class="fs-5 fw-bold text-primary">${fmt(paid)}</div>
              </div>
            </div>
            <div class="col-4">
              <div class="rounded p-2 ${balance > 0 ? 'bg-danger bg-opacity-10' : 'bg-light'} text-center">
                <div class="small text-muted">Saldo</div>
                <div class="fs-5 fw-bold ${balance > 0 ? 'text-danger' : 'text-muted'}" id="detBalance">${fmt(balance)}</div>
              </div>
            </div>
          </div>

          <!-- TABS: Partes / Mano de Obra / Historial -->
          <ul class="nav nav-tabs mb-3" id="tabsDetalle" role="tablist">
            <li class="nav-item" role="presentation">
              <button class="nav-link active" id="tab-partes" data-bs-toggle="tab"
                data-bs-target="#pane-partes" type="button">
                <i class="bi bi-cpu me-1"></i>Partes
                <span class="badge bg-secondary ms-1">${parts.length}</span>
              </button>
            </li>
            <li class="nav-item" role="presentation">
              <button class="nav-link" id="tab-labor" data-bs-toggle="tab"
                data-bs-target="#pane-labor" type="button">
                <i class="bi bi-person-gear me-1"></i>Mano de Obra
                <span class="badge bg-secondary ms-1">${labor.length}</span>
              </button>
            </li>
            <li class="nav-item" role="presentation">
              <button class="nav-link" id="tab-historial" data-bs-toggle="tab"
                data-bs-target="#pane-historial" type="button">
                <i class="bi bi-clock-history me-1"></i>Historial
                <span class="badge bg-secondary ms-1">${history.length}</span>
              </button>
            </li>
          </ul>

          <div class="tab-content" id="tabsDetalleContent">

            <!-- ── TAB PARTES ── -->
            <div class="tab-pane fade show active" id="pane-partes">
              <!-- Buscador de catálogo -->
              <div class="position-relative mb-2">
                <input type="text" id="inputBuscarProducto" class="form-control form-control-sm"
                  placeholder="Buscar en catálogo de productos... (SKU, nombre)">
                <div id="listaProductosBusqueda" class="autocomplete-list" style="display:none"></div>
              </div>
              <!-- Form rápido de parte -->
              <form id="formAddPart" class="row g-2 mb-3">
                <input type="hidden" id="partProductId">
                <div class="col-md-4">
                  <input type="text" id="partDescripcion" class="form-control form-control-sm"
                    placeholder="Descripción / nombre de la parte">
                </div>
                <div class="col-md-1">
                  <input type="number" id="partQty" class="form-control form-control-sm"
                    value="1" min="0.01" step="0.01" placeholder="Cant.">
                </div>
                <div class="col-md-2">
                  <div class="input-group input-group-sm">
                    <span class="input-group-text">$</span>
                    <input type="number" id="partPrecio" class="form-control" value="0" min="0" step="0.01" placeholder="Precio venta">
                  </div>
                </div>
                <input type="hidden" id="partCosto" value="0">
                <div class="col-md-3">
                  <button type="submit" class="btn btn-primary btn-sm w-100">
                    <i class="bi bi-plus-circle me-1"></i>Agregar Parte
                  </button>
                </div>
              </form>
              <!-- Tabla de partes -->
              <div class="table-responsive">
                <table class="table table-sm table-hover align-middle">
                  <thead class="table-light"><tr>
                    <th>Concepto</th><th>SKU</th>
                    <th class="text-center">Cant.</th>
                    <th class="text-end">P.Unit.</th>
                    <th class="text-end">Total</th>
                    <th class="text-center">Estado</th>
                    <th></th>
                  </tr></thead>
                  <tbody id="tbodyParts">${renderPartsRows(parts)}</tbody>
                </table>
              </div>
            </div>

            <!-- ── TAB MANO DE OBRA ── -->
            <div class="tab-pane fade" id="pane-labor">
              <form id="formAddLabor" class="row g-2 mb-3">
                <div class="col-md-4">
                  <input type="text" id="laborDesc" class="form-control form-control-sm"
                    placeholder="Descripción del trabajo *" required>
                </div>
                <div class="col-md-2">
                  <input type="text" id="laborTecnico" class="form-control form-control-sm" placeholder="Técnico">
                </div>
                <div class="col-md-1">
                  <input type="number" id="laborHoras" class="form-control form-control-sm"
                    placeholder="Hrs" min="0" step="0.5">
                </div>
                <div class="col-md-1">
                  <input type="number" id="laborQty" class="form-control form-control-sm"
                    value="1" min="1" placeholder="Cant.">
                </div>
                <div class="col-md-2">
                  <div class="input-group input-group-sm">
                    <span class="input-group-text">$</span>
                    <input type="number" id="laborPrecio" class="form-control" value="0" min="0" step="0.01">
                  </div>
                </div>
                <div class="col-md-2">
                  <button type="submit" class="btn btn-success btn-sm w-100">
                    <i class="bi bi-plus-circle me-1"></i>Agregar
                  </button>
                </div>
              </form>
              <div class="table-responsive">
                <table class="table table-sm table-hover align-middle">
                  <thead class="table-light"><tr>
                    <th>Descripción</th><th>Técnico</th>
                    <th class="text-center">Hrs</th><th class="text-center">Cant.</th>
                    <th class="text-end">P.Unit.</th><th class="text-end">Total</th><th></th>
                  </tr></thead>
                  <tbody id="tbodyLabor">${renderLaborRows(labor)}</tbody>
                </table>
              </div>
            </div>

            <!-- ── TAB HISTORIAL ── -->
            <div class="tab-pane fade" id="pane-historial">
              ${history.length === 0
        ? '<p class="text-muted text-center py-3 small">Sin historial</p>'
        : `<div class="table-responsive"><table class="table table-sm">
                    <thead class="table-light"><tr><th>Fecha</th><th>De</th><th>A</th><th>Por</th><th>Nota</th></tr></thead>
                    <tbody>${history.map(h => `<tr>
                      <td>${new Date(h.created_at).toLocaleString('es-MX')}</td>
                      <td>${statusBadge(h.from_status)}</td>
                      <td>${statusBadge(h.to_status)}</td>
                      <td>${h.changed_by}</td>
                      <td class="small">${h.notes || ''}</td>
                    </tr>`).join('')}</tbody>
                   </table></div>`}
            </div>
          </div>`;

    // Re-enlazar eventos (el DOM se recreó)
    document.getElementById('btnGuardarCabecera')?.addEventListener('click', saveCabecera);
    document.getElementById('btnAbrirEnCaja')?.addEventListener('click', () => {
      if (currentOrder) window.location.href = `pages-caja.html?service_id=${currentOrder.id}`;
    });
    document.getElementById('formAddPart')?.addEventListener('submit', e => { e.preventDefault(); addPart(); });
    document.getElementById('formAddLabor')?.addEventListener('submit', e => { e.preventDefault(); addLabor(); });
    document.getElementById('inputBuscarProducto')?.addEventListener('input', debounce(buscarProductos, 300));
  }

  /** Recarga solo los tabs de ítems sin cerrar el modal */
  async function refreshItems() {
    if (!currentOrder) return;
    try {
      const [pr, lr] = await Promise.all([
        API.taller.parts.list(currentOrder.id),
        API.taller.labor.list(currentOrder.id),
      ]);
      const parts = pr?.data || [];
      const labor = lr?.data || [];

      const tbP = document.getElementById('tbodyParts');
      const tbL = document.getElementById('tbodyLabor');
      if (tbP) tbP.innerHTML = renderPartsRows(parts);
      if (tbL) tbL.innerHTML = renderLaborRows(labor);

      // Actualizar badges de count en tabs
      document.getElementById('tab-partes')?.querySelector('.badge')
        && (document.getElementById('tab-partes').querySelector('.badge').textContent = parts.length);
      document.getElementById('tab-labor')?.querySelector('.badge')
        && (document.getElementById('tab-labor').querySelector('.badge').textContent = labor.length);

      // Refrescar totales (del backend, vía GET de la orden)
      const res = await API.taller.get(currentOrder.id);
      if (res?.success) {
        const d = res.data;
        currentOrder = d;
        const t = parseFloat(d.total || 0);
        const b = parseFloat(d.balance_due || 0);
        const elT = document.getElementById('detTotal');
        const elB = document.getElementById('detBalance');
        if (elT) elT.textContent = fmt(t);
        if (elB) { elB.textContent = fmt(b); elB.className = `fs-5 fw-bold ${b > 0 ? 'text-danger' : 'text-muted'}`; }
      }
    } catch (e) {
      console.error('[Taller] refreshItems:', e);
    }
  }

  // ─────────────────────────────────────────────────────────────
  // 8. TABLA HELPERS (partes y labor)
  // ─────────────────────────────────────────────────────────────
  function renderPartsRows(parts) {
    if (!parts.length) return '<tr><td colspan="7" class="text-center text-muted py-3">Sin partes registradas</td></tr>';
    return parts.map(p => `
            <tr>
              <td>${p.product_name || p.description || '—'}</td>
              <td><small class="text-muted">${p.sku || '—'}</small></td>
              <td class="text-center">${p.quantity}</td>
              <td class="text-end">${fmt(p.unit_price)}</td>
              <td class="text-end"><strong>${fmt(p.line_total)}</strong></td>
              <td class="text-center">
                <span class="badge ${p.item_status === 'installed' ? 'bg-success' : 'bg-secondary'} badge-sm">
                  ${p.item_status || 'pending'}
                </span>
              </td>
              <td class="text-center">
                ${p.item_status !== 'installed'
        ? `<button class="btn btn-xs btn-outline-danger" onclick="Taller.eliminarParte(${p.id})" title="Eliminar">
                         <i class="bi bi-trash"></i>
                       </button>`
        : '<span class="text-muted small">Instalada</span>'}
              </td>
            </tr>`).join('');
  }

  function renderLaborRows(labor) {
    if (!labor.length) return '<tr><td colspan="7" class="text-center text-muted py-3">Sin mano de obra registrada</td></tr>';
    return labor.map(l => `
            <tr>
              <td>${l.description}</td>
              <td><small class="text-muted">${l.technician || '—'}</small></td>
              <td class="text-center">${l.hours || '—'}</td>
              <td class="text-center">${l.quantity}</td>
              <td class="text-end">${fmt(l.unit_price)}</td>
              <td class="text-end"><strong>${fmt(l.line_total)}</strong></td>
              <td class="text-center">
                <button class="btn btn-xs btn-outline-danger" onclick="Taller.eliminarLabor(${l.id})" title="Eliminar">
                  <i class="bi bi-trash"></i>
                </button>
              </td>
            </tr>`).join('');
  }

  // ─────────────────────────────────────────────────────────────
  // 9. GUARDAR CABECERA
  // ─────────────────────────────────────────────────────────────
  async function saveCabecera() {
    if (!currentOrder) return;
    const notas = document.getElementById('editNotas')?.value ?? '';
    const tecId = document.getElementById('editTecnico')?.value || null;

    try {
      const res = await API.taller.update(currentOrder.id, { notes: notas, technician_id: tecId });
      if (res?.success) {
        showToast('Datos guardados', 'success');
        currentOrder.notes = notas;
      } else {
        showToast(`Error: ${res?.message}`, 'error');
      }
    } catch (e) {
      showToast('Error de conexión', 'error');
    }
  }

  // ─────────────────────────────────────────────────────────────
  // 10. CAMBIO DE ESTATUS
  // ─────────────────────────────────────────────────────────────
  function abrirModalEstatus(id, currentStatus) {
    document.getElementById('modalEstatusId').textContent = id;
    const contenedor = document.getElementById('opcionesEstatus');
    if (!contenedor) return;

    const allowed = STATUS_TRANSITIONS[currentStatus] || [];
    if (!allowed.length) {
      contenedor.innerHTML = '<p class="text-muted text-center small py-3">Estado terminal — no hay transiciones disponibles.</p>';
    } else {
      contenedor.innerHTML = allowed.map(s => {
        const isDanger = s === 'cancelled';
        return `<button class="btn ${isDanger ? 'btn-outline-danger' : 'btn-outline-secondary'} text-start w-100 mb-1"
                            onclick="Taller.ejecutarTransicion(${id},'${currentStatus}','${s}')">
                            <i class="bi bi-arrow-right-circle me-2"></i>${STATUS_LABELS[s] || s}
                        </button>`;
      }).join('');
    }

    bsModalEstatus?.show();
  }

  function ejecutarTransicion(id, fromStatus, toStatus) {
    const label = STATUS_LABELS[toStatus] || toStatus;
    const msg = toStatus === 'cancelled'
      ? `¿Confirma CANCELAR la Nota #${id}? El stock de partes ya instaladas será devuelto.`
      : `¿Cambiar Nota #${id} a "${label}"?`;

    confirmar(msg, () => transitionStatus(id, toStatus));
  }

  async function transitionStatus(id, newStatus) {
    bsModalEstatus?.hide();
    try {
      const res = await API.taller.changeStatus(id, newStatus);
      if (res?.success) {
        const label = STATUS_LABELS[newStatus] || newStatus;
        showToast(`Estado cambiado a: <strong>${label}</strong>`, 'success');
        if (newStatus === 'repaired') {
          showToast('✅ Listo para Caja — buscarlo en el módulo de ventas.', 'info');
        }
        loadOrders();
        loadStats();
        // Refrescar modal si está abierto con la misma orden
        if (currentOrder?.id === id) verDetalle(id);
      } else {
        // Manejo de 422: mostrar transiciones permitidas
        const allowed = (res?.allowed || []).map(s => STATUS_LABELS[s] || s);
        const allowedStr = allowed.length ? allowed.join(', ') : 'ninguna';
        showToast(`Transición inválida. Permitidas: <strong>${allowedStr}</strong>`, 'warning');
      }
    } catch (e) {
      console.error('[Taller] transitionStatus:', e);
      showToast('Error de conexión al cambiar estatus', 'error');
    }
  }

  function solicitarCancelacion(id) {
    confirmar(`¿Cancelar la Nota #${id}? Esta acción devolverá el stock de partes instaladas y no puede revertirse.`,
      () => transitionStatus(id, 'cancelled')
    );
  }

  // ─────────────────────────────────────────────────────────────
  // 11. AGREGAR PARTES
  // ─────────────────────────────────────────────────────────────
  let _productSearchTimer = null;
  function debounce(fn, delay) {
    return function (...args) {
      clearTimeout(_productSearchTimer);
      _productSearchTimer = setTimeout(() => fn.apply(this, args), delay);
    };
  }

  async function buscarProductos() {
    const val = document.getElementById('inputBuscarProducto')?.value?.trim();
    const lista = document.getElementById('listaProductosBusqueda');
    if (!lista) return;
    if (!val || val.length < 2) { lista.style.display = 'none'; return; }

    try {
      const res = await apiRequest(`/products?search=${encodeURIComponent(val)}&limit=8`, { method: 'GET' });
      if (!res?.success || !res.data?.length) {
        lista.innerHTML = '<div class="autocomplete-item text-muted small">Sin resultados</div>';
        lista.style.display = 'block';
        return;
      }
      lista.innerHTML = res.data.map(p => `
                <div class="autocomplete-item" onclick="Taller.seleccionarProducto(${p.id},'${(p.name || '').replace(/'/g, "\\'")}',${p.unit_price},${p.unit_cost})">
                  <div class="fw-semibold">${p.name}</div>
                  <div class="small text-muted">SKU: ${p.sku || '—'} &bull; Stock: ${p.stock || 0} &bull; ${fmt(p.unit_price)}</div>
                </div>`).join('');
      lista.style.display = 'block';
    } catch (e) {
      console.error('[Taller] buscarProductos:', e);
    }
  }

  function seleccionarProducto(id, name, price, cost) {
    const elInput = document.getElementById('inputBuscarProducto');
    if (elInput) elInput.value = name;
    const el = { partProductId: id, partDescripcion: name, partPrecio: price, partCosto: cost };
    Object.entries(el).forEach(([k, v]) => {
      const e = document.getElementById(k); if (e) e.value = v;
    });
    const lista = document.getElementById('listaProductosBusqueda');
    if (lista) lista.style.display = 'none';
  }

  async function addPart() {
    if (!currentOrder) return;
    const productId = document.getElementById('partProductId')?.value || null;
    const desc = document.getElementById('partDescripcion')?.value?.trim();
    const qty = parseFloat(document.getElementById('partQty')?.value || 1);
    const price = parseFloat(document.getElementById('partPrecio')?.value || 0);
    const cost = parseFloat(document.getElementById('partCosto')?.value || 0);

    if (!desc && !productId) {
      showToast('Completa la descripción o selecciona un producto del catálogo', 'warning');
      return;
    }

    try {
      const res = await API.taller.parts.add({
        order_id: currentOrder.id,
        product_id: productId ? parseInt(productId) : null,
        description: desc || null,
        quantity: qty,
        unit_price: price,
        unit_cost: cost,
      });

      if (res?.success) {
        showToast('Parte agregada ✓', 'success');
        // Limpiar form
        ['partProductId', 'partDescripcion', 'partQty', 'partPrecio', 'partCosto', 'inputBuscarProducto']
          .forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = el.type === 'number' ? (id === 'partQty' ? 1 : 0) : '';
          });
        const lista = document.getElementById('listaProductosBusqueda');
        if (lista) lista.style.display = 'none';
        refreshItems();
      } else {
        showToast(`Error: ${res?.message}`, 'error');
      }
    } catch (e) {
      showToast('Error de conexión al agregar parte', 'error');
    }
  }

  async function eliminarParte(itemId) {
    confirmar('¿Eliminar esta parte? Si ya fue instalada (stock descontado), el sistema impedirá la operación.', async () => {
      try {
        const res = await API.taller.parts.delete(itemId);
        if (res?.success) {
          showToast('Parte eliminada', 'success');
          refreshItems();
        } else {
          showToast(`No se pudo eliminar: ${res?.message}`, 'warning');
        }
      } catch (e) {
        showToast('Error de conexión', 'error');
      }
    });
  }

  // ─────────────────────────────────────────────────────────────
  // 12. AGREGAR MANO DE OBRA
  // ─────────────────────────────────────────────────────────────
  async function addLabor() {
    if (!currentOrder) return;
    const desc = document.getElementById('laborDesc')?.value?.trim();
    const tech = document.getElementById('laborTecnico')?.value?.trim() || null;
    const hours = parseFloat(document.getElementById('laborHoras')?.value || 0) || null;
    const qty = parseFloat(document.getElementById('laborQty')?.value || 1);
    const price = parseFloat(document.getElementById('laborPrecio')?.value || 0);

    if (!desc) { showToast('La descripción del trabajo es obligatoria', 'warning'); return; }

    try {
      const res = await API.taller.labor.add({
        order_id: currentOrder.id,
        description: desc,
        technician: tech,
        hours,
        quantity: qty,
        unit_price: price,
      });

      if (res?.success) {
        showToast('Mano de obra agregada ✓', 'success');
        ['laborDesc', 'laborTecnico', 'laborHoras', 'laborQty', 'laborPrecio']
          .forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
        refreshItems();
      } else {
        showToast(`Error: ${res?.message}`, 'error');
      }
    } catch (e) {
      showToast('Error de conexión', 'error');
    }
  }

  async function eliminarLabor(itemId) {
    confirmar('¿Eliminar este ítem de mano de obra?', async () => {
      try {
        const res = await API.taller.labor.delete(itemId);
        if (res?.success) {
          showToast('Ítem eliminado', 'success');
          refreshItems();
        } else {
          showToast(`Error: ${res?.message}`, 'error');
        }
      } catch (e) {
        showToast('Error de conexión', 'error');
      }
    });
  }

  // ─────────────────────────────────────────────────────────────
  // 13. NUEVA ORDEN
  // ─────────────────────────────────────────────────────────────
  async function cargarClientes() {
    try {
      const res = await apiRequest('/customers', { method: 'GET' });
      clientesCache = res?.data || [];
    } catch (e) { console.error('[Taller] cargarClientes:', e); }
  }

  function initBuscadorCliente() {
    const input = document.getElementById('buscadorCliente');
    const lista = document.getElementById('listaResultados');
    if (!input || !lista) return;

    input.addEventListener('input', function () {
      const val = this.value.toLowerCase().trim();
      lista.innerHTML = '';
      if (!val) { lista.style.display = 'none'; return; }

      const found = clientesCache.filter(c =>
        `${c.first_name} ${c.last_name}`.toLowerCase().includes(val) ||
        (c.phone && c.phone.includes(val))
      ).slice(0, 6);

      if (found.length) {
        found.forEach(c => {
          const div = document.createElement('div');
          div.className = 'autocomplete-item';
          div.innerHTML = `<div class="fw-semibold">${c.first_name} ${c.last_name}</div>
                                     <div class="small text-muted"><i class="bi bi-telephone me-1"></i>${c.phone || 'Sin teléfono'}</div>`;
          div.onclick = () => seleccionarCliente(c);
          lista.appendChild(div);
        });
        lista.style.display = 'block';
      } else {
        lista.style.display = 'none';
      }
    });

    document.addEventListener('click', e => {
      if (e.target !== input) lista.style.display = 'none';
    });
  }

  function seleccionarCliente(c) {
    document.getElementById('idCliente').value = c.id;
    document.getElementById('buscadorCliente').style.display = 'none';
    const icon = document.querySelector('.search-icon');
    if (icon) icon.style.display = 'none';
    document.getElementById('nombreClienteSel').textContent = `${c.first_name} ${c.last_name}`;
    document.getElementById('telefonoClienteSel').textContent = c.phone || '';
    document.getElementById('clienteSeleccionadoInfo').style.display = 'block';
    document.getElementById('listaResultados').style.display = 'none';
  }

  function limpiarCliente() {
    document.getElementById('idCliente').value = '';
    document.getElementById('clienteSeleccionadoInfo').style.display = 'none';
    const input = document.getElementById('buscadorCliente');
    input.style.display = 'block';
    input.value = '';
    input.focus();
    const icon = document.querySelector('.search-icon');
    if (icon) icon.style.display = 'block';
  }

  function agregarEquipoForm() {
    contadorEquipos++;
    const n = contadorEquipos;
    const div = document.createElement('div');
    div.className = 'equipo-card card mb-3 p-3';
    div.id = `equipo-${n}`;
    div.innerHTML = `
          <div class="d-flex justify-content-between align-items-center mb-3">
            <h6 class="fw-bold mb-0"><i class="bi bi-laptop me-2"></i>Equipo #${n}</h6>
            ${n > 1 ? `<button type="button" class="btn btn-outline-danger btn-sm"
                onclick="document.getElementById('equipo-${n}').remove()">
                <i class="bi bi-trash"></i> Quitar</button>` : ''}
          </div>
          <div class="row g-2">
            <div class="col-md-4">
              <label class="form-label small">Tipo *</label>
              <select class="form-select form-select-sm tipo-equipo" required>
                <option>Laptop</option><option>PC</option><option>Impresora</option>
                <option>Tablet</option><option>Consola</option><option>Otro</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small">Marca</label>
              <input type="text" class="form-control form-control-sm marca" placeholder="Dell, HP, Lenovo...">
            </div>
            <div class="col-md-4">
              <label class="form-label small">Modelo</label>
              <input type="text" class="form-control form-control-sm modelo">
            </div>
            <div class="col-md-4">
              <label class="form-label small">Color</label>
              <input type="text" class="form-control form-control-sm color">
            </div>
            <div class="col-md-4">
              <label class="form-label small">Estado al recibir *</label>
              <select class="form-select form-select-sm estado-equipo">
                <option>Encendido</option><option>Apagado</option>
                <option>No enciende</option><option>Mojado</option><option>Pantalla Rota</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small">Accesorios</label>
              <input type="text" class="form-control form-control-sm accesorios" placeholder="Cargador, funda...">
            </div>
            <div class="col-12">
              <label class="form-label small">Problema Reportado *</label>
              <textarea class="form-control form-control-sm falla" rows="2" required
                placeholder="Describe el problema que reporta el cliente"></textarea>
            </div>
          </div>`;
    document.getElementById('contenedorEquipos')?.appendChild(div);
  }

  async function createOrder() {
    const idCliente = document.getElementById('idCliente')?.value;
    if (!idCliente) {
      showToast('Selecciona un cliente de la lista', 'warning');
      document.getElementById('buscadorCliente')?.focus();
      return;
    }

    const notas = document.getElementById('notasNuevoServicio')?.value?.trim() || null;

    try {
      const res = await API.taller.create({ customer_id: parseInt(idCliente), notes: notas });
      if (!res?.success) { showToast(`Error: ${res?.message}`, 'error'); return; }

      const newId = res.id;

      // Registrar equipos como parts (service_items)
      const cards = document.querySelectorAll('.equipo-card');
      for (const card of cards) {
        await API.taller.parts.add({
          order_id: newId,
          device_type: card.querySelector('.tipo-equipo')?.value || 'Otro',
          device_brand: card.querySelector('.marca')?.value || null,
          device_model: card.querySelector('.modelo')?.value || null,
          device_color: card.querySelector('.color')?.value || null,
          device_condition: card.querySelector('.estado-equipo')?.value || null,
          accessories: card.querySelector('.accesorios')?.value || null,
          reported_issue: card.querySelector('.falla')?.value || '',
        }).catch(e => console.warn('[Taller] addPart device:', e));
      }

      showToast(`✅ Nota de Servicio <strong>#${newId}</strong> creada`, 'success');

      // Reset form
      document.getElementById('formNuevo')?.reset();
      document.getElementById('idCliente').value = '';
      document.getElementById('clienteSeleccionadoInfo').style.display = 'none';
      document.getElementById('buscadorCliente').style.display = 'block';
      document.getElementById('contenedorEquipos').innerHTML = '';
      contadorEquipos = 0;
      agregarEquipoForm();

      // Ir a la lista
      document.getElementById('lista-tab')?.click();
      loadOrders();
      loadStats();

    } catch (e) {
      console.error('[Taller] createOrder:', e);
      showToast('Error de conexión al crear la orden', 'error');
    }
  }

  // ─────────────────────────────────────────────────────────────
  // 14. PROVEEDOR EXTERNO
  // ─────────────────────────────────────────────────────────────
  const PROVEEDOR_ABREV = { 'SR DIGITAL': 'SR', 'Jesus Imp': 'Jesus', 'Plaza': 'Plaza' };

  function renderBadgeExterno(id, proveedor, estatusExt) {
    const abrev = proveedor ? (PROVEEDOR_ABREV[proveedor] || proveedor.slice(0, 4)) : 'NC';
    const clsMap = {
      por_enviar: 'badge-por-enviar',
      con_proveedor: 'badge-con-proveedor',
    };
    const cls = proveedor && estatusExt ? (clsMap[estatusExt] || 'badge-en-negocio') : 'badge-en-negocio';
    return `<span class="badge-proveedor ${cls}" style="cursor:pointer"
                    onclick="Taller.abrirModalProveedor(${id})"
                    title="${proveedor ? proveedor + ' · ' + estatusExt : 'En negocio'}">${abrev}</span>`;
  }

  let _idProveedorActivo = null;
  function abrirModalProveedor(id) {
    _idProveedorActivo = id;
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('modalProveedorExterno'));
    modal.show();
  }

  async function actualizarProveedorExterno(proveedor, estatusExt) {
    bootstrap.Modal.getInstance(document.getElementById('modalProveedorExterno'))?.hide();
    if (!_idProveedorActivo) return;
    try {
      const res = await API.taller.update(_idProveedorActivo, {
        external_provider: proveedor,
        external_status: estatusExt,
      });
      if (res?.success) { showToast('Proveedor actualizado', 'success'); loadOrders(); }
      else { showToast(`Error: ${res?.message}`, 'error'); }
    } catch (e) { showToast('Error de conexión', 'error'); }
  }

  // ─────────────────────────────────────────────────────────────
  // 15. FILTROS HELPERS
  // ─────────────────────────────────────────────────────────────
  function limpiarFiltros() {
    ['filtroEstatus', 'filtroFechaDesde', 'filtroFechaHasta', 'filtroBusqueda']
      .forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
    currentPage = 1;
    loadOrders();
  }

  function irPagina(page) {
    currentPage = page;
    loadOrders();
  }

  // ─────────────────────────────────────────────────────────────
  // 16. API PÚBLICA — window.Taller
  // ─────────────────────────────────────────────────────────────
  window.Taller = {
    // Lista
    irPagina,
    // Detalle
    verDetalle,
    // Estatus
    abrirModalEstatus,
    ejecutarTransicion,
    solicitarCancelacion,
    // Items
    eliminarParte,
    eliminarLabor,
    seleccionarProducto,
    // Cliente
    limpiarCliente,
    // Proveedor externo
    abrirModalProveedor,
    actualizarProveedorExterno,
  };

  // ─────────────────────────────────────────────────────────────
  // ARRANQUE
  // ─────────────────────────────────────────────────────────────
  document.addEventListener('DOMContentLoaded', init);

})();
