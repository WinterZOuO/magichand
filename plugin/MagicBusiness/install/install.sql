-- MagicBusiness: bootstrap of the plugin schema (AVideo convention: plugin/<Name>/install/install.sql).
-- Executed by AVideo's admin "database script" button (objects/pluginRunDatabaseScript.json.php),
-- install/installPluginsTables.php options 1/2/4, and AVideoPlugin::isPluginTablesInstalled().
-- Those executors are line-based: one statement may span lines, must end with ";" at the end
-- of a line, and comment lines must start with "--" in column 1. Keep it that way.
--
-- Only the bookkeeping table lives here; every real table is created by a numbered migration
-- in install/migrations/ (applied by Services/Migrator.php via updateScript() or
-- php plugin/MagicBusiness/install/migrate.php). The DDL below MUST equal Migrator::TABLE_DDL
-- (unit test SchemaFilesTest). Never reference non-mh_ tables here.
CREATE TABLE IF NOT EXISTS `mh_schema_migrations` (
  `version` INT UNSIGNED NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `applied_at` DATETIME NOT NULL COMMENT 'UTC',
  `execution_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
