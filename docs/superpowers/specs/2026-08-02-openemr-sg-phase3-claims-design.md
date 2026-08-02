# OpenEMR-SG Phase 3 Design: Singapore GP Scheme Claims (CHAS / MediSave / related)

**Date:** 2026-08-02  
**Status:** Reviewed (design consensus; awaiting product approval)  
**Author:** (to be assigned)  
**Product:** [CyberoniOntoni/openemr-sg](https://github.com/CyberoniOntoni/openemr-sg)  
**Depends on:** Phase 1 cash clinic (`docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md`); Phase 2 PDPA tooling (`docs/superpowers/specs/2026-08-01-openemr-sg-phase2-pdpa-design.md`)  
**Target market:** Singapore solo / small private GP clinic  
**Base version:** OpenEMR **8.2.0** (`v8_2_0` / `rel-820`)

---

## Overview

Phase 1 delivered a working **cash clinic** path (NRIC/FIN, SGD/GST receipts, patient search). Phase 2 delivered **PDPA process tooling** (consent, DSAR desk, export, retention queue, breach workbook). Phase 3 extends the product beyond cash-only billing so a solo/small private GP can record and settle **scheme-related visits** — primarily **CHAS** subsidies with optional patient cash top-up, and a domain foundation for **MediSave** and related programmes later.

The proposed Phase 3.0 MVP is **not** a live MOH/CPF claims gateway. Public, unpaid, clinic-facing APIs for CHAS/MediSave submission are not available as free developer endpoints; production claim rails in Singapore are delivered through **Healthier SG–compatible Clinic Management Systems (CMS)** and vendor contracts (e.g. Tier-1 SmartCMS partners). Inventing fake MOH endpoints would be harmful. Instead, Phase 3.0 delivers an **end-to-end staff workflow**: capture eligibility and scheme type, compute subsidy vs patient payable amounts, issue the Phase 1 cash receipt for the patient portion, track claim status (including scheme reimbursement recon), and produce a **clinic claim register / recon export pack** (CSV/JSON) that staff use as a worklist for **manual re-entry** into the clinic’s existing external portal — not a portal-native upload file. A clean `ClaimGatewayInterface` stub reserves the extension point for a future paid gateway adapter (Phase 3.x).

---

## Background & Motivation

### Current state (shipped)

| Area | Location / artefact | Capability |
|------|---------------------|------------|
| Patient identity | `src/Singapore/Identity/NricFin.php`, `sql/sg/001_*` | NRIC/FIN checksum, search |
| Cash receipts | `src/Singapore/Billing/ReceiptService.php`, `Gst.php`, `ReceiptNumber.php`, `sg_receipt` | Sequential GST receipts (`{PREFIX}-{YEAR}-{SEQ:06d}`) |
| Fee seeds | `sql/sg/003_sg_lists_fee_items.sql` | `SGFEE` codes (`SG-CONSULT`, etc.), `ct_claim = 0` |
| Cash UI | `oe-module-singapore/public/cash_pay.php`, `receipt_print.php` | Encounter → amount → receipt (**URL-only** today; no top-level menu) |
| Clinic settings | `sg_clinic_settings` | UEN, GST, receipt prefix/seq |
| PDPA | `src/Singapore/Pdpa/*`, `sql/sg/010–013_*` | `Purpose::BILLING_ADMIN`; `ConsentService::isGranted`; `ConsentRepository::listEvents` |
| PDPA export storage | `ExportBuilder::ensureStorageDir` | Site `documents/sg_pdpa/` + `.htaccess` deny |
| Module menu | `Bootstrap.php` → Admin → Singapore clinic | Parent `acl_req = ['admin', 'super']`; some pages (e.g. `admin_settings.php`) also allow `acct/bill` write at page level — menu is stricter |
| Tests | `tests/Tests/Isolated/Singapore/` (namespace under Isolated; Phase 1 design historically said `tests/Tests/Singapore/`) | Pure domain unit tests |
| Autoload | `OpenEMR\` → `src/` | `OpenEMR\Singapore\Claims\` needs no composer change |

**Verified:** Phase 1–2 browser checklist + sandbox smoke pass as intended.

### Pain points without Phase 3

1. **Scheme visits are off-system.** Staff jot CHAS card tier / subsidy on paper or in free-text notes; OpenEMR only records full cash total or nothing useful for reconciliation.
2. **Dual money streams.** Patient pays (cash/PayNow/NETS) *after* subsidy; clinic is later reimbursed by MOH/CPF. Phase 1 only models patient cash — no scheme receivable.
3. **No claim lifecycle.** No draft → ready → submitted → paid/rejected status; hard to answer “which CHAS claims are outstanding this month?”
4. **PDPA/audit gap.** Scheme claims carry NRIC + health context; without structured records, audit and DSAR export miss material financial/health metadata.
5. **Competitive gap.** Commercial SG CMS products (Plato, Vanda, GPConnect, UNO, etc.) bundle CHAS/CDMP/Healthier SG claims; openemr-sg must offer a useful *manual* rail before any certified gateway work.

### Singapore scheme reality (informative, not legal advice)

| Scheme | What it does for a private GP | Typical clinic workflow |
|--------|------------------------------|-------------------------|
| **CHAS** | Subsidises acute/chronic care at participating GPs for SC cardholders (Green/Orange/Blue) and PG/MG. Patient pays **total − subsidy**. | Front desk verifies card/tier → applies subsidy at till → clinic claims subsidy from MOH via CMS/portal. Caps: e.g. acute visit limits (commonly 1 acute or 1 chronic claim per patient per clinic per day; annual acute visit caps). |
| **MediSave** | Patient’s CPF medical savings used for approved outpatient care (e.g. CDMP chronic, selected vaccinations/screenings, Flexi-MediSave for older patients). Requires **MCAF** authorisation. | Patient authorises deduction → clinic submits claim to CPF Board via accredited channel → clinic receives credit; patient may still have cash co-pay. |
| **CDMP / Healthier SG** | Chronic programme rules, enrollment, enhanced tiers (e.g. Healthier SG Chronic Tier), ASF reporting. Often requires **HSG-compatible CMS**. | Enrollment + chronic coding + claim/remuneration data flows through certified CMS. |
| **Private insurance / panels** | Insurer-specific claim forms and e-portals. | Staff-assisted pack; out of Phase 3.0. |

**Public API honesty:** There is **no** documented free public REST API that a solo clinic can call to submit CHAS or MediSave claims without CMS vendor / MOH accreditation. Designs that pretend otherwise fail in production. Phase 3 therefore prioritises **staff workflow + recon export + stubs**.

### OpenEMR native billing (US-centric) — extend or parallel?

OpenEMR 8.2.0 has:

- `billing` — fee-sheet line charges (`fee`, `code`, `encounter`, `billed`, `x12_partner_id`, …)
- `claims` — versioned US claim rows keyed by `(patient_id, encounter_id, version)` with `x12_partner_id`, `submitted_claim`
- `ar_session` / `ar_activity` — payments and allocations
- X12/SFTP claim partners — US EDI

These are built for **US insurance EDI**, not Singapore MOH/CPF schemes. Reusing them would force awkward mappings (CHAS card as “payer”, X12 partners for MOH) and risk breaking upstream billing upgrades.

**Decision:** Keep **SG scheme claims parallel** under `src/Singapore/Claims/` and `sql/sg/02x_*`, while **reusing**:

- Fee sheet / `billing` rows as **optional source of charge line items** (read, do not rewrite core claim pipeline)
- Phase 1 `ReceiptService` for **patient-payable cash portion**
- Patient `sg_id_number` / NRIC for claim identity
- PDPA `billing_admin` via existing `ConsentService` / `ConsentRepository` (no new purpose code in 3.0)

**Known Phase 1 coexistence risk:** SG cash path issues `sg_receipt` without consistently marking OpenEMR fee-sheet lines `billed` or writing full AR allocations. Phase 3 does **not** fix core billing completeness; claim + receipt reconciliation is an **SG-layer** concern (see dual-billing controls below).

---

## Goals & Non-Goals

### Goals (Phase 3 overall)

1. Model **scheme claim episodes** linked to patient + encounter, with scheme type, eligibility snapshot, line items, subsidy and patient amounts, scheme recon amounts, and a clear status machine.
2. Support **split settlement**: scheme subsidy portion + Phase 1 cash receipt for patient top-up (full top-up in one settlement in 3.0).
3. Deliver a **clinic claim register / recon export pack** for staff worklist and manual portal re-entry (not a portal-native upload format).
4. Provide **extension points** for future gateway adapters without rewriting the domain.
5. Align with Phase 1–2 architecture: pin 8.2.0; code under `src/Singapore/` + `sql/sg/` + `oe-module-singapore`; isolated PHPUnit under `tests/Tests/Isolated/Singapore/`.
6. Respect PDPA: `billing_admin` consent check on finalize; audit-friendly tables; optional DSAR export section in polish PR (non-blocking for tag).

### Phase 3.0 MVP goals (thin slice — recommended)

| # | Criterion |
|---|-----------|
| 1 | Create/edit a **CHAS claim episode** for an encounter (acute or chronic simple/complex classification) |
| 2 | Capture **eligibility snapshot** (card tier, PG/MG flags, staff-asserted remaining visit/cap notes — no live eligibility API) |
| 3 | Capture **charge total** (manual amount and/or sum of selected fee-sheet lines) and **subsidy amount** (staff-entered or table-assisted estimate) |
| 4 | Compute **patient payable** = `max(0, total_charge − scheme_amount − write_off)`; issue **Phase 1 cash receipt** for full patient portion when > 0 |
| 5 | Status machine: `draft` → `ready` → `exported` → `submitted` → (`paid` \| `partially_paid` \| `rejected`) with optional `void`; scheme recon fields drive paid/partial |
| 6 | **Claim register export** (CSV + JSON manifest + `sg_claim_pack` row) for a date range or selected claims — for **manual portal re-entry / recon**, not MOH upload |
| 7 | Front-desk discoverable UI: Claims desk under **Fees-adjacent menu** (`acct/bill`) + encounter/patient deep links; claim settings under Admin → Singapore clinic |
| 8 | Isolated unit tests: money split, status transitions, CHAS estimate caps (config-driven full acute+chronic matrix), claim number sequence |
| 9 | Docs + smoke checklist; disclaimer that software assists process and does **not** replace CHAS/MOH/CPF accreditation or certified CMS |

### Non-goals (Phase 3.0)

| Non-goal | Rationale |
|----------|-----------|
| Live MOH / CPF / Synapxe claim submission API | No free public API; requires vendor CMS accreditation |
| Portal-native CHAS/MOH upload file format | Pack is recon/worklist; staff re-key into accredited portal |
| Healthier SG Tier-1 CMS certification | Large programme; Phase 4+ / separate product track |
| Full MediSave claim submission (MCAF e-flow, CPF credit recon) | Enum reserved in DB; **no MediSave create UI in 3.0**; full rail in **3.1** |
| CDMP cycle tracking / chronic disease programme automation | **3.2** |
| Private insurance / panel e-claims | Out of scope |
| NEHR / HIA contribution | Still Phase 4 roadmap |
| Multi-site enterprise billing | Carried non-goal |
| Multi-rate GST / GST-exempt mixed lines | Still out (same as Phase 1) |
| Hard-fork rewrite of OpenEMR `billing` / X12 claims | Parallel SG model |
| Automatic hard-delete of claim/clinical data | Align with Phase 2 |
| Multi-receipt partial patient collection | 3.0 = one full settlement only |
| Claim version chain (US-style `version`) | Void + new claim, or admin reopen with rules |
| Guaranteed correct subsidy under all MOH rule changes | Config tables + staff confirmation; human is accountable |
| New PDPA purpose `scheme_claims` | Defer; use existing `billing_admin` only in 3.0 |

### Success criteria (definition of done for 3.0)

| # | Criterion |
|---|-----------|
| 1 | Continues OpenEMR **8.2.0** base; code under `src/Singapore/Claims/` + `sql/sg/020+` + module pages |
| 2 | Solo GP can complete: encounter → CHAS claim draft → set subsidy → take cash top-up receipt → mark ready → export register pack |
| 3 | Outstanding claims list filterable by status/date/scheme; “patient unpaid” badge; stale recon highlight |
| 4 | Money invariant: `total_charge = scheme_amount + patient_amount + write_off` (within 0.01 SGD) |
| 5 | Scheme recon: record `scheme_received_amount` → `partially_paid` or `paid` per rules below |
| 6 | Dual-billing guards: no second patient receipt for same encounter via claim settle; desk warnings for cash+claim mismatch |
| 7 | Unit tests green for pure domain; smoke checklist documented and green |
| 8 | README-SG Phase 3 section + product disclaimer updated |
| 9 | Release tag target: `8.2.0-sg.3` after smoke (**PR 8 PDPA export polish is non-blocking** for tag) |

---

## Key Decisions

| # | Decision | Choice | Rationale |
|---|----------|--------|-----------|
| K1 | **Phase 3.0 slice** | **CHAS-first** claim capture + settlement + recon export pack | Highest daily volume for private GPs; clear till math; deliverable without gateway contracts |
| K2 | **Integration model** | Staff-assisted workflow + claim **register/recon** export + `ClaimGatewayInterface` stub | Honest about public APIs; works offline; pack is not portal-native upload |
| K3 | **Relation to OpenEMR claims** | **Parallel** SG tables/services; do not overload US X12 `claims` | Avoid US EDI semantics; thinner upgrade surface on 8.2.0 |
| K4 | **Charge source** | Prefer fee-sheet `billing` lines as optional inputs; allow manual total | Fits existing fee path (`SGFEE`); clinics may still enter simple totals |
| K5 | **Patient money** | Reuse `ReceiptService` for patient portion only; **one full settlement** of `patient_amount` | Phase 1 path stays authoritative for GST receipts |
| K6 | **Subsidy math** | **Staff-confirmed** amounts; optional **config-driven estimate** helpers (acute + chronic matrix) | MOH tables change; wrong auto-claims are a fraud/compliance risk |
| K7 | **Eligibility** | Staff-asserted snapshot on claim (tier, card type, notes); no live card API | No free eligibility API; MyCHAS is patient-facing |
| K8 | **MediSave in 3.0** | `scheme_type` enum includes `medisave`; **no create UI**; nullable stub columns reserved for 3.1 | Avoid half-built UX; prevent schema rewrite |
| K9 | **PDPA** | On finalize: `ConsentRepository::listEvents` + `ConsentService::isGranted(..., BILLING_ADMIN)`; default **warn** if missing | Aligns with Phase 2 APIs; no new purpose code |
| K10 | **Claim numbering** | `sg_claim` unique `claim_no` via clinic setting sequence (like receipts) | Audit and recon need stable human-readable IDs |
| K11 | **Void vs delete** | Soft `void` status only; no hard delete of claim rows | Audit / dual-billing investigation |
| K12 | **SQL numbering** | Start at **`020_`** after PDPA `013_` | Leaves 014–019 free for Phase 2 hotfixes |
| K13 | **Export vs patient settle** | **Allow export without patient settle**; desk shows **“patient unpaid”** badge | Subsidy claim to MOH is independent of till cash; till still tracked |
| K14 | **GST money basis** | All claim money fields are **till-basis gross SGD** (default: **GST-inclusive**, matching typical private GP till); `ReceiptService` splits GST on `patient_amount` only | Matches Phase 1 cash_pay; no GST on scheme receivable in-product |
| K15 | **Front-desk menu** | **SG Claims under Fees (`feeimg`)** with `acct/bill` ACL; fallback top-level if `feeimg` missing; Claim settings under Admin → Singapore clinic (`admin/super`) | Non-admin billers can reach desk; matches stock OpenEMR menu id |
| K16 | **Scheme recon** | Columns `scheme_received_amount`, `scheme_recon_notes`, `scheme_settled_at`; `partially_paid` when `0 < received < scheme_amount`; `paid` when `received ≥ scheme_amount` (0.01) | Completes AR lifecycle for subsidy |
| K17 | **One active claim** | DB unique on `(pid, encounter, active_scheme_key)` via generated column + service `SELECT FOR UPDATE` | Fraud-sensitive path needs more than soft service-only checks |
| K18 | **Corrections** | **No version chain**; void + new claim preferred; admin reopen to draft **blocks money edits if `patient_receipt_id` set** until admin **`clearPatientSettlement`** (unlink only; never deletes `sg_receipt`) | Avoid ambiguous receipt+version states; audited clear path |
| K19 | **Pack purpose** | Clinic claim **register / recon worklist** for manual portal re-entry | Avoid false “portal upload ready” expectation |

---

## Proposed Design

### Architecture

```text
openemr-sg (OpenEMR 8.2.0 + SG pack)
├── src/Singapore/
│   ├── Billing/                 # Phase 1 (unchanged contract; used by claims settlement)
│   ├── Pdpa/                    # Phase 2 (ConsentService / ConsentRepository on finalize)
│   └── Claims/                  # Phase 3 NEW
│       ├── SchemeType.php
│       ├── ClaimStatus.php
│       ├── ClaimNumber.php
│       ├── MoneySplit.php           # total = scheme + patient + write_off
│       ├── Chas/
│       │   ├── CardTier.php
│       │   ├── VisitClass.php       # acute | chronic_simple | chronic_complex
│       │   └── SubsidyEstimator.php # config-driven caps (estimate only)
│       ├── ClaimService.php         # create/update/transition/void/recon
│       ├── ClaimRepository.php
│       ├── SettlementService.php    # link cash receipt for patient portion
│       ├── DualBillingGuard.php     # encounter receipt/claim conflict checks
│       ├── Pack/
│       │   ├── ClaimPackBuilder.php
│       │   └── ClaimPackManifest.php
│       └── Gateway/
│           ├── ClaimGatewayInterface.php
│           └── NullClaimGateway.php     # always "not configured"
├── sql/sg/
│   ├── 020_sg_claims_core.sql
│   ├── 021_sg_claims_lines_eligibility.sql
│   └── 022_sg_claims_settings_lists.sql
├── interface/modules/custom_modules/oe-module-singapore/
│   ├── public/claim_edit.php
│   ├── public/claim_desk.php
│   ├── public/claim_export.php
│   ├── public/claim_settings.php
│   └── src/Bootstrap.php            # Fees-adjacent SG Claims + admin settings
└── tests/Tests/Isolated/Singapore/Claims/
```

**Principles (carry Phase 1–2):**

- Domain logic pure where possible (money, status, estimates) → isolated tests under `tests/Tests/Isolated/Singapore/Claims/`.
- Module public PHP pages are thin HTTP adapters (CSRF, ACL, call service).
- No invented external URLs; gateway is interface-only until a real adapter lands.
- Prefer additive SQL; idempotent seeds where practical.

### High-level component diagram

```mermaid
flowchart TB
  subgraph UI["oe-module-singapore public"]
    CE[claim_edit.php]
    CD[claim_desk.php]
    CX[claim_export.php]
    CP[cash_pay.php / receipt_print.php]
  end

  subgraph Domain["src/Singapore/Claims"]
    CS[ClaimService]
    SS[SettlementService]
    DBG[DualBillingGuard]
    SE[SubsidyEstimator]
    PB[ClaimPackBuilder]
    GW[ClaimGatewayInterface]
  end

  subgraph Phase1["src/Singapore/Billing"]
    RS[ReceiptService]
  end

  subgraph Phase2["src/Singapore/Pdpa"]
    CR[ConsentRepository]
    CO[ConsentService]
  end

  subgraph Data["MySQL"]
    SC[(sg_claim)]
    SL[(sg_claim_line)]
    SEY[(sg_claim_eligibility)]
    ST[(sg_claim_status_log)]
    SP[(sg_claim_pack)]
    RCP[(sg_receipt)]
    SET[(sg_clinic_settings)]
    BIL[(billing / fee sheet)]
  end

  CE --> CS
  CD --> CS
  CX --> PB
  CS --> SE
  CS --> CR
  CS --> CO
  SS --> DBG
  SS --> RS
  CS --> SC
  CS --> SL
  CS --> SEY
  CS --> ST
  SS --> RCP
  PB --> SP
  CS --> SET
  CE -.-> BIL
  PB --> SC
  CS -.-> GW
```

### Visit money flow (CHAS + cash top-up)

```mermaid
sequenceDiagram
  actor Staff
  participant Fee as Fee sheet (billing)
  participant Claim as ClaimService
  participant Sett as SettlementService
  participant Rec as ReceiptService
  participant Pack as ClaimPackBuilder

  Staff->>Fee: Add SGFEE lines (optional)
  Staff->>Claim: Create CHAS draft (pid, encounter, tier, class)
  Claim->>Claim: Snapshot eligibility + estimate subsidy (optional)
  Staff->>Claim: Confirm total_charge, scheme_amount, patient_amount
  Claim->>Claim: Validate money invariant; status=ready
  Note over Claim,Pack: Export allowed without patient settle (badge: patient unpaid)
  alt patient_amount > 0 and staff collects now
    Staff->>Sett: Collect full patient portion
    Sett->>Sett: DualBillingGuard checks
    Sett->>Rec: issue(line_total=patient_amount)
    Rec-->>Sett: sg_receipt id + receipt_no
    Sett->>Claim: Link patient_receipt_id; patient_settled_at
  else patient_amount = 0
    Sett->>Claim: Mark patient_settled (full subsidy)
  else defer till
    Note over Staff: Desk shows patient unpaid; may export scheme claim anyway
  end
  Staff->>Pack: Export ready claims (settle optional)
  Pack-->>Staff: Register CSV+JSON pack for manual portal re-entry
  Staff->>Claim: status=submitted (after external portal)
  Staff->>Claim: record scheme_received_amount → paid|partially_paid|rejected
```

### Domain model

#### Scheme types

```php
// SchemeType.php (conceptual)
final class SchemeType
{
    public const CHAS = 'chas';
    public const MEDISAVE = 'medisave';      // reserved; no create UI in 3.0
    public const CDMP = 'cdmp';             // reserved 3.2
    public const HEALTHIER_SG = 'healthier_sg'; // reserved
    public const OTHER = 'other';            // reserved; no create UI in 3.0

    /** Phase 3.0 first-class UI create */
    public static function phase30Creatable(): array
    {
        return [self::CHAS];
    }

    /** Allowed in DB CHECK / list (including future rows) */
    public static function all(): array
    {
        return [self::CHAS, self::MEDISAVE, self::CDMP, self::HEALTHIER_SG, self::OTHER];
    }
}
```

#### Status machine

```text
                ┌──────────┐
     create →   │  draft   │
                └────┬─────┘
                     │ finalize (invariant OK; consent warn/block)
                     ▼
                ┌──────────┐
                │  ready   │◄────────── admin reopen (rules below)
                └────┬─────┘
                     │ export pack includes claim (patient settle NOT required)
                     ▼
                ┌──────────┐
                │ exported │
                └────┬─────┘
                     │ staff confirms external submit
                     ▼
                ┌──────────┐
                │submitted │
                └────┬─────┘
           ┌─────────┼─────────┐
           ▼         ▼         ▼
        ┌────┐  ┌──────────┐ ┌────────┐
        │paid│  │partially_│ │rejected│
        └────┘  │  paid    │ └────────┘
                └──────────┘

  Any non-terminal → void (with reason)
  paid / rejected / void are terminal for normal edits
  Corrections: void + new claim, or admin reopen (no version chain)
```

```php
// ClaimStatus.php transitions (enforced in ClaimService)
// draft → ready | void
// ready → exported | draft (unfinalize) | void
// exported → submitted | ready (re-export fix) | void
// submitted → paid | partially_paid | rejected | void
// partially_paid → paid | void
// paid | rejected | void → none for normal users
// admin reopen: paid|rejected|partially_paid|submitted|exported → draft (logged)
//   — if patient_receipt_id set: money fields read-only until clearPatientSettlement
```

**Admin reopen + settlement clear (K18 — explicit 3.0 procedure):**

1. `adminReopen(claimId, userId, reason)` → status to `draft` (logged). Does **not** clear `patient_receipt_id`.
2. If `patient_receipt_id` is set after reopen: **money fields remain read-only** in UI and `updateDraft` rejects changes to totals/amounts.
3. Admin may call **`clearPatientSettlement(claimId, userId, reason)`** (admin/super only):
   - Requires non-empty `reason`.
   - Sets `patient_receipt_id = NULL`, `patient_settled_at = NULL`.
   - Appends status log (or dedicated audit note) with **prior receipt_id** and reason (e.g. `cleared settlement; prior_receipt_id=42`).
   - Does **not** delete or void the `sg_receipt` row (receipt remains for clinic audit; staff may void receipt only via existing cash/receipt ops if ever added — out of 3.0 claim scope).
4. After clear, money fields become editable again on the reopened draft.
5. Prefer **void + new claim** for most corrections; clear settlement is for rare admin recovery (wrong link, dual-bill cleanup).

**Scheme recon transitions (from `submitted` or `partially_paid`):**

| Action | Condition | Result status |
|--------|-----------|---------------|
| Record received amount | `scheme_received_amount` set, `0.01` tolerance | |
| | `received <= 0` with reject flag / notes | `rejected` |
| | `0 < received < scheme_amount − 0.01` | `partially_paid` |
| | `received >= scheme_amount − 0.01` | `paid` |

Who may transition: same as bill write (`acct/bill` write) or admin super. Amounts editable while status is `submitted` or `partially_paid`; freeze after `paid`/`rejected` unless admin reopen.

#### Core entities

| Entity | Responsibility |
|--------|----------------|
| **Claim episode** (`sg_claim`) | One scheme claim for one encounter; money totals; scheme recon; status; links to receipt and pack |
| **Eligibility snapshot** (`sg_claim_eligibility`) | Card tier, PG/MG, staff notes; frozen at finalize |
| **Line items** (`sg_claim_line`) | Optional breakdown; may reference `billing.id` |
| **Status log** (`sg_claim_status_log`) | Append-only transitions |
| **Claim pack** (`sg_claim_pack`) | Export artefact metadata (path, sha256, manifest) |
| **Clinic claim settings** | Prefix/seq, CHAS rates, feature toggles |

**Cardinality:** **At most one non-void claim per `(pid, encounter, scheme_type)`** enforced in DB (see uniqueness below). Default config `claims_allow_multiple_per_encounter = 0` keeps this; setting is reserved for rare clinic policy overrides that would require dropping/altering the unique key (document as DBA-only — default ship with unique enforced).

#### Uniqueness (DB + service)

MySQL 8.0 (OpenEMR 8.2 baseline) supports stored generated columns:

```sql
-- Conceptual; exact DDL in 020_sg_claims_core.sql
-- active_scheme_key is scheme_type when status <> 'void', else NULL
-- UNIQUE(pid, encounter, active_scheme_key) allows many voids, one active row per scheme

ALTER TABLE sg_claim
  ADD COLUMN active_scheme_key VARCHAR(32)
    GENERATED ALWAYS AS (
      CASE WHEN `status` <> 'void' THEN `scheme_type` ELSE NULL END
    ) STORED,
  ADD UNIQUE KEY uq_sg_claim_active (pid, encounter, active_scheme_key);
```

**Additionally**, on create/finalize: `SELECT … FROM sg_claim WHERE pid=? AND encounter=? AND scheme_type=? AND status<>'void' FOR UPDATE` inside the create transaction to serialise concurrent double-submit.

Risk language: uniqueness = **generated unique key + transactional lock**, not “service only.”

### CHAS subsidy estimation (estimate only)

**Rates re-verified against MOH CHAS public medical subsidy table as of 2026-08-02** (MOH page last updated 1 September 2025; matrix corrected on re-review for MG/PG chronic_simple). SQL seed header and Claim settings UI must show this verification date and instruct clinics to re-check after MOH updates. `effective_from` on seed rows: `2025-01-01` (align with current published schedule; adjust at implementation if MOH revises). Setting `chas_rates_verified_as_of` remains `2026-08-02` after the seed correction (same source page).

#### Seed matrix for `sg_chas_subsidy_rate` (per visit / annual where published)

Original CHAS Chronic Tier + common illness. Columns: Green | Orange | Blue | Merdeka Generation | Pioneer Generation.

| card_tier | visit_class | max_per_visit (SGD) | max_per_year (SGD) |
|-----------|-------------|---------------------|--------------------|
| green | acute | NULL (N/A) | NULL |
| orange | acute | 10.00 | NULL (annual visit cap is visit-count, not $ — staff notes) |
| blue | acute | 18.50 | NULL |
| mg | acute | 23.50 | NULL |
| pg | acute | 28.50 | NULL |
| green | chronic_simple | 28.00 | 112.00 |
| orange | chronic_simple | 50.00 | 200.00 |
| blue | chronic_simple | 80.00 | 320.00 |
| **mg** | **chronic_simple** | **85.00** | **340.00** |
| **pg** | **chronic_simple** | **90.00** | **360.00** |
| green | chronic_complex | 40.00 | 160.00 |
| orange | chronic_complex | 80.00 | 320.00 |
| blue | chronic_complex | 125.00 | 500.00 |
| mg | chronic_complex | 130.00 | 520.00 |
| pg | chronic_complex | 135.00 | 540.00 |

**Correction note (re-review):** An earlier draft incorrectly set MG chronic_simple to Blue rates (80/320) and PG chronic_simple to 85/340. Correct Original CHAS Chronic Tier **simple** steps: Blue **80/320**, MG **85/340**, PG **90/360** (same +5/+20 pattern as complex Blue 125 → MG 130 → PG 135). `SubsidyEstimatorTest` must expect these values.

Notes:

- Acute common illness: Green **not applicable** → estimator returns suggested `0` with message “N/A for CHAS Green common illness.”
- Annual $ caps apply to chronic tiers (typically 4× per-visit cap for simple/complex as published); Phase 3.0 does **not** compute remaining balance (staff `staff_asserted_cap_ok` + notes).
- Acute also has cross-clinic annual **visit** caps (e.g. 24 common-illness visits) — staff attestation only.
- Before PR 1 merge: re-open MOH CHAS page and spot-check all 15 seed rows once more.

**`SubsidyEstimator` rules:**

1. Look up rate row by `(card_tier, visit_class, effective_date)`.
2. If `max_per_visit` is NULL → suggest `0` + reason.
3. Else return `min(charge_total, max_per_visit)` as **suggested** amount.
4. **Never auto-finalize**; UI: “Suggested subsidy — confirm with current MOH schedule / remaining cap.”
5. Override: if amount ≠ suggestion and `claims_strict_subsidy_override=1`, require `subsidy_override_reason`.

### GST semantics (3.0 — explicit)

| Field | Basis |
|-------|--------|
| `total_charge`, `scheme_amount`, `patient_amount`, `write_off`, `scheme_received_amount` | **Same till basis** the clinic uses for cash_pay. **Default product assumption: GST-inclusive gross SGD** (clinic `gst_mode=inclusive`). |
| Patient receipt | `ReceiptService::issue(line_total=patient_amount)` — Phase 1 already splits GST using clinic `gst_rate` + `gst_mode`. |
| Scheme receivable | **Not** GST-split in-product; not written to `sg_receipt`. |
| Exclusive-mode clinics | Must enter claim amounts **consistently with how they enter cash_pay totals** (Phase 1 training). Claim UI help text: “Enter amounts the same way you enter Cash receipt totals (inclusive or exclusive per clinic GST mode). Subsidy is applied to that till total; GST is calculated only on the patient receipt.” |

No multi-rate / exempt mixed lines (non-goal).

### Settlement with Phase 1 cash receipts

```text
Claim money fields (SGD, 2 d.p., till-basis gross):
  total_charge      // clinic till total for claimable visit scope
  scheme_amount     // expected subsidy / reimbursement
  patient_amount    // full amount to collect from patient
  write_off         // optional (default 0)

Invariant (MoneySplit::assertBalanced):
  round(total_charge, 2) == round(scheme_amount + patient_amount + write_off, 2)

Scheme recon fields:
  scheme_received_amount  // actual received from MOH/CPF channel
  scheme_recon_notes
  scheme_settled_at
```

**3.0 patient collection rule:** **Full `patient_amount` in one settlement only.** No partial receipts, no balance-due field, no multiple receipts per claim. Adjustments: edit claim while `draft`/`ready` and before settle, or void claim and recreate. (`ReceiptService` already requires positive `line_total` for a single issue.)

**SettlementService:**

1. Claim must be `ready`, `exported`, or `submitted` (not `void`/`paid`/`rejected`).
2. If `patient_amount == 0`: set `patient_settled_at`, `patient_receipt_id = NULL`.
3. If `patient_amount > 0`:
   - Run `DualBillingGuard` (below).
   - Call `ReceiptService::issue` with pid, encounter, `line_total = patient_amount`, payment_method.
   - Immediately update claim with `patient_receipt_id` and `patient_settled_at` (see transaction strategy).
4. **Refuse** if claim already has `patient_receipt_id`.

#### Transaction boundary (`SettlementService` + `ReceiptService`)

`ReceiptService::issue` opens its **own** `QueryUtils::inTransaction` (lock settings → insert `sg_receipt` → bump seq). Nested/shared TX is **not** assumed safe without verifying OpenEMR `QueryUtils` nesting.

**3.0 approach (documented, implement as such):**

1. Call `ReceiptService::issue(...)` → obtain `receipt_id` / `receipt_no`.
2. In a **second** short transaction: `UPDATE sg_claim SET patient_receipt_id=?, patient_settled_at=? WHERE id=? AND patient_receipt_id IS NULL`.
3. If step 2 fails: surface error **including `receipt_no`** so staff can manually link or void-process; log claim_id + receipt_id; desk shows claims with receipts issued but unlinked only via recovery note (optional admin “link receipt” action — nice-to-have; minimum is clear error with receipt_no).
4. Do **not** attempt to roll back the receipt sequence on claim update failure (would create gaps / complexity); treat orphan receipt as recoverable ops case.

Smoke: simulate claim update failure after issue → UI shows receipt number for manual recovery.

#### Dual-billing / cash conflict controls

| Control | Behaviour |
|---------|-----------|
| **G1** | `settlePatientPortion` / `cash_pay?claim_id=`: refuse if this claim already has `patient_receipt_id`. |
| **G2** | Refuse settle if **another** non-void claim on same encounter already has `patient_receipt_id` (one patient settlement stream per encounter in 3.0). |
| **G3** | On `cash_pay.php` **without** `claim_id`: if open non-void CHAS claim exists for encounter, show **warning** banner: “This encounter has a CHAS claim — prefer Collect payment on the claim so top-up matches subsidy.” Do not hard-block full cash_pay (clinic may still cash-only). |
| **G4** | Desk filter / report: encounters where `SUM(sg_receipt.total)` ≥ fee-sheet sum (or claim `total_charge`) **and** a non-void scheme claim exists with `scheme_amount > 0` → flag “possible full cash + scheme”. |
| **G5** | Staff SOP (README + claim_edit help): **For CHAS visits, create claim first; collect patient portion only via claim settle (or cash_pay?claim_id=). Do not also cash_pay the full fee-sheet total.** |

`sg_receipt` schema **unchanged** in 3.0 (no `claim_id` column). Link is `sg_claim.patient_receipt_id` → `sg_receipt.id` only.

### Integration model detail

```php
namespace OpenEMR\Singapore\Claims\Gateway;

interface ClaimGatewayInterface
{
    /** @return array{configured: bool, name: string, notes: string} */
    public function describe(): array;

    /**
     * Optional remote eligibility — Phase 3.0 Null always returns unsupported.
     * @return array{supported: bool, eligible: ?bool, raw: mixed, message: string}
     */
    public function checkEligibility(array $context): array;

    /**
     * Optional remote submit — Phase 3.0 Null always returns unsupported.
     * @return array{supported: bool, external_ref: ?string, message: string}
     */
    public function submitClaim(int $claimId): array;
}

final class NullClaimGateway implements ClaimGatewayInterface
{
    public function describe(): array
    {
        return [
            'configured' => false,
            'name' => 'none',
            'notes' => 'No claim gateway configured. Use claim register export and external portal re-entry.',
        ];
    }
    // checkEligibility / submitClaim → supported=false
}
```

#### Claim register / recon export format (3.0)

**Purpose:** Clinic internal **claim register and recon worklist** supporting **manual re-entry** into the clinic’s accredited CHAS/CMS portal. **Not** a certified MOH upload format; staff may still re-key fields the portal requires (participation IDs, chronic codes, etc.).

**Persistence:** table `sg_claim_pack` (below). Files under site:

```text
{OE_SITE_DIR}/documents/sg_claims/
  .htaccess          # Require all denied (mirror ExportBuilder PDPA pattern)
  pack_{id}_{hash}.zip
```

**Download:** authenticated only via `claim_export.php?download={pack_id}` (session + `acct/bill` write or admin). Never expose storage path as a public static URL.

**ZIP contents:**

- `manifest.json`: generated_at, clinic UEN (from settings), claim_count, sha256 of CSV, date_from/date_to, created_by
- `claims.csv` columns (minimum register):

```text
claim_no, scheme_type, status, pid, patient_name, sg_id_type, sg_id_number,
encounter, visit_date, card_tier, visit_class, total_charge, scheme_amount,
patient_amount, write_off, patient_settled, patient_receipt_no,
scheme_received_amount, diagnosis_notes, created_at, exported_at
```

- `lines.csv` (optional detail).

**Nice-to-have columns (3.0.1 if cheap):** provider name / NPI-or-MCR-from-users if available, facility name. Still not portal-complete.

On successful pack build: insert `sg_claim_pack`, set each included claim `pack_export_id`, transition `ready` → `exported` (idempotent re-export may stay `exported`).

### File-level plan

```text
src/Singapore/Claims/
  SchemeType.php
  ClaimStatus.php
  ClaimNumber.php
  MoneySplit.php
  Chas/CardTier.php
  Chas/VisitClass.php
  Chas/SubsidyEstimator.php
  ClaimService.php
  ClaimRepository.php
  SettlementService.php
  DualBillingGuard.php
  Pack/ClaimPackBuilder.php
  Pack/ClaimPackManifest.php
  Gateway/ClaimGatewayInterface.php
  Gateway/NullClaimGateway.php

sql/sg/
  020_sg_claims_core.sql
  021_sg_claims_lines_eligibility.sql
  022_sg_claims_settings_lists.sql

interface/modules/custom_modules/oe-module-singapore/
  public/claim_edit.php
  public/claim_desk.php
  public/claim_export.php
  public/claim_settings.php
  src/Bootstrap.php

tests/Tests/Isolated/Singapore/Claims/
  MoneySplitTest.php
  ClaimStatusTest.php
  ClaimNumberTest.php
  SubsidyEstimatorTest.php
  ClaimServiceTransitionsTest.php
  DualBillingGuardTest.php

docs/superpowers/specs/2026-08-02-openemr-sg-phase3-claims-design.md
docs/superpowers/plans/phase3-claims-smoke-checklist.md
README-SG.md
```

### UI / screens

| Screen | Path | ACL (page-level) | Purpose |
|--------|------|------------------|---------|
| Claim edit / create | `claim_edit.php?pid=&encounter=&id=` | `acct/bill` **write** (same family as `cash_pay.php`) | Create/edit CHAS claim, confirm money, settle patient |
| Claims desk | `claim_desk.php` | `acct/bill` **read or write** | Filter by status/date/scheme/pid; unpaid badge; recon stale; dual-bill flags |
| Claim export | `claim_export.php` | `acct/bill` **write** | Build pack; download by pack id |
| Claim settings | `claim_settings.php` | `admin/super` only | Prefix, seq display, CHAS rate table + verified-as-of date, toggles |
| Cash pay | existing `cash_pay.php` | unchanged (`acct/bill` or `acct/eob` write) | Optional `claim_id` prefill; warning if open claim without claim_id |

#### Menu placement

**Do not** put Claims desk/export only under Admin → Singapore clinic (parent is `admin/super` — billers who can use cash_pay would not see children).

**Bootstrap attach point (stock OpenEMR 8.2.0 menus):**

- Find the **Fees** top-level item by `menu_id === 'feeimg'` (defined in `interface/main/tabs/menu/menus/standard.json`; also present in `front_office.json`). Same loop pattern as Admin: Bootstrap already finds `admimg` / label `Admin` for Singapore clinic.
- Append an **SG Claims** submenu object as a **child of `feeimg`**, not as a sibling top-level unless fallback is required.
- **Fallback:** if no `feeimg` is found (custom menu JSON), append **SG Claims** as a top-level menu item after the Fees search fails (log once at debug).

| Menu item | Location | `menu_id` | `acl_req` |
|-----------|----------|-----------|-----------|
| **SG Claims** (parent) | child of **Fees** (`feeimg`) | `sgclaims0` | requirement 0; children carry ACL |
| Claims desk | child of SG Claims | `sgclaims_desk0` | `['acct', 'bill']` (read or write per OpenEMR menu capability) |
| Claim export | child of SG Claims | `sgclaims_export0` | `['acct', 'bill']` write-oriented |
| Claim settings | **Admin → Singapore clinic** (`admimg` → existing `sgclinic0` parent) | `sgclaims_settings0` | `['admin', 'super']` |

Example Bootstrap shape (conceptual):

```php
$sgClaims = new \stdClass();
$sgClaims->menu_id = 'sgclaims0';
$sgClaims->label = xlt('SG Claims');
$sgClaims->children = [/* desk, export */];
// ...
foreach ($menu as $item) {
    if (($item->menu_id ?? '') === 'feeimg') {
        $item->children[] = $sgClaims;
        $attached = true;
        break;
    }
}
if (!$attached) {
    $menu[] = $sgClaims; // fallback top-level
}
```

**Discoverability without Admin:**

- Patient summary card (like PDPA): **Claims** → `claim_desk.php?pid=`
- Encounter / cash path: **Create CHAS claim** → `claim_edit.php?pid=&encounter=`
- After fee sheet: documented URL + patient/encounter links (cash_pay itself remains URL-capable with optional claim_id)

Page-level ACL must **match** menu ACL so users never 403 after clicking a visible item.

**claim_edit UX (happy path):**

1. Header: patient name, NRIC (full in clinical form; Phase 1 consistent), encounter date.
2. Scheme fixed to CHAS in 3.0 UI (no MediSave create).
3. Card tier dropdown; visit class; optional diagnosis/notes.
4. Charges: import fee-sheet lines **or** single total. Help: GST till-basis note (see GST section).
5. Suggested subsidy (acute + chronic matrix) + editable scheme amount; patient amount auto-calced.
6. PDPA banner if `billing_admin` not currently granted (warn default).
7. Actions: Save draft | Finalize ready | Collect patient payment (full) | Void.
8. After submit: Recon panel for `scheme_received_amount`.

---

## API / Interface Changes

No public REST API for third parties in Phase 3.0. Internal PHP service contracts:

### ClaimService (critical methods)

```php
namespace OpenEMR\Singapore\Claims;

final class ClaimService
{
    public function __construct(
        private ClaimRepository $repo,
        private ConsentRepository $consentRepo, // OpenEMR\Singapore\Pdpa\Consent\ConsentRepository
        // ...
    ) {}

    /**
     * @param array{
     *   pid:int, encounter:int, scheme_type:string, // 3.0 UI only sends chas
     *   visit_date?:string, notes?:string,
     *   eligibility?:array{card_tier:string,is_pg?:bool,is_mg?:bool,notes?:string},
     *   lines?:list<array{code?:string,description:string,qty:float,unit_amount:float,billing_id?:int}>,
     *   total_charge?:float, scheme_amount?:float, patient_amount?:float, write_off?:float,
     *   visit_class?:string, created_by:int
     * } $input
     * @return array{id:int, claim_no:string, status:string}
     */
    public function createDraft(array $input): array;

    public function updateDraft(int $claimId, array $input, int $userId): void;

    /**
     * Validates money invariant + required eligibility; draft → ready.
     * Consent:
     *   $events = $this->consentRepo->listEvents($pid);
     *   $ok = ConsentService::isGranted($events, Purpose::BILLING_ADMIN);
     *   if (!$ok && setting claims_require_billing_admin_consent):
     *     if mode warn (default): proceed, return warning flag for UI
     *     if mode block: throw InvalidArgumentException
     * Default 3.0: warn only (setting value 1 = warn, 2 = block; or separate claims_consent_mode).
     *
     * @return array{warnings: list<string>}
     */
    public function finalize(int $claimId, int $userId): array;

    public function transition(int $claimId, string $toStatus, int $userId, string $notes = ''): void;

    /**
     * Record scheme reimbursement. Sets scheme_received_amount, notes, scheme_settled_at;
     * derives paid | partially_paid | rejected.
     */
    public function recordSchemeReceipt(
        int $claimId,
        float $receivedAmount,
        int $userId,
        string $notes = '',
        bool $markRejected = false
    ): void;

    public function void(int $claimId, int $userId, string $reason): void;

    /** Admin only: terminal/exported → draft; money edits blocked if patient_receipt_id set */
    public function adminReopen(int $claimId, int $userId, string $reason): void;

    /**
     * Admin only: unlink patient settlement for reopen recovery.
     * NULLs patient_receipt_id + patient_settled_at; logs prior receipt_id + reason.
     * Does NOT delete sg_receipt.
     */
    public function clearPatientSettlement(int $claimId, int $userId, string $reason): void;

    /** @return array<string, mixed>|null */
    public function get(int $claimId): ?array;
}
```

**Consent mode setting:** `claims_require_billing_admin_consent` = `0` off | `1` warn (default) | `2` block.

### ClaimRepository

| Method | Responsibility |
|--------|----------------|
| `insertDraft(array $row): int` | Insert claim + eligibility + lines; allocate claim_no via lock |
| `updateDraft(int $id, array $row): void` | Update draft fields only |
| `getById(int $id): ?array` | Claim + eligibility + lines |
| `findActiveByEncounterScheme(int $pid, int $encounter, string $scheme): ?array` | Non-void row; used with FOR UPDATE |
| `list(array $filters): array` | Desk/export: filters `status`, `scheme_type`, `date_from`, `date_to`, `pid`, `patient_unpaid` (patient_amount>0 AND patient_settled_at IS NULL), `recon_stale`, `dual_bill_flag` |
| `appendStatusLog(int $claimId, string $from, string $to, int $userId, string $notes): void` | |
| `lockAndNextClaimNo(): string` | FOR UPDATE on `claim_next_seq` (pattern from ReceiptService) |
| `setPatientSettlement(int $claimId, ?int $receiptId, ?string $at): void` | Pass `$receiptId=null`, `$at=null` to clear (used by `clearPatientSettlement`) |
| `setPackExport(array $claimIds, int $packId): void` | |
| `insertPack(array $meta): int` | `sg_claim_pack` |
| `getPack(int $id): ?array` | |

### SettlementService

```php
final class SettlementService
{
    /**
     * Issues Phase 1 receipt for full patient_amount when > 0.
     * Enforces DualBillingGuard; one settlement only.
     * @param array{payment_method:string, payment_id?:int} $pay
     * @return array{receipt_id:?int, receipt_no:?string, patient_settled:bool}
     */
    public function settlePatientPortion(int $claimId, int $userId, array $pay): array;
}
```

### MoneySplit

```php
final class MoneySplit
{
    /**
     * @return array{total:float, scheme:float, patient:float, write_off:float}
     * @throws InvalidArgumentException if unbalanced or negative
     */
    public static function normalize(float $total, float $scheme, float $patient, float $writeOff = 0.0): array;

    /** patient = max(0, total − scheme − write_off) */
    public static function patientFromTotalAndScheme(float $total, float $scheme, float $writeOff = 0.0): float;
}
```

### Bootstrap menu additions

1. **SG Claims** (`sgclaims0`) as child of **Fees** `feeimg` (fallback top-level); children desk (`sgclaims_desk0`) + export (`sgclaims_export0`) — `acct/bill` ACL.  
2. **Claim settings** (`sgclaims_settings0`) only under existing Admin → Singapore clinic (`admimg` / `sgclinic0`) — `admin/super`.  
3. Patient demographics render: Claims link card (like PDPA).  
4. Pages no-op or redirect if `claims_enabled=0`.

### Optional core hooks

| Hook | Need | Notes |
|------|------|-------|
| Fee sheet | None required | claim_edit reads `billing` by pid/encounter |
| cash_pay.php | Soft | `claim_id` prefill; open-claim warning without claim_id |
| Demographics render | Yes for discoverability | Patient claims link |
| PDPA export | Polish PR 8 (non-blocking tag) | Section `sg_claims`: claim_no, visit_date, scheme_type, status, total_charge, scheme_amount, patient_amount, patient_receipt_no — exclude long free-text diagnosis if preferred |

---

## Data Model Changes

### SQL patch order

```text
sql/sg/
  020_sg_claims_core.sql              -- sg_claim (+ generated unique), status_log, sg_claim_pack, settings keys
  021_sg_claims_lines_eligibility.sql -- sg_claim_line, sg_claim_eligibility
  022_sg_claims_settings_lists.sql    -- list_options + full CHAS rate seed matrix + verified-as-of comment
```

Apply after Phase 2 `013_pdpa_breach.sql`.

### `sg_claim`

| Column | Type | Notes |
|--------|------|--------|
| `id` | BIGINT PK AI | |
| `claim_no` | VARCHAR(32) UNIQUE | e.g. `CLM-2026-000123` |
| `pid` | BIGINT NOT NULL | |
| `encounter` | BIGINT NOT NULL DEFAULT 0 | |
| `scheme_type` | VARCHAR(32) NOT NULL | `chas` (3.0 UI); others reserved |
| `visit_class` | VARCHAR(32) NULL | `acute` \| `chronic_simple` \| `chronic_complex` |
| `visit_date` | DATE NOT NULL | |
| `status` | VARCHAR(32) NOT NULL | FSM |
| `total_charge` | DECIMAL(12,2) NOT NULL DEFAULT 0 | till-basis gross |
| `scheme_amount` | DECIMAL(12,2) NOT NULL DEFAULT 0 | expected subsidy |
| `patient_amount` | DECIMAL(12,2) NOT NULL DEFAULT 0 | full patient top-up |
| `write_off` | DECIMAL(12,2) NOT NULL DEFAULT 0 | |
| `suggested_scheme_amount` | DECIMAL(12,2) NULL | estimator output |
| `subsidy_override_reason` | TEXT NULL | |
| `patient_receipt_id` | BIGINT NULL | → `sg_receipt.id` |
| `patient_settled_at` | DATETIME NULL | |
| `scheme_received_amount` | DECIMAL(12,2) NULL | actual subsidy received |
| `scheme_recon_notes` | TEXT NULL | |
| `scheme_settled_at` | DATETIME NULL | when recon recorded to paid/partial/rejected |
| `diagnosis_notes` | VARCHAR(255) NULL | free text; not ICD required in 3.0 |
| `external_ref` | VARCHAR(64) NULL | portal claim ref when known |
| `pack_export_id` | BIGINT NULL | → `sg_claim_pack.id` |
| `medisave_mcaf_on_file` | TINYINT NULL | **reserved 3.1**; unused in 3.0 UI |
| `medisave_withdraw_amount` | DECIMAL(12,2) NULL | **reserved 3.1** |
| `active_scheme_key` | VARCHAR(32) GENERATED | see uniqueness |
| `created_by`, `created_at` | | |
| `updated_by`, `updated_at` | | |
| `void_reason` | TEXT NULL | |
| `supersedes_claim_id` | BIGINT NULL | optional link when void+recreate; no full version chain |

Indexes: `UNIQUE(pid, encounter, active_scheme_key)`, `(status, visit_date)`, `(scheme_type, status)`, `claim_no` unique, `(pack_export_id)`.

### `sg_claim_pack`

| Column | Notes |
|--------|--------|
| `id` | PK AI |
| `created_by`, `created_at` | |
| `date_from`, `date_to` | nullable if selection-based |
| `claim_count` | int |
| `storage_path` | relative e.g. `documents/sg_claims/pack_….zip` |
| `sha256` | file integrity |
| `manifest_json` | full manifest |

### `sg_claim_eligibility`

| Column | Notes |
|--------|--------|
| `claim_id` PK/FK | 1:1 |
| `card_tier` | `green` \| `orange` \| `blue` \| `mg` \| `pg` \| `none` \| `unknown` |
| `is_pg`, `is_mg` | TINYINT |
| `card_last4` | optional |
| `staff_asserted_cap_ok` | TINYINT |
| `staff_remaining_cap_notes` | TEXT |
| `snapshot_json` | optional |
| `captured_by`, `captured_at` | |

### `sg_claim_line`

| Column | Notes |
|--------|--------|
| `id`, `claim_id`, `line_no` | |
| `billing_id` | nullable → `billing.id` |
| `code`, `description` | |
| `qty`, `unit_amount`, `amount` | DECIMAL |
| `is_claimable` | default 1 |

### `sg_claim_status_log`

Append-only: `claim_id`, `from_status`, `to_status`, `changed_by`, `changed_at`, `notes`.

### `sg_chas_subsidy_rate`

Full seed matrix as in estimation section; columns: `card_tier`, `visit_class`, `max_per_visit`, `max_per_year`, `effective_from`, `effective_to`, `notes`.

SQL file header comment:

```text
-- CHAS medical subsidy seeds verified against MOH public table as of 2026-08-02
-- (MOH page last updated 1 September 2025). Clinics must re-verify after MOH changes.
```

### Settings keys (`sg_clinic_settings`)

| Key | Default | Purpose |
|-----|---------|---------|
| `claims_enabled` | `1` | Soft feature flag; pages/menus check before write |
| `claim_prefix` | `CLM` | Claim number prefix |
| `claim_next_seq` | `1` | Atomic sequence |
| `claims_allow_multiple_per_encounter` | `0` | Reserved; default unique key enforces one active |
| `claims_require_billing_admin_consent` | `1` | `0` off / `1` warn / `2` block |
| `claims_strict_subsidy_override` | `0` | Require reason if ≠ estimate |
| `claims_recon_stale_days` | `30` | Desk highlight for submitted without paid |
| `claims_gateway` | `null` | Future adapter name |
| `chas_rates_verified_as_of` | `2026-08-02` | Display in claim_settings UI |

### Migration strategy

1. Additive only; no changes to core `billing` / `claims` or `sg_receipt` schemas.
2. Seeds use `INSERT … WHERE NOT EXISTS` / `ON DUPLICATE KEY` style.
3. `claim_next_seq` advanced inside transaction with `FOR UPDATE` (copy ReceiptService pattern).
4. Rollback: `claims_enabled=0`; do not drop tables in production without backup.

### Coexistence with `sg_receipt`

```text
sg_claim.patient_receipt_id ──► sg_receipt.id
sg_receipt unchanged schema in 3.0
```

---

## Alternatives Considered

### Alternative A — Extend OpenEMR `claims` + X12 partners for CHAS

**Approach:** Map CHAS to a “payer”, use `claims.submitted_claim` blob and billing `billed` flags.

| Pros | Cons |
|------|------|
| Reuses stock billing UI somewhat | US EDI semantics mislead maintainers |
| Single “claim” vocabulary | Painful upstream merges; SG rules ≠ X12 |

**Rejected** for Phase 3.0: parallel SG domain is cleaner.

### Alternative B — Full MediSave-first MVP

**Rejected as 3.0 primary:** lower daily frequency; MCAF complexity. Enum + stub columns only; UI in 3.1.

### Alternative C — Require paid CMS gateway from day one

**Rejected:** blocks open-source solo GP value; pack + stub ship now.

### Alternative D — Spreadsheet-only process outside OpenEMR

**Rejected:** Phase 3 intent is in-product scheme support.

### Alternative E — Drop `partially_paid` (recon binary only)

**Considered for simplicity.** **Rejected in favour of recon columns** so clinics can record partial MOH payments without free-text-only status. Binary-only would under-serve recon desk.

---

## Security & Privacy Considerations

### Threat model (simplified)

| Threat | Severity | Mitigation |
|--------|----------|------------|
| Unauthorised access to claim list | High | ACL `acct/bill` / admin; session auth; no public URLs |
| Export pack leakage | High | Auth download only; `documents/sg_claims/` + `.htaccess` deny |
| Dual billing (second claim or full cash + claim) | High | Unique active claim; DualBillingGuard; desk flags; SOP |
| Incorrect subsidy (over-claim) | High | Advisory estimator; staff confirm; override reason; disclaimer |
| False eligibility tier | Medium | Snapshot + captured_by; no “system verified” without gateway |
| CSRF | Medium | `CsrfUtils` on all POSTs |
| PDPA purpose creep | Medium | `billing_admin` only in 3.0; policy text covers billing |
| Injection / XSS | Medium | QueryUtils; `text`/`attr`/`xlt` |

### AuthN / AuthZ

| Surface | ACL |
|---------|-----|
| claim_edit, settle, export build | `acct/bill` write (match cash_pay family) |
| claim_desk read | `acct/bill` read or write |
| claim_settings, rate edit | `admin/super` only |
| pack download | same as export build |

### PDPA alignment (concrete)

```text
On finalize(claimId):
  claim = repo.getById(claimId)
  events = consentRepo.listEvents(claim.pid)
  granted = ConsentService::isGranted(events, Purpose::BILLING_ADMIN)
  mode = settings[claims_require_billing_admin_consent]  # 0|1|2
  if !granted && mode==2: throw
  if !granted && mode==1: warnings[] = 'No current billing_admin consent'
  // proceed draft → ready
```

No new `scheme_claims` purpose in 3.0 SQL/PHP.

**DSAR export section `sg_claims` (PR 8, non-blocking):** claim_no, visit_date, scheme_type, status, amounts, patient_receipt_no; not full diagnosis free text by default.

### Product disclaimer (UI + README)

Software **supports clinic administrative processes** for scheme-related billing records and recon exports. It is **not** an MOH/CPF-accredited claims system, **not** a Healthier SG–certified CMS, **not** a portal-native upload generator, and **does not** guarantee subsidy correctness or claim acceptance. Clinics remain responsible for scheme accreditation, accurate eligibility, and external submissions.

---

## Observability

### Logging

| Event | Level | Fields (no full NRIC) |
|-------|-------|------------------------|
| Claim created / finalize / void / status | info | claim_id, claim_no, pid, scheme, from, to, user |
| Settlement + receipt | info | claim_id, receipt_id, patient_amount |
| Settlement claim-update failure | error | claim_id, receipt_id, receipt_no |
| Pack built | info | pack_id, count, user |
| Scheme recon recorded | info | claim_id, received, status |
| Invariant / dual-bill block | warning | claim_id / encounter |

### Desk metrics (no Prometheus required)

- Counts by status; **patient unpaid**; **recon stale** (`submitted`/`partially_paid` older than `claims_recon_stale_days`); dual-bill flags.

---

## Rollout Plan

### Branch / version

| Item | Value |
|------|--------|
| Base | OpenEMR **8.2.0** |
| Feature branch | `sg/phase-3-claims` |
| Release tag target | `8.2.0-sg.3` |
| Feature flag | `claims_enabled` default `1` after SQL; pages check before write |

### Staged enablement

1. Apply SQL `020`–`022` on staging.  
2. Deploy code; menus appear per ACL.  
3. Admin → Claim settings: verify CHAS rates vs current MOH table; note verified-as-of.  
4. Train: estimate ≠ guarantee; **CHAS path uses claim settle not full cash_pay**; pack is re-entry worklist.  
5. Pilot one week; run mini-smoke after claim_edit/desk land (after PR 5a).  
6. Tag after full smoke green (**PR 8 optional**).

### Rollback

1. `claims_enabled = 0` (hide menus; block new claims).  
2. Retain `sg_claim` / `sg_claim_pack` for audit.  
3. Cash path unaffected.

---

## Testing Strategy

### Isolated unit tests (`tests/Tests/Isolated/Singapore/Claims/`)

| Test class | Coverage |
|------------|----------|
| `MoneySplitTest` | Balanced/unbalanced; patientFromTotalAndScheme; no `other_scheme` |
| `ClaimStatusTest` | Transition matrix including recon → paid/partial/rejected; export without settle allowed |
| `ClaimNumberTest` | `{PREFIX}-{YEAR}-{SEQ:06d}` (align ReceiptNumber) |
| `SubsidyEstimatorTest` | Full matrix: acute Green→0; chronic simple/complex caps; effective dates |
| `DualBillingGuardTest` | Second settle blocked; conflict detection helpers |
| `ClaimServiceTransitionsTest` | Pure FSM helpers |

### Smoke checklist (mandatory for tag)

1. SQL 020–022; Claim settings; seq=1; rates verified-as-of visible.  
2. Non-admin user with `acct/bill` sees **SG Claims** desk (not only admin).  
3. Patient + consent → encounter → fee lines → CHAS draft (Blue acute) → finalize.  
4. Settle full patient portion → receipt increments; claim linked.  
5. Export pack **with or without** settle → download via claim_export; status exported; `sg_claim_pack` row.  
6. Mark submitted → record partial then full scheme_received → partially_paid → paid.  
7. Dual-bill: full cash_pay warning when open claim; second claim same encounter blocked.  
8. Void draft; paid claim not editable.  
9. MediSave **not** creatable in UI.  
10. `claims_enabled=0` blocks new claims.

### Non-tests

- No live MOH portal; no HSG certification suite.

---

## Open Questions

| # | Question | Resolution in this revision |
|---|----------|------------------------------|
| Q1 | Block finalize without consent? | **Default warn** (`claims_require_billing_admin_consent=1`); block=2 |
| Q2 | ICD on lines? | Free-text notes only in 3.0 |
| Q3 | Receipt print CHAS breakdown? | Defer polish |
| Q4 | CHAS seed amounts | Full matrix + verified 2026-08-02 |
| Q5 | One claim vs per line | One claim header + lines |
| Q6 | Patient portal | No |
| Q7 | AR session link | Optional; payment_id may be 0 |
| Q8 | Who marks paid? | acct/bill write |
| Q9 | Export requires settle? | **No** — K13 |
| Q10 | Partial patient pay? | **Not in 3.0** — full only |

---

## References

### In-repo

- `docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md`
- `docs/superpowers/specs/2026-08-01-openemr-sg-phase2-pdpa-design.md`
- `README-SG.md`
- `src/Singapore/Billing/ReceiptService.php`, `Gst.php`, `ReceiptNumber.php`
- `src/Singapore/Pdpa/Consent/Purpose.php`, `ConsentService.php`, `ConsentRepository.php`
- `src/Singapore/Pdpa/Export/ExportBuilder.php` (`documents/sg_pdpa/`)
- `interface/modules/custom_modules/oe-module-singapore/src/Bootstrap.php`
- `interface/modules/custom_modules/oe-module-singapore/public/cash_pay.php`, `admin_settings.php`
- `sql/sg/002_sg_billing_config_receipts.sql`, `003_sg_lists_fee_items.sql`, `013_pdpa_breach.sql`
- OpenEMR core: `sql/database.sql` (`billing`, `claims`, `ar_session`)
- Tests: `tests/Tests/Isolated/Singapore/` (not the older Phase 1 design path `tests/Tests/Singapore/`)

### External (informative)

- MOH CHAS: [moh.gov.sg — CHAS](https://www.moh.gov.sg/managing-expenses/schemes-and-subsidies/chas/) — rates checked **2026-08-02**
- CPF MediSave outpatient: [cpf.gov.sg](https://www.cpf.gov.sg/member/healthcare-financing/using-your-medisave-savings/using-medisave-for-outpatient-treatments)
- MOH MediSave / MCAF: [moh.gov.sg — MediSave](https://www.moh.gov.sg/managing-expenses/schemes-and-subsidies/medisave/)
- CHAS.sg: [chas.sg](https://www.chas.sg/)

---

## Implementation order (engineering)

1. SQL `020`–`022` (including pack table, recon columns, generated unique, full rate matrix with correct MG/PG chronic_simple, settings)  
2. Pure domain + tests (`MoneySplit`, status, number, estimator full matrix, DualBillingGuard) + **Gateway interface + NullClaimGateway** (no network)  
3. ClaimRepository + ClaimService (CRUD, finalize+consent, void, recon, `clearPatientSettlement`, adminReopen)  
4. SettlementService + transaction strategy + DualBillingGuard wiring  
5a. claim_edit + Bootstrap **SG Claims under Fees `feeimg`** (smokeable)  
5b. claim_desk filters/badges/bulk  
6. ClaimPackBuilder + claim_export + `sg_claim_pack`  
7. claim_settings UI + patient demographics Claims card (**gateway already in step 2**)  
8. cash_pay claim_id + PDPA export section (**optional for tag**)  
9. README + full smoke; tag `8.2.0-sg.3`  

After **5a**: run mini-smoke (create → finalize → settle) before 6–9.

---

## Risks summary

| Risk | Severity | Mitigation |
|------|----------|------------|
| MOH schedule change | High | Config rates + verified-as-of; staff confirm |
| Overclaim subsidy | High | Advisory estimator; human finalize |
| Dual cash + scheme | High | DualBillingGuard; desk flags; SOP |
| Concurrent double claim | High | Generated UNIQUE + FOR UPDATE |
| Treated as accredited CMS / portal file | High | Disclaimer; pack framed as register/recon |
| Receipt orphan on settle crash | Medium | Surface receipt_no; second TX update |
| GST exclusive mode misuse | Medium | Explicit till-basis help text |
| Scope creep HSG cert | Medium | Hard non-goals |
| Gateway never materialises | Low | Register export remains primary |

---

## PR Plan

Incremental; each PR independently reviewable. Tag `8.2.0-sg.3` does **not** require PR 8.

### PR 1 — Claims SQL foundation + settings seeds

- **Title:** `feat(sg-claims): add sql/sg 020–022 claim tables, pack, rates, settings`
- **Files:** `sql/sg/020_sg_claims_core.sql`, `021_*.sql`, `022_*.sql` (includes `sg_claim_pack`, recon columns, generated unique key, full CHAS matrix, `claims_enabled`, `claims_recon_stale_days`, MediSave stub cols)
- **Dependencies:** Phase 1–2 (`013`)
- **Description:** Schema only; header notes rates verified-as-of.

### PR 2 — Pure domain + gateway interface stubs

- **Title:** `feat(sg-claims): domain MoneySplit, ClaimStatus, ClaimNumber, SubsidyEstimator, DualBillingGuard, Gateway`
- **Files:** `src/Singapore/Claims/*` pure classes + `Gateway/*`; `tests/Tests/Isolated/Singapore/Claims/*`
- **Dependencies:** none for pure tests; PR 1 for later integration
- **Description:** TDD pure logic + NullClaimGateway (no network). Full chronic+acute estimator tests.

### PR 3 — ClaimRepository + ClaimService lifecycle + recon

- **Title:** `feat(sg-claims): ClaimRepository and ClaimService lifecycle and scheme recon`
- **Files:** `ClaimRepository.php`, `ClaimService.php` (incl. consent finalize, recordSchemeReceipt, adminReopen, **clearPatientSettlement**)
- **Dependencies:** PR 1, PR 2
- **Description:** Persist drafts; claim_no lock; unique+FOR UPDATE; status log; recon fields; admin clear settlement (unlink receipt, never delete `sg_receipt`).

### PR 4 — SettlementService + DualBillingGuard wiring

- **Title:** `feat(sg-claims): settle patient portion via ReceiptService with dual-billing guards`
- **Files:** `SettlementService.php`; tests; document two-step TX + receipt_no recovery
- **Dependencies:** PR 3; Phase 1 ReceiptService
- **Description:** Full patient amount only; refuse double settle.

### PR 5a — claim_edit + SG Claims menu under Fees (smokeable)

- **Title:** `feat(sg-claims): claim_edit page and SG Claims menu under Fees (feeimg)`
- **Files:** `public/claim_edit.php`; `Bootstrap.php` (attach `sgclaims0` under `feeimg`; fallback top-level; desk/export `menu_id`s)
- **Dependencies:** PR 3, PR 4
- **Description:** Happy path create/finalize/settle/void; CHAS only; GST help text; consent warn. **Mini-smoke after merge.**

### PR 5b — claim_desk filters, badges, dual-bill report

- **Title:** `feat(sg-claims): claim_desk filters, unpaid and recon badges`
- **Files:** `public/claim_desk.php`; repository list filters
- **Dependencies:** PR 5a
- **Description:** status/date/scheme/pid; patient unpaid; recon stale; dual-bill flag.

### PR 6 — Claim pack export

- **Title:** `feat(sg-claims): ClaimPackBuilder, sg_claim_pack, claim_export download`
- **Files:** `Pack/*`, `public/claim_export.php`; storage `documents/sg_claims/`
- **Dependencies:** PR 3, PR 5b (selection UX); date-range alone acceptable if 5b slips
- **Description:** Register/recon CSV; export without patient settle allowed; auth download.

### PR 7 — Claim settings UI + patient demographics card

- **Title:** `feat(sg-claims): claim_settings and patient Claims card`
- **Files:** `public/claim_settings.php`; Bootstrap patient render + `sgclaims_settings0` under Singapore clinic; rate verified-as-of display (MG/PG chronic_simple 85/340 and 90/360)
- **Dependencies:** PR 1, PR 5a
- **Description:** Admin-only settings; patient discoverability. **Gateway stub is not in this PR** (shipped in PR 2).

### PR 8 — cash_pay claim_id + PDPA export section (optional for tag)

- **Title:** `feat(sg-claims): cash_pay claim_id prefill and PDPA sg_claims export section`
- **Files:** `cash_pay.php`; `ExportBuilder.php` section `sg_claims`
- **Dependencies:** PR 4, PR 5a; Phase 2 export
- **Description:** Polish only; **non-blocking for `8.2.0-sg.3`**.

### PR 9 — Docs, smoke checklist, README-SG Phase 3

- **Title:** `docs(sg-claims): Phase 3 design, smoke checklist, README-SG`
- **Files:** specs copy, smoke checklist, README-SG
- **Dependencies:** PR 5a–7 functionally complete
- **Description:** Enablement SQL order; SOP for dual-pay; disclaimer; tag notes.

---

## Decisions log (summary table)

| Decision | Choice |
|----------|--------|
| Market phase | Scheme claims beyond cash |
| 3.0 MVP | CHAS + cash top-up + recon fields + register export |
| Pack | Clinic register/recon for manual portal re-entry |
| Integration | Offline/staff; no fake MOH APIs |
| Core billing | Parallel SG claims; fee sheet + ReceiptService |
| MediSave | Enum + stub columns; no UI create in 3.0 |
| Export vs settle | Export allowed without patient settle |
| GST | Till-basis gross; default inclusive; GST on patient receipt only |
| Menu | SG Claims under Fees `feeimg` for billers; settings admin |
| Uniqueness | Generated unique key + FOR UPDATE |
| Corrections | No version chain; void+new or guarded reopen |
| Patient underpay | Full settlement only in 3.0 |
| Base version | OpenEMR 8.2.0 |
| Tests path | `tests/Tests/Isolated/Singapore/Claims/` |

---

## Approval

- Architecture & 3.0 scope slice: **pending user review** (revised post design review)
- Data model + settlement + recon: **pending user review**
- PR plan: **pending user review**

**Next step after approval:** implementation plan and branch `sg/phase-3-claims`, starting with PR 1–2.
