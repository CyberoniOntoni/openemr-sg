-- OpenEMR-SG Phase 3: claim lines + eligibility snapshot
-- Apply after 020_sg_claims_core.sql

CREATE TABLE IF NOT EXISTS `sg_claim_eligibility` (
  `claim_id` BIGINT UNSIGNED NOT NULL,
  `card_tier` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `is_pg` TINYINT(1) NOT NULL DEFAULT 0,
  `is_mg` TINYINT(1) NOT NULL DEFAULT 0,
  `card_last4` VARCHAR(8) DEFAULT NULL,
  `staff_asserted_cap_ok` TINYINT(1) NOT NULL DEFAULT 0,
  `staff_remaining_cap_notes` TEXT,
  `snapshot_json` MEDIUMTEXT,
  `captured_by` BIGINT NOT NULL DEFAULT 0,
  `captured_at` DATETIME NOT NULL,
  PRIMARY KEY (`claim_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `sg_claim_line` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `claim_id` BIGINT UNSIGNED NOT NULL,
  `line_no` INT NOT NULL DEFAULT 1,
  `code` VARCHAR(32) DEFAULT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
  `unit_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `billing_id` BIGINT DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_claim_line_claim` (`claim_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
