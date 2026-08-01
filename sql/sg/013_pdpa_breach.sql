-- sql/sg/013_pdpa_breach.sql
-- OpenEMR-SG Phase 2 PDPA: breach register / workbook
-- Apply after sql/sg/012_pdpa_export_retention.sql.
--
-- Tables: sg_pdpa_breach

CREATE TABLE IF NOT EXISTS `sg_pdpa_breach` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL,
  `discovered_at` DATETIME NOT NULL,
  `occurred_at` DATETIME NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'open',
  `description` TEXT NOT NULL,
  `systems_affected` TEXT NULL,
  `data_categories` TEXT NULL COMMENT 'JSON array',
  `approx_individuals` INT NOT NULL DEFAULT 0,
  `cause` VARCHAR(32) NOT NULL DEFAULT 'unknown',
  `checklist_json` TEXT NOT NULL,
  `notifiable_pdpc` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `notifiable_individuals` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `notify_pdpc_by` DATETIME NULL,
  `notify_individuals_by` DATETIME NULL,
  `actions_taken` TEXT NULL,
  `lessons` TEXT NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_breach_status` (`status`)
) ENGINE=InnoDB;
