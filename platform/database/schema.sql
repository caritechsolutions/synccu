-- SyncCU Core Banking Platform - Database Schema
-- Multi-tenant architecture with tenant_id isolation

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET AUTOCOMMIT = 0;
START TRANSACTION;
SET time_zone = "+00:00";

CREATE DATABASE IF NOT EXISTS `synccu` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `synccu`;

-- Tenants table
CREATE TABLE IF NOT EXISTS `tenants` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `name` VARCHAR(255) NOT NULL,
  `slug` VARCHAR(100) NOT NULL UNIQUE,
  `domain` VARCHAR(255) DEFAULT NULL,
  `logo_url` VARCHAR(500) DEFAULT NULL,
  `primary_color` VARCHAR(7) DEFAULT '#1a56db',
  `secondary_color` VARCHAR(7) DEFAULT '#7c3aed',
  `settings` JSON DEFAULT NULL,
  `status` ENUM('active','suspended','pending') DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Users table with RBAC
CREATE TABLE IF NOT EXISTS `users` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `member_number` VARCHAR(20) DEFAULT NULL,
  `tenant_id` CHAR(36) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `first_name` VARCHAR(100) NOT NULL,
  `last_name` VARCHAR(100) NOT NULL,
  `national_id` VARCHAR(30) DEFAULT NULL,
  `date_of_birth` DATE DEFAULT NULL,
  `phone` VARCHAR(20) DEFAULT NULL,
  `address_line_1` VARCHAR(255) DEFAULT NULL,
  `address_line_2` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(100) DEFAULT NULL,
  `state` VARCHAR(2) DEFAULT NULL,
  `zip_code` VARCHAR(10) DEFAULT NULL,
  `role` ENUM('super_admin','admin','manager','teller','member') NOT NULL DEFAULT 'member',
  `status` ENUM('active','inactive','locked','pending_verification') DEFAULT 'pending_verification',
  `email_verified_at` TIMESTAMP NULL DEFAULT NULL,
  `two_factor_enabled` TINYINT(1) DEFAULT 0,
  `two_factor_secret` VARCHAR(255) DEFAULT NULL,
  `failed_login_attempts` INT DEFAULT 0,
  `locked_until` TIMESTAMP NULL DEFAULT NULL,
  `last_failed_login_at` DATETIME DEFAULT NULL,
  `password_changed_at` TIMESTAMP NULL DEFAULT NULL,
  `force_password_change` TINYINT(1) DEFAULT 0,
  `last_login_at` TIMESTAMP NULL DEFAULT NULL,
  `last_login_ip` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_tenant_email` (`tenant_id`, `email`),
  UNIQUE KEY `unique_tenant_member_number` (`tenant_id`, `member_number`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  INDEX `idx_users_tenant` (`tenant_id`),
  INDEX `idx_users_role` (`role`),
  INDEX `idx_users_status` (`status`)
) ENGINE=InnoDB;

-- Refresh tokens
CREATE TABLE IF NOT EXISTS `refresh_tokens` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `user_id` CHAR(36) NOT NULL,
  `token_hash` VARCHAR(255) NOT NULL UNIQUE,
  `expires_at` TIMESTAMP NOT NULL,
  `revoked` TINYINT(1) DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_refresh_tokens_user` (`user_id`)
) ENGINE=InnoDB;

