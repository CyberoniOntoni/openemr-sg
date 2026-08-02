-- OpenEMR-SG Phase 3: CHAS subsidy rate seed matrix
-- Rates verified-as-of 2026-08-02 against MOH CHAS public medical subsidy table
-- (MOH page last updated 1 September 2025). Re-verify before production changes.
--
-- MG/PG chronic_simple: 85/340 and 90/360 (not Blue rates).
-- Apply after 021_sg_claims_lines_eligibility.sql

CREATE TABLE IF NOT EXISTS `sg_chas_subsidy_rate` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `card_tier` VARCHAR(16) NOT NULL,
  `visit_class` VARCHAR(32) NOT NULL,
  `max_per_visit` DECIMAL(12,2) DEFAULT NULL,
  `max_per_year` DECIMAL(12,2) DEFAULT NULL,
  `effective_from` DATE NOT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_chas_rate` (`card_tier`, `visit_class`, `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Truncate-safe re-seed for known matrix (idempotent replace by unique key)
INSERT INTO `sg_chas_subsidy_rate`
  (`card_tier`, `visit_class`, `max_per_visit`, `max_per_year`, `effective_from`, `notes`)
VALUES
  ('green', 'acute', NULL, NULL, '2025-01-01', 'CHAS Green common illness N/A'),
  ('orange', 'acute', 10.00, NULL, '2025-01-01', 'Acute common illness'),
  ('blue', 'acute', 18.50, NULL, '2025-01-01', 'Acute common illness'),
  ('mg', 'acute', 23.50, NULL, '2025-01-01', 'Acute common illness'),
  ('pg', 'acute', 28.50, NULL, '2025-01-01', 'Acute common illness'),
  ('green', 'chronic_simple', 28.00, 112.00, '2025-01-01', 'Original CHAS Chronic Tier simple'),
  ('orange', 'chronic_simple', 50.00, 200.00, '2025-01-01', 'Original CHAS Chronic Tier simple'),
  ('blue', 'chronic_simple', 80.00, 320.00, '2025-01-01', 'Original CHAS Chronic Tier simple'),
  ('mg', 'chronic_simple', 85.00, 340.00, '2025-01-01', 'Original CHAS Chronic Tier simple'),
  ('pg', 'chronic_simple', 90.00, 360.00, '2025-01-01', 'Original CHAS Chronic Tier simple'),
  ('green', 'chronic_complex', 40.00, 160.00, '2025-01-01', 'Original CHAS Chronic Tier complex'),
  ('orange', 'chronic_complex', 80.00, 320.00, '2025-01-01', 'Original CHAS Chronic Tier complex'),
  ('blue', 'chronic_complex', 125.00, 500.00, '2025-01-01', 'Original CHAS Chronic Tier complex'),
  ('mg', 'chronic_complex', 130.00, 520.00, '2025-01-01', 'Original CHAS Chronic Tier complex'),
  ('pg', 'chronic_complex', 135.00, 540.00, '2025-01-01', 'Original CHAS Chronic Tier complex')
ON DUPLICATE KEY UPDATE
  `max_per_visit` = VALUES(`max_per_visit`),
  `max_per_year` = VALUES(`max_per_year`),
  `notes` = VALUES(`notes`);
