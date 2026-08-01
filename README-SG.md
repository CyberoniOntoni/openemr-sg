# OpenEMR-SG

Singapore adaptation of OpenEMR for solo / small private GP clinics.

## Phase 1 features

- NRIC/FIN validation (checksum + normalize) on patient save
- Patient search by NRIC/FIN or phone (plus name/DOB via core finder)
- SGD + GST cash billing and sequential printable receipts
- Admin → **Singapore clinic** settings (UEN, GST, receipt prefix)

## Phase 2 features (PDPA process tooling)

- **Privacy policy versions** with one active notice for consent snapshots
- **Patient consent events** (grant / refuse / withdraw) by purpose; marketing never pre-checked
- **Access / correction request desk** with due dates and status workflow
- **Scoped patient data export** packages for access fulfillment
- **Retention review queue** (human hold / keep / archive decisions only)
- **Data breach incident workbook** with fixed checklist and guidance-only notifiability fields

**Patient consent UI:** Patient summary → **PDPA → Consent panel** (not a separate Admin menu item).
**Admin menus:** Admin → **Singapore clinic** → PDPA policy, settings, requests, export, retention, breaches.

### Disclaimer

This software **supports** clinic processes under Singapore PDPA and PDPC *Advisory Guidelines for the Healthcare Sector*. It is **not** legal advice, does **not** replace organisational policies or mandatory notifications, and is **not** a “PDPA certified / compliant” product claim. UI pages also show a short form of this disclaimer.

### Not in Phase 2 (non-goals)

- Legal advice, DPO appointment, or compliance certification claims
- Auto-notification to PDPC or affected individuals
- Automatic hard-delete of medical / clinical records (`auto_delete` hard-off)
- Patient portal self-service DSAR
- NEHR / Health Information Act contribution
- CHAS / MediSave / Healthier SG claims
- Full chart dump of every form/blob
- Multi-site enterprise DLP / SIEM

## Not in Phase 1

- CHAS / MediSave / Healthier SG claims
- NEHR / HIA contribution
- Full PDPA suite (delivered in Phase 2 as **process tooling**, not a compliance product), multi-site, multi-rate GST

## Base version

**OpenEMR 8.2.0** (`v8_2_0` / `rel-820`). Release tags for this fork use the form `8.2.0-sg.x`.

| Branch / tag | Content |
|--------------|---------|
| **`master`** | Ship branch — Phase 1 + Phase 2 |
| `8.2.0-sg.1` | First release tag (Phase 1 cash clinic + Phase 2 PDPA tooling) |
| `sg/phase-1-cash-clinic` | Historical Phase 1 branch |
| `sg/phase-2-pdpa` | Historical Phase 2 branch |

## Enablement (install / enable Phase 1)

Do these steps on a working OpenEMR 8.2.0 site (see upstream `DOCKER_README.md` for Docker setup).

### 1. Base OpenEMR 8.2.0

- Run a standard OpenEMR **8.2.0** install, **or** clone this repo and check out tag **`8.2.0-sg.1`** (or current `master`).
- Confirm app boots and you can log in as an admin user.

### 2. Apply Singapore SQL in order (Phase 1)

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

## Enablement (Phase 2 PDPA)

Complete Phase 1 enablement first (SQL **001–004**, module enabled, clinic settings as needed). Then:

### 1. Apply PDPA SQL after 001–004

| Order | File | Purpose |
|------:|------|---------|
| 5 | `sql/sg/010_pdpa_policy_consent.sql` | Policy versions + consent events + purpose list |
| 6 | `sql/sg/011_pdpa_access_requests.sql` | Access/correction requests + status log |
| 7 | `sql/sg/012_pdpa_export_retention.sql` | Export packages + retention decisions + PDPA settings seeds |
| 8 | `sql/sg/013_pdpa_breach.sql` | Breach incident workbook tables |

```bash
mysql -u openemr -p openemr < sql/sg/010_pdpa_policy_consent.sql
mysql -u openemr -p openemr < sql/sg/011_pdpa_access_requests.sql
mysql -u openemr -p openemr < sql/sg/012_pdpa_export_retention.sql
mysql -u openemr -p openemr < sql/sg/013_pdpa_breach.sql
```

### 2. Enable the Singapore module

Same as Phase 1: **Modules → Manage Modules** → **Singapore GP Clinic** / `oe-module-singapore` → Install (if needed) → **Enable**.

### 3. Configure PDPA policy **before** capturing consent

1. **Admin → Singapore clinic → PDPA policy**
2. Create a privacy notice / policy version and set it **active**.
3. Optionally adjust **Admin → Singapore clinic → PDPA settings** (access due days default 30; adult retention years default 6; paediatric until age default 21).

Without an active policy, the patient consent panel will not allow meaningful capture (UI warns / save fails depending on path).

### 4. Staff day path (high level)

| Step | Where |
|------|--------|
| Capture / withdraw consent | Patient → **PDPA → Consent panel** (`public/pdpa_patient.php?pid=…`) |
| Access / correction desk | Admin → Singapore clinic → **PDPA requests** |
| Scoped export | Admin → Singapore clinic → **PDPA export** (or from a request) |
| Retention review | Admin → Singapore clinic → **PDPA retention** |
| Breach workbook | Admin → Singapore clinic → **PDPA breaches** |

Full browser steps: **`docs/superpowers/plans/phase2-pdpa-smoke-checklist.md`**.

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

| Phase | Checklist |
|-------|-----------|
| Phase 1 | `docs/superpowers/plans/phase1-smoke-checklist.md` |
| Phase 2 PDPA | `docs/superpowers/plans/phase2-pdpa-smoke-checklist.md` |

**Environment note:** Docker browser smoke may be incomplete in this development environment (no Docker stack / browser automation available during documentation tasks). Run the checklist on a machine with `docker/development-easy` (or equivalent) before treating a phase as production-ready.

## Release tags

| Tag | Scope | Status |
|-----|--------|--------|
| **`8.2.0-sg.1`** | Phase 1 cash clinic + Phase 2 PDPA process tooling on OpenEMR 8.2.0 | **Shipped** — CI green; isolated SG unit tests green; run browser smoke below before production |
| `8.2.0-sg.2` | Next cut (fixes / hardening / later features) | Reserved |

```bash
# First release (already published on origin when this section says Shipped)
git checkout 8.2.0-sg.1

# Future tags (maintainer)
git tag -a 8.2.0-sg.2 -m "OpenEMR-SG follow-up release"
git push origin 8.2.0-sg.2
```

### Pre-production smoke (required for a live clinic)

Automated CI + isolated tests are **not** a substitute for a browser pass on your stack.

1. Follow **Enablement** above (SQL **001–004** then **010–013**, module enable, clinic + PDPA settings).
2. Walk **`docs/superpowers/plans/phase1-smoke-checklist.md`**.
3. Walk **`docs/superpowers/plans/phase2-pdpa-smoke-checklist.md`**.
4. Only then put real patient data on the instance.

## Spec and plan

| Doc | Path |
|-----|------|
| Phase 1 design | `docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md` |
| Phase 1 implementation plan | `docs/superpowers/plans/2026-08-01-openemr-sg-phase1.md` |
| Phase 1 smoke checklist | `docs/superpowers/plans/phase1-smoke-checklist.md` |
| Phase 2 design | `docs/superpowers/specs/2026-08-01-openemr-sg-phase2-pdpa-design.md` |
| Phase 2 implementation plan | `docs/superpowers/plans/2026-08-01-openemr-sg-phase2-pdpa.md` |
| Phase 2 smoke checklist | `docs/superpowers/plans/phase2-pdpa-smoke-checklist.md` |
