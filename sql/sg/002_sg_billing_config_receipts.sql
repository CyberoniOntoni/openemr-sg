-- OpenEMR-SG: clinic billing settings + receipts (idempotent)
-- Apply after 001_sg_patient_identity.sql (order: 001 → 002 → 003 → 004).
--
-- sg_clinic_settings: key/value config for GST, UEN, receipt sequence.
-- sg_receipt: issued GST receipts (sequence consumed from receipt_next_seq).

CREATE TABLE IF NOT EXISTS `sg_clinic_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB;

INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES
  ('gst_rate', '9'),
  ('gst_mode', 'inclusive'),
  ('uen', ''),
  ('gst_reg_no', ''),
  ('receipt_prefix', 'RCP'),
  ('receipt_next_seq', '1')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;

CREATE TABLE IF NOT EXISTS `sg_receipt` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `encounter` BIGINT NOT NULL DEFAULT 0,
  `payment_id` BIGINT NOT NULL DEFAULT 0,
  `receipt_no` VARCHAR(32) NOT NULL,
  `issued_at` DATETIME NOT NULL,
  `gst_rate` DECIMAL(5,2) NOT NULL,
  `gst_amount` DECIMAL(12,2) NOT NULL,
  `subtotal` DECIMAL(12,2) NOT NULL,
  `total` DECIMAL(12,2) NOT NULL,
  `payment_method` VARCHAR(32) NOT NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_receipt_no` (`receipt_no`),
  KEY `idx_sg_receipt_pid` (`pid`)
) ENGINE=InnoDB;
