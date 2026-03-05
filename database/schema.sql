-- ============================================================
-- NeoCode POS — Enterprise Database Schema
-- Version  : 2.0.0
-- Engine   : InnoDB | Charset: utf8mb4 | Collation: utf8mb4_unicode_ci
-- Author   : NeoCode Innovations
-- Standard : snake_case | English naming | DECIMAL(15,2) for money
--            Soft deletes (deleted_at) | Audit timestamps on all entities
--
-- Table creation order (FK dependency chain):
--   1.  branches
--   2.  users
--   3.  active_sessions
--   4.  licenses
--   5.  settings
--   6.  suppliers
--   7.  customers
--   8.  categories
--   9.  products           (category_id → categories)
--  10.  stock_movements    (stock audit ledger)
--  11.  sales
--  12.  sale_items
--  13.  payments (sales partial payments)
--  14.  service_orders
--  15.  service_order_parts   (repuestos usados)
--  16.  service_order_labor   (mano de obra)
--  17.  service_payments
--  18.  service_order_history  (estado de cambio audit trail)
--  19.  cash_outs
--  20.  cash_adjustments
--  21.  cash_cuts
--  22.  cash_shifts           (turnos de caja)
--  23.  cash_transactions     (ledger financiero inmutable)
--  24.  customer_follow_ups
--  25.  customer_notifications
--  26.  saved_reports
--  27.  audit_logs
--  28.  rate_limits
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- ============================================================
-- 1. BRANCHES
-- Root entity. Every transactional record belongs to a branch.
-- ============================================================
CREATE TABLE IF NOT EXISTS branches (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    name            VARCHAR(150)    NOT NULL,
    address         VARCHAR(300)    NULL,
    phone           VARCHAR(20)     NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME        NULL     COMMENT 'Soft delete — NULL = active',
    PRIMARY KEY (id),
    INDEX idx_is_active (is_active),
    INDEX idx_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Physical business locations. All financial entities carry branch_id.';

-- ============================================================
-- 2. USERS
-- Platform accounts. CEO role cannot be deleted (enforced in app layer).
-- ============================================================
CREATE TABLE IF NOT EXISTS users (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id           INT UNSIGNED    NOT NULL DEFAULT 1,
    name                VARCHAR(150)    NOT NULL,
    username            VARCHAR(80)     NOT NULL,
    email               VARCHAR(150)    NULL,
    password_hash       VARCHAR(255)    NOT NULL COMMENT 'bcrypt via password_hash(). Never plain text.',
    role                ENUM('ceo','admin','manager','seller','technician') NOT NULL DEFAULT 'seller',
    status              ENUM('active','locked','inactive') NOT NULL DEFAULT 'active'
                          COMMENT 'locked after N failed login attempts',
    failed_logins       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_login_at       DATETIME        NULL,
    last_login_ip       VARCHAR(45)     NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_username    (username),
    INDEX idx_branch          (branch_id),
    INDEX idx_role            (role),
    INDEX idx_status          (status),
    INDEX idx_deleted_at      (deleted_at),
    CONSTRAINT fk_users_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='System accounts. failed_logins triggers status=locked at threshold defined in app config.';

-- ============================================================
-- 3. ACTIVE_SESSIONS
-- Server-side token store. Replaces JWT for immediate invalidation.
-- ============================================================
CREATE TABLE IF NOT EXISTS active_sessions (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id             INT UNSIGNED    NOT NULL,
    token               VARCHAR(128)    NOT NULL COMMENT 'bin2hex(random_bytes(32)) — 64 hex chars',
    ip_address          VARCHAR(45)     NULL,
    user_agent          VARCHAR(512)    NULL,
    started_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_activity_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active           TINYINT(1)      NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_token         (token),
    INDEX idx_user_active       (user_id, is_active),
    INDEX idx_last_activity     (last_activity_at),
    CONSTRAINT fk_sessions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Active session tokens. Invalidated after 8h inactivity (enforced in config.php middleware).';

-- ============================================================
-- 4. LICENSES
-- Singleton (id=1). Controls plan, user cap, and expiration.
-- ============================================================
CREATE TABLE IF NOT EXISTS licenses (
    id                  INT UNSIGNED    NOT NULL DEFAULT 1,
    license_key         VARCHAR(255)    NULL,
    company_name        VARCHAR(255)    NULL     DEFAULT 'Unlicensed',
    plan                ENUM('basic','employees','manager','ceo','enterprise') NOT NULL DEFAULT 'basic',
    max_users           TINYINT UNSIGNED NOT NULL DEFAULT 2,
    activated_at        DATETIME        NULL,
    expires_at          DATETIME        NULL,
    is_active           TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Singleton license record (id=1). Managed exclusively by CEO role via licenses API.';

-- ============================================================
-- 5. SETTINGS
-- Global key-value configuration store.
-- ============================================================
CREATE TABLE IF NOT EXISTS settings (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    key_name    VARCHAR(100)    NOT NULL,
    value       TEXT            NULL,
    description VARCHAR(255)    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_key_name (key_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Application-wide configuration. Accessed via settings API (requires auth).';

-- ============================================================
-- 6. SUPPLIERS
-- Product and external service providers.
-- ============================================================
CREATE TABLE IF NOT EXISTS suppliers (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    name        VARCHAR(150)    NOT NULL,
    contact     VARCHAR(100)    NULL,
    phone       VARCHAR(20)     NULL,
    email       VARCHAR(150)    NULL,
    address     VARCHAR(300)    NULL,
    notes       TEXT            NULL,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_name      (name),
    INDEX idx_is_active (is_active),
    INDEX idx_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Product and external repair service providers.';

-- ============================================================
-- 7. CUSTOMERS
-- Customer directory. Referenced by sales and service orders.
-- ============================================================
CREATE TABLE IF NOT EXISTS customers (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    first_name      VARCHAR(100)    NOT NULL,
    last_name       VARCHAR(100)    NULL,
    second_last     VARCHAR(100)    NULL,
    phone           VARCHAR(20)     NULL,
    phone_alt       VARCHAR(20)     NULL,
    email           VARCHAR(150)    NULL,
    address         VARCHAR(300)    NULL,
    tax_id          VARCHAR(20)     NULL     COMMENT 'RFC (México)',
    notes           TEXT            NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_first_name    (first_name),
    INDEX idx_phone         (phone),
    INDEX idx_email         (email),
    INDEX idx_deleted_at    (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Customer directory. Soft-deleted to preserve transaction history.';

-- ============================================================
-- 8. CATEGORIES
-- Normalized product category catalog.
-- ============================================================
CREATE TABLE IF NOT EXISTS categories (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100)    NOT NULL,
    description VARCHAR(255)    NULL,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_name      (name),
    INDEX idx_is_active     (is_active),
    INDEX idx_deleted_at    (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Normalized product/expense category catalog. Referenced by products and cash_outs.';

-- ============================================================
-- 9. PRODUCTS
-- Inventory catalog. Stock is DECIMAL to support fractional units.
-- category_id FK → categories (nullable for legacy / uncategorized products).
-- ============================================================
CREATE TABLE IF NOT EXISTS products (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    supplier_id     INT UNSIGNED    NULL,
    category_id     INT UNSIGNED    NULL      COMMENT 'FK → categories. NULL = uncategorized',
    sku             VARCHAR(100)    NULL      COMMENT 'Optional barcode / internal code',
    name            VARCHAR(255)    NOT NULL,
    brand           VARCHAR(100)    NULL,
    unit_cost       DECIMAL(15, 2)  NOT NULL DEFAULT 0.00 COMMENT 'Purchase price snapshot',
    unit_price      DECIMAL(15, 2)  NOT NULL DEFAULT 0.00 COMMENT 'Sale price',
    stock           DECIMAL(15, 4)  NOT NULL DEFAULT 0.0000
                      COMMENT 'DECIMAL(15,4) supports fractional units (kg, m, etc.)',
    stock_min       DECIMAL(15, 4)  NOT NULL DEFAULT 0.0000 COMMENT 'Low-stock alert threshold',
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sku       (sku),
    INDEX idx_name          (name),
    INDEX idx_category      (category_id),
    INDEX idx_supplier      (supplier_id),
    INDEX idx_stock         (stock),
    INDEX idx_is_active     (is_active),
    INDEX idx_deleted_at    (deleted_at),
    CONSTRAINT fk_products_supplier
        FOREIGN KEY (supplier_id) REFERENCES suppliers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_products_category
        FOREIGN KEY (category_id) REFERENCES categories (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Product catalog. Stock adjusted atomically (SELECT … FOR UPDATE) on every sale/cancellation.';

-- ============================================================
-- 10. STOCK_MOVEMENTS
-- Immutable ledger of every stock change.
-- Written on: product create/update, sale, service part usage, adjustment.
-- NEVER delete from this table.
-- ============================================================
CREATE TABLE IF NOT EXISTS stock_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'BIGINT: high-volume table',
    product_id      INT UNSIGNED    NOT NULL,
    branch_id       INT UNSIGNED    NOT NULL DEFAULT 1,
    movement_type   ENUM('initial','purchase','adjustment','sale','service','return','write_off')
                      NOT NULL DEFAULT 'adjustment',
    quantity        DECIMAL(15, 4)  NOT NULL
                      COMMENT 'Signed: positive = stock in, negative = stock out',
    stock_before    DECIMAL(15, 4)  NOT NULL,
    stock_after     DECIMAL(15, 4)  NOT NULL,
    reference_type  VARCHAR(50)     NULL
                      COMMENT 'sales | service_orders | products (manual) | ...',
    reference_id    INT UNSIGNED    NULL,
    notes           TEXT            NULL,
    created_by      VARCHAR(150)    NULL      COMMENT 'username snapshot',
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_product       (product_id),
    INDEX idx_branch        (branch_id),
    INDEX idx_type          (movement_type),
    INDEX idx_created_at    (created_at),
    INDEX idx_reference     (reference_type, reference_id),
    CONSTRAINT fk_sm_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_sm_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Stock audit trail. Append-only. Every unit change must create a row here.';

-- ============================================================
-- 9a. CASH_SHIFTS
-- Cash register shift (turno de caja). A sale requires an open shift
-- in the same branch. Closing calculates expected vs actual cash.
-- ============================================================
CREATE TABLE IF NOT EXISTS cash_shifts (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id       INT UNSIGNED    NOT NULL DEFAULT 1,
    user_id         INT UNSIGNED    NOT NULL COMMENT 'Who opened the shift',
    opened_by       VARCHAR(150)    NOT NULL COMMENT 'Username snapshot',
    closed_by       VARCHAR(150)    NULL,
    status          ENUM('open','closed') NOT NULL DEFAULT 'open',
    opening_fund    DECIMAL(15, 2)  NOT NULL DEFAULT 0.00 COMMENT 'Cash placed in drawer at open',
    expected_cash   DECIMAL(15, 2)  NOT NULL DEFAULT 0.00 COMMENT 'Calculated: opening + cash sales - cash outs',
    actual_cash     DECIMAL(15, 2)  NULL      COMMENT 'Counted by cashier at close',
    difference      DECIMAL(15, 2)  NULL      COMMENT 'actual_cash - expected_cash (signed)',
    total_sales     DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total_cash_in   DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total_cash_out  DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    notes           TEXT            NULL,
    opened_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at       DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_branch        (branch_id),
    INDEX idx_user          (user_id),
    INDEX idx_status        (status),
    INDEX idx_opened_at     (opened_at),
    CONSTRAINT fk_shifts_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shifts_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Cash register shift. One open shift per branch at a time enforced in application layer.';

-- ============================================================
-- 9. SALES
-- Sale header. Detail lines live in sale_items.
-- ============================================================
CREATE TABLE IF NOT EXISTS sales (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id       INT UNSIGNED    NOT NULL DEFAULT 1,
    cash_shift_id   INT UNSIGNED    NULL      COMMENT 'FK → cash_shifts. NULL if no shift tracking.',
    customer_id     INT UNSIGNED    NULL,
    service_order_id INT UNSIGNED   NULL      COMMENT 'FK → service_orders when sale closes a repair',
    subtotal        DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    tax_amount      DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    discount        DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total           DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    amount_paid     DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    balance_due     DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    status          ENUM('pending','partial','paid','cancelled') NOT NULL DEFAULT 'pending',
    created_by      VARCHAR(150)    NULL      COMMENT 'Username snapshot at creation time',
    paid_by         VARCHAR(150)    NULL,
    notes           TEXT            NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    paid_at         DATETIME        NULL,
    deleted_at      DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_branch        (branch_id),
    INDEX idx_shift         (cash_shift_id),
    INDEX idx_customer      (customer_id),
    INDEX idx_service_order (service_order_id),
    INDEX idx_status        (status),
    INDEX idx_created_at    (created_at),
    INDEX idx_deleted_at    (deleted_at),
    CONSTRAINT fk_sales_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sales_customer
        FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_sales_shift
        FOREIGN KEY (cash_shift_id) REFERENCES cash_shifts (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_sales_service_order
        FOREIGN KEY (service_order_id) REFERENCES service_orders (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sale transaction header. Creation and cancellation modify product stock within a DB transaction.';

-- ============================================================
-- 10. SALE_ITEMS
-- Line items for each sale. Product stock is debited here.
-- ============================================================
CREATE TABLE IF NOT EXISTS sale_items (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    sale_id         INT UNSIGNED    NOT NULL,
    product_id      INT UNSIGNED    NULL      COMMENT 'NULL if product was deleted from catalog',
    description     VARCHAR(255)    NOT NULL  DEFAULT '',
    quantity        DECIMAL(15, 4)  NOT NULL  DEFAULT 1.0000,
    unit_cost       DECIMAL(15, 2)  NOT NULL  DEFAULT 0.00 COMMENT 'Snapshot at time of sale',
    unit_price      DECIMAL(15, 2)  NOT NULL  DEFAULT 0.00,
    subtotal        DECIMAL(15, 2)  NOT NULL  DEFAULT 0.00,
    tax_amount      DECIMAL(15, 2)  NOT NULL  DEFAULT 0.00,
    total           DECIMAL(15, 2)  NOT NULL  DEFAULT 0.00,
    PRIMARY KEY (id),
    INDEX idx_sale      (sale_id),
    INDEX idx_product   (product_id),
    CONSTRAINT fk_sale_items_sale
        FOREIGN KEY (sale_id) REFERENCES sales (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_sale_items_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sale line items. Cascades delete from parent sale.';

-- ============================================================
-- 11. PAYMENTS (Sales)
-- Partial or full payment records for sales.
-- ============================================================
CREATE TABLE IF NOT EXISTS payments (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    sale_id         INT UNSIGNED    NOT NULL,
    amount          DECIMAL(15, 2)  NOT NULL,
    method          ENUM('cash','transfer','card','credit','other') NOT NULL DEFAULT 'cash',
    reference       VARCHAR(100)    NULL      COMMENT 'Transferencia # / terminal # / etc.',
    registered_by   VARCHAR(150)    NULL,
    notes           TEXT            NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_sale          (sale_id),
    INDEX idx_method        (method),
    INDEX idx_created_at    (created_at),
    CONSTRAINT fk_payments_sale
        FOREIGN KEY (sale_id) REFERENCES sales (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Payment ledger for sales. Each row = one payment event. Sum = amount_paid in sales header.';

-- ============================================================
-- 11b. CASH_TRANSACTIONS
-- Immutable financial ledger. Every money-moving event writes here:
-- sales, service payments, cash_outs, cash adjustments.
-- NEVER delete from this table.
-- ============================================================
CREATE TABLE IF NOT EXISTS cash_transactions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    branch_id       INT UNSIGNED    NOT NULL DEFAULT 1,
    cash_shift_id   INT UNSIGNED    NULL,
    transaction_type ENUM('sale_payment','service_payment','cash_out','cash_in','adjustment','refund')
                      NOT NULL,
    amount          DECIMAL(15, 2)  NOT NULL COMMENT 'Signed: positive=in, negative=out',
    method          ENUM('cash','transfer','card','credit','other') NOT NULL DEFAULT 'cash',
    reference_type  VARCHAR(50)     NULL COMMENT 'sales | service_orders | cash_outs | ...',
    reference_id    INT UNSIGNED    NULL,
    description     VARCHAR(255)    NULL,
    registered_by   VARCHAR(150)    NULL COMMENT 'Username snapshot',
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_branch        (branch_id),
    INDEX idx_shift         (cash_shift_id),
    INDEX idx_type          (transaction_type),
    INDEX idx_method        (method),
    INDEX idx_created_at    (created_at),
    INDEX idx_reference     (reference_type, reference_id),
    CONSTRAINT fk_ct_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_ct_shift
        FOREIGN KEY (cash_shift_id) REFERENCES cash_shifts (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable financial ledger. Append-only. Every money movement creates a row here.';

-- ============================================================
-- 12. SERVICE_ORDERS
-- Repair order header. Parts and labor normalized as separate tables.
-- ============================================================
CREATE TABLE IF NOT EXISTS service_orders (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id           INT UNSIGNED    NOT NULL DEFAULT 1,
    customer_id         INT UNSIGNED    NULL,
    order_number        VARCHAR(30)     NULL GENERATED ALWAYS AS (CONCAT('SRV-', LPAD(id, 6, '0'))) STORED
                          COMMENT 'Auto human-readable reference number: SRV-000001',
    status              ENUM('received','diagnosing','quoted','awaiting_approval','in_repair',
                             'repaired','delivered','cancelled') NOT NULL DEFAULT 'received',
    payment_status      ENUM('pending','partial','paid') NOT NULL DEFAULT 'pending',
    total               DECIMAL(15, 2)  NOT NULL DEFAULT 0.00
                          COMMENT 'Sum of parts + labor. Recalculated on each item change.',
    amount_paid         DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    balance_due         DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    -- External repair provider (when sent out)
    external_provider   VARCHAR(100)    NULL      COMMENT 'e.g. SR Digital, Plaza, Jesús Imp.',
    external_status     ENUM('to_send','with_provider') NULL,
    -- Personnel tracking
    technician_id       INT UNSIGNED    NULL      COMMENT 'FK → users WHERE role=technician',
    received_by         VARCHAR(150)    NULL,
    paid_by             VARCHAR(150)    NULL,
    notes               TEXT            NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    delivered_at        DATETIME        NULL,
    paid_at             DATETIME        NULL,
    deleted_at          DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_branch            (branch_id),
    INDEX idx_customer          (customer_id),
    INDEX idx_status            (status),
    INDEX idx_payment_status    (payment_status),
    INDEX idx_created_at        (created_at),
    INDEX idx_deleted_at        (deleted_at),
    CONSTRAINT fk_so_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_so_customer
        FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_so_technician
        FOREIGN KEY (technician_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Repair service order. Parts and labor are normalized in separate child tables.';

-- ============================================================
-- 17. SERVICE_ORDER_HISTORY
-- Immutable log of every status transition on a service order.
-- NEVER delete from this table.
-- ============================================================
CREATE TABLE IF NOT EXISTS service_order_history (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_order_id    INT UNSIGNED    NOT NULL,
    from_status         VARCHAR(50)     NULL      COMMENT 'NULL on first insert (creation)',
    to_status           VARCHAR(50)     NOT NULL,
    user_id             INT UNSIGNED    NULL,
    changed_by          VARCHAR(150)    NULL      COMMENT 'username snapshot',
    notes               TEXT            NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_order         (service_order_id),
    INDEX idx_created_at    (created_at),
    CONSTRAINT fk_soh_order
        FOREIGN KEY (service_order_id) REFERENCES service_orders (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Status change history for service orders. Append-only — never delete.';

-- ============================================================
-- 13. SERVICE_ORDER_PARTS
-- Parts / spare parts used in a service order (1:N).
-- Each device being repaired can have multiple part line items.
-- ============================================================
CREATE TABLE IF NOT EXISTS service_order_parts (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    service_order_id    INT UNSIGNED    NOT NULL,
    product_id          INT UNSIGNED    NULL COMMENT 'NULL = part not in catalog (ad-hoc)',
    -- Device this part belongs to
    device_type         VARCHAR(80)     NOT NULL DEFAULT 'Other',
    device_brand        VARCHAR(100)    NULL,
    device_model        VARCHAR(100)    NULL,
    device_serial       VARCHAR(100)    NULL,
    device_color        VARCHAR(50)     NULL,
    device_condition    VARCHAR(80)     NULL     DEFAULT 'Off'
                          COMMENT 'Physical state at receipt: Off, On, Broken, etc.',
    accessories         TEXT            NULL,
    reported_issue      TEXT            NOT NULL COMMENT 'Falla reportada por el cliente',
    -- Diagnosis / repair
    diagnosis           TEXT            NULL,
    solution            TEXT            NULL,
    -- Costing
    description         VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'Part or service description',
    quantity            DECIMAL(15, 4)  NOT NULL DEFAULT 1.0000,
    unit_cost           DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    unit_price          DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    line_total          DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    -- Status
    item_status         ENUM('pending','sourcing','received','installed','cancelled')
                          NOT NULL DEFAULT 'pending',
    priority            TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_service_order     (service_order_id),
    INDEX idx_product           (product_id),
    INDEX idx_item_status       (item_status),
    CONSTRAINT fk_so_parts_order
        FOREIGN KEY (service_order_id) REFERENCES service_orders (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_so_parts_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Parts/spare parts per service order device. Each row = one part consumed in the repair.';

-- ============================================================
-- 14. SERVICE_ORDER_LABOR
-- Labor / work items per service order (1:N).
-- Separates human work billing from parts billing.
-- ============================================================
CREATE TABLE IF NOT EXISTS service_order_labor (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    service_order_id    INT UNSIGNED    NOT NULL,
    description         VARCHAR(255)    NOT NULL COMMENT 'e.g. Diagnóstico, Cambio de pantalla, Etc.',
    technician          VARCHAR(150)    NULL,
    hours               DECIMAL(6, 2)   NULL      COMMENT 'Optional: billed hours',
    unit_price          DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    quantity            DECIMAL(6, 2)   NOT NULL DEFAULT 1.00,
    line_total          DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_service_order (service_order_id),
    CONSTRAINT fk_so_labor_order
        FOREIGN KEY (service_order_id) REFERENCES service_orders (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Labor/work items per service order. Decoupled from parts for independent cost analysis.';

-- ============================================================
-- 15. SERVICE_PAYMENTS
-- Payment ledger for service orders (mirrors payments table).
-- ============================================================
CREATE TABLE IF NOT EXISTS service_payments (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    service_order_id    INT UNSIGNED    NOT NULL,
    amount              DECIMAL(15, 2)  NOT NULL,
    method              ENUM('cash','transfer','card','credit','other') NOT NULL DEFAULT 'cash',
    reference           VARCHAR(100)    NULL,
    registered_by       VARCHAR(150)    NULL,
    notes               TEXT            NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_service_order (service_order_id),
    INDEX idx_method        (method),
    INDEX idx_created_at    (created_at),
    CONSTRAINT fk_svc_payments_order
        FOREIGN KEY (service_order_id) REFERENCES service_orders (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Payment ledger for service orders. Symmetric to payments table for sales.';

-- ============================================================
-- 16. CASH_OUTS
-- Operational expenses and cash outflows.
-- ============================================================
CREATE TABLE IF NOT EXISTS cash_outs (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id   INT UNSIGNED    NOT NULL DEFAULT 1,
    concept     VARCHAR(255)    NOT NULL,
    category    VARCHAR(100)    NULL,
    description TEXT            NULL,
    amount      DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    method      ENUM('cash','transfer','card','other') NOT NULL DEFAULT 'cash',
    registered_by VARCHAR(150)  NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_branch        (branch_id),
    INDEX idx_category      (category),
    INDEX idx_method        (method),
    INDEX idx_created_at    (created_at),
    INDEX idx_deleted_at    (deleted_at),
    CONSTRAINT fk_cash_outs_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Expense/outflow ledger. Edit and delete restricted to CEO role.';

-- ============================================================
-- 17. CASH_ADJUSTMENTS
-- CEO-only manual override on cash register totals.
-- ============================================================
CREATE TABLE IF NOT EXISTS cash_adjustments (
    id                      INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    cash_override           DECIMAL(15, 2)  NULL,
    transfer_override       DECIMAL(15, 2)  NULL,
    reason                  TEXT            NULL,
    registered_by           VARCHAR(150)    NULL,
    created_at              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Manual cash register overrides. CEO only. Last record wins on UI calculation.';

-- ============================================================
-- 18. CASH_CUTS
-- End-of-shift or end-of-day register snapshot.
-- ============================================================
CREATE TABLE IF NOT EXISTS cash_cuts (
    id                      INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    branch_id               INT UNSIGNED    NULL,
    period_from             DATETIME        NULL,
    period_to               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    total_sales             DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total_cash              DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total_transfers         DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    total_cash_outs         DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    opening_fund            DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    closing_total           DECIMAL(15, 2)  NOT NULL DEFAULT 0.00,
    registered_by           VARCHAR(150)    NULL,
    notes                   TEXT            NULL,
    PRIMARY KEY (id),
    INDEX idx_branch        (branch_id),
    INDEX idx_period_to     (period_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Shift/day cash register cut. Historical snapshot — never updated after insert.';

-- ============================================================
-- 19. CUSTOMER_FOLLOW_UPS
-- CRM: contact log for VIP / frequent customers.
-- ============================================================
CREATE TABLE IF NOT EXISTS customer_follow_ups (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    customer_id     INT UNSIGNED    NOT NULL,
    channel         ENUM('whatsapp','phone','email','in_person') NOT NULL DEFAULT 'whatsapp',
    notes           TEXT            NULL,
    performed_by    VARCHAR(100)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_customer  (customer_id),
    INDEX idx_created_at (created_at),
    CONSTRAINT fk_follow_ups_customer
        FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Contact history for CRM follow-up. Soft-delete not needed: append-only log.';

-- ============================================================
-- 20. CUSTOMER_NOTIFICATIONS
-- Queue of system-generated alerts for inactive VIP customers.
-- ============================================================
CREATE TABLE IF NOT EXISTS customer_notifications (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    type            ENUM('inactive_customers','vip_customers','new_customers') NOT NULL,
    payload         JSON            NULL      COMMENT 'Snapshot of customer data at generation time',
    is_read         TINYINT(1)      NOT NULL DEFAULT 0,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at         DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_is_read   (is_read),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Notification queue generated by cron jobs for CRM alerts.';

-- ============================================================
-- 21. SAVED_REPORTS
-- CEO/Admin reports saved for historical reference.
-- ============================================================
CREATE TABLE IF NOT EXISTS saved_reports (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED    NULL,
    name            VARCHAR(150)    NOT NULL,
    type            VARCHAR(50)     NOT NULL DEFAULT 'general',
    parameters      JSON            NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at      DATETIME        NULL,
    PRIMARY KEY (id),
    INDEX idx_type          (type),
    INDEX idx_user          (user_id),
    INDEX idx_created_at    (created_at),
    INDEX idx_deleted_at    (deleted_at),
    CONSTRAINT fk_saved_reports_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Saved reports for historical financial analysis. CEO and Admin access only.';

-- ============================================================
-- 22. AUDIT_LOGS
-- Immutable system event log. NEVER delete records from this table.
-- ============================================================
CREATE TABLE IF NOT EXISTS audit_logs (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'BIGINT: high-volume table',
    user_id     INT UNSIGNED    NULL,
    action      VARCHAR(100)    NOT NULL
                  COMMENT 'LOGIN_OK | LOGIN_FAIL | SALE_CREATED | ORDER_DELETED | PAYMENT_REVERSED | ...',
    entity_type VARCHAR(50)     NULL      COMMENT 'sales | service_orders | users | ...',
    entity_id   INT UNSIGNED    NULL,
    details     TEXT            NULL      COMMENT 'JSON or descriptive text of the event',
    ip_address  VARCHAR(45)     NULL,
    user_agent  VARCHAR(512)    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_user          (user_id),
    INDEX idx_action        (action),
    INDEX idx_entity        (entity_type, entity_id),
    INDEX idx_created_at    (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable audit trail. NEVER truncate or delete in production. Partition by month for scale.';

-- ============================================================
-- 23. RATE_LIMITS
-- Per-IP, per-context request throttling.
-- ============================================================
CREATE TABLE IF NOT EXISTS rate_limits (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    ip_address  VARCHAR(45)     NOT NULL,
    context     VARCHAR(50)     NOT NULL DEFAULT 'api'
                  COMMENT 'login | api | settings | reports | license | ...',
    hit_at      INT UNSIGNED    NOT NULL COMMENT 'Unix timestamp of the request',
    PRIMARY KEY (id),
    INDEX idx_ip_context    (ip_address, context),
    INDEX idx_hit_at        (hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rate limiting store. Records older than 60s are purged by middleware on each request.';

-- ============================================================
-- SEED DATA
-- ============================================================

-- Default branch
INSERT IGNORE INTO branches (id, name, is_active) VALUES
(1, 'Matriz', 1);

-- License (inactive — CEO activates from UI)
INSERT IGNORE INTO licenses (id, company_name, plan, max_users, is_active) VALUES
(1, 'NeoCode Solutions', 'basic', 2, 0);

-- Default product categories
INSERT IGNORE INTO categories (id, name, description) VALUES
(1,  'Smartphones',     'Teléfonos inteligentes nuevos y usados'),
(2,  'Accesorios',      'Fundas, cables, cargadores, audífonos'),
(3,  'Refacciones',     'Pantallas, baterías y piezas de reparación'),
(4,  'Computadoras',    'Laptops, desktops y periféricos'),
(5,  'Tablets',         'iPads y tabletas Android'),
(6,  'Relojes',         'Smartwatches y relojes digitales'),
(7,  'Audio',           'Bocinas, audífonos y sistemas de sonido'),
(8,  'Gaming',          'Consolas y accesorios de juego'),
(9,  'Servicios',       'Mano de obra y servicios técnicos'),
(10, 'Otros',           'Productos sin categoría específica');

-- Default system settings
INSERT IGNORE INTO settings (key_name, value, description) VALUES
('company_name',    'NeoCode Solutions',    'Business name displayed on receipts and reports'),
('phone',           '',                     'Primary business phone'),
('email',           'admin@neocode.com.mx', 'Primary contact email'),
('address',         '',                     'Business address'),
('tax_rate',        '16.00',                'Default VAT / IVA percentage'),
('currency',        'MXN',                  'Operating currency code (ISO 4217)'),
('timezone',        'America/Mexico_City',  'Server timezone for report generation'),
('session_ttl',     '480',                  'Session idle timeout in minutes');

-- CEO user (LeonelRamirez)
-- Default password: 'Neocode2025!'
-- !! CHANGE IMMEDIATELY AFTER FIRST DEPLOY !!
-- To regenerate hash: php -r "echo password_hash('YourPassword', PASSWORD_BCRYPT, ['cost'=>12]);"
INSERT IGNORE INTO users
    (id, branch_id, name, username, email, password_hash, role, status)
VALUES (
    1,
    1,
    'Leonel Ramirez',
    'LeonelRamirez',
    'leonel@neocode.com.mx',
    '$2y$12$LQv3c1yqBWVHxkd0LHAkCOYz6TqznmGihYWog9mv6g7/o1XHHnFru', -- hash of 'Neocode2025!'
    'ceo',
    'active'
);

-- ============================================================
-- POST-INSTALL CHECKLIST
-- ============================================================
-- 1. Change CEO password via UPDATE users SET password_hash=? WHERE username='LeonelRamirez'
-- 2. Activate license from the UI (settings/license page).
-- 3. Add additional branches in the admin panel.
-- 4. REMOVE or DISABLE api/setup_db.php after successful install.
-- 5. For future schema changes, create files in database/migrations/
--    using the format: YYYYMMDD_HHMMSS_description.sql
-- ============================================================

SET FOREIGN_KEY_CHECKS = 1;
