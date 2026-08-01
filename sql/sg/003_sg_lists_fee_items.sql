-- OpenEMR-SG: payment methods list + seed fee codes (idempotent-ish)
-- Apply after 002_sg_billing_config_receipts.sql.
--
-- Payment methods: list_options list_id = sg_payment_method
-- Fee items: custom code_type SGFEE (ct_id 200) + codes rows with SGD fees.
-- codes schema matched to OpenEMR 8.2 sql/database.sql CREATE TABLE codes.

-- ---------------------------------------------------------------------------
-- Payment methods (sg_payment_method)
-- ---------------------------------------------------------------------------

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`)
SELECT 'lists', 'sg_payment_method', 'SG Payment Method', 1
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `list_options` WHERE `list_id` = 'lists' AND `option_id` = 'sg_payment_method'
);

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'cash' AS option_id, 'Cash' AS title, 10 AS seq, 1 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'cash');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'paynow' AS option_id, 'PayNow' AS title, 20 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'paynow');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'nets' AS option_id, 'NETS' AS title, 30 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'nets');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'card' AS option_id, 'Card' AS title, 40 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'card');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'cheque' AS option_id, 'Cheque' AS title, 50 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'cheque');

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_payment_method' AS list_id, 'other' AS option_id, 'Other' AS title, 60 AS seq, 0 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `list_options` WHERE `list_id` = 'sg_payment_method' AND `option_id` = 'other');

-- ---------------------------------------------------------------------------
-- Fee code type SGFEE (ct_id 200) — fee-bearing, fee-sheet visible, non-claim
-- Prices are illustrative SGD cash-clinic defaults (clinic can edit later).
-- ---------------------------------------------------------------------------

INSERT INTO `code_types` (
  `ct_key`, `ct_id`, `ct_seq`, `ct_mod`, `ct_just`, `ct_mask`, `ct_fee`, `ct_rel`,
  `ct_nofs`, `ct_diag`, `ct_active`, `ct_label`, `ct_external`, `ct_claim`,
  `ct_proc`, `ct_term`, `ct_problem`, `ct_drug`
)
SELECT
  'SGFEE', 200, 200, 0, '', '', 1, 0,
  0, 0, 1, 'SG Clinic Fee', 0, 0,
  1, 0, 0, 0
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `code_types` WHERE `ct_key` = 'SGFEE'
);

-- code_type = 200 (SGFEE.ct_id). Columns from OpenEMR 8.2 codes table.
INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Consultation', 'Consult', 'SG-CONSULT', 200, '', 1, 40.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-CONSULT' AND `code_type` = 200
);

INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Follow-up', 'Follow-up', 'SG-FOLLOWUP', 200, '', 1, 30.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-FOLLOWUP' AND `code_type` = 200
);

INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Procedure', 'Procedure', 'SG-PROC', 200, '', 1, 50.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-PROC' AND `code_type` = 200
);

INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Dressing', 'Dressing', 'SG-DRESS', 200, '', 1, 20.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-DRESS' AND `code_type` = 200
);

INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Medical certificate', 'MC', 'SG-MC', 200, '', 1, 15.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-MC' AND `code_type` = 200
);

INSERT INTO `codes` (
  `code_text`, `code_text_short`, `code`, `code_type`, `modifier`, `units`, `fee`,
  `superbill`, `related_code`, `taxrates`, `cyp_factor`, `active`, `reportable`,
  `financial_reporting`, `revenue_code`
)
SELECT
  'Miscellaneous', 'Misc', 'SG-MISC', 200, '', 1, 10.00,
  '', '', '', 0, 1, 0, 0, ''
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM `codes` WHERE `code` = 'SG-MISC' AND `code_type` = 200
);
