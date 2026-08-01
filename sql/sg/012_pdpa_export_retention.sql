-- sql/sg/012_pdpa_export_retention.sql
-- OpenEMR-SG Phase 2 PDPA: export packages + retention decisions
-- Apply after sql/sg/011_pdpa_access_requests.sql.
--
-- Tables: sg_pdpa_export, sg_pdpa_retention_decision
-- Optional: patient_data.sg_pdpa_retention_hold (commented; app may use decision rows only)

CREATE TABLE IF NOT EXISTS `sg_pdpa_export` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `request_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `manifest_json` TEXT NOT NULL,
  `storage_path` VARCHAR(512) NOT NULL DEFAULT '',
  `sha256` VARCHAR(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_export_pid` (`pid`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_retention_decision` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `action` VARCHAR(32) NOT NULL COMMENT 'hold|keep|ready_to_archive',
  `notes` TEXT NULL,
  `decided_by` BIGINT NOT NULL DEFAULT 0,
  `decided_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_retdec_pid` (`pid`)
) ENGINE=InnoDB;

-- optional hold flag on patient_data if preferred:
-- ALTER TABLE patient_data ADD COLUMN sg_pdpa_retention_hold TINYINT(1) NOT NULL DEFAULT 0;
