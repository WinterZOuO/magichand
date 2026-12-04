-- Rollback of 0002: drops only the tables this migration created (triggers go with their table).
DROP TABLE IF EXISTS `mh_rate_limits`;
DROP TABLE IF EXISTS `mh_audit_logs`;
DROP TABLE IF EXISTS `mh_user_roles`;
DROP TABLE IF EXISTS `mh_settings`;
