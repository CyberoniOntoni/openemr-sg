-- OpenEMR-SG: patient identity (idempotent-ish; run once per site)
-- Review before production; adjust IF NOT EXISTS for your MySQL version.
--
-- Adds SG identity columns to patient_data and seeds list_options for sg_id_type.
-- Note: multi-column ADD is not re-runnable; prefer SHOW COLUMNS checks in a
-- module install listener, or apply manually once per site.

ALTER TABLE `patient_data`
  ADD COLUMN `sg_id_type` VARCHAR(16) NOT NULL DEFAULT 'NRIC' COMMENT 'NRIC|FIN|PASSPORT|OTHER',
  ADD COLUMN `sg_id_number` VARCHAR(32) NOT NULL DEFAULT '',
  ADD COLUMN `sg_id_validated` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN `sg_id_override_reason` TEXT NULL;

-- List header (registers the list in OpenEMR's "lists" meta-list)
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`)
SELECT 'lists', 'sg_id_type', 'SG ID Type', 1
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `list_options` WHERE `list_id` = 'lists' AND `option_id` = 'sg_id_type'
);

-- sg_id_type options: NRIC (default), FIN, PASSPORT, OTHER
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_id_type' AS list_id, 'NRIC' AS option_id, 'NRIC' AS title, 10 AS seq, 1 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_id_type' AND `option_id` = 'NRIC');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_id_type' AS list_id, 'FIN' AS option_id, 'FIN' AS title, 20 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_id_type' AND `option_id` = 'FIN');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_id_type' AS list_id, 'PASSPORT' AS option_id, 'Passport' AS title, 30 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_id_type' AND `option_id` = 'PASSPORT');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_id_type' AS list_id, 'OTHER' AS option_id, 'Other' AS title, 40 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_id_type' AND `option_id` = 'OTHER');

-- DEM layout fields (Who group = group_id '1'): SG ID type + number for demographics UI.
-- seq placed after drivers_license (150). Idempotent via NOT EXISTS on form_id+field_id.
-- data_type 1 = list, 2 = text; source F = Form/Demographics field on patient_data.
INSERT INTO `layout_options` (
  `form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`,
  `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`,
  `list_backup_id`, `source`, `conditions`, `validation`, `codes`
)
SELECT
  'DEM', 'sg_id_type', '1', 'SG ID Type', 152, 1, 1, 0, 0,
  'sg_id_type', 1, 1, 'NRIC', '', 'Singapore ID type (NRIC, FIN, Passport, Other)', 0,
  '', 'F', '', '', ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `layout_options` WHERE `form_id` = 'DEM' AND `field_id` = 'sg_id_type'
);

INSERT INTO `layout_options` (
  `form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`,
  `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`,
  `list_backup_id`, `source`, `conditions`, `validation`, `codes`
)
SELECT
  'DEM', 'sg_id_number', '1', 'SG ID Number', 154, 2, 1, 12, 32,
  '', 1, 1, '', '', 'NRIC/FIN or other national ID number', 0,
  '', 'F', '', '', ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `layout_options` WHERE `form_id` = 'DEM' AND `field_id` = 'sg_id_number'
);

-- Optional override reason (shown so staff can bypass checksum with audit text).
INSERT INTO `layout_options` (
  `form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`,
  `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`,
  `list_backup_id`, `source`, `conditions`, `validation`, `codes`
)
SELECT
  'DEM', 'sg_id_override_reason', '1', 'SG ID Override Reason', 156, 2, 1, 40, 255,
  '', 1, 3, '', '', 'Required only when saving an invalid NRIC/FIN (audit reason)', 0,
  '', 'F', '', '', ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `layout_options` WHERE `form_id` = 'DEM' AND `field_id` = 'sg_id_override_reason'
);
