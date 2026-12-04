-- 0003: tutor profiles, commission rules, membership plans, video products (Phase 1).
CREATE TABLE IF NOT EXISTS `mh_tutor_profiles` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `users_id` INT NOT NULL COMMENT 'AVideo users.id',
  `display_name` VARCHAR(80) NOT NULL,
  `bio` TEXT NULL,
  `payout_instructions` TEXT NULL COMMENT 'free text written by the tutor; sensitive, never logged',
  `status` ENUM('APPLIED','APPROVED','REJECTED','SUSPENDED') NOT NULL,
  `applied_at` DATETIME NOT NULL COMMENT 'UTC',
  `reviewed_at` DATETIME NULL,
  `reviewed_by` INT NULL,
  `review_note` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tutor_user` (`users_id`),
  KEY `ix_tutor_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_commission_rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope` ENUM('DEFAULT','TUTOR') NOT NULL,
  `tutor_users_id` INT NOT NULL DEFAULT 0 COMMENT '0 for the platform default',
  `platform_bps` SMALLINT UNSIGNED NULL COMMENT 'platform share in basis points, 3000 = 30.00 percent; NULL on a TUTOR rule = override removed (default applies)',
  `effective_from` DATETIME NOT NULL COMMENT 'UTC; the rule in force is the latest effective_from <= now',
  `note` VARCHAR(255) NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_rule_lookup` (`scope`, `tutor_users_id`, `effective_from`),
  CONSTRAINT `ck_rule_bps` CHECK ((`platform_bps` IS NULL OR `platform_bps` <= 10000) AND (`scope` <> 'DEFAULT' OR `platform_bps` IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mh_commission_rules` (`scope`, `tutor_users_id`, `platform_bps`, `effective_from`, `note`, `created_by`, `created_at`)
SELECT 'DEFAULT', 0, 3000, '2000-01-01 00:00:00', 'Initial platform default: 30 percent', NULL, UTC_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `mh_commission_rules` WHERE `scope` = 'DEFAULT');

CREATE TABLE IF NOT EXISTS `mh_membership_plans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL,
  `name` VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `tier_level` SMALLINT UNSIGNED NOT NULL COMMENT 'access level included: a plan unlocks content requiring a tier <= this',
  `price_minor` BIGINT NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `billing_interval` ENUM('MONTH','QUARTER','YEAR') NOT NULL COMMENT 'sets the fixed term; no auto-renewal',
  `status` ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_plan_code` (`code`),
  CONSTRAINT `ck_plan_price` CHECK (`price_minor` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mh_membership_plans` (`code`, `name`, `description`, `tier_level`, `price_minor`, `currency`, `billing_interval`, `status`, `sort_order`, `created_at`, `updated_at`) VALUES
  ('basic', 'Basic', 'Free videos (granted automatically to every member)', 0, 0, 'HKD', 'MONTH', 'ACTIVE', 10, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('silver', 'Silver', 'Silver content', 1, 5800, 'HKD', 'MONTH', 'ACTIVE', 20, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('gold', 'Gold', 'Silver and Gold content', 2, 9800, 'HKD', 'MONTH', 'ACTIVE', 30, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('vip', 'VIP', 'All designated premium content', 3, 19800, 'HKD', 'MONTH', 'ACTIVE', 40, UTC_TIMESTAMP(), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE `code` = `code`;

CREATE TABLE IF NOT EXISTS `mh_video_products` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `videos_id` INT NOT NULL COMMENT 'AVideo videos.id (no duplicate video record)',
  `owner_users_id` INT NOT NULL COMMENT 'videos.users_id at configuration time = the tutor',
  `is_free` TINYINT(1) NOT NULL DEFAULT 0,
  `price_minor` BIGINT NULL COMMENT 'NULL = not purchasable individually',
  `currency` CHAR(3) NOT NULL,
  `purchase_type` ENUM('PERMANENT','TIME_LIMITED') NOT NULL DEFAULT 'PERMANENT',
  `access_days` SMALLINT UNSIGNED NULL COMMENT 'only for TIME_LIMITED',
  `required_tier` SMALLINT UNSIGNED NULL COMMENT 'NULL = not part of a membership tier',
  `publication_status` ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  `published_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_video` (`videos_id`),
  KEY `ix_product_owner` (`owner_users_id`),
  KEY `ix_product_pub` (`publication_status`),
  CONSTRAINT `ck_product_price` CHECK (`price_minor` IS NULL OR `price_minor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
