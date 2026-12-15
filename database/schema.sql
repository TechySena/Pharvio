-- ============================================================================
-- PHARVIO — Pharmacy Management & POS System
-- Complete Database Schema
-- Engine: InnoDB | Charset: utf8mb4 | Currency: GHS DECIMAL(12,2)
--
-- This file is DROP-SAFE: re-importing it replaces the pharvio database and
-- all of its data with a fresh, seeded installation.
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `pharvio` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `pharvio`;

-- Drop existing tables in dependency order (children before parents).
DROP TABLE IF EXISTS `audit_logs`, `settings`, `notifications`, `payroll`,
    `attendance`, `employees`, `sale_payments`, `stock_movements`,
    `return_items`, `returns`, `sale_items`, `sales`, `customers`,
    `medicine_batches`, `purchase_items`, `purchases`, `suppliers`,
    `medicines`, `medicine_units`, `medicine_categories`, `expenses`,
    `income`, `accounts`, `users`, `role_permissions`, `permissions`, `roles`;

-- ============================================================================
-- 1. ACCESS CONTROL
-- ============================================================================

CREATE TABLE `roles` (
    `id`          INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(100)     NOT NULL,
    `slug`        VARCHAR(100)     NOT NULL,
    `description` VARCHAR(255)     NULL DEFAULT NULL,
    `is_system`   TINYINT(1)       NOT NULL DEFAULT 0,
    `created_at`  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_roles_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `permissions` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(100)    NOT NULL,
    `slug`        VARCHAR(120)    NOT NULL,
    `module`      VARCHAR(80)     NOT NULL DEFAULT 'general',
    `description` VARCHAR(255)    NULL DEFAULT NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_permissions_slug` (`slug`),
    KEY `idx_permissions_module` (`module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_permissions` (
    `role_id`       INT UNSIGNED NOT NULL,
    `permission_id` INT UNSIGNED NOT NULL,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`role_id`, `permission_id`),
    KEY `idx_rp_permission` (`permission_id`),
    CONSTRAINT `fk_rp_role`       FOREIGN KEY (`role_id`)       REFERENCES `roles` (`id`)       ON DELETE CASCADE,
    CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
    `id`                   INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `role_id`              INT UNSIGNED    NOT NULL,
    `employee_id`          INT UNSIGNED    NULL DEFAULT NULL,
    `name`                 VARCHAR(150)    NOT NULL,
    `email`                VARCHAR(150)    NOT NULL,
    `username`             VARCHAR(80)     NOT NULL,
    `password`             VARCHAR(255)    NOT NULL,
    `phone`                VARCHAR(30)     NULL DEFAULT NULL,
    `avatar`               VARCHAR(255)    NULL DEFAULT NULL,
    `status`               ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active',
    `must_change_password` TINYINT(1)      NOT NULL DEFAULT 0,
    `last_login_at`        DATETIME        NULL DEFAULT NULL,
    `last_login_ip`        VARCHAR(45)     NULL DEFAULT NULL,
    `failed_attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `locked_until`         DATETIME        NULL DEFAULT NULL,
    `remember_token`       VARCHAR(100)    NULL DEFAULT NULL,
    `created_at`           TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`           TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`           DATETIME        NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    UNIQUE KEY `uq_users_username` (`username`),
    KEY `idx_users_role` (`role_id`),
    KEY `idx_users_status` (`status`),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 2. FINANCE / ACCOUNTING
-- ============================================================================

CREATE TABLE `accounts` (
    `id`             INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100)    NOT NULL,
    `type`           ENUM('cash','mobile_money','bank','other') NOT NULL DEFAULT 'cash',
    `account_number` VARCHAR(60)     NULL DEFAULT NULL,
    `description`    VARCHAR(255)    NULL DEFAULT NULL,
    `is_default`     TINYINT(1)      NOT NULL DEFAULT 0,
    `opening_balance` DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
    `status`         TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_accounts_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `income` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `account_id`     INT UNSIGNED NULL DEFAULT NULL,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL,
    `amount`         DECIMAL(12,2) NOT NULL,
    `source`         VARCHAR(150) NOT NULL,
    `description`    VARCHAR(500) NULL DEFAULT NULL,
    `income_date`    DATE         NOT NULL,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer','credit','other') NOT NULL DEFAULT 'cash',
    `reference`      VARCHAR(100) NULL DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_income_date` (`income_date`),
    KEY `idx_income_account` (`account_id`),
    KEY `idx_income_user` (`user_id`),
    CONSTRAINT `fk_income_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_income_user`    FOREIGN KEY (`user_id`)    REFERENCES `users` (`id`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `expenses` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category`       VARCHAR(100) NOT NULL DEFAULT 'other',
    `account_id`     INT UNSIGNED NULL DEFAULT NULL,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL,
    `payee`          VARCHAR(150) NULL DEFAULT NULL,
    `amount`         DECIMAL(12,2) NOT NULL,
    `expense_date`   DATE         NOT NULL,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer','other') NOT NULL DEFAULT 'cash',
    `description`    VARCHAR(500) NULL DEFAULT NULL,
    `reference`      VARCHAR(100) NULL DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_expenses_category` (`category`),
    KEY `idx_expenses_date` (`expense_date`),
    KEY `idx_expenses_account` (`account_id`),
    KEY `idx_expenses_user` (`user_id`),
    CONSTRAINT `fk_expenses_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_expenses_user`    FOREIGN KEY (`user_id`)    REFERENCES `users` (`id`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. PHARMACY CATALOGUE
-- ============================================================================

CREATE TABLE `medicine_categories` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_medcat_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `medicine_units` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`         VARCHAR(60)  NOT NULL,
    `abbreviation` VARCHAR(20)  NOT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_unit_name` (`name`),
    UNIQUE KEY `uq_unit_abbr` (`abbreviation`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `medicines` (
    `id`              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `category_id`     INT UNSIGNED     NULL DEFAULT NULL,
    `unit_id`         INT UNSIGNED     NULL DEFAULT NULL,
    `name`            VARCHAR(150)     NOT NULL,
    `generic_name`    VARCHAR(150)     NULL DEFAULT NULL,
    `brand`           VARCHAR(120)     NULL DEFAULT NULL,
    `dosage_form`     VARCHAR(60)      NULL DEFAULT NULL,
    `strength`        VARCHAR(60)      NULL DEFAULT NULL,
    `barcode`         VARCHAR(100)     NULL DEFAULT NULL,
    `sku`             VARCHAR(80)      NULL DEFAULT NULL,
    `description`     TEXT             NULL,
    `is_prescription` TINYINT(1)       NOT NULL DEFAULT 0,
    `reorder_level`   INT UNSIGNED     NOT NULL DEFAULT 10,
    `cost_price`      DECIMAL(12,2)    NOT NULL DEFAULT 0.00,
    `selling_price`   DECIMAL(12,2)    NOT NULL DEFAULT 0.00,
    `status`          ENUM('active','inactive','discontinued') NOT NULL DEFAULT 'active',
    `created_at`      TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`      DATETIME         NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_medicines_sku` (`sku`),
    UNIQUE KEY `uq_medicines_barcode` (`barcode`),
    KEY `idx_medicines_name` (`name`),
    KEY `idx_medicines_category` (`category_id`),
    KEY `idx_medicines_unit` (`unit_id`),
    KEY `idx_medicines_status` (`status`),
    CONSTRAINT `fk_medicines_category` FOREIGN KEY (`category_id`) REFERENCES `medicine_categories` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_medicines_unit`     FOREIGN KEY (`unit_id`)     REFERENCES `medicine_units` (`id`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. SUPPLIERS
-- ============================================================================

CREATE TABLE `suppliers` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(150) NOT NULL,
    `contact_person` VARCHAR(120) NULL DEFAULT NULL,
    `email`          VARCHAR(150) NULL DEFAULT NULL,
    `phone`          VARCHAR(30)  NULL DEFAULT NULL,
    `address`        VARCHAR(255) NULL DEFAULT NULL,
    `city`           VARCHAR(100) NULL DEFAULT NULL,
    `region`         VARCHAR(100) NULL DEFAULT NULL,
    `tax_id`         VARCHAR(60)  NULL DEFAULT NULL,
    `notes`          TEXT         NULL,
    `status`         ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_suppliers_name` (`name`),
    KEY `idx_suppliers_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 5. PURCHASING
-- ============================================================================

CREATE TABLE `purchases` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `invoice_number` VARCHAR(50)  NOT NULL,
    `supplier_id`    INT UNSIGNED NOT NULL,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL,
    `purchase_date`  DATE         NOT NULL,
    `subtotal`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `tax`            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `total`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `amount_paid`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer','credit','other') NOT NULL DEFAULT 'credit',
    `status`         ENUM('pending','received','partial','completed','cancelled') NOT NULL DEFAULT 'pending',
    `notes`          TEXT         NULL,
    `received_at`    DATETIME     NULL DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_purchases_invoice` (`invoice_number`),
    KEY `idx_purchases_supplier` (`supplier_id`),
    KEY `idx_purchases_date` (`purchase_date`),
    KEY `idx_purchases_user` (`user_id`),
    KEY `idx_purchases_status` (`status`),
    CONSTRAINT `fk_purchases_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
    CONSTRAINT `fk_purchases_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `purchase_items` (
    `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `purchase_id`   INT UNSIGNED  NOT NULL,
    `medicine_id`   INT UNSIGNED  NOT NULL,
    `batch_number`  VARCHAR(100)  NULL DEFAULT NULL,
    `batch_id`      INT UNSIGNED  NULL DEFAULT NULL,
    `quantity`      INT UNSIGNED  NOT NULL,
    `cost_price`    DECIMAL(12,2) NOT NULL,
    `selling_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `expiry_date`   DATE          NULL DEFAULT NULL,
    `line_total`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `created_at`    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pi_purchase` (`purchase_id`),
    KEY `idx_pi_medicine` (`medicine_id`),
    KEY `idx_pi_batch` (`batch_id`),
    CONSTRAINT `fk_pi_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pi_medicine` FOREIGN KEY (`medicine_id`) REFERENCES `medicines` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 6. STOCK / BATCHES
-- ============================================================================

CREATE TABLE `medicine_batches` (
    `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `medicine_id`       INT UNSIGNED NOT NULL,
    `supplier_id`       INT UNSIGNED NULL DEFAULT NULL,
    `purchase_item_id`  INT UNSIGNED NULL DEFAULT NULL,
    `batch_number`      VARCHAR(100) NOT NULL,
    `manufacturing_date` DATE        NULL DEFAULT NULL,
    `expiry_date`       DATE         NOT NULL,
    `quantity`          INT UNSIGNED NOT NULL DEFAULT 0,
    `initial_quantity`  INT UNSIGNED NOT NULL DEFAULT 0,
    `cost_price`        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `selling_price`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `status`            ENUM('available','low','depleted','expired','disposed','quarantined') NOT NULL DEFAULT 'available',
    `notes`             VARCHAR(255) NULL DEFAULT NULL,
    `created_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_batch_number` (`medicine_id`, `batch_number`),
    KEY `idx_batches_expiry` (`expiry_date`),
    KEY `idx_batches_status` (`status`),
    KEY `idx_batches_supplier` (`supplier_id`),
    KEY `idx_batches_purchase_item` (`purchase_item_id`),
    CONSTRAINT `fk_batches_medicine`      FOREIGN KEY (`medicine_id`)      REFERENCES `medicines` (`id`)       ON DELETE CASCADE,
    CONSTRAINT `fk_batches_supplier`      FOREIGN KEY (`supplier_id`)      REFERENCES `suppliers` (`id`)       ON DELETE SET NULL,
    CONSTRAINT `fk_batches_purchase_item` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_movements` (
    `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `medicine_id`      INT UNSIGNED NOT NULL,
    `batch_id`         INT UNSIGNED NOT NULL,
    `movement_type`    ENUM('opening_stock','purchase','sale','sale_return','purchase_return','adjustment_in','adjustment_out','damaged','expired','transfer_in','transfer_out') NOT NULL,
    `quantity`         INT          NOT NULL,
    `previous_quantity` INT         NOT NULL DEFAULT 0,
    `new_quantity`     INT          NOT NULL DEFAULT 0,
    `unit_cost`        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `reference_type`   VARCHAR(60)  NULL DEFAULT NULL,
    `reference_id`     INT UNSIGNED NULL DEFAULT NULL,
    `notes`            VARCHAR(255) NULL DEFAULT NULL,
    `user_id`          INT UNSIGNED NULL DEFAULT NULL,
    `created_at`       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sm_medicine` (`medicine_id`),
    KEY `idx_sm_batch` (`batch_id`),
    KEY `idx_sm_type` (`movement_type`),
    KEY `idx_sm_reference` (`reference_type`, `reference_id`),
    KEY `idx_sm_created` (`created_at`),
    KEY `idx_sm_user` (`user_id`),
    CONSTRAINT `fk_sm_medicine` FOREIGN KEY (`medicine_id`) REFERENCES `medicines` (`id`),
    CONSTRAINT `fk_sm_batch`    FOREIGN KEY (`batch_id`)    REFERENCES `medicine_batches` (`id`),
    CONSTRAINT `fk_sm_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 7. CUSTOMERS
-- ============================================================================

CREATE TABLE `customers` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`          VARCHAR(150) NOT NULL,
    `phone`         VARCHAR(30)  NULL DEFAULT NULL,
    `email`         VARCHAR(150) NULL DEFAULT NULL,
    `address`       VARCHAR(255) NULL DEFAULT NULL,
    `date_of_birth` DATE         NULL DEFAULT NULL,
    `customer_type` ENUM('retail','wholesale','institutional','walk_in') NOT NULL DEFAULT 'walk_in',
    `credit_limit`  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `balance`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `status`        ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `notes`         TEXT         NULL,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`    DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_customers_name` (`name`),
    KEY `idx_customers_phone` (`phone`),
    KEY `idx_customers_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 7a. CUSTOMER PAYMENTS
-- ============================================================================

CREATE TABLE `customer_payments` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `customer_id`    INT UNSIGNED NOT NULL,
    `amount`         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer') NOT NULL DEFAULT 'cash',
    `reference`      VARCHAR(100) NULL DEFAULT NULL,
    `payment_date`   DATE         NOT NULL,
    `notes`          TEXT         NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cp_customer` (`customer_id`),
    KEY `idx_cp_user` (`user_id`),
    CONSTRAINT `fk_cp_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
    CONSTRAINT `fk_cp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 8. SALES
-- ============================================================================

CREATE TABLE `sales` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `receipt_number` VARCHAR(50)  NOT NULL,
    `customer_id`    INT UNSIGNED NULL DEFAULT NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `sale_date`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `subtotal`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `tax`            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `total`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `amount_paid`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `change_due`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer','credit') NOT NULL DEFAULT 'cash',
    `payment_status` ENUM('paid','partial','unpaid','refunded') NOT NULL DEFAULT 'paid',
    `status`         ENUM('completed','void','returned') NOT NULL DEFAULT 'completed',
    `notes`          TEXT         NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sales_receipt` (`receipt_number`),
    KEY `idx_sales_customer` (`customer_id`),
    KEY `idx_sales_user` (`user_id`),
    KEY `idx_sales_date` (`sale_date`),
    KEY `idx_sales_status` (`status`),
    CONSTRAINT `fk_sales_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_sales_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sale_items` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sale_id`      INT UNSIGNED NOT NULL,
    `medicine_id`  INT UNSIGNED NOT NULL,
    `batch_id`     INT UNSIGNED NOT NULL,
    `quantity`     INT UNSIGNED NOT NULL,
    `unit_price`   DECIMAL(12,2) NOT NULL,
    `cost_price`   DECIMAL(12,2) NOT NULL,
    `discount`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `line_total`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `returned_qty` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_si_sale` (`sale_id`),
    KEY `idx_si_medicine` (`medicine_id`),
    KEY `idx_si_batch` (`batch_id`),
    CONSTRAINT `fk_si_sale`     FOREIGN KEY (`sale_id`)     REFERENCES `sales` (`id`)     ON DELETE CASCADE,
    CONSTRAINT `fk_si_medicine` FOREIGN KEY (`medicine_id`) REFERENCES `medicines` (`id`),
    CONSTRAINT `fk_si_batch`    FOREIGN KEY (`batch_id`)    REFERENCES `medicine_batches` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sale_payments` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sale_id`        INT UNSIGNED NOT NULL,
    `amount`         DECIMAL(12,2) NOT NULL,
    `payment_method` ENUM('cash','mobile_money','card','bank_transfer','credit') NOT NULL,
    `reference`      VARCHAR(100) NULL DEFAULT NULL,
    `paid_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_spay_sale` (`sale_id`),
    KEY `idx_spay_user` (`user_id`),
    CONSTRAINT `fk_spay_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_spay_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 9. RETURNS
-- ============================================================================

CREATE TABLE `returns` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `return_number`  VARCHAR(50)  NOT NULL,
    `sale_id`        INT UNSIGNED NOT NULL,
    `customer_id`    INT UNSIGNED NULL DEFAULT NULL,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL,
    `return_date`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `total`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `refund_method`  ENUM('cash','mobile_money','card','bank_transfer','credit') NULL DEFAULT NULL,
    `status`         ENUM('pending','approved','completed','cancelled') NOT NULL DEFAULT 'pending',
    `reason`         VARCHAR(255) NULL DEFAULT NULL,
    `notes`          TEXT         NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_returns_number` (`return_number`),
    KEY `idx_returns_sale` (`sale_id`),
    KEY `idx_returns_customer` (`customer_id`),
    KEY `idx_returns_user` (`user_id`),
    KEY `idx_returns_date` (`return_date`),
    CONSTRAINT `fk_returns_sale`     FOREIGN KEY (`sale_id`)     REFERENCES `sales` (`id`),
    CONSTRAINT `fk_returns_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_returns_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `return_items` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `return_id`    INT UNSIGNED NOT NULL,
    `sale_item_id` INT UNSIGNED NOT NULL,
    `medicine_id`  INT UNSIGNED NOT NULL,
    `batch_id`     INT UNSIGNED NOT NULL,
    `quantity`     INT UNSIGNED NOT NULL,
    `unit_price`   DECIMAL(12,2) NOT NULL,
    `line_total`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `reason`       VARCHAR(255) NULL DEFAULT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ri_return` (`return_id`),
    KEY `idx_ri_sale_item` (`sale_item_id`),
    KEY `idx_ri_medicine` (`medicine_id`),
    KEY `idx_ri_batch` (`batch_id`),
    CONSTRAINT `fk_ri_return`    FOREIGN KEY (`return_id`)    REFERENCES `returns` (`id`)    ON DELETE CASCADE,
    CONSTRAINT `fk_ri_sale_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`),
    CONSTRAINT `fk_ri_medicine`  FOREIGN KEY (`medicine_id`)  REFERENCES `medicines` (`id`),
    CONSTRAINT `fk_ri_batch`     FOREIGN KEY (`batch_id`)     REFERENCES `medicine_batches` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 10. EMPLOYEES / ATTENDANCE / PAYROLL
-- ============================================================================

CREATE TABLE `employees` (
    `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `employee_code`      VARCHAR(30)  NOT NULL,
    `name`               VARCHAR(150) NOT NULL,
    `phone`              VARCHAR(30)  NULL DEFAULT NULL,
    `email`              VARCHAR(150) NULL DEFAULT NULL,
    `address`            VARCHAR(255) NULL DEFAULT NULL,
    `department`         VARCHAR(100) NULL DEFAULT NULL,
    `position`           VARCHAR(100) NOT NULL,
    `salary`             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `employment_status`  ENUM('active','on_leave','terminated','resigned') NOT NULL DEFAULT 'active',
    `date_joined`        DATE         NOT NULL,
    `created_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`         DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_emp_code` (`employee_code`),
    KEY `idx_emp_department` (`department`),
    KEY `idx_emp_status` (`employment_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attendance` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `employee_id` INT UNSIGNED NOT NULL,
    `date`        DATE         NOT NULL,
    `clock_in`    DATETIME     NULL DEFAULT NULL,
    `clock_out`   DATETIME     NULL DEFAULT NULL,
    `hours_worked` DECIMAL(5,2) NULL DEFAULT NULL,
    `status`      ENUM('present','absent','late','half_day','on_leave') NOT NULL DEFAULT 'present',
    `notes`       VARCHAR(255) NULL DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_attendance` (`employee_id`, `date`),
    KEY `idx_att_date` (`date`),
    KEY `idx_att_status` (`status`),
    CONSTRAINT `fk_att_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payroll` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `employee_id`     INT UNSIGNED NOT NULL,
    `pay_period_start` DATE       NOT NULL,
    `pay_period_end`  DATE         NOT NULL,
    `basic_salary`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `allowances`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `deductions`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `overtime_pay`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `net_salary`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `payment_date`    DATE         NULL DEFAULT NULL,
    `payment_method`  ENUM('cash','mobile_money','card','bank_transfer','other') NULL DEFAULT NULL,
    `status`          ENUM('pending','processing','paid','cancelled') NOT NULL DEFAULT 'pending',
    `notes`           TEXT         NULL,
    `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_payroll_employee` (`employee_id`),
    KEY `idx_payroll_period` (`pay_period_start`, `pay_period_end`),
    KEY `idx_payroll_status` (`status`),
    CONSTRAINT `fk_payroll_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 11. NOTIFICATIONS
-- ============================================================================

CREATE TABLE `notifications` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`    INT UNSIGNED NOT NULL,
    `title`      VARCHAR(150) NOT NULL,
    `message`    TEXT         NOT NULL,
    `type`       ENUM('info','warning','danger','success') NOT NULL DEFAULT 'info',
    `module`     VARCHAR(60)  NULL DEFAULT NULL,
    `is_read`    TINYINT(1)   NOT NULL DEFAULT 0,
    `link`       VARCHAR(255) NULL DEFAULT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notif_user` (`user_id`),
    KEY `idx_notif_read` (`is_read`),
    KEY `idx_notif_type` (`type`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 12. SETTINGS
-- ============================================================================

CREATE TABLE `settings` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(100) NOT NULL,
    `value`       TEXT         NULL,
    `description` VARCHAR(255) NULL DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_settings_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 13. AUDIT LOGS
-- ============================================================================

CREATE TABLE `audit_logs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`       INT UNSIGNED    NULL DEFAULT NULL,
    `action`        VARCHAR(60)     NOT NULL,
    `module`        VARCHAR(80)     NOT NULL DEFAULT 'system',
    `record_id`     INT UNSIGNED    NULL DEFAULT NULL,
    `old_values`    JSON            NULL,
    `new_values`    JSON            NULL,
    `description`   VARCHAR(500)    NULL DEFAULT NULL,
    `ip_address`    VARCHAR(45)     NULL DEFAULT NULL,
    `user_agent`    VARCHAR(500)    NULL DEFAULT NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_user` (`user_id`),
    KEY `idx_audit_action` (`action`),
    KEY `idx_audit_module` (`module`),
    KEY `idx_audit_created` (`created_at`),
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SEED DATA
-- ============================================================================

-- Roles
INSERT INTO `roles` (`name`, `slug`, `description`, `is_system`) VALUES
('Super Administrator', 'super_admin', 'Full system access', 1),
('Pharmacy Manager',    'pharmacy_manager', 'Manages pharmacy operations', 1),
('Pharmacist',          'pharmacist', 'Processes sales and manages customers', 1);

-- Permissions
INSERT INTO `permissions` (`name`, `slug`, `module`, `description`) VALUES
-- Dashboard
('View Dashboard',      'view-dashboard',      'dashboard', 'View the main dashboard'),
-- POS
('Access POS',          'access-pos',           'pos', 'Access the Point of Sale'),
('Process Sale',        'process-sale',         'pos', 'Process a new sale'),
('Apply POS Discount',  'pos-discount',         'pos', 'Apply discounts at POS'),
-- Medicines
('View Medicines',      'view-medicines',       'medicines', 'View medicine catalogue'),
('Create Medicine',     'create-medicine',      'medicines', 'Add new medicines'),
('Edit Medicine',       'edit-medicine',        'medicines', 'Edit medicine details'),
('Delete Medicine',     'delete-medicine',      'medicines', 'Delete medicines'),
('Manage Categories',   'manage-categories',    'medicines', 'Create and manage medicine categories'),
('Manage Units',        'manage-units',         'medicines', 'Create and manage medicine units'),
-- Batches
('View Batches',        'view-batches',         'batches', 'View medicine batches'),
('Create Batch',        'create-batch',         'batches', 'Create new batches'),
('Edit Batch',          'edit-batch',           'batches', 'Edit batch details'),
-- Inventory
('View Inventory',      'view-inventory',       'inventory', 'View inventory levels'),
('Adjust Stock',        'adjust-stock',         'inventory', 'Adjust stock quantities'),
('View Stock Movements','view-stock-movements', 'inventory', 'View stock movement history'),
-- Sales
('View Sales',          'view-sales',           'sales', 'View sales records'),
('Create Sale',         'create-sale',          'sales', 'Create new sales'),
('Edit Sale',           'edit-sale',            'sales', 'Edit sale records'),
('Void Sale',           'void-sale',            'sales', 'Void/cancel sales'),
('View Receipt',        'view-receipt',         'sales', 'View and print receipts'),
-- Returns
('View Returns',        'view-returns',         'returns', 'View return records'),
('Process Return',      'process-return',       'returns', 'Process sales returns'),
-- Purchases
('View Purchases',      'view-purchases',       'purchases', 'View purchase records'),
('Create Purchase',     'create-purchase',      'purchases', 'Create new purchases'),
('Edit Purchase',       'edit-purchase',        'purchases', 'Edit purchase records'),
('Receive Purchase',    'receive-purchase',     'purchases', 'Receive purchased goods'),
-- Suppliers
('View Suppliers',      'view-suppliers',       'suppliers', 'View suppliers'),
('Create Supplier',     'create-supplier',      'suppliers', 'Add new suppliers'),
('Edit Supplier',       'edit-supplier',        'suppliers', 'Edit supplier details'),
('Delete Supplier',     'delete-supplier',      'suppliers', 'Delete suppliers'),
-- Customers
('View Customers',      'view-customers',       'customers', 'View customers'),
('Create Customer',     'create-customer',      'customers', 'Add new customers'),
('Edit Customer',       'edit-customer',        'customers', 'Edit customer details'),
('Delete Customer',     'delete-customer',      'customers', 'Delete customers'),
-- Accounting
('View Accounting',     'view-accounting',      'accounting', 'View accounting overview'),
('View Income',         'view-income',          'accounting', 'View income records'),
('Create Income',       'create-income',        'accounting', 'Record income'),
('View Expenses',       'view-expenses',        'accounting', 'View expense records'),
('Create Expense',      'create-expense',       'accounting', 'Record expenses'),
('Manage Accounts',     'manage-accounts',      'accounting', 'Manage financial accounts'),
-- Employees
('View Employees',      'view-employees',       'employees', 'View employee list'),
('Create Employee',     'create-employee',      'employees', 'Add new employees'),
('Edit Employee',       'edit-employee',        'employees', 'Edit employee details'),
('Delete Employee',     'delete-employee',      'employees', 'Delete employees'),
-- Attendance
('View Attendance',     'view-attendance',      'attendance', 'View attendance records'),
('Manage Attendance',   'manage-attendance',    'attendance', 'Manage attendance (clock in/out)'),
-- Payroll
('View Payroll',        'view-payroll',         'payroll', 'View payroll records'),
('Process Payroll',     'process-payroll',      'payroll', 'Process payroll'),
-- Reports
('View Reports',        'view-reports',         'reports', 'View reports'),
('Export Reports',      'export-reports',       'reports', 'Export/print reports'),
-- Users
('View Users',          'view-users',           'users', 'View user accounts'),
('Create User',         'create-user',          'users', 'Create new user accounts'),
('Edit User',           'edit-user',            'users', 'Edit user accounts'),
('Delete User',         'delete-user',          'users', 'Delete user accounts'),
('Change User Password','change-user-password', 'users', 'Change user passwords'),
-- Roles & Permissions
('View Roles',          'view-roles',           'roles', 'View roles'),
('Manage Roles',        'manage-roles',         'roles', 'Create and edit roles'),
('Manage Permissions',  'manage-permissions',   'roles', 'Manage permission assignments'),
-- Notifications
('View Notifications',  'view-notifications',   'notifications', 'View notifications'),
('Manage Notifications','manage-notifications', 'notifications', 'Manage notification settings'),
-- Audit
('View Audit Logs',     'view-audit-logs',      'audit', 'View audit log entries'),
-- Settings
('View Settings',       'view-settings',        'settings', 'View system settings'),
('Manage Settings',     'manage-settings',      'settings', 'Modify system settings'),
-- AI Assistant
('Use AI Assistant',    'use-ai-assistant',     'ai', 'Use the AI assistant for role-filtered pharmacy insights');

-- Role Permissions
-- Super Administrator gets ALL permissions
INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 1, `id` FROM `permissions`;

-- Pharmacy Manager: everything except user/role management and audit logs
INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 2, `id` FROM `permissions`
WHERE `slug` NOT IN ('create-user','edit-user','delete-user','change-user-password','view-users',
                      'view-roles','manage-roles','manage-permissions',
                      'view-audit-logs','manage-settings');

-- Pharmacist: view dashboard, POS, view medicines, sales, customers, view inventory, view batches, view reports (limited), notifications
INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 3, `id` FROM `permissions`
WHERE `slug` IN ('view-dashboard','access-pos','process-sale','pos-discount',
                  'view-medicines','view-batches','view-inventory','view-stock-movements',
                  'view-sales','create-sale','view-receipt',
                  'view-returns','process-return',
                  'view-customers','create-customer','edit-customer',
                  'view-reports','view-notifications','use-ai-assistant');

-- Accounts
INSERT INTO `accounts` (`name`, `type`, `is_default`, `opening_balance`, `description`) VALUES
('Cash Drawer',       'cash',         1, 5000.00, 'Main cash drawer at the pharmacy'),
('Mobile Money (MoMo)','mobile_money',0, 2000.00, 'MTN MoMo business account'),
('Main Bank Account', 'bank',         0, 25000.00, 'Pharvio Pharmacy main bank account');

-- Medicine Categories
INSERT INTO `medicine_categories` (`name`, `description`) VALUES
('Analgesics',            'Pain relievers and fever reducers'),
('Antibiotics',           'Antibacterial agents'),
('Antimalarials',         'Antimalarial drugs'),
('Antidiabetics',         'Blood sugar management'),
('Gastrointestinal',      'Digestive system medicines'),
('Cardiovascular',        'Heart and circulatory system'),
('Respiratory',           'Respiratory system medicines'),
('Dermatological',        'Skin and topical preparations'),
('Vitamins & Supplements','Vitamins and dietary supplements'),
('Eye & Ear Preparations','Ophthalmic and otic medicines'),
('Antihistamines',        'Allergy medications'),
('Pediatric Medicines',   'Medicines for children');

-- Medicine Units
INSERT INTO `medicine_units` (`name`, `abbreviation`) VALUES
('Tablet',     'tab'),
('Capsule',    'cap'),
('Bottle',     'btl'),
('Sachet',     'sach'),
('Tube',       'tube'),
('Millilitre', 'ml'),
('Milligram',  'mg'),
('Injection',  'inj'),
('Suppository','supp'),
('Drops',      'drops'),
('Cream',      'cream'),
('Ointment',   'ointment'),
('Syrup',      'syrup'),
('Powder',     'powder'),
('Strip',      'strip');

-- Suppliers
INSERT INTO `suppliers` (`name`, `contact_person`, `email`, `phone`, `address`, `city`, `region`, `status`) VALUES
('Ernest Chemists Ltd',   'Mr. Kwame Asante', 'orders@ernestchemists.com', '+233 30 222 1234', '14 African Union Ave', 'Accra', 'Greater Accra', 'active'),
('Phyto-Riker Ltd',       'Dr. Ama Mensah',   'supply@phytoriker.com',    '+233 30 253 4567', '5 Industrial Area',     'Tema', 'Greater Accra', 'active'),
('Dan Adams Ltd',         'Mr. Kofi Adjei',   'sales@danadams.com',       '+233 30 277 7890', '22 Ring Road Central',  'Accra', 'Greater Accra', 'active'),
('Tsela Pharma Ltd',      'Ms. Efua Owusu',   'orders@tselapharma.com',   '+233 32 209 1234', '8 Prempeh Road',        'Kumasi','Ashanti',      'active');

-- Customers
INSERT INTO `customers` (`name`, `phone`, `email`, `address`, `customer_type`, `credit_limit`, `balance`) VALUES
('Walk-in Customer', NULL, NULL, NULL, 'walk_in', 0.00, 0.00),
('Korle-Bu Teaching Hospital', '+233 30 277 7524', 'pharmacy@korlebu.gov.gh', 'Korle, Accra', 'institutional', 50000.00, 12500.00),
('Nana Ama Koomson', '+233 24 123 4567', 'nanaama@gmail.com', 'East Legon, Accra', 'retail', 2000.00, 350.00),
('City Health Pharmacy', '+233 20 987 6543', 'info@cityhealth.com', 'Oxford St, Osu, Accra', 'wholesale', 30000.00, 8750.00),
('Kwaku Mensah', '+233 26 555 1234', NULL, 'Tema Comm 7', 'retail', 1000.00, 0.00);

-- Medicine Categories
-- (already inserted above)

-- Medicine Units
-- (already inserted above)

-- Medicines
INSERT INTO `medicines` (`category_id`, `unit_id`, `name`, `generic_name`, `brand`, `dosage_form`, `strength`, `barcode`, `sku`, `is_prescription`, `reorder_level`, `cost_price`, `selling_price`, `status`) VALUES
(1, 1, 'Paracetamol 500mg',  'Paracetamol',          'Emzor',    'Tablet', '500mg',  '6281100000010', 'MED-001', 0, 20, 0.50,  1.50,  'active'),
(2, 1, 'Amoxicillin 250mg',  'Amoxicillin',          'Phyto-Riker','Capsule','250mg', '6281100000027', 'MED-002', 1, 15, 1.20,  3.50,  'active'),
(3, 2, 'Artemether/Lumefantrine 20/120','Artemether/Lumefantrine','Coartem','Capsule','20/120mg','6281100000034','MED-003',1,25, 2.00,  6.00,  'active'),
(4, 1, 'Metformin 500mg',    'Metformin HCl',        'Glycomet', 'Tablet', '500mg',  '6281100000041', 'MED-004', 1, 20, 1.80,  4.50,  'active'),
(5, 3, 'Omeprazole 20mg',    'Omeprazole',           'Losec',    'Capsule','20mg',   '6281100000058', 'MED-005', 0, 15, 2.50,  7.00,  'active'),
(11,1, 'Cetirizine 10mg',    'Cetirizine HCl',       'Zyrtec',   'Tablet', '10mg',   '6281100000065', 'MED-006', 0, 20, 1.00,  3.00,  'active'),
(6, 1, 'Amlodipine 5mg',     'Amlodipine Besylate',  'Norvasc',  'Tablet', '5mg',    '6281100000072', 'MED-007', 1, 15, 1.50,  4.00,  'active'),
(1, 1, 'Ibuprofen 400mg',    'Ibuprofen',            'Brufen',   'Tablet', '400mg',  '6281100000089', 'MED-008', 0, 25, 0.60,  2.00,  'active'),
(9, 3, 'Vitamin C 1000mg',   'Ascorbic Acid',        'Redoxon',  'Tablet', '1000mg', '6281100000096', 'MED-009', 0, 30, 2.00,  5.50,  'active'),
(10,11,'Chloramphenicol Eye Drops','Chloramphenicol',  'Optichlor','Drops', '0.5%',   '6281100000102', 'MED-010', 1, 10, 3.00,  8.00,  'active');

-- Medicine Batches
-- Seed expiry dates are relative to ~September 2026 to give useful demo data:
--   * some batches already expired  -> expiry module demo
--   * some expiring within 30/60/90 days -> near-expiry warnings
--   * several with different expiry dates -> FEFO (First Expiry, First Out)
-- quantity always equals initial_quantity (stock received, no sales yet).
INSERT INTO `medicine_batches` (`medicine_id`, `supplier_id`, `batch_number`, `manufacturing_date`, `expiry_date`, `quantity`, `initial_quantity`, `cost_price`, `selling_price`, `status`) VALUES
-- Paracetamol (MED-001): batch A already expired, batch B has current stock
(1, 1, 'PAR-2024-A', '2024-01-15', '2026-06-30', 15, 15, 0.50, 1.50, 'expired'),
(1, 1, 'PAR-2025-A', '2025-03-10', '2027-09-30', 180, 180, 0.55, 1.50, 'available'),
-- Amoxicillin (MED-002): near expiry (within ~90 days) + long-dated stock
(2, 2, 'AMX-2024-A', '2024-06-01', '2026-12-20', 100, 100, 1.20, 3.50, 'available'),
(2, 2, 'AMX-2025-A', '2025-01-20', '2027-06-30', 50, 50, 1.30, 3.50, 'available'),
-- Artemether/Lumefantrine (MED-003)
(3, 3, 'ALT-2025-A', '2025-02-01', '2027-02-28', 100, 100, 2.00, 6.00, 'available'),
-- Metformin (MED-004): one expiring within ~60 days
(4, 1, 'MET-2024-A', '2024-08-15', '2026-10-31', 60, 60, 1.80, 4.50, 'available'),
(4, 1, 'MET-2025-A', '2025-04-01', '2027-04-30', 40, 40, 1.85, 4.50, 'available'),
-- Omeprazole (MED-005): expiring within ~30 days (strong near-expiry warning)
(5, 2, 'OMZ-2024-A', '2024-03-01', '2026-10-15', 90, 90, 2.50, 7.00, 'available'),
-- Cetirizine (MED-006)
(6, 3, 'CTZ-2025-A', '2025-05-01', '2027-11-30', 70, 70, 1.00, 3.00, 'available'),
-- Amlodipine (MED-007): LOW STOCK (8 units left, reorder level 15)
(7, 1, 'AML-2025-A', '2025-03-15', '2027-09-14', 8, 8, 1.50, 4.00, 'low'),
-- Ibuprofen (MED-008): two valid batches with different expiries -> FEFO demo
(8, 3, 'IBU-2025-A', '2025-02-20', '2027-08-19', 150, 150, 0.60, 2.00, 'available'),
(8, 3, 'IBU-2025-B', '2025-11-01', '2028-03-31', 100, 100, 0.62, 2.00, 'available'),
-- Vitamin C (MED-009): two valid batches with different expiries -> FEFO demo
(9, 2, 'VTC-2025-A', '2025-04-10', '2027-10-09', 100, 100, 2.00, 5.50, 'available'),
(9, 2, 'VTC-2025-B', '2025-12-01', '2028-05-31', 50, 50, 2.10, 5.50, 'available'),
-- Chloramphenicol Eye Drops (MED-010): batch A already expired, batch B valid
(10, 1, 'CHL-2024-A', '2024-10-01', '2025-10-31', 10, 10, 3.00, 8.00, 'expired'),
(10, 1, 'CHL-2025-A', '2025-06-01', '2027-06-30', 30, 30, 3.10, 8.00, 'available');

-- Users (development seed accounts — one per role for RBAC testing)
-- Passwords stored with password_hash() / PASSWORD_BCRYPT — never plain text.
--   admin      / password  → Super Administrator   (forces change on first login)
--   manager    / manager   → Pharmacy Manager
--   pharmacist / pharmacist→ Pharmacist
INSERT INTO `users` (`role_id`, `name`, `email`, `username`, `password`, `status`, `must_change_password`) VALUES
(1, 'System Administrator', 'admin@pharvio.com', 'admin',       '$2y$10$D9hukSIuFaW29gafLHX1juDvI9o35rS7CeYY241Rh7OWWUSOUQKAC', 'active', 1),
(2, 'Pharmacy Manager',     'manager@pharvio.com', 'manager',   '$2y$10$F/k2hpmEt2tHmWPSIKw2Y.sDTiQUxNt5aanlx1Wz6GN6lqk8gMIxK', 'active', 0),
(3, 'Pharmacist',           'pharmacist@pharvio.com', 'pharmacist', '$2y$10$RUGV1Is461UpUhb/DiO5fuWKFqPLPgj4XBOgiMYkSYmrPaVfdSdK6', 'active', 0);

-- Stock Movements (opening stock for each batch)
INSERT INTO `stock_movements` (`medicine_id`, `batch_id`, `movement_type`, `quantity`, `previous_quantity`, `new_quantity`, `unit_cost`, `notes`, `user_id`) VALUES
(1,  1,  'opening_stock', 15,   0,   15,   0.50,  'Opening stock — PAR-2024-A', 1),
(1,  2,  'opening_stock', 180,  0,   180,  0.55,  'Opening stock — PAR-2025-A', 1),
(2,  3,  'opening_stock', 100,  0,   100,  1.20,  'Opening stock — AMX-2024-A', 1),
(2,  4,  'opening_stock', 50,   0,   50,   1.30,  'Opening stock — AMX-2025-A', 1),
(3,  5,  'opening_stock', 100,  0,   100,  2.00,  'Opening stock — ALT-2025-A', 1),
(4,  6,  'opening_stock', 60,   0,   60,   1.80,  'Opening stock — MET-2024-A', 1),
(4,  7,  'opening_stock', 40,   0,   40,   1.85,  'Opening stock — MET-2025-A', 1),
(5,  8,  'opening_stock', 90,   0,   90,   2.50,  'Opening stock — OMZ-2024-A', 1),
(6,  9,  'opening_stock', 70,   0,   70,   1.00,  'Opening stock — CTZ-2025-A', 1),
(7, 10,  'opening_stock', 8,    0,   8,    1.50,  'Opening stock — AML-2025-A', 1),
(8, 11,  'opening_stock', 150,  0,   150,  0.60,  'Opening stock — IBU-2025-A', 1),
(8, 12,  'opening_stock', 100,  0,   100,  0.62,  'Opening stock — IBU-2025-B', 1),
(9, 13,  'opening_stock', 100,  0,   100,  2.00,  'Opening stock — VTC-2025-A', 1),
(9, 14,  'opening_stock', 50,   0,   50,   2.10,  'Opening stock — VTC-2025-B', 1),
(10,15,  'opening_stock', 10,   0,   10,   3.00,  'Opening stock — CHL-2024-A', 1),
(10,16,  'opening_stock', 30,   0,   30,   3.10,  'Opening stock — CHL-2025-A', 1);

-- Settings
INSERT INTO `settings` (`name`, `value`, `description`) VALUES
('pharmacy_name',      'Pharvio Pharmacy',                              'Pharmacy display name'),
('pharmacy_address',   '123 Oxford Street, Osu, Accra, Ghana',          'Physical address'),
('pharmacy_phone',     '+233 30 123 4567',                              'Contact phone'),
('pharmacy_email',     'info@pharvio.com',                              'Contact email'),
('currency',           'GHS',                                           'Currency code'),
('currency_symbol',    '¢',                                             'Currency symbol'),
('timezone',           'Africa/Accra',                                  'Application timezone'),
('tax_rate',           '0',                                             'Tax rate percentage'),
('receipt_footer',     'Thank you for choosing Pharvio Pharmacy!',      'Receipt footer text'),
('low_stock_threshold','10',                                            'Default low-stock alert threshold'),
('expiry_warning_days','90',                                            'Days before expiry to trigger warning'),
('date_format',        'd/m/Y',                                         'Display date format');

-- Notifications (welcome messages for each development account)
INSERT INTO `notifications` (`user_id`, `title`, `message`, `type`, `module`) VALUES
(1, 'Welcome to Pharvio', 'Your pharmacy system is ready. Visit Settings to configure your business.', 'success', 'system'),
(2, 'Welcome to Pharvio', 'Your pharmacy system is ready. Visit Settings to configure your business.', 'success', 'system'),
(3, 'Welcome to Pharvio', 'Your pharmacy system is ready. Visit Settings to configure your business.', 'success', 'system'),
(1, 'Stock alerts are automatic', 'Low-stock, near-expiry and expired alerts appear here automatically each day.', 'info', 'inventory');

-- END OF SCHEMA