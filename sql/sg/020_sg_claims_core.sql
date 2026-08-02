-- OpenEMR-SG Phase 3: scheme claims core (idempotent-ish CREATE IF NOT EXISTS)
-- Apply after sql/sg/013_pdpa_breach.sql (order: …013 → 020 → 021 → 022).
--
-- CHAS rates verified-as-of: 2026-08-02 (MOH public medical subsidy table).
-- Re-check MOH before production rate changes.

CREATE TABLE IF NOT EXISTS `sg_claim` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `claim_no` VARCHAR(32) NOT NULL,
  `pid` BIGINT NOT NULL,
  `encounter` BIGINT NOT NULL DEFAULT 0,
  `scheme_type` VARCHAR(32) NOT NULL,
  `visit_class` VARCHAR(32) DEFAULT NULL,
  `visit_date` DATE NOT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'draft',
  `total_charge` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `scheme_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `patient_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `write_off` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `suggested_scheme_amount` DECIMAL(12,2) DEFAULT NULL,
  `subsidy_override_reason` TEXT,
  `patient_receipt_id` BIGINT DEFAULT NULL,
  `patient_settled_at` DATETIME DEFAULT NULL,
  `scheme_received_amount` DECIMAL(12,2) DEFAULT NULL,
  `scheme_recon_notes` TEXT,
  `scheme_settled_at` DATETIME DEFAULT NULL,
  `diagnosis_notes` VARCHAR(255) DEFAULT NULL,
  `external_ref` VARCHAR(64) DEFAULT NULL,
  `pack_export_id` BIGINT UNSIGNED DEFAULT NULL,
  `medisave_mcaf_on_file` TINYINT(1) DEFAULT NULL,
  `medisave_withdraw_amount` DECIMAL(12,2) DEFAULT NULL,
  `void_reason` TEXT,
  `supersedes_claim_id` BIGINT UNSIGNED DEFAULT NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_by` BIGINT NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL,
  `active_scheme_key` VARCHAR(32)
    GENERATED ALWAYS AS (
      CASE WHEN `status` <> 'void' THEN `scheme_type` ELSE NULL END
    ) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_claim_no` (`claim_no`),
  UNIQUE KEY `uq_sg_claim_active` (`pid`, `encounter`, `active_scheme_key`),
  KEY `idx_sg_claim_status_date` (`status`, `visit_date`),
  KEY `idx_sg_claim_scheme_status` (`scheme_type`, `status`),
  KEY `idx_sg_claim_pack` (`pack_export_id`),
  KEY `idx_sg_claim_pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `sg_claim_status_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `claim_id` BIGINT UNSIGNED NOT NULL,
  `from_status` VARCHAR(32) DEFAULT NULL,
  `to_status` VARCHAR(32) NOT NULL,
  `changed_by` BIGINT NOT NULL DEFAULT 0,
  `changed_at` DATETIME NOT NULL,
  `notes` TEXT,
  PRIMARY KEY (`id`),
  KEY `idx_sg_claim_status_log_claim` (`claim_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `sg_claim_pack` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `date_from` DATE DEFAULT NULL,
  `date_to` DATE DEFAULT NULL,
  `claim_count` INT NOT NULL DEFAULT 0,
  `storage_path` VARCHAR(512) NOT NULL,
  `sha256` VARCHAR(64) NOT NULL,
  `manifest_json` MEDIUMTEXT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES
  ('claims_enabled', '1'),
  ('claim_prefix', 'CLM'),
  ('claim_next_seq', '1'),
  ('claims_require_billing_admin_consent', '1'),
  ('claims_strict_subsidy_override', '0'),
  ('claims_allow_multiple_per_encounter', '0'),
  ('claims_recon_stale_days', '45'),
  ('chas_rates_verified_as_of', '2026-08-02')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
