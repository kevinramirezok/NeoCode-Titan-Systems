// ============================================================
// NeoCode POS — Session Manager (Slice 7)
// File    : assets/js/auth.js   Version : 1.0.0
//
// PURPOSE
//   Centralises all authentication state management.
//   Works exclusively via:
//     - Cookie neocode_session (HttpOnly, server-managed)
//     - localStorage['neocode_user'] (UI state only, no token)
//
// PUBLIC API
//   Auth.checkSession()           → call on every protected page load
//   Auth.getUser()                → returns parsed user object or null
//   Auth.setUser(obj)             → saves user to localStorage
//   Auth.clearUser()              → wipes localStorage user data
//   Auth.isLoggedIn()             → quick boolean check (local state)
//   Auth.requireRole(...roles)    → redirect if user role not allowed
//   Auth.logout()                 → calls /api/auth/logout + clearUser
//   Auth.initUserUI()             → fills name/role/branch in navbar
// ============================================================

'use strict';

const Auth = (function () {

    const STORAGE_KEY = 'neocode_user';
    const LOGIN_PAGE = 'pages-login.html';
    const VERIFY_URL = () => `${API_BASE_URL}/users.php?action=verify`;

    // ── Getters ───────────────────────────────────────────────
    function getUser() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY) || sessionStorage.getItem(STORAGE_KEY);
            return raw ? JSON.parse(raw) : null;
        } catch (_) {
            return null;
        }
    }

    function isLoggedIn() {
        return getUser() !== null;
    }

    // ── Setters ───────────────────────────────────────────────
    function setUser(userObj, persistent = false) {
        const storage = persistent ? localStorage : sessionStorage;
        storage.setItem(STORAGE_KEY, JSON.stringify(userObj));
    }

    function clearUser() {
        localStorage.removeItem(STORAGE_KEY);
        sessionStorage.removeItem(STORAGE_KEY);
        // Legacy keys
        ['neocode_logged', 'neocode_sucursal', 'neocode_token',
            'neocode_user', 'auth_token'].forEach(k => {
                localStorage.removeItem(k);
                sessionStorage.removeItem(k);
            });
    }

    // ── checkSession ─────────────────────────────────────────
    // Hits GET /api/users?action=verify with credentials:include.
    // If server says the cookie is valid  → update local user & resolve.
    // If server returns 401/403           → clear user + redirect to login.
    // Call this at the top of every protected page's DOMContentLoaded.
    async function checkSession() {
        try {
            const res = await fetch(VERIFY_URL(), {
                method: 'GET',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
            });

            if (res.status === 401 || res.status === 403) {
                clearUser();
                window.location.href = LOGIN_PAGE;
                return null;
            }

            const data = await res.json();

            if (!data || !data.success) {
                clearUser();
                window.location.href = LOGIN_PAGE;
                return null;
            }

            // Refresh local UI state from verified server response
            const serverUser = data.user || data.data;
            if (serverUser) {
                const existing = getUser() || {};
                setUser({ ...existing, ...serverUser }, !!localStorage.getItem(STORAGE_KEY));
            }

            return getUser();
        } catch (err) {
            console.error('[Auth.checkSession] Network error:', err);
            // Don't redirect on network failure — could be offline momentarily
            return getUser();
        }
    }

    // ── requireRole ───────────────────────────────────────────
    // Pass allowed roles. If user's role is not in the list → 403 page.
    // Usage: Auth.requireRole('ceo', 'admin')
    function requireRole(...allowedRoles) {
        const user = getUser();
        if (!user) {
            window.location.href = LOGIN_PAGE;
            return false;
        }
        const role = (user.role || user.rol || '').toLowerCase();
        if (!allowedRoles.map(r => r.toLowerCase()).includes(role)) {
            // Show toast via api.js helper if loaded, or fallback alert
            if (typeof showToast === 'function') {
                showToast('No tienes permisos para acceder a esta sección.', 'error');
            }
            setTimeout(() => { window.location.href = LOGIN_PAGE; }, 1500);
            return false;
        }
        return true;
    }

    // ── logout ────────────────────────────────────────────────
    async function logout() {
        try {
            await fetch(`${API_BASE_URL}/auth.php?action=logout`, {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
            });
        } catch (_) {
            // Session may already be gone — still wipe local state
        }
        clearUser();
        window.location.href = LOGIN_PAGE;
    }

    // ── initUserUI ───────────────────────────────────────────
    // Fills standard navbar elements if they exist on the page:
    //   [data-nc-user-name]    → user display name
    //   [data-nc-user-role]    → role badge
    //   [data-nc-user-branch]  → branch name
    //   [data-nc-user-avatar]  → avatar initials
    // Pages only need data-* attributes — no JS coupling required.
    function initUserUI() {
        const user = getUser();
        if (!user) return;

        const name = user.name || user.nombre || user.username || 'Usuario';
        const role = user.role || user.rol || '';
        const branch = user.branch_name || user.sucursal_nombre || '';

        const roleLabels = {
            ceo: 'CEO', admin: 'Administrador', manager: 'Gerente',
            technician: 'Técnico', seller: 'Vendedor',
        };

        const set = (sel, val) => document.querySelectorAll(sel).forEach(el => {
            if (el.tagName === 'INPUT') el.value = val; else el.textContent = val;
        });

        set('[data-nc-user-name]', name);
        set('[data-nc-user-role]', roleLabels[role.toLowerCase()] || role);
        set('[data-nc-user-branch]', branch);

        // Initials avatar
        document.querySelectorAll('[data-nc-user-avatar]').forEach(el => {
            const parts = name.trim().split(' ');
            el.textContent = (parts[0]?.[0] || '') + (parts[1]?.[0] || '');
        });

        // Show/hide CEO-only sections
        const isCeo = ['ceo', 'admin'].includes(role.toLowerCase());
        document.querySelectorAll('[data-nc-ceo-only]').forEach(el => {
            el.style.display = isCeo ? '' : 'none';
        });

        // Logout buttons
        document.querySelectorAll('[data-nc-logout]').forEach(el => {
            el.addEventListener('click', (e) => { e.preventDefault(); Auth.logout(); });
        });
    }

    // ── Public API ────────────────────────────────────────────
    return { checkSession, getUser, setUser, clearUser, isLoggedIn, requireRole, logout, initUserUI };

})();

// Expose globally
window.Auth = Auth;