-- Accounts (savings, checking, shares, loan)
CREATE TABLE IF NOT EXISTS `accounts` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `user_id` CHAR(36) NOT NULL,
  `account_number` VARCHAR(20) NOT NULL,
  `account_type` ENUM('savings','checking','permanent_shares','regular_shares','term_deposit','loan') NOT NULL,
  `account_product_id` CHAR(36) DEFAULT NULL,
  `name` VARCHAR(100) NOT NULL,
  `purpose` VARCHAR(100) DEFAULT NULL,
  `balance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `available_balance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `currency` CHAR(3) DEFAULT 'USD',
  `status` ENUM('active','frozen','closed','dormant') DEFAULT 'active',
  `is_institutional` TINYINT(1) NOT NULL DEFAULT 0,
  `interest_rate` DECIMAL(5,2) DEFAULT 0.00,
  `earning_type` ENUM('interest','dividend','none') DEFAULT 'none',
  `earning_rate` DECIMAL(5,2) DEFAULT 0.00,
  `earning_interval` ENUM('yearly','bi_annually','quarterly') DEFAULT NULL,
  `opened_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `closed_at` TIMESTAMP NULL DEFAULT NULL,
  `maturity_date` DATE DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_tenant_account` (`tenant_id`, `account_number`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_accounts_tenant` (`tenant_id`),
  INDEX `idx_accounts_user` (`user_id`),
  INDEX `idx_accounts_type` (`account_type`),
  INDEX `idx_accounts_status` (`status`),
  INDEX `idx_accounts_product` (`account_product_id`)
) ENGINE=InnoDB;

-- Transactions
CREATE TABLE IF NOT EXISTS `transactions` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `account_id` CHAR(36) DEFAULT NULL,
  `type` ENUM('deposit','withdrawal','transfer','payment','fee','late_fee','interest','adjustment','loan_disbursement','loan_payment','expense') NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `balance_after` DECIMAL(15,2) DEFAULT NULL,
  `description` VARCHAR(500) DEFAULT NULL,
  `reference_number` VARCHAR(50) NOT NULL,
  `end_to_end_id` VARCHAR(35) DEFAULT NULL COMMENT 'ISO 20022 EndToEndId for cross-system traceability',
  `instruction_id` VARCHAR(35) DEFAULT NULL COMMENT 'ISO 20022 InstructionId assigned by initiating party',
  `purpose_code` VARCHAR(10) DEFAULT NULL COMMENT 'ISO 20022 purpose code e.g. SALA, LOAN, CASH, TRAD',
  `debtor_name` VARCHAR(140) DEFAULT NULL COMMENT 'ISO 20022 structured debtor name',
  `debtor_account` VARCHAR(34) DEFAULT NULL COMMENT 'ISO 20022 debtor IBAN or account identifier',
  `debtor_agent_bic` VARCHAR(11) DEFAULT NULL COMMENT 'ISO 20022 debtor agent BIC/SWIFT code',
  `creditor_name` VARCHAR(140) DEFAULT NULL COMMENT 'ISO 20022 structured creditor name',
  `creditor_account` VARCHAR(34) DEFAULT NULL COMMENT 'ISO 20022 creditor IBAN or account identifier',
  `creditor_agent_bic` VARCHAR(11) DEFAULT NULL COMMENT 'ISO 20022 creditor agent BIC/SWIFT code',
  `remittance_info` VARCHAR(140) DEFAULT NULL COMMENT 'ISO 20022 unstructured remittance information',
  `charge_bearer` ENUM('DEBT','CRED','SHAR','SLEV') DEFAULT NULL COMMENT 'ISO 20022 charge bearer type',
  `settlement_date` DATE DEFAULT NULL COMMENT 'ISO 20022 settlement/value date',
  `iso_status_code` VARCHAR(10) DEFAULT NULL COMMENT 'ISO 20022 status reason code e.g. AC01, AM04, RJCT',
  `related_transaction_id` CHAR(36) DEFAULT NULL,
  `related_account_id` CHAR(36) DEFAULT NULL,
  `status` ENUM('pending','completed','failed','reversed','cancelled') DEFAULT 'pending',
  `processed_by` CHAR(36) DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`processed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_transactions_tenant` (`tenant_id`),
  INDEX `idx_transactions_account` (`account_id`),
  INDEX `idx_transactions_type` (`type`),
  INDEX `idx_transactions_status` (`status`),
  INDEX `idx_transactions_reference` (`reference_number`),
  INDEX `idx_transactions_e2e` (`end_to_end_id`),
  INDEX `idx_transactions_created` (`created_at`)
) ENGINE=InnoDB;

-- Loans
CREATE TABLE IF NOT EXISTS `loans` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `user_id` CHAR(36) NOT NULL,
  `account_id` CHAR(36) DEFAULT NULL,
  `loan_number` VARCHAR(20) NOT NULL,
  `loan_type` ENUM('personal','auto','mortgage','business','education','credit_line') NOT NULL,
  `principal_amount` DECIMAL(15,2) NOT NULL,
  `interest_rate` DECIMAL(5,2) NOT NULL,
  `term_months` INT NOT NULL,
  `monthly_payment` DECIMAL(15,2) NOT NULL,
  `outstanding_balance` DECIMAL(15,2) NOT NULL,
  `disbursed_amount` DECIMAL(15,2) DEFAULT 0.00,
  `total_paid` DECIMAL(15,2) DEFAULT 0.00,
  `status` ENUM('application','approved','active','delinquent','default','paid_off','cancelled') DEFAULT 'application',
  `approved_by` CHAR(36) DEFAULT NULL,
  `approved_at` TIMESTAMP NULL DEFAULT NULL,
  `disbursed_at` TIMESTAMP NULL DEFAULT NULL,
  `next_payment_date` DATE DEFAULT NULL,
  `maturity_date` DATE DEFAULT NULL,
  `collateral` JSON DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `grace_period_days` INT DEFAULT 15,
  `late_fee_rate` DECIMAL(5,2) DEFAULT 5.00,
  `purpose` TEXT DEFAULT NULL,
  `denial_reason` TEXT DEFAULT NULL,
  `co_signer_id` CHAR(36) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_tenant_loan` (`tenant_id`, `loan_number`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`approved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_loans_tenant` (`tenant_id`),
  INDEX `idx_loans_user` (`user_id`),
  INDEX `idx_loans_status` (`status`)
) ENGINE=InnoDB;

-- Loan payment schedule
CREATE TABLE IF NOT EXISTS `loan_schedules` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `loan_id` CHAR(36) NOT NULL,
  `payment_number` INT NOT NULL,
  `due_date` DATE NOT NULL,
  `principal_amount` DECIMAL(15,2) NOT NULL,
  `interest_amount` DECIMAL(15,2) NOT NULL,
  `total_amount` DECIMAL(15,2) NOT NULL,
  `paid_amount` DECIMAL(15,2) DEFAULT 0.00,
  `late_fee` DECIMAL(15,2) DEFAULT 0.00,
  `status` ENUM('upcoming','due','paid','overdue','partial') DEFAULT 'upcoming',
  `paid_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`loan_id`) REFERENCES `loans`(`id`) ON DELETE CASCADE,
  INDEX `idx_schedule_loan` (`loan_id`),
  INDEX `idx_schedule_due_date` (`due_date`),
  INDEX `idx_schedule_status` (`status`)
) ENGINE=InnoDB;

-- Audit logs
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) DEFAULT NULL,
  `user_id` CHAR(36) DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `entity_type` VARCHAR(50) NOT NULL,
  `entity_id` CHAR(36) DEFAULT NULL,
  `old_values` JSON DEFAULT NULL,
  `new_values` JSON DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE SET NULL,
  INDEX `idx_audit_tenant` (`tenant_id`),
  INDEX `idx_audit_user` (`user_id`),
  INDEX `idx_audit_action` (`action`),
  INDEX `idx_audit_entity` (`entity_type`, `entity_id`),
  INDEX `idx_audit_created` (`created_at`)
) ENGINE=InnoDB;

-- API keys
CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `key_hash` VARCHAR(255) NOT NULL UNIQUE,
  `key_prefix` VARCHAR(10) NOT NULL,
  `permissions` JSON DEFAULT NULL,
  `rate_limit` INT DEFAULT 1000,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  `expires_at` TIMESTAMP NULL DEFAULT NULL,
  `revoked` TINYINT(1) DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  INDEX `idx_api_keys_tenant` (`tenant_id`),
  INDEX `idx_api_keys_prefix` (`key_prefix`)
) ENGINE=InnoDB;

-- Notifications
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `user_id` CHAR(36) NOT NULL,
  `type` VARCHAR(50) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `message` TEXT NOT NULL,
  `read_at` TIMESTAMP NULL DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_notifications_user` (`user_id`),
  INDEX `idx_notifications_read` (`read_at`)
) ENGINE=InnoDB;

