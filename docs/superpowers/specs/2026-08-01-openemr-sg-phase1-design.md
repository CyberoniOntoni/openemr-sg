# OpenEMR-SG Phase 1 Design: Solo GP Cash Clinic

**Date:** 2026-08-01  
**Status:** Draft for review  
**Product:** [CyberoniOntoni/openemr-sg](https://github.com/CyberoniOntoni/openemr-sg)  
**Upstream:** [openemr/openemr](https://github.com/openemr/openemr)  
**Target market:** Singapore solo / small private GP clinic  

---

## 1. Goals

### 1.1 Phase 1 goal

Deliver a usable **front desk + simple cash clinic** on an OpenEMR fork adapted for Singapore, so a solo GP can:

1. Register a patient with validated **NRIC/FIN** (or passport/other).
2. **Find the patient later by NRIC/FIN or phone number** (or name/DOB).
3. Open a visit, add fee items, take payment (Cash / PayNow / NETS / Card / etc.).
4. Print a receipt with **SGD**, **GST** breakdown, clinic **UEN**, and sequential receipt number.

### 1.2 Non-goals (Phase 1)

Explicitly **out of scope**:

- CHAS, MediSave, CDMP, Healthier SG claim rails  
- NEHR / Health Information Act (HIA) contribution and Synapxe HIMS certification  
- Full PDPA suite (consent registry, retention automation, DSAR portal) — deferred  
- Multi-site / enterprise group practice complexity  
- Multi-rate GST / GST-exempt mixed lines  
- Hard-fork rewrites of core OpenEMR billing  

### 1.3 Success criteria (definition of done)

| # | Criterion |
|---|-----------|
| 1 | Product line based on **OpenEMR 8.2.0** (not floating `master` 8.3-dev) |
| 2 | Singapore-specific code lives primarily under `src/Singapore/` + `sql/sg/` |
| 3 | NRIC/FIN checksum validation on save; searchable by normalized ID |
| 4 | Patient finder supports **NRIC/FIN**, **phone**, name, DOB |
| 5 | Cash path: encounter → charges → payment → receipt with GST + UEN |
| 6 | Unit tests for NRIC, phone normalize, GST math, receipt sequence |
| 7 | Tagged release e.g. `8.2.0-sg.1` when the day-path works end-to-end |

---

## 2. Customization approach

### 2.1 Chosen approach: SG module pack + thin core hooks

Keep OpenEMR core mostly stock. Implement Singapore domain logic in a dedicated package and only patch core where hooks are unavoidable (patient form save, patient finder query, receipt print entry points).

**Rejected alternatives:**

| Approach | Why not for Phase 1 |
|----------|---------------------|
| Hard fork of core UI/SQL throughout `interface/` | Fast demo, painful every upstream merge |
| Config-only / LBF custom fields only | Cannot deliver solid NRIC validation, GST receipts, or robust search |

### 2.2 Version / upgrade strategy

| Item | Decision |
|------|----------|
| Base | Pin to **OpenEMR 8.2.0** (`v8_2_0` / `rel-820`) |
| Remotes | `origin` = this fork; `upstream` = `openemr/openemr` |
| Feature branch | `sg/phase-1-cash-clinic` |
| Release tag | `8.2.0-sg.1` (then `8.2.0-sg.2`, …) |
| Upstream patches | Merge 8.2.x security/bugfix releases; plan 8.3 only after Phase 1 stable |
| Merge policy | Prefer hooks/wrappers over deep core edits |

---

## 3. Architecture

```text
openemr-sg (fork of openemr 8.2.x)
├── upstream OpenEMR (mostly untouched)
├── src/Singapore/                 # SG domain logic
│   ├── Identity/                  # NRIC/FIN validate + normalize; phone normalize
│   ├── Search/                    # Patient search by NRIC | phone | name
│   ├── Billing/                   # SGD, GST calc, receipt numbers
│   └── Setup/                     # install defaults (locale, lists)
├── sql/sg/                        # SG schema + seed data (idempotent patches)
├── interface/modules/custom_modules/oe-module-singapore/  # admin UI, bootstrap
├── templates/…                    # receipt print only where needed
├── tests/Tests/Singapore/         # unit tests
├── docs/superpowers/specs/        # this design
└── README-SG.md                   # install, features, non-goals
```

### 3.1 Install defaults (Singapore clinic)

- Currency: **SGD**  
- Timezone: **Asia/Singapore**  
- Country default: **SG**  
- Payment methods: Cash, PayNow, NETS, Card, Cheque, Other  
- GST rate: configurable, default **9%**  
- GST mode default: inclusive **or** exclusive (clinic setting)  
- Fee schedule seeds: Consultation, Follow-up, Procedure, Dressing, Medical certificate, Misc  

---

## 4. Data model

Additive changes. Prefer SG tables + lists over rewriting core patient/billing schemas.

### 4.1 Patient identity

| Field | Storage | Notes |
|-------|---------|--------|
| `sg_id_type` | list / column | `NRIC` \| `FIN` \| `PASSPORT` \| `OTHER` |
| `sg_id_number` | string, **indexed** | Normalized (uppercase, no spaces/dashes) |
| `sg_id_validated` | bool | True if NRIC/FIN passed checksum |
| `sg_id_override_reason` | text, nullable | Required if staff force-saves invalid ID |

**Validation rules:**

- **NRIC/FIN:** format + checksum (public algorithm); reject on save unless override + reason.  
- **Passport/Other:** non-empty + reasonable length/charset only.  
- **Uniqueness:** configurable unique check among active patients for validated NRIC/FIN (default: warn on duplicate; optional hard block).  

**Display:**

- Lists/search UI: may mask (e.g. show last 4 + letter) in future; **Phase 1 default: full ID on paper receipt; full ID in clinical edit forms; search accepts full ID.**  

### 4.2 Address / contact

- Country default `SG`  
- Postal code: 6-digit pattern  
- Unit no. optional (`#12-34`) in address line 2 or dedicated field  
- Mobile: accept `8/9xxxxxxx` and `+65…`  

### 4.3 Clinic billing config

| Setting | Example |
|---------|---------|
| Currency | SGD |
| GST rate | 9.00 |
| GST mode default | inclusive \| exclusive |
| Clinic UEN | string |
| GST registration no. | string (blank ⇒ “not GST-registered” on print) |
| Receipt prefix | e.g. `RCP` |
| Invoice prefix | e.g. `INV` |
| Next sequence | integer, atomic increment |

### 4.4 Cash billing and receipts

Reuse OpenEMR codes/fees + billing/payment tables where practical.

Optional SG receipt table if core print metadata is insufficient:

```text
sg_receipt (
  id,
  pid,
  encounter,
  payment_id,
  receipt_no,      -- e.g. RCP-2026-000123
  issued_at,
  gst_rate,
  gst_amount,
  subtotal,
  total,
  payment_method,
  created_by
)
```

### 4.5 SQL patch layout

```text
sql/sg/
  001_sg_patient_identity.sql
  002_sg_billing_config_receipts.sql
  003_sg_lists_fee_items.sql
  004_sg_indexes_search.sql
```

Patches must be **idempotent** (safe to re-run or gated by version table).

---

## 5. Patient search (required)

Patient finder must support **any of** the following in one search box:

| Query type | Behaviour |
|------------|-----------|
| **NRIC / FIN** | Normalize (strip spaces/dashes, uppercase); match `sg_id_number` **exact** |
| **Phone** | Normalize (strip spaces, optional `+65` / leading `65`); match mobile/home on normalized digits |
| **Name / DOB** | Existing OpenEMR behaviour retained |

**UI**

- Placeholder: `Name, NRIC/FIN, or phone`  
- Empty state: `No patient with that NRIC or phone.` (when query looks like ID/phone)  

**Implementation**

- `src/Singapore/Search/PatientSearch.php`  
- Thin hook into patient finder query path  
- Indexes: `sg_id_number`; phone columns used for match (and/or normalized phone column if needed for performance)  

**Phase 1 scope note:** exact full NRIC/FIN match only (no last-4 partial search unless added later).

---

## 6. Screens / UX

### 6.1 Patient register / edit

- ID type + ID number near top (**required**)  
- Live validate NRIC/FIN; clear pass/fail message  
- Override checkbox + reason if invalid but must save  
- Search: name, DOB, **NRIC/FIN**, **phone**  

### 6.2 Visit cash flow (happy path)

1. Find or create patient (including by NRIC or phone)  
2. Check-in / open encounter (stock calendar acceptable)  
3. **Add charges** (fee items, qty, price; GST auto)  
4. **Take payment** (method + amount; full pay)  
5. **Print/download receipt**  

### 6.3 Receipt layout

- Clinic name, address, phone  
- UEN / GST registration (if set)  
- Patient name + ID  
- Line items, subtotal, GST, total (SGD)  
- Payment method, receipt no., datetime, “Paid”  

### 6.4 Admin → Singapore settings

- UEN, GST registration no., GST %, inclusive/exclusive default  
- Receipt/invoice prefixes  
- Toggle: enforce unique NRIC/FIN  

---

## 7. File-level plan

```text
src/Singapore/
  Identity/NricFin.php
  Identity/Phone.php
  Search/PatientSearch.php
  Billing/Gst.php
  Billing/ReceiptNumber.php
  Billing/Receipt.php
  Setup/Defaults.php

sql/sg/
  001_sg_patient_identity.sql
  002_sg_billing_config_receipts.sql
  003_sg_lists_fee_items.sql
  004_sg_indexes_search.sql

interface/modules/custom_modules/oe-module-singapore/
  (module bootstrap, admin settings page)

# thin hooks only:
# - patient finder → PatientSearch
# - demographics save → NRIC validation
# - receipt print template

tests/Tests/Singapore/
  NricFinTest.php
  PhoneTest.php
  PatientSearchTest.php
  GstTest.php
  ReceiptNumberTest.php

docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md
README-SG.md
```

---

## 8. Implementation order

1. Repo hygiene: `upstream` remote, branch from **8.2.0**, `README-SG.md`  
2. SG skeleton: `src/Singapore/`, `sql/sg/`, test namespace, autoload  
3. Install defaults: SGD, Asia/Singapore, lists, fee items, GST globals  
4. Identity: NRIC/FIN + demographics fields + save validation  
5. **Search: NRIC/FIN + phone (+ name/DOB)**  
6. Cash billing: fee → pay → `sg_receipt` + sequence  
7. Receipt print template  
8. Admin SG settings  
9. Unit + smoke tests  
10. Tag `8.2.0-sg.1`  

---

## 9. Testing bar

| Type | Coverage |
|------|----------|
| Unit | NRIC/FIN valid/invalid checksums; phone normalize; GST inclusive/exclusive; receipt sequence |
| Unit / integration | PatientSearch by NRIC, by phone, by name |
| Smoke | Create patient → find by NRIC → find by phone → charge → pay → receipt increments |

No CHAS/NEHR tests in Phase 1.

---

## 10. Risks and mitigations

| Risk | Mitigation |
|------|------------|
| OpenEMR billing UI is US-centric | Thin SG payment/receipt path; do not rebuild all of billing |
| Duplicate patient IDs | Configurable unique check + search by NRIC |
| GST edge cases | Single rate only; no mixed exempt lines in Phase 1 |
| Upstream drift | Module pack + pin 8.2.0 + thin hooks |
| Phone match false positives | Normalize to digits; prefer mobile field; document format |

---

## 11. Later phases (roadmap only — not Phase 1)

| Phase | Themes |
|-------|--------|
| 2 | PDPA pack (consent, retention notes, access/export helpers); stronger audit defaults |
| 3 | CHAS / MediSave / scheme fields and claim export prep |
| 4 | NEHR / HIA readiness (FHIR mapping, vendor engagement, security baseline) |

---

## 12. Decisions log

| Decision | Choice |
|----------|--------|
| Market | Solo / small private GP (A) |
| MVP | Front desk + simple cash clinic (B) |
| Architecture | SG module pack + thin core hooks |
| Base version | OpenEMR 8.2.0 |
| Search | Name/DOB **and** NRIC/FIN **and** phone |
| GST default rate | 9% configurable |
| NEHR / schemes | Out of Phase 1 |

---

## 13. Approval

- Architecture (section 3 in design discussion): **approved**  
- Data model + screens (section 2): **approved** with search-by-NRIC/phone added  
- Implementation order + files (section 3): **approved**  

**Next step after user review of this file:** write implementation plan via writing-plans skill, then implement on branch `sg/phase-1-cash-clinic`.
