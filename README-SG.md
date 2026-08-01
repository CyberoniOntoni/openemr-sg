# OpenEMR-SG

Singapore adaptation of OpenEMR for solo / small private GP clinics.

## Phase 1 features

- NRIC/FIN validation (checksum + normalize) on patient save
- Patient search by NRIC/FIN or phone (plus name/DOB via core finder)
- SGD + GST cash billing and sequential printable receipts
- Admin → **Singapore clinic** settings (UEN, GST, receipt prefix)

## Not in Phase 1

- CHAS / MediSave / Healthier SG claims
- NEHR / HIA contribution
- Full PDPA suite, multi-site, multi-rate GST

## Base version

**OpenEMR 8.2.0** (`v8_2_0` / `rel-820`). Release tags for this fork use the form `8.2.0-sg.x`.

Branch: `sg/phase-1-cash-clinic`.

## Enablement (install / enable Phase 1)

Do these steps on a working OpenEMR 8.2.0 site (see upstream `DOCKER_README.md` for Docker setup).

### 1. Base OpenEMR 8.2.0

- Run a standard OpenEMR **8.2.0** install (or use this repo checked out on `sg/phase-1-cash-clinic`).
- Confirm app boots and you can log in as an admin user.

### 2. Apply Singapore SQL in order

Apply scripts under `sql/sg/` **once per site**, in this order:

| Order | File | Purpose |
|------:|------|---------|
| 1 | `sql/sg/001_sg_patient_identity.sql` | `patient_data` SG ID columns + `sg_id_type` list + DEM layout fields |
| 2 | `sql/sg/002_sg_billing_config_receipts.sql` | `sg_clinic_settings`, `sg_receipt` |
| 3 | `sql/sg/003_sg_lists_fee_items.sql` | Payment methods + `SGFEE` fee codes |
| 4 | `sql/sg/004_sg_indexes_search.sql` | Search indexes (e.g. `sg_id_number`) |

Example (from host against the site DB, or inside the openemr container):

```bash
# Adjust connection for your environment
mysql -u openemr -p openemr < sql/sg/001_sg_patient_identity.sql
mysql -u openemr -p openemr < sql/sg/002_sg_billing_config_receipts.sql
mysql -u openemr -p openemr < sql/sg/003_sg_lists_fee_items.sql
mysql -u openemr -p openemr < sql/sg/004_sg_indexes_search.sql
```

Notes:

- Prefer `sql/sg/*` over module `table.sql` (the module file only documents the order and does not re-run non-idempotent ALTERs).
- `001` column ALTERs are not fully re-runnable; apply once per site.

### 3. Enable the Singapore module

1. Log in as admin.
2. **Modules → Manage Modules** (or equivalent Module Manager).
3. Find **Singapore GP Clinic** / `oe-module-singapore`.
4. **Install** (if required) then **Enable**.

Path: `interface/modules/custom_modules/oe-module-singapore/`.

### 4. Optional: apply safe SGD globals

After the DB is up, you may apply currency/timezone defaults:

```php
\OpenEMR\Singapore\Setup\Defaults::applyGlobals();
```

This sets (when the DB is writable):

- `gbl_currency_symbol` → `$`
- `currency_decimals` → `2`
- `gbl_time_zone` → `Asia/Singapore`
- `phone_country_code` → `65`

Clinic-specific values (UEN, GST reg, rate/mode, receipt prefix) are **not** in Admin → Globals; use the settings page below. See `Defaults::manualConfigNotes()` for optional locale/facility steps.

### 5. Admin → Singapore clinic settings

**Admin → Singapore clinic**  
URL: `/interface/modules/custom_modules/oe-module-singapore/public/admin_settings.php`

Configure at least:

| Setting | Typical Phase 1 value |
|---------|------------------------|
| UEN | Clinic UEN |
| GST registration number | GST reg (blank ⇒ “Not GST-registered” on print) |
| GST rate (%) | `9` |
| GST mode | `inclusive` or `exclusive` |
| Receipt prefix | e.g. `RCP` |
| Unique NRIC/FIN | optional uniqueness toggle |

Receipt sequence (`receipt_next_seq`) is system-managed by `ReceiptService` (not editable).

### 6. Patient NRIC + finder + cash receipt path

**Register / edit patient**

- Demographics layout includes **SG ID Type**, **SG ID Number**, and optional override reason.
- For type `NRIC` or `FIN`, checksum is validated on save (module listener). Invalid IDs require a non-empty override reason.

**Find patient**

- Patient finder global search classifies NRIC/phone/name via `OpenEMR\Singapore\Search\PatientSearch` (hooked in `dynamic_finder_ajax.php`).
- Search by full NRIC/FIN or SG phone (e.g. `91234567` / `+65 …`).

**Cash pay + receipt**

1. Open patient → create/select **encounter**.
2. Add fee sheet charges as usual (seed fees: `SGFEE` codes from `003`).
3. Issue cash GST receipt:

   ```text
   /interface/modules/custom_modules/oe-module-singapore/public/cash_pay.php?pid={pid}&encounter={encounter}
   ```

   Optional query/post: `amount`, `payment_method` (`cash`, `paynow`, `nets`, `card`, …).

4. On success, redirect to printable receipt:

   ```text
   /interface/modules/custom_modules/oe-module-singapore/public/receipt_print.php?id={sg_receipt.id}
   ```

5. Confirm `receipt_no` format `{PREFIX}-{YEAR}-{SEQ:06d}` and that sequence increments on each issue.

## Automated tests (isolated)

No database required. From repo root (host PHP 8.2+ with Composer `vendor/`, or in-container):

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\Tests\\Isolated\\Singapore"
```

Also covered by the full isolated suite:

```bash
composer phpunit-isolated
# or: openemr-cmd phpunit-isolated   # alias: pit
```

## Docker / browser smoke

See **`docs/superpowers/plans/phase1-smoke-checklist.md`** for the full Phase 1 day-path checklist.

**Environment note:** Docker browser smoke may be incomplete in this development environment (no Docker stack / browser automation available during documentation tasks). Run the checklist on a machine with `docker/development-easy` (or equivalent) before treating Phase 1 as production-ready.

## Release tag

**Do not** create tag `8.2.0-sg.1` until the Docker/browser smoke checklist fully passes.

When smoke is green:

```bash
git tag -a 8.2.0-sg.1 -m "OpenEMR-SG Phase 1 cash clinic MVP"
# push tag only when the maintainer requests it
```

## Spec and plan

| Doc | Path |
|-----|------|
| Design | `docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md` |
| Implementation plan | `docs/superpowers/plans/2026-08-01-openemr-sg-phase1.md` |
| Smoke checklist | `docs/superpowers/plans/phase1-smoke-checklist.md` |
