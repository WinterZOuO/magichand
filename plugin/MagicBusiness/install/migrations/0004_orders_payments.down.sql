-- Rollback of 0004 (reverse dependency order).
DROP TABLE IF EXISTS `mh_memberships`;
DROP TABLE IF EXISTS `mh_entitlements`;
DROP TABLE IF EXISTS `mh_payment_events`;
DROP TABLE IF EXISTS `mh_payments`;
DROP TABLE IF EXISTS `mh_order_items`;
DROP TABLE IF EXISTS `mh_orders`;
