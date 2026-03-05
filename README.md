# NeoCode POS v2.0

**NeoCode Innovations** · Enterprise Point-of-Sale & Service Workshop Management System

> A transactional financial engine, not a CRUD layer. Every peso that enters or exits the system is recorded in an append-only ledger. No financial operation can disappear from the audit trail.

[![PHP](https://img.shields.io/badge/PHP-8.1%2B-blue)](https://www.php.net/) [![MySQL](https://img.shields.io/badge/MySQL-8.0%2B-orange)](https://www.mysql.com/) [![Bootstrap](https://img.shields.io/badge/Bootstrap-5.3-purple)](https://getbootstrap.com/) [![License](https://img.shields.io/badge/License-Proprietary-red)](https://neocode.com.mx)

---

## Architecture

```
┌─────────────────────────────────────────────────────────────┐
│                        Browser                              │
│  *.html + assets/js/  (IIFE ES6 modules, Bootstrap 5)       │
│  Auth: Cookie neocode_session (HttpOnly, server-managed)     │
└──────────────────┬──────────────────────────────────────────┘
                   │ HTTPS fetch + credentials:include
┌──────────────────▼──────────────────────────────────────────┐
│           Apache / Nginx + PHP-FPM                          │
│           api/*.php  (single-file REST endpoints)            │
│           Routing: match() + query-string params             │
│           No framework — pure PHP 8.1+ with PDO             │
└──────────────────┬──────────────────────────────────────────┘
                   │ PDO prepared statements
┌──────────────────▼──────────────────────────────────────────┐
│           MySQL 8.0+ / MariaDB 10.6+                        │
│           InnoDB · utf8mb4_unicode_ci · 28 tables           │
│           GENERATED ALWAYS AS (order_number)                 │
└─────────────────────────────────────────────────────────────┘
```

### Directory Structure

```
/
├── api/                    Active REST endpoints (PHP 8.1+)
│   ├── legacy/             Quarantined v1.x endpoints (NOT active)
│   ├── config.php          PDO singleton, .env loader, CORS, helpers
│   ├── middleware.php       requireAuth, requireRole, rate limiting, audit
│   ├── users.php           Auth: login, logout, verify, CRUD, session mgmt
│   ├── sales.php           Sales engine: atomic transactions, split payment
│   ├── service_orders.php  Workshop: 8-state machine, stock deduction
│   ├── service_items.php   Parts & labor per order
│   ├── cash_management.php Shift lifecycle, ledger entries
│   ├── products.php        Inventory + stock_movements
│   ├── dashboard.php       6 BI widgets, role-scoped
│   ├── reports.php         Consolidated, sales, services, inventory, cash
│   ├── print.php           Ticket / work order render
│   ├── seed_data.php       QA demo data seeder (never run in production)
│   └── install.php.disabled  v1.x installer (disabled post-setup)
│
├── assets/
│   ├── js/                 api.js · auth.js · dashboard.js · ventas.js
│   │                       taller.js · caja.js · main.js
│   ├── css/style.css
│   └── vendor/             Bootstrap 5, Chart.js, Quill, TinyMCE (local copies)
│
├── database/
│   ├── schema.sql          Canonical v2.0 schema — 28 tables
│   └── legacy/             v1.x migration SQL (historical reference only)
│
├── templates/
│   ├── ticket_80mm.php     Thermal printer receipt
│   └── work_order_a4.php   A4 service order printout
│
├── docs/                   Historical documentation (v1.x reference)
├── .env.example            Environment variable template
└── *.html                  SPA-style pages (Bootstrap 5 + IIFE modules)
```

---

## Security Model

### Authentication

Token transport uses a two-layer approach:

| Layer | Mechanism | Notes |
|---|---|---|
| Primary | Cookie `neocode_session` — `HttpOnly; SameSite=Lax` | Inaccessible to JavaScript — XSS-resistant |
| Fallback | `Authorization: Bearer` header | CLI clients and external integrations only |

Token generation: `bin2hex(random_bytes(32))` — 256 bits of entropy. Stored in `active_sessions` alongside IP, User-Agent, and `last_activity_at`. Every authenticated request triggers a sliding-window TTL refresh (`UPDATE active_sessions SET last_activity_at = NOW()`).

### Authorization (RBAC)

Every endpoint calls `requireAuth(PDO)` before any business logic. Role enforcement uses `requireRole(array $roles, array $session)` or `requireCEO(array $session)` for destructive operations. The CEO user cannot be deleted by any API operation — the guard is implemented at the endpoint layer, not the UI.

| Role | Privileges |
|---|---|
| `ceo` | Full access — all branches, destructive ops, session kill, balance adjustments |
| `admin` | All branches — no destructive delete or balance adjustment |
| `manager` | Own branch only — sales, services, reports |
| `seller` | POS operations — sales, customer lookup |
| `technician` | Workshop only — service orders, parts |

### Rate Limiting

The `rate_limits` table tracks hits per IP per context using a sliding window. Thresholds:

| Context | Limit | Window |
|---|---|---|
| `login` | 5 attempts | 1 min |
| `dashboard` | 120 req | 1 min |
| `sales` | 90 req | 1 min |
| Default API | 60 req | 1 min |

Exceeds threshold → `429 Too Many Requests` + `Retry-After` header.

### Security Controls Summary

| Control | Implementation |
|---|---|
| Token entropy | `bin2hex(random_bytes(32))` — 64 hex chars |
| Passwords | `password_hash()` bcrypt `PASSWORD_DEFAULT` |
| Timing-safe comparison | `hash_equals()` on all token checks |
| SQL injection | PDO prepared statements — 100% of queries |
| XSS | Token never exposed to JS; `htmlspecialchars()` in templates |
| CORS | Explicit whitelist: production domain + localhost + RFC1918 |
| HTTP headers | `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` |
| Session uniqueness | New login invalidates previous session |
| Inactivity TTL | `SESSION_TTL_MINUTES` (default: 480 min) — configurable via `.env` |
| Soft deletes | `deleted_at IS NULL` — no financial records are hard-deleted |

---

## Financial Integrity

The cash engine guarantees consistency through pessimistic locking and an append-only ledger.

### Transaction Invariants

```
INVARIANT 1 — Atomicity
  Every sale, payment, or stock adjustment executes inside a single transaction:
    BEGIN
      SELECT cash_shifts … FOR UPDATE    ← pessimistic shift lock
      SELECT products    … FOR UPDATE    ← pessimistic stock lock
      INSERT cash_transactions           ← ledger entry (append-only)
      INSERT sale_items
      UPDATE products SET stock = stock - qty
      UPDATE sales SET status = 'paid'
    COMMIT / ROLLBACK on any exception

INVARIANT 2 — Immutable Ledger
  cash_transactions rows are never updated or deleted post-INSERT.
  A correction is expressed as a new row with opposite sign + audit note.
  Invariant: SUM(amount) WHERE shift_id = ? == expected shift balance, always.

INVARIANT 3 — Single Open Shift Per Branch
  SELECT … FOR UPDATE before opening a shift.
  Two concurrent opens → 409 Conflict.

INVARIANT 4 — Split Payment Server Validation
  SUM(payments.amount) MUST equal sale.total before COMMIT.
  Mismatch → rollback + 422 Unprocessable Entity.

INVARIANT 5 — Stock Movement as Source of Truth
  Every stock change produces a stock_movements row:
    type ∈ {initial, purchase, sale, service, adjustment, return}
  products.stock == SUM(stock_movements.quantity) WHERE product_id = ?

INVARIANT 6 — Workshop Parts in Same Transaction
  service_order_parts INSERT + products.stock UPDATE → same BEGIN/COMMIT.
  Part status: pending → installed (triggers stock deduction).
  Cancel order → return movement + same transaction.
```

### Audit Trail

All financial operations call `logAudit(PDO, action, detail, table, rowId, userId)` which writes to `audit_logs`. No financial mutation occurs without a corresponding audit entry.

---

## Database Model

28 tables across 6 domains. All use InnoDB, `utf8mb4_unicode_ci`, soft deletes (`deleted_at`).

```
INFRASTRUCTURE (7)
  branches            — Branches: name, address, phone, manager_id
  users               — RBAC users: role, failed_logins, locked_at, deleted_at
  active_sessions     — Token store: token_hash, ip, user_agent, last_activity_at
  licenses            — Activation key, plan, features_json, expiry_at
  settings            — Key-value system configuration store
  audit_logs          — Immutable: action, actor, table, row_id, ip, before/after JSON
  rate_limits         — IP + context + hit_count for sliding-window enforcement

FINANCE (9)
  cash_shifts         — Shift: open_amount, expected_cash, actual_cash, difference
  cash_transactions   — Append-only ledger: amount, type, method, reference_id, shift_id
  cash_outs           — Categorized expense outflows
  cash_adjustments    — Manual balance adjustments (CEO only)
  cash_cuts           — Periodic cash reports
  sales               — Sale header: branch, user, customer, total, tax, discount, status
  sale_items          — Line items: product_id, qty, unit_price, unit_cost
  payments            — Split payments: sale_id, method, amount (N rows per sale)

WORKSHOP (5)
  service_orders      — Ticket: 8-state machine, received_at, delivered_at, paid_at
  service_order_history — Immutable transition log: actor, prev_status, new_status, note
  service_order_parts — Parts used: product_id → stock_movements on install
  service_order_labor — Labor charges per order
  service_payments    — Split payments (same model as sales)

INVENTORY (4)
  products            — SKU, barcode, category_id, supplier_id, price, cost, stock, stock_min
  categories          — Self-referencing tree (parent_id)
  stock_movements     — Ledger: type, prev_qty, new_qty, qty_change, actor_id
  suppliers           — Vendor contact + product count

CUSTOMERS (3)
  customers           — Contact, loyalty_points, RFC
  customer_follow_ups — CRM log: type (WhatsApp/Call/Email/Visit), notes
  customer_notifications — Scheduled contact reminders

REPORTING (1)
  saved_reports       — Persisted report parameters and results
```

**Critical constraint:** `sales.order_number` is `GENERATED ALWAYS AS` — never insert this column. Any `INSERT INTO sales` that includes `order_number` will fail with a MySQL error.

### Legacy Schema Segregation (v1.x — NOT active)

The following tables exist only in `api/legacy/` and `database/legacy/`, used by v1.x code no longer referenced by any active HTML page. They are **incompatible** with the v2.0 schema:

`usuarios · id_usuario · nota_venta · nota_venta_detalle · abonos · nota_servicio · servicio_equipos · abonos_servicio · salidas_caja · productos · clientes (v1.x columns)`

---

## Dashboard BI

Endpoint: `GET /api/dashboard.php` — returns all 6 widgets in a single response, or individually via `?widget=<name>`.

| Widget | PHP Function | SQL Source | Chart.js Output |
|---|---|---|---|
| **Revenue** | `widgetRevenue()` | `SUM(sales + service_payments)` current vs previous month | `{ current, previous, growth_pct }` |
| **Profit** | `widgetProfit()` | Revenue − COGS − cash_outs — 6-month trend | `{ gross_margin, net_margin, trend[] }` |
| **Workshop Funnel** | `widgetFunnel()` | `COUNT(service_orders) GROUP BY status` | `{ labels[], values[], overdue_count }` |
| **Top Products** | `widgetTopProducts()` | `SUM(sale_items.total) GROUP BY product` TOP 5 | `[{ name, revenue, margin_pct }]` |
| **Cash Today** | `widgetCashToday()` | `SUM(cash_transactions) WHERE DATE = today` | `{ cash_in, cash_out, balance, shift_status }` |
| **Low Stock** | `widgetLowStock()` | `WHERE stock <= stock_min AND status = 'active'` | `[{ name, stock, stock_min, category }]` |

**Access scoping:**
- `ceo` / `admin` → all branches; optionally filter via `?sucursal_id=N`
- `manager` → own `branch_id` only (enforced server-side, not filterable)

**Frontend resilience:** `dashboard.js` calls `?widget=all` first. On failure, executes `Promise.allSettled([...individual widget calls])` — widgets that load display independently.

---

## Deployment Environment

### Requirements

| Component | Minimum | Validated |
|---|---|---|
| PHP | 8.1 (uses `match()`, `str_starts_with()`, `never`) | 8.5.3 via Chocolatey |
| MySQL | 8.0 (`GENERATED ALWAYS AS`) | 8.x |
| MariaDB alternative | 10.6 | — |
| PHP extensions | `pdo`, `pdo_mysql`, `openssl` | Required |
| Web server | Apache `mod_rewrite` or Nginx | Apache with `.htaccess` included |

### Initial Setup

```bash
# 1. Copy and configure environment
cp .env.example .env
# Edit .env with real DB credentials, SETUP_TOKEN, SESSION_TTL_MINUTES

# 2. Create database
mysql -u root -p -e "
  CREATE DATABASE neocode_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'neocode_user'@'localhost' IDENTIFIED BY 'STRONG_PASSWORD';
  GRANT ALL PRIVILEGES ON neocode_pos.* TO 'neocode_user'@'localhost';
"

# 3. Run schema setup (v2.0)
php api/setup_db.php
# Or via HTTP: https://yourdomain.com/api/setup_db.php?token=YOUR_SETUP_TOKEN

# 4. Create CEO user
php -r "echo password_hash('SECURE_PASSWORD', PASSWORD_DEFAULT);"
mysql -u neocode_user -p neocode_pos -e "
  INSERT INTO users (name, username, password_hash, email, role, branch_id, status)
  VALUES ('CEO', 'admin', '<hash>', 'admin@yourdomain.com', 'ceo', 1, 'active');
"

# 5. File permissions
chmod 644 api/*.php
chmod 600 .env
```

### Environment Variables (`.env`)

| Variable | Description | Default |
|---|---|---|
| `DB_HOST` | Database host | `127.0.0.1` |
| `DB_PORT` | Database port | `3306` |
| `DB_NAME` | Database name | `neocode_pos` |
| `DB_USER` | Database user | — |
| `DB_PASS` | Database password | — |
| `APP_ENV` | `development` or `production` | `production` |
| `SETUP_TOKEN` | Protects `setup_db.php` HTTP access | — |
| `SESSION_TTL_MINUTES` | Session idle timeout | `480` |
| `MAX_FAILED_LOGINS` | Lockout threshold | `5` |
| `CORS_ORIGINS` | Comma-separated allowed origins | `http://localhost` |
| `REPORT_EMAIL` | Destination for automated reports | — |

### Local Development

```bash
# Built-in PHP server (no Apache required)
cd "Sistema Neocode"
php -S localhost:8080 -t .

# Test auth
curl -c cookies.txt -X POST http://localhost:8080/api/users.php \
  -H "Content-Type: application/json" \
  -d '{"action":"login","username":"admin","password":"SECURE_PASSWORD"}'

# Seed demo data
curl -b cookies.txt "http://localhost:8080/api/seed_data.php?token=YOUR_SETUP_TOKEN"
```

### Diagnostic Queries

```sql
-- Active sessions
SELECT u.username, s.ip_address, s.last_activity_at
FROM active_sessions s JOIN users u ON u.id = s.user_id
WHERE s.is_active = 1 ORDER BY s.last_activity_at DESC;

-- Last 50 audit entries
SELECT action, ip_address, created_at FROM audit_logs
ORDER BY created_at DESC LIMIT 50;

-- Current shift ledger
SELECT type, amount, payment_method, created_at
FROM cash_transactions WHERE shift_id = ? ORDER BY created_at;

-- Products below minimum stock
SELECT name, stock, stock_min FROM products
WHERE stock <= stock_min AND status = 'active' ORDER BY stock ASC;

-- Workshop orders overdue (>48h in received/diagnosing)
SELECT id, status, received_at,
       TIMESTAMPDIFF(HOUR, received_at, NOW()) AS hours_elapsed
FROM service_orders
WHERE status IN ('received','diagnosing')
  AND TIMESTAMPDIFF(HOUR, received_at, NOW()) > 48
  AND deleted_at IS NULL;

-- Cash invariant verification
SELECT shift_id, SUM(amount) AS ledger_balance
FROM cash_transactions
GROUP BY shift_id;
```

---

## Known Technical Debt

| Item | Risk | Required Action |
|---|---|---|
| `CLAVES_ACTIVACION_NEOCODE.txt` — plain-text credentials in repo root | **Critical** | Rotate CEO password + license keys → delete file |
| `api/cron-reporte-diario.php` lines 18 + 376 — hardcoded `leonel@neocode.com.mx` | High | Move to `.env` as `REPORT_EMAIL` |
| `api/email-reportes.php` lines 32 + 52 — same hardcoded email | High | Same — use `REPORT_EMAIL` env var |
| `api/licencia.php` lines 74-76 — license keys hardcoded in PHP source | High | Move key validation to `licenses` DB table |
| `api/clientes-frecuentes.php` — active file querying v1.x table names (`nota_venta`, `nota_servicio`) | Medium | Update queries to v2.0 tables: `sales`, `service_orders` |
| `api/install.php.disabled` — v1.x installer, INSTALL_SECRET = '' default | Low | Delete after confirming `setup_db.php` is complete |
| `api/legacy/` — 6 v1.x files (caja, notas, productos, salidas, servicios, usuarios), 0 active HTML references | Low | Delete in next release cycle after stakeholder sign-off |
| `assets/vendor/` — local copies of ApexCharts, ECharts, Quill, TinyMCE loaded instead via CDN | Low | Remove local copies; CDN is the active source |

---

## QA Demo Data

`api/seed_data.php` inserts a complete demo dataset in a single atomic transaction.

| Dataset | Count |
|---|---|
| Branches | 3 |
| Users (with roles) | 9 |
| Categories | 12 |
| Suppliers | 5 |
| Products | 50 |
| Customers | 30 |
| Sales + items | 200 (180-day history) |
| Service orders (all states) | 50 |
| Cash shifts | 540 |

```bash
curl "http://localhost:8080/api/seed_data.php?token=YOUR_SETUP_TOKEN"
```

Idempotent: writes `seed_v2_completed = true` to `settings` on completion. A second call returns `409 Already seeded`.

> **Never execute `seed_data.php` on a production database.**

---

## Release Status

| Field | Value |
|---|---|
| **Version** | 2.0.0 |
| **Company** | NeoCode Innovations |
| **Target Release** | 2026 |
| **Production URL** | https://neocode.com.mx |
| **Timezone** | America/Mexico_City |
| **PHP** | 8.1+ (validated on 8.5.3) |
| **Database** | MySQL 8.0+ / MariaDB 10.6+ |
| **Schema tables** | 28 (v2.0 canonical) |
| **Support** | soporte@neocode.com.mx |


```bash
# PHP built-in server from project root
php -S localhost:8080

# Test authentication
curl -c cookies.txt -X POST "http://localhost:8080/api/users.php?action=login" \
     -H "Content-Type: application/json" \
     -d '{"username":"admin","password":"PASSWORD"}'

# Dashboard (with session cookie)
curl -b cookies.txt "http://localhost:8080/api/dashboard.php"
```

### Diagnostic Queries

```sql
-- Active sessions
SELECT u.username, s.ip_address, s.last_activity_at
FROM active_sessions s JOIN users u ON u.id = s.user_id
WHERE s.is_active = 1 ORDER BY s.last_activity_at DESC;

-- Last 50 audit entries
SELECT action, username, ip_address, created_at
FROM audit_logs ORDER BY created_at DESC LIMIT 50;

-- Current shift ledger balance (replace ? with shift_id)
SELECT type, amount, payment_method, created_at
FROM cash_transactions WHERE shift_id = ? ORDER BY created_at;

-- Products below minimum stock
SELECT name, stock, stock_min FROM products
WHERE stock <= stock_min AND status = 'active' ORDER BY stock ASC;

-- Service orders overdue (>48h in received/diagnosing)
SELECT id, customer_name, status, received_at,
       TIMESTAMPDIFF(HOUR, received_at, NOW()) AS hours_elapsed
FROM service_orders
WHERE status IN ('received','diagnosing')
  AND TIMESTAMPDIFF(HOUR, received_at, NOW()) > 48
  AND deleted_at IS NULL;
```

---

## Known Technical Debt

| Item | Risk | Action Required |
|---|---|---|
| `CLAVES_ACTIVACION_NEOCODE.txt` contains plain-text credentials | **Critical** | Rotate CEO password + license keys, then delete file |
| `api/cron-reporte-diario.php` has hardcoded email | Medium | Move to `.env` as `REPORT_EMAIL` |
| `api/licencia.php` has hardcoded license keys in PHP source | High | Move key validation to `licenses` DB table |
| `api/install.php.disabled` — v1.x installer, disabled | Low | Delete after confirming `setup_db.php` completed |
| `api/legacy/` — 6 v1.x API files, 0 active references | Low | Delete in next release cycle after confirming no edge integrations |
| No `composer.json` — no PHP dependency management | Low | Initialize Composer for future dependency management |

---

## QA — Demo Data

`api/seed_data.php` generates a complete demo dataset in a single atomic transaction:

- 3 branches, 10 categories, 50 products with initial stock movements
- 180-day financial history: 540 cash shifts + 200 sales with split payments
- 50 service orders, full 8-state history, parts, labor, payments
- Idempotent: writes `seed_v2_completed = true` to `settings` on completion

```bash
curl "http://localhost:8080/api/seed_data.php?token=YOUR_SETUP_TOKEN"
```

**Never execute `seed_data.php` on a production database.**

---

## Release Status

| Field | Value |
|---|---|
| **Version** | 2.0.0 |
| **Company** | NeoCode Innovations |
| **Release date** | March 2026 |
| **Production URL** | https://neocode.com.mx |
| **Timezone** | America/Mexico_City |
| **PHP** | 8.1+ (validated 8.5.3) |
| **DB** | MySQL 8.0+ / MariaDB 10.6+ |
| **Tables** | 28 (v2.0 schema) |
| **Support** | soporte@neocode.com.mx |
