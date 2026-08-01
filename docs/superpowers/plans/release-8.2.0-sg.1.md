# Release 8.2.0-sg.1

**Tag:** `8.2.0-sg.1`  
**Base:** OpenEMR 8.2.0  
**Scope:** Phase 1 (solo GP cash clinic) + Phase 2 (PDPA process tooling)

## Included

### Phase 1 — cash clinic

- NRIC/FIN validation and optional unique-NRIC clinic setting
- Patient finder by NRIC/FIN and SG phone
- SGD + GST cash receipts (`sg_receipt`, sequential `receipt_no`)
- Admin → Singapore clinic settings (UEN, GST, receipt prefix)

### Phase 2 — PDPA tooling

- Privacy policy versions (one active)
- Consent events by purpose (marketing never pre-checked)
- Access / correction request desk with due dates
- Scoped patient export packages
- Retention review queue (no auto-delete)
- Breach incident workbook

## Verify before install

```bash
git checkout 8.2.0-sg.1
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\Tests\\Isolated\\Singapore"
```

## Install order (one site)

1. OpenEMR 8.2.0 app from this tag  
2. SQL: `001` → `002` → `003` → `004` → `010` → `011` → `012` → `013` under `sql/sg/`  
3. Modules → **Singapore GP Clinic** → Install (if needed) → Enable  
4. Optional: `\OpenEMR\Singapore\Setup\Defaults::applyGlobals()`  
5. Admin → Singapore clinic settings + active PDPA policy  

Details: **`README-SG.md`**.

## Pre-production browser smoke

- [ ] `docs/superpowers/plans/phase1-smoke-checklist.md`
- [ ] `docs/superpowers/plans/phase2-pdpa-smoke-checklist.md`

## Not in this release

- CHAS / MediSave / Healthier SG claims  
- NEHR / HIA contribution  
- Auto PDPC notification or automatic clinical record hard-delete  
- “PDPA certified” product claims (process tooling only)  