-- Tenant Settings (key-value per tenant)
CREATE TABLE IF NOT EXISTS `tenant_settings` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  UNIQUE KEY `unique_tenant_setting` (`tenant_id`, `setting_key`)
) ENGINE=InnoDB;

-- Documents / Attachments
CREATE TABLE IF NOT EXISTS `documents` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `uploaded_by` CHAR(36) DEFAULT NULL,
  `entity_type` VARCHAR(50) NOT NULL COMMENT 'transaction, loan, member, account',
  `entity_id` CHAR(36) NOT NULL,
  `category` VARCHAR(50) DEFAULT NULL COMMENT 'sof, id_verification, proof_of_address, etc',
  `original_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `file_size` INT UNSIGNED NOT NULL,
  `file_data` LONGBLOB NOT NULL COMMENT 'Raw file content stored in database',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`uploaded_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_documents_entity` (`entity_type`, `entity_id`),
  INDEX `idx_documents_tenant` (`tenant_id`)
) ENGINE=InnoDB;

-- Network nodes (peer CU registry)
CREATE TABLE IF NOT EXISTS `network_nodes` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `node_code` VARCHAR(20) NOT NULL COMMENT 'Short unique code e.g. SYNCU-001',
  `name` VARCHAR(255) NOT NULL,
  `endpoint_url` VARCHAR(512) NOT NULL COMMENT 'Base URL of peer instance API',
  `api_key_hash` VARCHAR(255) NOT NULL COMMENT 'Hashed shared secret for auth',
  `api_key_prefix` VARCHAR(10) NOT NULL COMMENT 'First 8 chars for identification',
  `outbound_api_key` VARCHAR(255) DEFAULT NULL COMMENT 'API key for calling peer (plain text)',
  `status` ENUM('active','inactive','pending','unreachable') DEFAULT 'pending',
  `is_router` TINYINT(1) DEFAULT 0 COMMENT 'Whether this peer acts as a router',
  `last_heartbeat_at` TIMESTAMP NULL DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_tenant_node_code` (`tenant_id`, `node_code`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  INDEX `idx_network_nodes_tenant` (`tenant_id`),
  INDEX `idx_network_nodes_status` (`status`)
) ENGINE=InnoDB;

