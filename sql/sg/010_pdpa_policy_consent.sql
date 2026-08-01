-- sql/sg/010_pdpa_policy_consent.sql
-- OpenEMR-SG Phase 2 PDPA: policy + consent events + purpose list
-- Apply once after Phase 1 sql/sg/001-004.
--
-- Tables: sg_pdpa_policy, sg_pdpa_consent_event
-- list_options: sg_pdpa_purpose (care, billing, coordination, marketing, research)
-- sg_clinic_settings: PDPA request due days + retention defaults
--
-- Seed one default inactive policy is optional; admin will create active policy.

CREATE TABLE IF NOT EXISTS `sg_pdpa_policy` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(64) NOT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `summary_text` TEXT NOT NULL,
  `full_url` VARCHAR(512) NOT NULL DEFAULT '',
  `document_id` BIGINT NULL,
  `effective_from` DATE NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_pdpa_policy_version` (`version`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_consent_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `purpose_code` VARCHAR(64) NOT NULL,
  `action` VARCHAR(16) NOT NULL COMMENT 'grant|withdraw|refuse',
  `policy_id` BIGINT UNSIGNED NULL,
  `policy_version` VARCHAR(64) NOT NULL DEFAULT '',
  `channel` VARCHAR(32) NOT NULL DEFAULT 'in_person',
  `captured_by` BIGINT NOT NULL DEFAULT 0,
  `captured_at` DATETIME NOT NULL,
  `notes` TEXT NULL,
  `source` VARCHAR(32) NOT NULL DEFAULT 'admin',
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_consent_pid` (`pid`),
  KEY `idx_sg_pdpa_consent_pid_purpose` (`pid`, `purpose_code`)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- PDPA purposes (list_options list_id = sg_pdpa_purpose)
-- ---------------------------------------------------------------------------

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT 'lists', 'sg_pdpa_purpose', 'SG PDPA Purposes', 1, 0, 0, '', '', '', 0, 0, 1, '', 1, NOW()
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `list_options` WHERE `list_id` = 'lists' AND `option_id` = 'sg_pdpa_purpose'
);

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'care_treatment' AS option_id, 'Care / Treatment' AS title, 10 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'care_treatment');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'billing_admin' AS option_id, 'Billing / Administration' AS title, 20 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'billing_admin');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'care_coordination' AS option_id, 'Care Coordination' AS title, 30 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'care_coordination');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'marketing_sms' AS option_id, 'Marketing (SMS)' AS title, 40 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'marketing_sms');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'marketing_email' AS option_id, 'Marketing (Email)' AS title, 50 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'marketing_email');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_pdpa_purpose' AS list_id, 'research' AS option_id, 'Research' AS title, 60 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_pdpa_purpose' AND `option_id` = 'research');

-- ---------------------------------------------------------------------------
-- PDPA / retention clinic settings (sg_clinic_settings from 002)
-- ---------------------------------------------------------------------------

INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES
  ('pdpa_request_due_days', '30'),
  ('retention_adult_years', '6'),
  ('retention_paediatric_until_age', '21'),
  ('retention_anchor', 'last_encounter')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
