-- Installs that ran an early version of SyncCU already have a `gl_accounts`
-- table in an older shape (no contra flag, no return item, a stored balance).
-- Migration 011 could not create the new table over it. Keep the old table as
-- `gl_accounts_legacy` and create the current one. Idempotent.

DELIMITER //

DROP PROCEDURE IF EXISTS `_migrate_012_gl_accounts`//

CREATE PROCEDURE `_migrate_012_gl_accounts`()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gl_accounts')
     AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gl_accounts'
                       AND COLUMN_NAME = 'is_contra') THEN
    IF EXISTS (SELECT 1 FROM information_schema.TABLES
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gl_accounts_legacy') THEN
      DROP TABLE `gl_accounts_legacy`;
    END IF;
    RENAME TABLE `gl_accounts` TO `gl_accounts_legacy`;
  END IF;
END//

DELIMITER ;

CALL `_migrate_012_gl_accounts`();
DROP PROCEDURE IF EXISTS `_migrate_012_gl_accounts`;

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
