-- Schema baseline: the table of install.mysql.sql, unchanged since 0.1.0.
-- Sites updating from 0.1.x have no recorded schema version, so Joomla runs this file there: keep it harmless.
CREATE TABLE IF NOT EXISTS `#__edgeperf_store` (
  `name` varchar(64) NOT NULL,
  `value` mediumtext NOT NULL,
  `updated` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