-- Network transfers (inter-CU transfers)
CREATE TABLE IF NOT EXISTS `network_transfers` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `direction` ENUM('outbound','inbound') NOT NULL,
  `peer_node_id` CHAR(36) DEFAULT NULL COMMENT 'References network_nodes.id',
  `peer_node_code` VARCHAR(20) NOT NULL,
  `local_account_id` CHAR(36) DEFAULT NULL,
  `local_transaction_id` CHAR(36) DEFAULT NULL,
  `remote_reference` VARCHAR(50) DEFAULT NULL COMMENT 'Reference number on the peer side',
  `sender_name` VARCHAR(255) NOT NULL,
  `sender_account` VARCHAR(50) NOT NULL,
  `sender_institution` VARCHAR(255) NOT NULL,
  `recipient_name` VARCHAR(255) NOT NULL,
  `recipient_account` VARCHAR(50) NOT NULL,
  `recipient_institution` VARCHAR(255) NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `fee` DECIMAL(15,2) DEFAULT 0.00,
  `currency` CHAR(3) DEFAULT 'USD',
  `status` ENUM('pending','sent','received','confirmed','failed','reversed','settled') DEFAULT 'pending',
  `settled_in_batch` CHAR(36) DEFAULT NULL COMMENT 'References network_settlements.id',
  `end_to_end_id` VARCHAR(35) DEFAULT NULL COMMENT 'ISO 20022 EndToEndId',
  `instruction_id` VARCHAR(35) DEFAULT NULL COMMENT 'ISO 20022 InstructionId',
  `purpose_code` VARCHAR(10) DEFAULT NULL COMMENT 'ISO 20022 purpose code',
  `charge_bearer` ENUM('DEBT','CRED','SHAR','SLEV') DEFAULT 'SHAR' COMMENT 'ISO 20022 charge bearer',
  `settlement_date` DATE DEFAULT NULL COMMENT 'ISO 20022 settlement date',
  `sender_agent_bic` VARCHAR(11) DEFAULT NULL COMMENT 'Sender institution BIC/SWIFT',
  `recipient_agent_bic` VARCHAR(11) DEFAULT NULL COMMENT 'Recipient institution BIC/SWIFT',
  `failure_reason` VARCHAR(500) DEFAULT NULL,
  `iso_status_code` VARCHAR(10) DEFAULT NULL COMMENT 'ISO 20022 status reason code',
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`local_account_id`) REFERENCES `accounts`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`local_transaction_id`) REFERENCES `transactions`(`id`) ON DELETE SET NULL,
  INDEX `idx_network_transfers_tenant` (`tenant_id`),
  INDEX `idx_network_transfers_peer` (`peer_node_code`),
  INDEX `idx_network_transfers_status` (`status`),
  INDEX `idx_network_transfers_settled` (`settled_in_batch`),
  INDEX `idx_network_transfers_e2e` (`end_to_end_id`),
  INDEX `idx_network_transfers_created` (`created_at`)
) ENGINE=InnoDB;

