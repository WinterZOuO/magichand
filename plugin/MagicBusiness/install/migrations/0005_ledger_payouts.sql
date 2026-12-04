-- 0005: payout requests, wallet accounts, immutable double-entry ledger, commission snapshots (Phase 1).
-- The ledger tables are append-only: BEFORE UPDATE / BEFORE DELETE triggers reject any change (defence in
-- depth; the services have no update/delete path either). Balances are never stored: they are SUM(amount).
CREATE TABLE IF NOT EXISTS `mh_payout_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tutor_users_id` INT NOT NULL,
  `amount_minor` BIGINT NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `status` ENUM('REQUESTED','APPROVED','REJECTED','PROCESSING','COMPLETED','FAILED') NOT NULL DEFAULT 'REQUESTED',
  `instructions` TEXT NULL COMMENT 'snapshot of the tutor payout instructions at request time (sensitive, never logged)',
  `requested_at` DATETIME NOT NULL COMMENT 'UTC',
  `reviewed_by` INT NULL,
  `reviewed_at` DATETIME NULL,
  `admin_note` VARCHAR(500) NULL,
  `payment_reference` VARCHAR(120) NULL,
  `completed_at` DATETIME NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_payout_tutor` (`tutor_users_id`, `id`),
  KEY `ix_payout_status` (`status`, `id`),
  CONSTRAINT `ck_payout_amount` CHECK (`amount_minor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_wallet_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_users_id` INT NOT NULL DEFAULT 0 COMMENT 'tutor users.id; 0 for platform and external accounts',
  `account_type` ENUM('TUTOR_PENDING','TUTOR_AVAILABLE','TUTOR_RESERVED','TUTOR_WITHDRAWN','PLATFORM_REVENUE','EXTERNAL') NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_account` (`owner_users_id`, `account_type`, `currency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_ledger_txns` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `txn_key` VARCHAR(80) NOT NULL COMMENT 'idempotency key, e.g. sale:<order_item_id>',
  `entry_type` ENUM('SALE','MATURITY','PAYOUT_RESERVE','PAYOUT_RELEASE','PAYOUT_COMPLETE','REFUND','ADJUSTMENT') NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `line_count` SMALLINT UNSIGNED NOT NULL,
  `order_id` BIGINT UNSIGNED NULL,
  `order_item_id` BIGINT UNSIGNED NULL,
  `payout_id` BIGINT UNSIGNED NULL,
  `memo` VARCHAR(255) NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_txn_key` (`txn_key`),
  KEY `ix_txn_order` (`order_id`),
  KEY `ix_txn_item` (`order_item_id`),
  KEY `ix_txn_type` (`entry_type`, `id`),
  CONSTRAINT `fk_txn_order` FOREIGN KEY (`order_id`) REFERENCES `mh_orders` (`id`),
  CONSTRAINT `fk_txn_item` FOREIGN KEY (`order_item_id`) REFERENCES `mh_order_items` (`id`),
  CONSTRAINT `fk_txn_payout` FOREIGN KEY (`payout_id`) REFERENCES `mh_payout_requests` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_wallet_ledger` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `txn_id` BIGINT UNSIGNED NOT NULL,
  `line_no` SMALLINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `amount` BIGINT NOT NULL COMMENT 'signed integer minor units; the lines of one txn sum to 0',
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_line` (`txn_id`, `line_no`),
  KEY `ix_line_account` (`account_id`, `id`),
  CONSTRAINT `fk_line_txn` FOREIGN KEY (`txn_id`) REFERENCES `mh_ledger_txns` (`id`),
  CONSTRAINT `fk_line_account` FOREIGN KEY (`account_id`) REFERENCES `mh_wallet_accounts` (`id`),
  CONSTRAINT `ck_line_amount` CHECK (`amount` <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER IF NOT EXISTS `mh_ledger_txns_no_update` BEFORE UPDATE ON `mh_ledger_txns` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_ledger_txns is append-only';

CREATE TRIGGER IF NOT EXISTS `mh_ledger_txns_no_delete` BEFORE DELETE ON `mh_ledger_txns` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_ledger_txns is append-only';

CREATE TRIGGER IF NOT EXISTS `mh_wallet_ledger_no_update` BEFORE UPDATE ON `mh_wallet_ledger` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_wallet_ledger is append-only';

CREATE TRIGGER IF NOT EXISTS `mh_wallet_ledger_no_delete` BEFORE DELETE ON `mh_wallet_ledger` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_wallet_ledger is append-only';

CREATE TABLE IF NOT EXISTS `mh_commissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_item_id` BIGINT UNSIGNED NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `tutor_users_id` INT NOT NULL DEFAULT 0 COMMENT '0 = platform-only sale (membership)',
  `currency` CHAR(3) NOT NULL,
  `gross_minor` BIGINT NOT NULL,
  `platform_bps` SMALLINT UNSIGNED NOT NULL COMMENT 'snapshot of the rate applied to this sale',
  `platform_minor` BIGINT NOT NULL,
  `tutor_minor` BIGINT NOT NULL,
  `rule_id` BIGINT UNSIGNED NULL,
  `rule_source` ENUM('DEFAULT','TUTOR_OVERRIDE','PLATFORM_ONLY') NOT NULL,
  `status` ENUM('PENDING','AVAILABLE','REVERSED') NOT NULL,
  `hold_days` SMALLINT UNSIGNED NOT NULL COMMENT 'snapshot of ledger.hold_days at sale time',
  `available_at` DATETIME NOT NULL COMMENT 'paid_at + hold_days',
  `matured_at` DATETIME NULL,
  `reversed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_comm_item` (`order_item_id`),
  KEY `ix_comm_tutor` (`tutor_users_id`, `status`),
  KEY `ix_comm_due` (`status`, `available_at`),
  KEY `ix_comm_order` (`order_id`),
  CONSTRAINT `fk_comm_item` FOREIGN KEY (`order_item_id`) REFERENCES `mh_order_items` (`id`),
  CONSTRAINT `fk_comm_order` FOREIGN KEY (`order_id`) REFERENCES `mh_orders` (`id`),
  CONSTRAINT `fk_comm_rule` FOREIGN KEY (`rule_id`) REFERENCES `mh_commission_rules` (`id`),
  CONSTRAINT `ck_comm_split` CHECK (`platform_bps` <= 10000 AND `platform_minor` >= 0 AND `tutor_minor` >= 0 AND `platform_minor` + `tutor_minor` = `gross_minor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
