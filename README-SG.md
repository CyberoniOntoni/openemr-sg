# OpenEMR-SG

Singapore adaptation of OpenEMR for solo / small private GP clinics.

## Phase 1 features
- NRIC/FIN validation
- Patient search by NRIC/FIN or phone
- SGD + GST cash billing and receipts

## Not in Phase 1
- CHAS / MediSave / NEHR

## Base version
OpenEMR 8.2.0 (`8.2.0-sg.x` tags)

## Install (dev)
See DOCKER_README.md (upstream). After install, enable module **Singapore (oe-module-singapore)** and run SQL under `sql/sg/` in order.

## Spec
`docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md`
