-- Rollback of 0005 (reverse dependency order; triggers are dropped with their tables).
DROP TABLE IF EXISTS `mh_commissions`;
DROP TABLE IF EXISTS `mh_wallet_ledger`;
DROP TABLE IF EXISTS `mh_ledger_txns`;
DROP TABLE IF EXISTS `mh_wallet_accounts`;
DROP TABLE IF EXISTS `mh_payout_requests`;
