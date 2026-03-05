// ============================================================
// NeoCode POS — API Client (Slice 7)
// File    : assets/js/api.js   Version : 3.0.0
//
// MIGRATION NOTES (v2 → v3):
//   ✗ Removed: Authorization: Bearer header injection
//   ✗ Removed: localStorage / sessionStorage token reads
//   ✓ Added:   credentials: 'include' on every fetch
//   ✓ Added:   401 → silent redirect (no alert) to protect UX
//   ✓ Added:   403 → show message then redirect
//   ✓ Added:   429 → toast warning, no redirect
//   ✓ Kept:    buildApiUrl, API.* shorthand methods (updated)
//   ✓ Kept:    fetchConAuth as named alias for compatibility
// ============================================================

'use strict';

// ── Base URL ────────────────────────────────────────────────
const API_BASE_URL = (
    window.location.hostname === 'localhost' ||
    window.location.hostname === '127.0.0.1' ||
    window.location.hostname.startsWith('192.168.')
) ? 'api' : 'https://neocode.com.mx/Sistemaneo/api';

// ── Anti-loop guard for 401 redirect ────────────────────────
let _sessionExpiredRedirecting = false;

// ── URL builder ─────────────────────────────────────────────
// /resource/123/action → resource.php?id=123&action=action
// /resource/action     → resource.php?action=action
// /resource            → resource.php
function buildApiUrl(endpoint, extraParams = {}) {
    const parts = endpoint.replace(/^\//, '').split('/');
    const resource = parts[0];
    const rest = parts.slice(1);
    let url = `${API_BASE_URL}/${resource}.php`;
    const qp = new URLSearchParams();

    if (rest.length > 0) {
        const first = rest[0];
        if (!isNaN(first) && first !== '') {
            qp.set('id', first);
            if (rest.length > 1) qp.set('action', rest[1]);
        } else {
            qp.set('action', first);
        }
    }

    for (const [k, v] of Object.entries(extraParams)) {
        if (v !== null && v !== undefined) qp.set(k, v);
    }

    const qs = qp.toString();
    return qs ? `${url}?${qs}` : url;
}

// ── Core fetch wrapper ───────────────────────────────────────
// All requests carry credentials: 'include' so the browser
// automatically sends the neocode_session HttpOnly cookie.
// No token header is injected — session is cookie-based.
async function apiRequest(endpoint, options = {}) {
    if (_sessionExpiredRedirecting) return null;

    const url = buildApiUrl(endpoint);
    const config = {
        ...options,
        credentials: 'include',          // ← ALWAYS send session cookie
        headers: {
            'Content-Type': 'application/json',
            ...(options.headers || {}),
        },
    };

    try {
        const response = await fetch(url, config);

        // ── 401 Unauthorized: cookie expired / invalid ──────────
        if (response.status === 401 && !endpoint.includes('login')) {
            if (!_sessionExpiredRedirecting) {
                _sessionExpiredRedirecting = true;
                // Wipe local UI state (no token to remove — cookie is HttpOnly)
                localStorage.removeItem('neocode_user');
                sessionStorage.removeItem('neocode_user');
                window.location.href = 'pages-login.html';
            }
            return null;
        }

        // ── 403 Forbidden: role / IP block ─────────────────────
        if (response.status === 403 && !endpoint.includes('login')) {
            if (!_sessionExpiredRedirecting) {
                _sessionExpiredRedirecting = true;
                let msg = 'Acceso denegado.';
                try { const d = await response.clone().json(); msg = d.message || msg; } catch (_) { }
                showToast(msg, 'error');
                setTimeout(() => { window.location.href = 'pages-login.html'; }, 2000);
            }
            return null;
        }

        // ── 429 Rate limit ──────────────────────────────────────
        if (response.status === 429) {
            showToast('Demasiadas solicitudes. Espere un momento e intente de nuevo.', 'warning');
            return { success: false, message: 'Rate limit excedido' };
        }

        // ── Parse JSON ──────────────────────────────────────────
        let data;
        try { data = await response.json(); } catch (_) { data = {}; }
        return data;

    } catch (err) {
        console.error('[NeoCode API] Network error:', err);
        return { success: false, message: 'Error de conexión con el servidor.' };
    }
}

// ── fetchConAuth — kept as legacy alias ─────────────────────
// Before: injected Authorization: Bearer. Now: just calls apiRequest.
// This keeps ALL existing pages that call fetchConAuth() working.
async function fetchConAuth(url, options = {}) {
    if (_sessionExpiredRedirecting) return null;
    const config = {
        ...options,
        credentials: 'include',
        headers: {
            'Content-Type': 'application/json',
            ...(options.headers || {}),
        },
    };
    // Remove any stale Authorization header callers may have built
    delete config.headers['Authorization'];

    try {
        const response = await fetch(url, config);
        if (response.status === 401) {
            if (!_sessionExpiredRedirecting) {
                _sessionExpiredRedirecting = true;
                localStorage.removeItem('neocode_user');
                sessionStorage.removeItem('neocode_user');
                window.location.href = 'pages-login.html';
            }
            return null;
        }
        if (response.status === 403) {
            if (!_sessionExpiredRedirecting) {
                _sessionExpiredRedirecting = true;
                let msg = 'Acceso denegado.';
                try { const d = await response.clone().json(); msg = d.message || msg; } catch (_) { }
                showToast(msg, 'error');
                setTimeout(() => { window.location.href = 'pages-login.html'; }, 2000);
            }
            return null;
        }
        return response;
    } catch (err) {
        console.error('[NeoCode fetchConAuth] Error:', err);
        return null;
    }
}

// ── getAuthHeaders — kept as no-op for legacy compat ────────
// Previously returned { Authorization: 'Bearer ...' }.
// Now returns just Content-Type — auth is handled by cookie.
function getAuthHeaders() {
    return { 'Content-Type': 'application/json' };
}

// ── Toast notification (non-blocking, no alert()) ────────────
function showToast(message, type = 'info') {
    // Remove any existing toast
    document.querySelector('.nc-toast')?.remove();

    const colors = {
        info: '#1e3a5f', error: '#991b1b', warning: '#92400e', success: '#166534',
    };
    const icons = { info: 'ℹ️', error: '❌', warning: '⚠️', success: '✅' };

    const toast = document.createElement('div');
    toast.className = 'nc-toast';
    toast.style.cssText = `
    position:fixed;top:20px;right:20px;z-index:99999;
    background:${colors[type] || colors.info};color:#fff;
    padding:12px 20px;border-radius:10px;font-size:14px;font-family:inherit;
    box-shadow:0 4px 20px rgba(0,0,0,.25);display:flex;align-items:center;gap:8px;
    max-width:360px;animation:ncToastIn .25s ease;
  `;
    toast.innerHTML = `<span>${icons[type] || ''}</span><span>${message}</span>`;

    if (!document.getElementById('nc-toast-style')) {
        const st = document.createElement('style');
        st.id = 'nc-toast-style';
        st.textContent = `@keyframes ncToastIn{from{transform:translateX(120%);opacity:0}to{transform:translateX(0);opacity:1}}`;
        document.head.appendChild(st);
    }

    document.body.appendChild(toast);
    setTimeout(() => toast.remove(), 4000);
}

// ── Shorthand API object ────────────────────────────────────
const API = {
    get: (endpoint, params) => apiRequest(endpoint, { method: 'GET' }),
    post: (endpoint, data) => apiRequest(endpoint, { method: 'POST', body: JSON.stringify(data) }),
    put: (endpoint, data) => apiRequest(endpoint, { method: 'PUT', body: JSON.stringify(data) }),
    delete: (endpoint) => apiRequest(endpoint, { method: 'DELETE' }),

    // ── Slice 1-2: Legacy endpoint aliases ──────────────────
    clientes: {
        list: () => API.get('/clientes'),
        get: (id) => API.get(`/clientes/${id}`),
        create: (d) => API.post('/clientes', d),
        update: (id, d) => API.put(`/clientes/${id}`, d),
        delete: (id) => API.delete(`/clientes/${id}`),
    },
    productos: {
        list: () => API.get('/productos'),
        get: (id) => API.get(`/productos/${id}`),
        create: (d) => API.post('/productos', d),
        update: (id, d) => API.put(`/productos/${id}`, d),
        delete: (id) => API.delete(`/productos/${id}`),
    },
    proveedores: {
        list: () => API.get('/proveedores'),
        get: (id) => API.get(`/proveedores/${id}`),
        create: (d) => API.post('/proveedores', d),
        update: (id, d) => API.put(`/proveedores/${id}`, d),
        delete: (id) => API.delete(`/proveedores/${id}`),
    },
    sucursales: {
        list: () => API.get('/sucursales'),
        get: (id) => API.get(`/sucursales/${id}`),
        create: (d) => API.post('/sucursales', d),
        update: (id, d) => API.put(`/sucursales/${id}`, d),
        delete: (id) => API.delete(`/sucursales/${id}`),
    },
    usuarios: {
        list: () => API.get('/usuarios'),
        get: (id) => API.get(`/usuarios/${id}`),
        create: (d) => API.post('/usuarios', d),
        update: (id, d) => API.put(`/usuarios/${id}`, d),
        delete: (id) => API.delete(`/usuarios/${id}`),
        login: (creds) => API.post('/usuarios/login', creds),
        logout: () => API.post('/usuarios/logout', {}),
        verificar: () => API.get('/usuarios/verificar'),
    },

    // ── Slice 3: Service Orders (Taller) ────────────────────
    taller: {
        list: (params = {}) => {
            const qs = new URLSearchParams(
                Object.fromEntries(Object.entries(params).filter(([, v]) => v != null && v !== ''))
            ).toString();
            return apiRequest(`/service_orders${qs ? '?' + qs : ''}`, { method: 'GET' });
        },
        get: (id) => apiRequest(`/service_orders?id=${id}`, { method: 'GET' }),
        create: (d) => apiRequest('/service_orders', { method: 'POST', body: JSON.stringify(d) }),
        update: (id, d) => apiRequest(`/service_orders?id=${id}`, { method: 'PUT', body: JSON.stringify(d) }),
        delete: (id) => apiRequest(`/service_orders?id=${id}`, { method: 'DELETE' }),
        // Transición de estado (state machine)
        changeStatus: (id, status, notes = '') =>
            apiRequest(`/service_orders?id=${id}&action=status`, {
                method: 'PUT',
                body: JSON.stringify({ status, notes }),
            }),
        // Items: partes y mano de obra
        parts: {
            list: (orderId) => apiRequest(`/service_items?order_id=${orderId}&type=parts`, { method: 'GET' }),
            add: (d) => apiRequest('/service_items?type=parts', { method: 'POST', body: JSON.stringify(d) }),
            update: (id, d) => apiRequest(`/service_items?id=${id}&type=parts`, { method: 'PUT', body: JSON.stringify(d) }),
            delete: (id) => apiRequest(`/service_items?id=${id}&type=parts`, { method: 'DELETE' }),
        },
        labor: {
            list: (orderId) => apiRequest(`/service_items?order_id=${orderId}&type=labor`, { method: 'GET' }),
            add: (d) => apiRequest('/service_items?type=labor', { method: 'POST', body: JSON.stringify(d) }),
            update: (id, d) => apiRequest(`/service_items?id=${id}&type=labor`, { method: 'PUT', body: JSON.stringify(d) }),
            delete: (id) => apiRequest(`/service_items?id=${id}&type=labor`, { method: 'DELETE' }),
        },
        // Legacy alias (mantenido por compatibilidad)
        partes: {
            list: (orderId) => apiRequest(`/service_items?order_id=${orderId}&type=parts`, { method: 'GET' }),
            add: (d) => apiRequest('/service_items?type=parts', { method: 'POST', body: JSON.stringify(d) }),
            update: (id, d) => apiRequest(`/service_items?id=${id}&type=parts`, { method: 'PUT', body: JSON.stringify(d) }),
            delete: (id) => apiRequest(`/service_items?id=${id}&type=parts`, { method: 'DELETE' }),
        },
    },


    // ── Slice 4: Sales & Cash ───────────────────────────────
    ventas: {
        list: () => API.get('/sales'),
        get: (id) => API.get(`/sales/${id}`),
        create: (d) => API.post('/sales', d),
        pay: (id, d) => API.put(`/sales/${id}/pay`, d),
        cancel: (id) => API.delete(`/sales/${id}`),
        fromService: (orderId, d) => API.post(`/sales/from_service/${orderId}`, d),
    },
    caja: {
        open: (d) => apiRequest('/cash_management', { method: 'POST', body: JSON.stringify({ ...d, action: 'open' }) }),
        close: (id, d) => apiRequest('/cash_management', { method: 'POST', body: JSON.stringify({ ...d, action: 'close', shift_id: id }) }),
        cashIn: (d) => apiRequest('/cash_management', { method: 'POST', body: JSON.stringify({ ...d, action: 'cash_in' }) }),
        cashOut: (d) => apiRequest('/cash_management', { method: 'POST', body: JSON.stringify({ ...d, action: 'cash_out' }) }),
        summary: () => API.get('/cash_management?action=summary'),
        shifts: () => API.get('/cash_management?action=shifts'),
        transactions: () => API.get('/cash_management?action=transactions'),
    },

    // ── Slice 5: BI & Reports ───────────────────────────────
    dashboard: {
        all: () => API.get('/dashboard'),
        widget: (name) => API.get(`/dashboard/${name}`),
    },
    reportes: {
        consolidated: (start, end) => API.get(`/reports/consolidated?start_date=${start}&end_date=${end}`),
        sales: (start, end) => API.get(`/reports/sales?start_date=${start}&end_date=${end}`),
        services: (start, end) => API.get(`/reports/services?start_date=${start}&end_date=${end}`),
        inventory: (start, end) => API.get(`/reports/inventory?start_date=${start}&end_date=${end}`),
        cashShifts: (start, end) => API.get(`/reports/cash_shifts?start_date=${start}&end_date=${end}`),
        technician: (start, end) => API.get(`/reports/technician?start_date=${start}&end_date=${end}`),
    },

    // ── Slice 6: Print ──────────────────────────────────────
    print: {
        sale: (id) => `${API_BASE_URL}/print.php?type=sale&id=${id}`,
        service: (id) => `${API_BASE_URL}/print.php?type=service&id=${id}`,
        quote: (id) => `${API_BASE_URL}/print.php?type=quote&id=${id}`,
        receipt: (id) => `${API_BASE_URL}/print.php?type=receipt&id=${id}`,
        // Opens the print page in a new tab
        open: (type, id) => window.open(`${API_BASE_URL}/print.php?type=${type}&id=${id}`, '_blank'),
    },

    // ── Legacy compatibility ─────────────────────────────────
    notas: {
        list: () => API.get('/notas'),
        get: (id) => API.get(`/notas/${id}`),
        create: (d) => API.post('/notas', d),
        update: (id, d) => API.put(`/notas/${id}`, d),
        delete: (id) => API.delete(`/notas/${id}`),
    },
    salidas: {
        list: () => API.get('/salidas'),
        get: (id) => API.get(`/salidas/${id}`),
        create: (d) => API.post('/salidas', d),
        update: (id, d) => API.put(`/salidas/${id}`, d),
        delete: (id) => API.delete(`/salidas/${id}`),
    },
    configuracion: {
        get: () => API.get('/configuracion'),
        save: (d) => API.post('/configuracion', d),
    },
    licencia: {
        activar: (clave) => API.post('/licencia/activar', { clave }),
        verificar: () => API.get('/licencia/verificar'),
        info: () => API.get('/licencia/info'),
    },
};

// ── Globals ─────────────────────────────────────────────────
window.API = API;
window.API_BASE_URL = API_BASE_URL;
window.apiRequest = apiRequest;
window.getAuthHeaders = getAuthHeaders;   // no-op — kept for compat
window.fetchConAuth = fetchConAuth;     // alias — kept for compat
window.showToast = showToast;
window.buildApiUrl = buildApiUrl;

console.log('🚀 NeoCode API v3 (cookie-auth):', API_BASE_URL);
