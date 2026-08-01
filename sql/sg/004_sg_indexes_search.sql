-- OpenEMR-SG: search indexes for patient identity lookup
-- Run after 001_sg_patient_identity.sql (requires sg_id_number column).
-- Index create is not re-runnable if the index already exists.

CREATE INDEX `idx_patient_sg_id_number` ON `patient_data` (`sg_id_number`);
-- phone_cell already used; optional:
-- CREATE INDEX `idx_patient_phone_cell` ON `patient_data` (`phone_cell`);
