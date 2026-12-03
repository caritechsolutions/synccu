-- Accounting: general ledger (chart of accounts, journals, posting rules),
-- period settings, recurring journals, investments, fixed assets, payables.
-- Idempotent.

CREATE TABLE IF NOT EXISTS `gl_accounts` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `type` ENUM('asset','liability','equity','income','expense') NOT NULL,
  `is_contra` TINYINT(1) NOT NULL DEFAULT 0,
  `regulatory_code` VARCHAR(20) DEFAULT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_gl_account_code` (`tenant_id`, `code`),
  INDEX `idx_gl_accounts_type` (`tenant_id`, `type`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gl_journal_entries` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `entry_number` VARCHAR(30) NOT NULL,
  `entry_date` DATE NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `source` VARCHAR(30) NOT NULL DEFAULT 'manual',
  `source_type` VARCHAR(30) DEFAULT NULL,
  `source_id` CHAR(36) DEFAULT NULL,
  `status` ENUM('draft','pending','posted','rejected','reversed') NOT NULL DEFAULT 'posted',
  `total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `created_by` CHAR(36) DEFAULT NULL,
  `approved_by` CHAR(36) DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `reversal_of` CHAR(36) DEFAULT NULL,
  `reversed_by_entry` CHAR(36) DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_gl_source` (`tenant_id`, `source_type`, `source_id`),
  INDEX `idx_gl_je_date` (`tenant_id`, `entry_date`),
  INDEX `idx_gl_je_status` (`tenant_id`, `status`),
  INDEX `idx_gl_je_number` (`tenant_id`, `entry_number`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gl_journal_lines` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `entry_id` CHAR(36) NOT NULL,
  `line_no` INT NOT NULL DEFAULT 1,
  `account_id` CHAR(36) NOT NULL,
  `debit` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `credit` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `memo` VARCHAR(255) DEFAULT NULL,
  INDEX `idx_gl_jl_entry` (`entry_id`),
  INDEX `idx_gl_jl_account` (`tenant_id`, `account_id`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gl_posting_rules` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `rule_key` VARCHAR(60) NOT NULL,
  `account_id` CHAR(36) NOT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_gl_rule` (`tenant_id`, `rule_key`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gl_settings` (
  `tenant_id` CHAR(36) NOT NULL,
  `setting_key` VARCHAR(60) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`tenant_id`, `setting_key`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gl_recurring_journals` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `frequency` ENUM('monthly','quarterly','annually') NOT NULL DEFAULT 'monthly',
  `next_run_date` DATE NOT NULL,
  `end_date` DATE DEFAULT NULL,
  `lines` JSON NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_run_date` DATE DEFAULT NULL,
  `created_by` CHAR(36) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_gl_rj_tenant` (`tenant_id`, `is_active`, `next_run_date`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `investments` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `institution` VARCHAR(150) DEFAULT NULL,
  `type` ENUM('shares','fund','treasury','deposit','bond','other') NOT NULL DEFAULT 'other',
  `reference` VARCHAR(100) DEFAULT NULL,
  `cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `fair_value` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `annual_rate` DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
  `acquired_date` DATE DEFAULT NULL,
  `maturity_date` DATE DEFAULT NULL,
  `asset_account_id` CHAR(36) DEFAULT NULL,
  `income_account_id` CHAR(36) DEFAULT NULL,
  `receivable_account_id` CHAR(36) DEFAULT NULL,
  `accrued_income` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `last_accrued_through` DATE DEFAULT NULL,
  `status` ENUM('active','disposed','matured') NOT NULL DEFAULT 'active',
  `disposed_date` DATE DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_inv_tenant` (`tenant_id`, `status`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `fixed_asset_categories` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `method` ENUM('straight_line','reducing_balance') NOT NULL DEFAULT 'straight_line',
  `useful_life_months` INT NOT NULL DEFAULT 60,
  `annual_rate` DECIMAL(6,2) NOT NULL DEFAULT 20.00,
  `asset_account_id` CHAR(36) DEFAULT NULL,
  `accum_account_id` CHAR(36) DEFAULT NULL,
  `expense_account_id` CHAR(36) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_fa_category` (`tenant_id`, `name`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `fixed_assets` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `asset_number` VARCHAR(30) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `category_id` CHAR(36) NOT NULL,
  `serial_number` VARCHAR(100) DEFAULT NULL,
  `location` VARCHAR(150) DEFAULT NULL,
  `supplier` VARCHAR(150) DEFAULT NULL,
  `cost` DECIMAL(15,2) NOT NULL,
  `salvage_value` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `acquired_date` DATE NOT NULL,
  `method` ENUM('straight_line','reducing_balance') NOT NULL DEFAULT 'straight_line',
  `useful_life_months` INT NOT NULL DEFAULT 60,
  `annual_rate` DECIMAL(6,2) NOT NULL DEFAULT 20.00,
  `accumulated_depreciation` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `last_depreciated_through` DATE DEFAULT NULL,
  `status` ENUM('active','fully_depreciated','disposed') NOT NULL DEFAULT 'active',
  `disposed_date` DATE DEFAULT NULL,
  `disposal_proceeds` DECIMAL(15,2) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_fa_number` (`tenant_id`, `asset_number`),
  INDEX `idx_fa_tenant` (`tenant_id`, `status`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `suppliers` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `contact` VARCHAR(150) DEFAULT NULL,
  `phone` VARCHAR(50) DEFAULT NULL,
  `email` VARCHAR(150) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_supplier` (`tenant_id`, `name`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `supplier_bills` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `supplier_id` CHAR(36) NOT NULL,
  `bill_number` VARCHAR(60) DEFAULT NULL,
  `bill_date` DATE NOT NULL,
  `due_date` DATE DEFAULT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `expense_account_id` CHAR(36) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('open','paid','void') NOT NULL DEFAULT 'open',
  `paid_date` DATE DEFAULT NULL,
  `paid_from_location_id` CHAR(36) DEFAULT NULL,
  `journal_entry_id` CHAR(36) DEFAULT NULL,
  `payment_entry_id` CHAR(36) DEFAULT NULL,
  `created_by` CHAR(36) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_bills_tenant` (`tenant_id`, `status`),
  INDEX `idx_bills_supplier` (`supplier_id`)
) ENGINE=InnoDB;

DELIMITER //

DROP PROCEDURE IF EXISTS `_migrate_011_accounting`//

CREATE PROCEDURE `_migrate_011_accounting`()
BEGIN
  -- Term deposits as an account type / product category
  ALTER TABLE `accounts` MODIFY COLUMN `account_type`
    ENUM('savings','checking','permanent_shares','regular_shares','term_deposit','loan') NOT NULL;
  ALTER TABLE `account_products` MODIFY COLUMN `category`
    ENUM('savings','checking','permanent_shares','regular_shares','term_deposit') NOT NULL;

  -- Each account product may post to its own ledger account
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_products'
                   AND COLUMN_NAME = 'gl_account_id') THEN
    ALTER TABLE `account_products` ADD COLUMN `gl_account_id` CHAR(36) DEFAULT NULL;
  END IF;

  -- Term deposit details on the account
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts'
                   AND COLUMN_NAME = 'maturity_date') THEN
    ALTER TABLE `accounts` ADD COLUMN `maturity_date` DATE DEFAULT NULL;
  END IF;

  -- Used by the login lockout; missing from installs created from the base schema
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                   AND COLUMN_NAME = 'last_failed_login_at') THEN
    ALTER TABLE `users` ADD COLUMN `last_failed_login_at` DATETIME DEFAULT NULL;
  END IF;
END//

DELIMITER ;

CALL `_migrate_011_accounting`();
DROP PROCEDURE IF EXISTS `_migrate_011_accounting`;