-- Network settlements (month-end reconciliation batches)
CREATE TABLE IF NOT EXISTS `network_settlements` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `peer_node_id` CHAR(36) DEFAULT NULL,
  `peer_node_code` VARCHAR(20) NOT NULL,
  `period_start` DATE NOT NULL,
  `period_end` DATE NOT NULL,
  `total_outbound` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `total_inbound` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `net_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Positive = we owe peer, negative = peer owes us',
  `transfer_count` INT NOT NULL DEFAULT 0,
  `status` ENUM('draft','pending_approval','approved','invoiced','paid','disputed') DEFAULT 'draft',
  `approved_by` CHAR(36) DEFAULT NULL,
  `approved_at` TIMESTAMP NULL DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `metadata` JSON DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`approved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_network_settlements_tenant` (`tenant_id`),
  INDEX `idx_network_settlements_peer` (`peer_node_code`),
  INDEX `idx_network_settlements_period` (`period_start`, `period_end`),
  INDEX `idx_network_settlements_status` (`status`)
) ENGINE=InnoDB;

-- Account Products (templates for creating member accounts)
CREATE TABLE IF NOT EXISTS `account_products` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `category` ENUM('savings','checking','permanent_shares','regular_shares','term_deposit') NOT NULL,
  `gl_account_id` CHAR(36) DEFAULT NULL,
  `earning_type` ENUM('interest','dividend') NOT NULL,
  `earning_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `earning_interval` ENUM('yearly','bi_annually','quarterly') NOT NULL DEFAULT 'yearly',
  `min_opening_balance` DECIMAL(15,2) DEFAULT 0.00,
  `description` TEXT DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  `status` ENUM('active','inactive') DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_product_code` (`tenant_id`, `code`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  INDEX `idx_ap_tenant` (`tenant_id`),
  INDEX `idx_ap_category` (`tenant_id`, `category`),
  INDEX `idx_ap_status` (`tenant_id`, `status`)
) ENGINE=InnoDB;

-- Period Low Balances (monthly lowest balance tracking for interest/dividend calculation)
CREATE TABLE IF NOT EXISTS `period_low_balances` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `account_id` CHAR(36) NOT NULL,
  `year` SMALLINT NOT NULL,
  `month` TINYINT NOT NULL,
  `lowest_balance` DECIMAL(15,2) NOT NULL,
  `lowest_balance_date` DATE NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_period` (`tenant_id`, `account_id`, `year`, `month`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE CASCADE,
  INDEX `idx_plb_account` (`account_id`),
  INDEX `idx_plb_period` (`tenant_id`, `year`, `month`)
) ENGINE=InnoDB;

