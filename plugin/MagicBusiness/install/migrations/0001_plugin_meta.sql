-- 0001: trivial key/value table for plugin state (Phase 0). All timestamps are UTC.
-- Idempotent on purpose: DDL is not transactional in MariaDB, so a half-applied
-- migration must be safe to run again.
CREATE TABLE IF NOT EXISTS `mh_plugin_meta` (
  `meta_key` VARCHAR(64) NOT NULL,
  `meta_value` VARCHAR(255) NOT NULL DEFAULT '',
  `updated_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`meta_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mh_plugin_meta` (`meta_key`, `meta_value`, `updated_at`)
VALUES ('installed_at_utc', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%sZ'), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE `meta_key` = `meta_key`;
