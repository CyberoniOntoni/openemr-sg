-- sql/sg/011_pdpa_access_requests.sql
-- OpenEMR-SG Phase 2 PDPA: access / correction requests + status log
-- Apply after sql/sg/010_pdpa_policy_consent.sql.
--
-- Tables: sg_pdpa_request, sg_pdpa_request_status_log

CREATE TABLE IF NOT EXISTS `sg_pdpa_request` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NULL,
  `type` VARCHAR(16) NOT NULL COMMENT 'access|correction',
  `status` VARCHAR(32) NOT NULL DEFAULT 'received',
  `received_at` DATETIME NOT NULL,
  `due_at` DATETIME NOT NULL,
  `requester_name` VARCHAR(255) NOT NULL DEFAULT '',
  `requester_contact` VARCHAR(255) NOT NULL DEFAULT '',
  `relationship` VARCHAR(64) NOT NULL DEFAULT 'self',
  `identity_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `verified_by` BIGINT NOT NULL DEFAULT 0,
  `verified_at` DATETIME NULL,
  `scope_notes` TEXT NULL,
  `correction_detail` TEXT NULL,
  `outcome_notes` TEXT NULL,
  `refusal_reason` TEXT NULL,
  `export_id` BIGINT UNSIGNED NULL,
  `assigned_to` BIGINT NOT NULL DEFAULT 0,
  `closed_at` DATETIME NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_request_status` (`status`),
  KEY `idx_sg_pdpa_request_due` (`due_at`),
  KEY `idx_sg_pdpa_request_pid` (`pid`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_request_status_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `from_status` VARCHAR(32) NOT NULL DEFAULT '',
  `to_status` VARCHAR(32) NOT NULL,
  `changed_by` BIGINT NOT NULL DEFAULT 0,
  `changed_at` DATETIME NOT NULL,
  `note` TEXT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_reqlog_req` (`request_id`)
) ENGINE=InnoDB;
