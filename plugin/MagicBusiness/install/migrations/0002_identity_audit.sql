-- 0002: settings, business roles, audit log, rate limiter (Phase 1, module "identity & audit").
-- All timestamps are UTC and written by PHP (Services/Clock). Core tables (users, videos) are never referenced by
-- foreign keys: an AVideo delete must neither be blocked by nor cascade into business history.
-- Idempotent on purpose: DDL is not transactional in MariaDB, a half-applied migration must be safe to re-run.
CREATE TABLE IF NOT EXISTS `mh_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_by` INT NULL COMMENT 'users.id of the administrator, NULL for seeds',
  `updated_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mh_settings` (`setting_key`, `setting_value`, `updated_by`, `updated_at`) VALUES
  ('currency.default', 'HKD', NULL, UTC_TIMESTAMP()),
  ('ledger.hold_days', '7', NULL, UTC_TIMESTAMP()),
  ('payout.min_minor', '5000', NULL, UTC_TIMESTAMP()),
  ('payout.max_open', '3', NULL, UTC_TIMESTAMP()),
  ('order.pending_ttl_minutes', '1440', NULL, UTC_TIMESTAMP()),
  ('referral.commission_enabled', '0', NULL, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;

CREATE TABLE IF NOT EXISTS `mh_user_roles` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `users_id` INT NOT NULL COMMENT 'AVideo users.id (canonical identity)',
  `role` ENUM('ADMIN','TUTOR','MEMBER') NOT NULL,
  `status` ENUM('ACTIVE','SUSPENDED') NOT NULL DEFAULT 'ACTIVE',
  `granted_by` INT NULL,
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  `updated_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_role` (`users_id`, `role`),
  KEY `ix_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  `actor_users_id` INT NULL COMMENT 'NULL = system / provider',
  `actor_role` VARCHAR(16) NULL,
  `action` VARCHAR(64) NOT NULL,
  `entity_type` VARCHAR(32) NOT NULL,
  `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
  `details` TEXT NULL COMMENT 'redacted JSON, no secrets',
  `ip` VARCHAR(45) NULL,
  PRIMARY KEY (`id`),
  KEY `ix_audit_entity` (`entity_type`, `entity_id`),
  KEY `ix_audit_actor` (`actor_users_id`, `id`),
  KEY `ix_audit_action` (`action`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER IF NOT EXISTS `mh_audit_logs_no_update` BEFORE UPDATE ON `mh_audit_logs` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_audit_logs is append-only';

CREATE TRIGGER IF NOT EXISTS `mh_audit_logs_no_delete` BEFORE DELETE ON `mh_audit_logs` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_audit_logs is append-only';

CREATE TABLE IF NOT EXISTS `mh_rate_limits` (
  `bucket` VARCHAR(100) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL COMMENT 'unix time of the window start',
  `hits` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket`, `window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
