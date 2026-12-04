-- 0004: orders, order items, payments, webhook event claims, entitlements, memberships (Phase 1).
-- Idempotency anchors (unique keys): mh_orders(provider, payment_txn_id), mh_payments(provider, provider_session_id),
-- mh_payments(provider, kind, provider_txn_id), mh_payment_events(provider, provider_event_id),
-- mh_entitlements(order_item_id), mh_memberships(order_item_id).
CREATE TABLE IF NOT EXISTS `mh_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no` VARCHAR(20) NOT NULL COMMENT 'opaque reference shown to users and used in URLs',
  `users_id` INT NOT NULL COMMENT 'AVideo users.id of the buyer',
  `status` ENUM('PENDING','PAID','FAILED','CANCELLED','REFUNDED') NOT NULL DEFAULT 'PENDING',
  `currency` CHAR(3) NOT NULL,
  `subtotal_minor` BIGINT NOT NULL COMMENT 'original price, integer minor units',
  `discount_minor` BIGINT NOT NULL DEFAULT 0,
  `total_minor` BIGINT NOT NULL COMMENT 'final price',
  `provider` VARCHAR(20) NULL,
  `payment_txn_id` VARCHAR(120) NULL COMMENT 'provider transaction id once known',
  `payment_status` ENUM('NONE','PENDING','SUCCEEDED','FAILED','REFUNDED') NOT NULL DEFAULT 'NONE',
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  `paid_at` DATETIME NULL,
  `refunded_at` DATETIME NULL,
  `cancelled_at` DATETIME NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_no` (`order_no`),
  UNIQUE KEY `uq_order_provider_txn` (`provider`, `payment_txn_id`),
  KEY `ix_orders_user` (`users_id`, `id`),
  KEY `ix_orders_status` (`status`, `id`),
  CONSTRAINT `ck_order_amounts` CHECK (`subtotal_minor` >= 0 AND `discount_minor` >= 0 AND `total_minor` >= 0 AND `total_minor` = `subtotal_minor` - `discount_minor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_order_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `item_type` ENUM('VIDEO','MEMBERSHIP') NOT NULL,
  `videos_id` INT NULL COMMENT 'AVideo videos.id (VIDEO items)',
  `plan_id` BIGINT UNSIGNED NULL COMMENT 'MEMBERSHIP items',
  `tutor_users_id` INT NULL COMMENT 'seller at purchase time; NULL for platform membership sales',
  `title` VARCHAR(190) NOT NULL COMMENT 'snapshot',
  `unit_price_minor` BIGINT NOT NULL,
  `discount_minor` BIGINT NOT NULL DEFAULT 0,
  `final_minor` BIGINT NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `purchase_type` ENUM('PERMANENT','TIME_LIMITED','MEMBERSHIP_TERM') NOT NULL COMMENT 'snapshot of the policy sold',
  `access_days` SMALLINT UNSIGNED NULL,
  `term_interval` ENUM('MONTH','QUARTER','YEAR') NULL,
  `tier_level` SMALLINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  KEY `ix_item_order` (`order_id`),
  KEY `ix_item_video` (`videos_id`),
  KEY `ix_item_tutor` (`tutor_users_id`),
  CONSTRAINT `fk_item_order` FOREIGN KEY (`order_id`) REFERENCES `mh_orders` (`id`),
  CONSTRAINT `fk_item_plan` FOREIGN KEY (`plan_id`) REFERENCES `mh_membership_plans` (`id`),
  CONSTRAINT `ck_item_amounts` CHECK (`unit_price_minor` >= 0 AND `discount_minor` >= 0 AND `final_minor` >= 0 AND `final_minor` = `unit_price_minor` - `discount_minor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_payments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `kind` ENUM('CHARGE','REFUND') NOT NULL DEFAULT 'CHARGE',
  `provider` VARCHAR(20) NOT NULL,
  `provider_session_id` VARCHAR(120) NULL COMMENT 'checkout session / intent reference created at checkout',
  `provider_txn_id` VARCHAR(120) NULL COMMENT 'provider transaction (charge or refund) id',
  `amount_minor` BIGINT NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `status` ENUM('CREATED','PENDING','SUCCEEDED','FAILED','REFUNDED') NOT NULL DEFAULT 'CREATED',
  `failure_code` VARCHAR(60) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  `settled_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pay_session` (`provider`, `provider_session_id`),
  UNIQUE KEY `uq_pay_txn` (`provider`, `kind`, `provider_txn_id`),
  KEY `ix_pay_order` (`order_id`),
  CONSTRAINT `fk_pay_order` FOREIGN KEY (`order_id`) REFERENCES `mh_orders` (`id`),
  CONSTRAINT `ck_pay_amount` CHECK (`amount_minor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_payment_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider` VARCHAR(20) NOT NULL,
  `provider_event_id` VARCHAR(120) NOT NULL,
  `event_type` VARCHAR(80) NOT NULL,
  `order_id` BIGINT UNSIGNED NULL,
  `outcome` ENUM('PROCESSED','IGNORED','FAILED') NOT NULL,
  `detail` VARCHAR(255) NULL,
  `payload_sha256` CHAR(64) NOT NULL,
  `payload` MEDIUMTEXT NULL COMMENT 'bounded JSON of the verified event; no card data',
  `received_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event` (`provider`, `provider_event_id`),
  KEY `ix_event_order` (`order_id`),
  CONSTRAINT `fk_event_order` FOREIGN KEY (`order_id`) REFERENCES `mh_orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_entitlements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `users_id` INT NOT NULL,
  `videos_id` INT NOT NULL,
  `source_type` ENUM('PURCHASE','ADMIN_GRANT') NOT NULL,
  `order_item_id` BIGINT UNSIGNED NULL,
  `granted_at` DATETIME NOT NULL COMMENT 'UTC',
  `expires_at` DATETIME NULL COMMENT 'NULL = permanent',
  `status` ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
  `revoked_at` DATETIME NULL,
  `revoke_reason` VARCHAR(40) NULL,
  `created_by` INT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ent_item` (`order_item_id`),
  KEY `ix_ent_lookup` (`users_id`, `videos_id`, `status`),
  KEY `ix_ent_video` (`videos_id`),
  CONSTRAINT `fk_ent_item` FOREIGN KEY (`order_item_id`) REFERENCES `mh_order_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_memberships` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `users_id` INT NOT NULL,
  `plan_id` BIGINT UNSIGNED NOT NULL,
  `order_item_id` BIGINT UNSIGNED NULL,
  `tier_level` SMALLINT UNSIGNED NOT NULL COMMENT 'snapshot of the plan tier at purchase',
  `starts_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL COMMENT 'fixed term, no auto-renewal',
  `status` ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
  `revoked_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mem_item` (`order_item_id`),
  KEY `ix_mem_user` (`users_id`, `status`, `expires_at`),
  CONSTRAINT `fk_mem_plan` FOREIGN KEY (`plan_id`) REFERENCES `mh_membership_plans` (`id`),
  CONSTRAINT `fk_mem_item` FOREIGN KEY (`order_item_id`) REFERENCES `mh_order_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
