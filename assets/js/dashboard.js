/**
 * NeoCode POS — Módulo Dashboard  v1.0.0 — Slice 10
 * assets/js/dashboard.js
 *
 * ✔ API.dashboard.all() como carga inicial, fallback a APIs individuales
 * ✔ KPI Cards: ingresos brutos, margen neto, equipos en taller + crecimiento %
 * ✔ Chart.js — línea de tendencia de profit (últimos 6 meses)
 * ✔ Chart.js — funnel de taller (barras por estado)
 * ✔ Alertas de stock bajo (productos con existencia ≤ stock_min)
 * ✔ Filtrado CEO: <select id="selectSucursal"> refresca todos los widgets
 * ✔ Clima Open-Meteo (sin API key)
 * ✔ Noticias RSS2JSON (5 fuentes reales + fallback estático)
 * ✔ Clientes frecuentes / VIP
 * ✔ Reloj + fecha en tiempo real
 * ✔ Auth.checkSession() + Auth.initUserUI()
 * Requiere: api.js, auth.js, Bootstrap 5, Chart.js
 */
const Dashboard = (() => {
    'use strict';

    // ── Estado ────────────────────────────────────────────────────
    let chartProfit  = null;
    let chartTaller  = null;
    let sucursalActiva = null;   // null = todas; valor = id de sucursal seleccionada (CEO)

    // ── Helpers ───────────────────────────────────────────────────
    const qs   = id  => document.getElementById(id);
    const txt  = (id, v)  => { const e = qs(id); if (e) e.textContent = v; };
    const html = (id, v)  => { const e = qs(id); if (e) e.innerHTML   = v; };
    const fmt  = n   => '$' + parseFloat(n || 0).toLocaleString('es-MX', {
        minimumFractionDigits: 2, maximumFractionDigits: 2,
    });

    function escapeHtml(t) {
        if (!t) return '';
        const d = document.createElement('div');
        d.textContent = t;
        return d.innerHTML;
    }

    // ── Reloj y Fecha ─────────────────────────────────────────────
    function _tickClock() {
        const now      = new Date();
        const hora     = now.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        const fechaLarga = now.toLocaleDateString('es-MX', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
        const fechaCorta = now.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
        const diaSemana  = now.toLocaleDateString('es-MX', { weekday: 'long' });

        txt('clockWidget',  hora);
        txt('bigClock',     hora);
        txt('headerTime',   hora);
        txt('dateWidget',   fechaCorta);
        txt('dayWidget',    diaSemana);
        txt('bigDate',      fechaLarga);
        txt('headerDate',   fechaCorta);
    }

    // ── Carga Principal (dashboard.php) ───────────────────────────
    async function cargarDashboard() {
        try {
            const params = sucursalActiva ? { sucursal_id: sucursalActiva } : {};
            const res = await API.get('/dashboard', params);

            if (!res?.success) {
                console.warn('[Dashboard] dashboard.php sin éxito, usando fallback:', res?.message);
                await _cargarFallback();
                return;
            }

            const d = res.data || {};

            _renderKpi(d.kpi           || {});
            _renderStats(d.stats       || {});
            _renderUltimasVentas(d.ultimas_ventas || []);
            if (d.trend)        _renderChartProfit(d.trend);
            if (d.taller_funnel) _renderChartTaller(d.taller_funnel);
            _renderStockAlertas(d.stock_alerts || []);

        } catch (e) {
            console.error('[Dashboard] cargarDashboard:', e);
            await _cargarFallback();
        }
    }

    // ── Fallback: APIs individuales ───────────────────────────────
    async function _cargarFallback() {
        // Lanzar en paralelo todo lo que podamos
        const [clRes, prRes, venRes, cajRes, prodRes, tallRes] = await Promise.allSettled([
            API.get('/clientes'),
            API.get('/proveedores'),
            API.get('/notas'),
            API.get('/caja', { action: 'resumen-pagos' }),
            API.get('/productos'),
            API.get('/service_orders'),
        ]);

        // Clientes
        if (clRes.status === 'fulfilled' && clRes.value?.data)
            txt('statClientes', clRes.value.data.length);

        // Proveedores
        if (prRes.status === 'fulfilled' && prRes.value?.data)
            txt('statProveedores', prRes.value.data.length);

        // Ventas hoy + tabla
        if (venRes.status === 'fulfilled' && venRes.value?.data) {
            const ventas = venRes.value.data;
            const hoy    = new Date().toISOString().slice(0, 10);
            const hoyVt  = ventas.filter(v =>
                (v.fecha ?? v.created_at ?? '').startsWith(hoy) && v.estatus !== 'Cancelada'
            );
            const total  = hoyVt.reduce((s, v) => s + parseFloat(v.total || 0), 0);
            txt('statVentasHoy',  fmt(total));
            txt('statNotasHoy',   `${hoyVt.length} notas`);
            _renderUltimasVentas(ventas.slice(0, 5));
        }

        // Caja
        if (cajRes.status === 'fulfilled' && cajRes.value?.success) {
            const d     = cajRes.value;
            const eNeto = parseFloat(d.ingresos_efectivo   || 0) - parseFloat(d.salidas_efectivo   || 0);
            const tNeto = parseFloat(d.ingresos_transferencias || 0) - parseFloat(d.salidas_transferencias || 0);
            const salTot = parseFloat(d.salidas_efectivo || 0) + parseFloat(d.salidas_transferencias || 0);
            txt('statCaja',                fmt(eNeto + tNeto));
            txt('statSalidas',             `${fmt(salTot)} salidas`);
            txt('statEfectivo',            fmt(eNeto));
            txt('statNotasEfectivo',       `Ingresos: ${fmt(d.ingresos_efectivo)}`);
            txt('statTransferencias',      fmt(tNeto));
            txt('statNotasTransferencias', `Ingresos: ${fmt(d.ingresos_transferencias)}`);
        }

        // Productos + stock bajo
        if (prodRes.status === 'fulfilled' && prodRes.value?.data) {
            const prods = prodRes.value.data;
            txt('statProductos', prods.length);
            const bajo = prods.filter(p =>
                (parseInt(p.existencia) || 0) <= (parseInt(p.stock_min) || 5)
            );
            txt('statStockBajo', `${bajo.length} bajo stock`);
            _renderStockAlertas(bajo.slice(0, 10).map(p => ({
                nombre: p.nombre, existencia: p.existencia, stock_min: p.stock_min || 5,
            })));
        }

        // Taller funnel (fallback)
        if (tallRes.status === 'fulfilled' && tallRes.value?.data) {
            const orders = tallRes.value.data;
            const pendiente  = orders.filter(o => (o.status ?? o.estatus) === 'Pendiente').length;
            const reparando  = orders.filter(o => (o.status ?? o.estatus) === 'En Proceso' || (o.status ?? o.estatus) === 'Reparando').length;
            const listo      = orders.filter(o => (o.status ?? o.estatus) === 'Listo'      || (o.status ?? o.estatus) === 'Completado').length;
            _renderChartTaller({ labels: ['Pendiente', 'Reparando', 'Listo'], values: [pendiente, reparando, listo] });
            txt('kpiTaller', orders.filter(o => !['Entregado', 'Cancelado'].includes(o.status ?? o.estatus)).length);
        }
    }

    // ── Render: KPI Cards ─────────────────────────────────────────
    function _renderKpi(kpi) {
        txt('kpiIngresoBruto', fmt(kpi.ingresos_brutos));
        _renderGrowth('kpiIngresoBrutoCrecimiento', kpi.ingresos_brutos_crecimiento);

        txt('kpiMargenNeto', fmt(kpi.margen_neto));
        _renderGrowth('kpiMargenNetoCrecimiento', kpi.margen_neto_crecimiento);

        const tallerEl = qs('kpiTaller');
        if (tallerEl) tallerEl.textContent = kpi.equipos_taller ?? '—';
        _renderGrowth('kpiTallerCrecimiento', kpi.equipos_taller_crecimiento);

        // Propagar a tarjetas legacy si vienen en kpi
        if (kpi.ventas_hoy !== undefined) {
            txt('statVentasHoy', fmt(kpi.ventas_hoy));
            txt('statNotasHoy',  `${kpi.notas_hoy ?? 0} notas`);
        }
    }

    function _renderGrowth(id, pct) {
        const el = qs(id);
        if (!el) return;
        if (pct == null) { el.innerHTML = ''; return; }
        const n   = parseFloat(pct);
        const up  = n >= 0;
        const cls = up ? 'text-success' : 'text-danger';
        const ico = up ? 'bi-arrow-up-short' : 'bi-arrow-down-short';
        el.innerHTML = `<span class="${cls} small fw-semibold"><i class="bi ${ico}"></i>${Math.abs(n).toFixed(1)}%</span>`;
    }

    // ── Render: Stats legacy ──────────────────────────────────────
    function _renderStats(s) {
        if (s.clientes    !== undefined) txt('statClientes',    s.clientes);
        if (s.productos   !== undefined) txt('statProductos',   s.productos);
        if (s.stock_bajo  !== undefined) txt('statStockBajo',   `${s.stock_bajo} bajo stock`);
        if (s.proveedores !== undefined) txt('statProveedores', s.proveedores);
        if (s.caja_total  !== undefined) {
            txt('statCaja',    fmt(s.caja_total));
            txt('statSalidas', `${fmt(s.salidas_total)} salidas`);
        }
        if (s.efectivo_neto !== undefined) {
            txt('statEfectivo',            fmt(s.efectivo_neto));
            txt('statNotasEfectivo',       `Ingresos: ${fmt(s.ingresos_efectivo)}`);
            txt('statTransferencias',      fmt(s.transferencias_neto));
            txt('statNotasTransferencias', `Ingresos: ${fmt(s.ingresos_transferencias)}`);
        }
    }

    // ── Render: Últimas Ventas ────────────────────────────────────
    function _renderUltimasVentas(ventas) {
        const tbody = qs('tablaUltimasVentas');
        if (!tbody) return;
        if (!ventas.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted">No hay ventas registradas</td></tr>';
            return;
        }
        tbody.innerHTML = ventas.map(v => {
            const id      = v.id ?? v.id_notaventa;
            const cliente = escapeHtml(v.cliente ?? v.customer_name ?? v.cliente_nombre ?? '—');
            const est     = v.estatus ?? (
                v.status === 'paid'      ? 'Pagada'   :
                v.status === 'cancelled' ? 'Cancelada': 'Pendiente'
            );
            const estCls  = (est === 'Pagada'    || est === 'paid')      ? 'bg-success' :
                            (est === 'Cancelada' || est === 'cancelled') ? 'bg-danger'  : 'bg-warning';
            const fecha   = v.fecha ?? v.created_at;
            return `<tr>
              <td><strong>#${id}</strong></td>
              <td>${cliente}</td>
              <td class="fw-bold text-success">${fmt(v.total)}</td>
              <td><span class="badge ${estCls}">${escapeHtml(est)}</span></td>
              <td>${fecha ? new Date(fecha).toLocaleDateString('es-MX') : '—'}</td>
            </tr>`;
        }).join('');
    }

    // ── Render: Alertas de Stock ──────────────────────────────────
    function _renderStockAlertas(items) {
        const el = qs('listaStockAlertas');
        if (!el) return;
        if (!items.length) {
            el.innerHTML = '<div class="text-success text-center py-2"><i class="bi bi-check-circle me-1"></i>Sin alertas de stock</div>';
            return;
        }
        el.innerHTML = items.map(p => `
            <div class="d-flex justify-content-between align-items-center border-bottom py-2">
              <span class="small fw-semibold text-truncate me-2" style="max-width:60%">${escapeHtml(p.nombre)}</span>
              <span class="badge ${parseInt(p.existencia) <= 0 ? 'bg-danger' : 'bg-warning text-dark'}">
                ${p.existencia ?? 0} / mín ${p.stock_min ?? 5}
              </span>
            </div>`).join('');
    }

    // ── Chart.js: Tendencia de Profit ─────────────────────────────
    function _renderChartProfit(trend) {
        const canvas = qs('chartProfit');
        if (!canvas || typeof Chart === 'undefined') return;
        if (chartProfit) chartProfit.destroy();
        chartProfit = new Chart(canvas, {
            type: 'line',
            data: {
                labels:   trend.labels || [],
                datasets: [{
                    label:                'Profit neto',
                    data:                 trend.values || [],
                    fill:                 true,
                    tension:              0.4,
                    borderColor:          '#2563eb',
                    backgroundColor:      'rgba(37,99,235,0.10)',
                    pointBackgroundColor: '#2563eb',
                    pointRadius:          4,
                }],
            },
            options: {
                responsive:          true,
                maintainAspectRatio: false,
                plugins: {
                    legend:  { display: false },
                    tooltip: { callbacks: { label: ctx => ' $' + ctx.parsed.y.toLocaleString('es-MX', { minimumFractionDigits: 2 }) } },
                },
                scales: {
                    y: { ticks: { callback: v => '$' + v.toLocaleString('es-MX') }, grid: { color: '#f0f0f0' } },
                    x: { grid: { display: false } },
                },
            },
        });
    }

    // ── Chart.js: Funnel de Taller ────────────────────────────────
    function _renderChartTaller(funnel) {
        const canvas = qs('chartTaller');
        if (!canvas || typeof Chart === 'undefined') return;
        if (chartTaller) chartTaller.destroy();
        chartTaller = new Chart(canvas, {
            type: 'bar',
            data: {
                labels:   funnel.labels || ['Pendiente', 'Reparando', 'Listo'],
                datasets: [{
                    label:           'Equipos',
                    data:            funnel.values || [0, 0, 0],
                    backgroundColor: ['#f59e0b', '#3b82f6', '#10b981'],
                    borderRadius:    6,
                }],
            },
            options: {
                responsive:          true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: '#f0f0f0' } },
                    x: { grid: { display: false } },
                },
            },
        });
    }

    // ── Clima: Open-Meteo ─────────────────────────────────────────
    function _weatherIcon(code) {
        if (code === 0)  return 'bi-sun';
        if (code <= 3)   return 'bi-cloud-sun';
        if (code <= 49)  return 'bi-cloud';
        if (code <= 69)  return 'bi-cloud-rain';
        if (code <= 79)  return 'bi-cloud-snow';
        if (code <= 99)  return 'bi-cloud-lightning-rain';
        return 'bi-cloud';
    }

    function _weatherDesc(code) {
        if (code === 0) return 'Despejado';
        if (code <= 3)  return 'Parcialmente nublado';
        if (code <= 49) return 'Nublado';
        if (code <= 59) return 'Llovizna';
        if (code <= 69) return 'Lluvia';
        if (code <= 79) return 'Nieve';
        if (code <= 99) return 'Tormenta';
        return 'Variable';
    }

    async function cargarClima() {
        try {
            const r = await fetch(
                'https://api.open-meteo.com/v1/forecast?latitude=20.6597&longitude=-103.3496' +
                '&current=temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m&timezone=auto'
            );
            const d = await r.json();
            if (!d.current) throw new Error('sin datos de clima');

            const { temperature_2m: temp, relative_humidity_2m: hum,
                    apparent_temperature: feels, weather_code: code, wind_speed_10m: wind } = d.current;
            const city = 'Guadalajara';
            const ico  = _weatherIcon(code);

            txt('weatherTemp',     `${Math.round(temp)}°C`);
            txt('weatherCity',     city);
            txt('weatherHumidity', `${hum}%`);
            txt('weatherWind',     `${Math.round(wind)} km/h`);
            txt('weatherFeels',    `${Math.round(feels)}°C`);
            txt('weatherDesc',     _weatherDesc(code));
            txt('headerTemp',      `${Math.round(temp)}°C`);
            txt('headerCity',      city);

            const wIco = qs('weatherIcon');
            const hIco = qs('headerWeatherIcon');
            if (wIco) wIco.className = `bi ${ico} weather-icon`;
            if (hIco) hIco.className = `bi ${ico} text-warning me-2`;
        } catch (e) {
            txt('weatherCity', 'No disponible');
            txt('weatherTemp', '--°C');
            txt('headerCity',  'Sin datos');
        }
    }

    // ── Noticias RSS ─────────────────────────────────────────────
    async function cargarNoticias() {
        const fuentes = [
            { url: 'https://api.rss2json.com/v1/api.json?rss_url=https://www.infobae.com/arc/outboundfeeds/rss/',        nombre: 'Infobae ARG' },
            { url: 'https://api.rss2json.com/v1/api.json?rss_url=https://www.infobae.com/arc/outboundfeeds/mexico/rss/', nombre: 'Infobae MEX' },
            { url: 'https://api.rss2json.com/v1/api.json?rss_url=https://www.ole.com.ar/rss/ultimas-noticias/',          nombre: 'Olé Fútbol'  },
            { url: 'https://api.rss2json.com/v1/api.json?rss_url=https://www.fifa.com/rss/index.xml',                    nombre: 'Mundial'     },
            { url: 'https://api.rss2json.com/v1/api.json?rss_url=https://www.eleconomista.com.mx/rss/mercados.xml',      nombre: 'Inversiones' },
        ];

        const resultados = await Promise.allSettled(
            fuentes.map(f => fetch(f.url).then(r => r.json().then(d => ({ ...d, _fuente: f.nombre }))))
        );

        const noticias = [];
        resultados.forEach(r => {
            if (r.status !== 'fulfilled' || r.value.status !== 'ok') return;
            const item = r.value.items?.[0];
            if (!item) return;
            const diffH = (Date.now() - new Date(item.pubDate)) / 3_600_000;
            noticias.push({
                titulo: item.title,
                fuente: r.value._fuente,
                url:    item.link,
                tiempo: diffH < 1 ? 'Hace minutos' : diffH < 24 ? `Hace ${Math.floor(diffH)}h` : 'Ayer',
            });
        });

        if (!noticias.length) {
            noticias.push(
                { titulo: 'NVIDIA RTX 5090: el doble de rendimiento con DLSS 4',       fuente: "Tom's Hardware",   url: 'https://tomshardware.com',     tiempo: 'Hoy'          },
                { titulo: 'Apple Intelligence llega a México con iOS 18.3',             fuente: 'Apple Newsroom',   url: 'https://apple.com/newsroom',   tiempo: 'Hoy'          },
                { titulo: 'Samsung Galaxy S25 Ultra: cámara 200MP y Galaxy AI',         fuente: 'Android Authority',url: 'https://androidauthority.com', tiempo: 'Ayer'         },
                { titulo: 'Microsoft Copilot controla tu PC por voz',                   fuente: 'Windows Central',  url: 'https://windowscentral.com',   tiempo: 'Esta semana'  },
                { titulo: 'Starlink supera los 5 millones de usuarios globales',         fuente: 'SpaceNews',        url: 'https://spacenews.com',        tiempo: 'Esta semana'  },
            );
        }

        const container = qs('newsContainer');
        if (container) container.innerHTML = noticias.slice(0, 5).map(n => `
            <div class="news-card card mb-2 border-0 shadow-sm">
              <div class="card-body py-2 px-3">
                <a href="${escapeHtml(n.url)}" target="_blank" rel="noopener" class="text-decoration-none">
                  <h6 class="mb-1 text-dark" style="font-size:.9rem;line-height:1.3">${escapeHtml(n.titulo)}</h6>
                </a>
                <small class="text-muted">
                  <span class="badge bg-light text-secondary me-1">${escapeHtml(n.fuente)}</span>
                  <i class="bi bi-clock me-1"></i>${escapeHtml(n.tiempo)}
                </small>
              </div>
            </div>`).join('');
    }

    // ── Clientes VIP ─────────────────────────────────────────────
    async function cargarClientesVIP() {
        const container = qs('clientesVIPContainer');
        try {
            const res = await API.get('/clientes-frecuentes', { action: 'top-clientes', dias: 30 });
            if (!container) return;
            if (!res?.success || !res.data?.length) {
                container.innerHTML = '<div class="text-center text-muted py-3"><i class="bi bi-inbox" style="font-size:2rem"></i><div>No hay clientes frecuentes aún</div></div>';
                return;
            }
            container.innerHTML = res.data.slice(0, 5).map(c => `
                <div class="border-bottom py-2">
                  <div class="d-flex justify-content-between align-items-start">
                    <div class="flex-grow-1">
                      <div class="d-flex align-items-center mb-1">
                        <span class="badge ${escapeHtml(c.badge_class)} me-2" style="font-size:.7rem">${escapeHtml(c.icono)} ${escapeHtml(c.categoria)}</span>
                        <strong style="font-size:.9rem">${escapeHtml(c.nombre)} ${escapeHtml(c.apellido_p || '')}</strong>
                      </div>
                      <div class="small text-muted">
                        <i class="bi bi-bag-check me-1"></i>${c.total_compras} compras
                        <span class="mx-1">•</span>
                        <i class="bi bi-cash me-1"></i>${fmt(c.total_gastado)}
                      </div>
                      <div class="small text-muted"><i class="bi bi-clock me-1"></i>Hace ${c.dias_sin_comprar} días</div>
                    </div>
                    <button class="btn btn-sm btn-outline-success"
                            onclick="Dashboard.contactarCliente(${c.id_cliente},'${escapeHtml(c.tel1 || '')}','${escapeHtml(c.nombre)}')"
                            title="WhatsApp">
                      <i class="bi bi-whatsapp"></i>
                    </button>
                  </div>
                </div>`).join('');
        } catch (e) {
            if (container) container.innerHTML = '<div class="text-center text-danger py-3"><i class="bi bi-exclamation-triangle"></i><div>Error al cargar clientes</div></div>';
        }
    }

    function contactarCliente(idCliente, telefono, nombre) {
        const msg = encodeURIComponent(
            `Hola ${nombre}, ¿cómo estás? Te contactamos de Neocode para ver si necesitas algo. ¡Estamos para servirte!`
        );
        window.open(`https://wa.me/52${telefono}?text=${msg}`, '_blank');
        _registrarSeguimiento(idCliente, 'WhatsApp', `Contacto vía WhatsApp al ${telefono}`);
    }

    async function _registrarSeguimiento(idCliente, tipo, notas) {
        try {
            await API.post('/clientes-frecuentes', { action: 'guardar-seguimiento' },
                { id_cliente: idCliente, tipo, notas });
        } catch (e) { /* silent */ }
    }

    // ── CEO: Selector de Sucursales ───────────────────────────────
    async function _initCeoSelector() {
        const user = Auth.getUser();
        if (!user || user.rol?.toLowerCase() !== 'ceo') return;

        // Mostrar indicador de sucursal en header
        const ind = qs('sucursalIndicator');
        if (ind) {
            ind.style.removeProperty('display');
            ind.classList.remove('d-none');
            ind.classList.add('d-lg-block');
        }

        // Mostrar el bloque de filtro CEO en el dashboard
        const bloque = qs('ceoBranchFilter');
        if (bloque) bloque.classList.remove('d-none');

        try {
            const res = await API.get('/sucursales');
            if (!res?.success || !res.data) return;

            const actual   = Auth.getSucursal?.() || {};

            // Modal de cambio rápido
            const lista = qs('listaSucursales');
            if (lista) {
                lista.innerHTML = res.data.filter(s => s.activa).map(s => `
                    <button class="btn btn-lg ${s.id_sucursal === actual.id ? 'btn-primary' : 'btn-outline-primary'}"
                            onclick="Dashboard.cambiarSucursal(${s.id_sucursal},'${escapeHtml(s.nombre)}')"
                            ${s.id_sucursal === actual.id ? 'disabled' : ''}>
                      <i class="bi bi-${s.id_sucursal === 1 ? 'building-fill' : 'shop'} me-2"></i>
                      ${escapeHtml(s.nombre)}
                      ${s.id_sucursal === actual.id ? '<span class="badge bg-white text-primary ms-2">Actual</span>' : ''}
                    </button>`).join('');
            }

            // <select> inline en el dashboard (CEO filter)
            const selector = qs('selectSucursal');
            if (selector) {
                selector.innerHTML =
                    '<option value="">— Todas las sucursales —</option>' +
                    res.data.filter(s => s.activa).map(s =>
                        `<option value="${s.id_sucursal}">${escapeHtml(s.nombre)}</option>`
                    ).join('');

                selector.value = sucursalActiva || '';

                selector.addEventListener('change', e => {
                    sucursalActiva = e.target.value || null;
                    const selTxt = e.target.options[e.target.selectedIndex].text;
                    txt('sucursalNombre', sucursalActiva ? selTxt : 'Todas');
                    cargarDashboard();
                });
            }
        } catch (e) {
            console.error('[Dashboard] _initCeoSelector:', e);
        }
    }

    function cambiarSucursal(id, nombre) {
        Auth.setSucursal?.(id, nombre);
        bootstrap.Modal.getInstance(qs('modalCambiarSucursal'))?.hide();
        sucursalActiva = id;
        txt('sucursalNombre', nombre);
        cargarDashboard();
    }

    // ── Boot ──────────────────────────────────────────────────────
    async function init() {
        // 1. Auth guard
        await Auth.checkSession();
        Auth.initUserUI();

        // 2. Nombre de bienvenida
        const user = Auth.getUser();
        if (user) txt('welcomeName', user.nombre?.split(' ')[0] ?? 'Usuario');

        // 3. Reloj
        _tickClock();
        setInterval(_tickClock, 1000);

        // 4. CEO selector (antes de cargar para que sucursalActiva esté listo)
        await _initCeoSelector();

        // 5. Carga principal + widgets externos en paralelo
        cargarDashboard();
        cargarClima();
        cargarNoticias();
        cargarClientesVIP();
    }

    document.addEventListener('DOMContentLoaded', init);

    return { cargarDashboard, cambiarSucursal, contactarCliente };
})();
