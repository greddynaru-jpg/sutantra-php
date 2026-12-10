-- ─────────────────────────────────────────────────────────────────────────────
-- Bulk Orders schema — one-time update for the EXISTING Hostinger database
-- ─────────────────────────────────────────────────────────────────────────────
-- The deployment pipeline does not run `php artisan migrate`, so run this once
-- against the same database configured in sutantra-api/.env (DB_DATABASE).
--
-- What this does:
--   • Adds the Bulk Orders columns that the module needs (including the
--     editable per-order seller address and LMN HOME FOODS phone number).
--   • Adds a UNIQUE index so each bulk order keeps one invoice number.
--   • Does NOT create/drop tables, does NOT touch any other table, and does
--     NOT modify or delete existing bulk_orders rows.
--
-- Recommended: take a database backup first (Hostinger → phpMyAdmin → Export).
--
-- ── Option A (recommended): idempotent MySQL/MariaDB script ──────────────────
-- Safe to run more than once; skips anything that already exists.

DELIMITER $$

DROP PROCEDURE IF EXISTS ensure_bulk_orders_schema$$
CREATE PROCEDURE ensure_bulk_orders_schema()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'address'
    ) THEN
        ALTER TABLE `bulk_orders` ADD COLUMN `address` TEXT NULL AFTER `company`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'delivery_charges'
    ) THEN
        ALTER TABLE `bulk_orders`
            ADD COLUMN `delivery_charges` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `price`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'seller_address'
    ) THEN
        ALTER TABLE `bulk_orders` ADD COLUMN `seller_address` TEXT NULL AFTER `company_name`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'seller_phone'
    ) THEN
        ALTER TABLE `bulk_orders` ADD COLUMN `seller_phone` VARCHAR(30) NULL AFTER `seller_address`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'invoice_number'
    ) THEN
        ALTER TABLE `bulk_orders`
            ADD COLUMN `invoice_number` VARCHAR(40) NULL AFTER `udyam_registration`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND COLUMN_NAME = 'invoice_generated_at'
    ) THEN
        ALTER TABLE `bulk_orders`
            ADD COLUMN `invoice_generated_at` TIMESTAMP NULL AFTER `invoice_number`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'bulk_orders'
          AND INDEX_NAME = 'bulk_orders_invoice_number_unique'
    ) THEN
        ALTER TABLE `bulk_orders`
            ADD UNIQUE KEY `bulk_orders_invoice_number_unique` (`invoice_number`);
    END IF;
END$$

DELIMITER ;

CALL ensure_bulk_orders_schema();
DROP PROCEDURE IF EXISTS ensure_bulk_orders_schema;

-- Verify (optional):
-- SHOW COLUMNS FROM `bulk_orders`;
-- SHOW INDEX FROM `bulk_orders` WHERE Key_name = 'bulk_orders_invoice_number_unique';


-- ── Option B: plain one-time ALTER (only if the columns do not exist yet) ────
-- Uncomment and run these lines INSTEAD of Option A. If any column already
-- exists, remove that ADD line (MySQL will not accept a duplicate column).

-- ALTER TABLE `bulk_orders`
--     ADD COLUMN `address` TEXT NULL AFTER `company`,
--     ADD COLUMN `delivery_charges` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `price`,
--     ADD COLUMN `seller_address` TEXT NULL AFTER `company_name`,
--     ADD COLUMN `seller_phone` VARCHAR(30) NULL AFTER `seller_address`,
--     ADD COLUMN `invoice_number` VARCHAR(40) NULL AFTER `udyam_registration`,
--     ADD COLUMN `invoice_generated_at` TIMESTAMP NULL AFTER `invoice_number`,
--     ADD UNIQUE KEY `bulk_orders_invoice_number_unique` (`invoice_number`);


-- ── Option C: run the Laravel migration manually via SSH/terminal ───────────
-- From the sutantra-api directory:
--     php artisan migrate --path=database/migrations/2026_12_09_000000_ensure_bulk_orders_schema.php --force
--     php artisan migrate --path=database/migrations/2026_12_10_114730_add_seller_phone_to_bulk_orders.php --force
-- Those migrations are idempotent and perform the same changes.
