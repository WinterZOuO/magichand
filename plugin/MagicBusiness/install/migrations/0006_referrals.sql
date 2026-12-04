-- 0006: referral codes and relationships (Phase 1). A relationship can never change: triggers reject UPDATE/DELETE.
CREATE TABLE IF NOT EXISTS `mh_referral_codes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `users_id` INT NOT NULL,
  `code` VARCHAR(16) NOT NULL,
  `created_at` DATETIME NOT NULL COMMENT 'UTC',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_refcode_user` (`users_id`),
  UNIQUE KEY `uq_refcode_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mh_referrals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `referrer_users_id` INT NOT NULL,
  `referred_users_id` INT NOT NULL,
  `code` VARCHAR(16) NOT NULL COMMENT 'code used at the time',
  `source` ENUM('SIGNUP','PORTAL') NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_referred` (`referred_users_id`),
  KEY `ix_referrer` (`referrer_users_id`),
  CONSTRAINT `ck_no_self_referral` CHECK (`referrer_users_id` <> `referred_users_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER IF NOT EXISTS `mh_referrals_no_update` BEFORE UPDATE ON `mh_referrals` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_referrals is immutable';

CREATE TRIGGER IF NOT EXISTS `mh_referrals_no_delete` BEFORE DELETE ON `mh_referrals` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mh_referrals is immutable';