-- Member Messages (secure messaging between members and staff)
CREATE TABLE IF NOT EXISTS `member_messages` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `member_id` CHAR(36) NOT NULL,
  `sender` ENUM('member','staff') NOT NULL,
  `staff_user_id` CHAR(36) DEFAULT NULL,
  `subject` VARCHAR(150) NOT NULL,
  `body` TEXT NOT NULL,
  `is_read_by_member` TINYINT(1) NOT NULL DEFAULT 0,
  `is_read_by_staff` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`member_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`staff_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_mm_tenant` (`tenant_id`),
  INDEX `idx_mm_member` (`member_id`, `created_at`),
  INDEX `idx_mm_staff_unread` (`tenant_id`, `is_read_by_staff`)
) ENGINE=InnoDB;

-- Applications (member-submitted loan/service applications)
CREATE TABLE IF NOT EXISTS `applications` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `member_id` CHAR(36) NOT NULL,
  `app_type` ENUM('loan','service') NOT NULL,
  `product` VARCHAR(120) NOT NULL,
  `amount` DECIMAL(15,2) DEFAULT NULL,
  `term_months` INT DEFAULT NULL,
  `details` TEXT DEFAULT NULL,
  `status` ENUM('pending','in_review','approved','declined','cancelled') NOT NULL DEFAULT 'pending',
  `reviewed_by` CHAR(36) DEFAULT NULL,
  `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
  `staff_notes` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`member_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_app_status` (`tenant_id`, `status`, `created_at`)
) ENGINE=InnoDB;

-- Member portal: bill pay payees
CREATE TABLE IF NOT EXISTS `payees` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `member_id` CHAR(36) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `category` VARCHAR(50) DEFAULT NULL,
  `account_reference` VARCHAR(80) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`member_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_payees_member` (`tenant_id`, `member_id`, `is_active`)
) ENGINE=InnoDB;

-- Member portal: bill payments
CREATE TABLE IF NOT EXISTS `bill_payments` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `member_id` CHAR(36) NOT NULL,
  `payee_id` CHAR(36) DEFAULT NULL,
  `from_account_id` CHAR(36) NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `reference_number` VARCHAR(50) DEFAULT NULL,
  `transaction_id` CHAR(36) DEFAULT NULL,
  `status` ENUM('completed','pending','failed') NOT NULL DEFAULT 'completed',
  `memo` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`member_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`payee_id`) REFERENCES `payees`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`from_account_id`) REFERENCES `accounts`(`id`) ON DELETE CASCADE,
  INDEX `idx_billpay_member` (`tenant_id`, `member_id`, `created_at`)
) ENGINE=InnoDB;

-- Loan type reference codes (editable code -> description, like the old core system)
CREATE TABLE IF NOT EXISTS `loan_types` (
  `id` CHAR(36) NOT NULL PRIMARY KEY,
  `tenant_id` CHAR(36) NOT NULL,
  `code` VARCHAR(2) NOT NULL,
  `description` VARCHAR(100) NOT NULL,
  `category` ENUM('personal','auto','mortgage','business','education','credit_line') NOT NULL DEFAULT 'personal',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_tenant_loan_code` (`tenant_id`, `code`),
  FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Seed default tenant and super admin
INSERT IGNORE INTO `tenants` (`id`, `name`, `slug`, `status`) VALUES
('00000000-0000-0000-0000-000000000001', 'Default Credit Union', 'default', 'active');

-- Seed loan type codes A-O for the default tenant
INSERT IGNORE INTO `loan_types` (`id`, `tenant_id`, `code`, `description`, `category`) VALUES
(UUID(), '00000000-0000-0000-0000-000000000001', 'A', 'Home Improvement',   'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'B', 'Car Purchase',       'auto'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'C', 'Debt Consolidation', 'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'D', 'Small Business',     'business'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'E', 'Car Repairs',        'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'F', 'Travel',             'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'G', 'Home Furnishing',    'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'H', 'Miscellaneous',      'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'I', 'Insurance',          'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'J', 'Land Purchase',      'mortgage'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'K', 'Educational',        'education'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'L', 'Medical',            'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'M', 'Xmas Loan',          'personal'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'N', 'Back to School',     'education'),
(UUID(), '00000000-0000-0000-0000-000000000001', 'O', 'Other',              'personal');

COMMIT;

-- ------------------------------------------------------------------
-- Accounting (general ledger, investments, fixed assets, payables)
-- ------------------------------------------------------------------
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
