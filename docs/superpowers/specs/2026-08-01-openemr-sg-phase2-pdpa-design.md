# OpenEMR-SG Phase 2 Design: PDPA Tooling for Solo GP

**Date:** 2026-08-01  
**Status:** Draft for review  
**Product:** [CyberoniOntoni/openemr-sg](https://github.com/CyberoniOntoni/openemr-sg)  
**Depends on:** Phase 1 cash clinic (`docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md`)  
**Target market:** Singapore solo / small private GP clinic  

---

## 1. Goals

### 1.1 Phase 2 goal

Deliver **in-product PDPA process tooling** so a solo GP clinic can:

1. **Capture consent** at registration/visit with purpose(s), active policy version, timestamp, and staff user — distinguishing **care-related** purposes from **marketing/optional** opt-ins.
2. **Log and process** access (DSAR-style) and **correction** requests with status workflow and due dates.
3. **Export** a scoped patient data package to fulfil access requests.
4. **Apply retention policy settings** (aligned with medical-record minimums) and run a **human review queue** for archive/destroy decisions (**no automatic clinical deletion**).
5. **Record suspected data breaches** with an assessment checklist and notifiability fields (PDPC/individual timelines as **guidance only**, not automated filing).

### 1.2 Non-goals

- Legal advice, DPO appointment, or a “PDPA certified / compliant” product claim  
- Auto-notification to PDPC or affected individuals  
- Patient portal self-service DSAR  
- NEHR / Health Information Act contribution  
- CHAS / MediSave / Healthier SG claims  
- Full chart dump of every form/blob  
- Automatic hard-delete of medical records  
- Multi-site enterprise DLP / SIEM  
- Encryption KMS productization (document hosting practices only)

### 1.3 Success criteria (definition of done)

| # | Criterion |
|---|-----------|
| 1 | Active privacy policy version configurable; consent events snapshot policy id/version |
| 2 | Staff can grant/withdraw purposes; marketing purposes never pre-checked |
| 3 | Access/correction cases with status + due date + overdue list |
| 4 | Scoped export pack for a patient; contents listed in UI |
| 5 | Retention queue with hold / keep / archive decisions; auto-delete hard-off |
| 6 | Breach incident + fixed checklist + notifiability fields (guidance dates only) |
| 7 | Isolated unit tests: consent current-state, retention rules, due dates, checklist definitions |
| 8 | Docs + smoke checklist + disclaimer (tool aids process ≠ legal compliance) |
| 9 | Continues Phase 1 constraints: OpenEMR **8.2.0** base; code under `src/Singapore/` + `sql/sg/` + module |

### 1.4 Disclaimer (product and UI)

Software **supports** clinic processes under PDPA and PDPC *Advisory Guidelines for the Healthcare Sector*. It does **not** replace legal advice, organisational policies, or mandatory notifications. UI and README must state this clearly.

---

## 2. Regulatory mapping (informative)

| PDPA theme (simplified) | Phase 2 software support |
|-------------------------|---------------------------|
| Consent / purpose / notification | Policy summary + purpose events with timestamps |
| Access (s.21-style) | Request desk + scoped export |
| Correction (s.22-style) | Request desk; clinical correction still done in chart |
| Retention limitation vs medical record duty | Config years + review queue; no auto-delete |
| Protection / accountability | ACL, audit-friendly event tables, export integrity hash |
| Breach notification | Incident workbook + checklist + guidance timelines |

Medical records retention continues to follow sector rules (commonly **≥ 6 years** from last treatment; longer for paediatric — clinic-configurable). PDPA “stop retaining when no longer needed” is balanced by **legal/business purpose** to keep records; the product never auto-destroys clinical data.

---

## 3. Customization approach

### 3.1 Chosen approach

**Extend `oe-module-singapore` + `src/Singapore/Pdpa/`** (same module-pack + thin hooks as Phase 1).

**Rejected:**

| Approach | Why not |
|----------|---------|
| Separate `oe-module-sg-pdpa` only | Dual enablement; duplicated settings/bootstrap |
| LBF/forms only | Weak request tracking, retention queue, breach workbook |

### 3.2 Version / branch

| Item | Decision |
|------|----------|
| Base | OpenEMR **8.2.0** (unchanged product line) |
| Feature branch | `sg/phase-2-pdpa` (from current master / Phase 1 tip) |
| Release tag target | `8.2.0-sg.2` after smoke |

---

## 4. Architecture

```text
src/Singapore/Pdpa/
  Policy/                 # active policy CRUD helpers
  Consent/                # purposes, events, current state
  Access/                 # access + correction requests
  Export/                 # package builder + manifest
  Retention/              # policy math + candidate queue
  Breach/                 # incidents + checklist definitions

sql/sg/
  010_pdpa_policy_consent.sql
  011_pdpa_access_requests.sql
  012_pdpa_export_retention.sql
  013_pdpa_breach.sql

interface/modules/custom_modules/oe-module-singapore/
  public/pdpa_*.php
  src/Bootstrap.php       # menu + optional demographics hooks
  src/Pdpa/               # optional thin HTTP adapters

tests/Tests/Isolated/Singapore/Pdpa/
```

**Principles**

- Consent is **append-only** events; current state = latest event per `(pid, purpose_code)`.  
- Clinical records are **never hard-deleted** by automation.  
- Marketing requires **explicit opt-in** (never pre-checked).  
- Care purposes may be pre-checked for treatment/billing; still recorded as events.  
- Breach “notify by” dates are **display guidance**, not workflow automation to regulators.

---

## 5. Data model

### 5.1 Policy — `sg_pdpa_policy`

| Column | Notes |
|--------|--------|
| `id` | PK |
| `version` | Unique string, e.g. `2026-08-v1` |
| `title` | Display title |
| `summary_text` | Front-desk notice body |
| `full_url` | Optional external notice URL |
| `document_id` | Optional OpenEMR document link |
| `effective_from` | Date |
| `is_active` | At most one active (enforce in service) |
| `created_by`, `created_at` | Accountability |

Consent events store `policy_id` + denormalised `policy_version` snapshot.

### 5.2 Purposes — list `sg_pdpa_purpose`

| option_id | Default care pre-check | Explicit opt-in required |
|-----------|------------------------|---------------------------|
| `care_treatment` | Yes | No (still logged) |
| `billing_admin` | Yes | No |
| `care_coordination` | Clinic setting | Configurable |
| `marketing_sms` | **No** | **Yes** |
| `marketing_email` | **No** | **Yes** |
| `research` | **No** | **Yes** (UI off/collapsed by default) |

### 5.3 Consent events — `sg_pdpa_consent_event` (append-only)

| Column | Notes |
|--------|--------|
| `id` | PK |
| `pid` | Patient |
| `purpose_code` | From list |
| `action` | `grant` \| `withdraw` \| `refuse` |
| `policy_id`, `policy_version` | Snapshot |
| `channel` | `in_person` \| `phone` \| `form` \| `other` |
| `captured_by`, `captured_at` | Staff + datetime (store UTC or local consistently; display SGT) |
| `notes` | Optional |
| `source` | `registration` \| `visit` \| `admin` |

**Current state:** latest row per `(pid, purpose_code)` by `captured_at`, `id`.

### 5.4 Requests — `sg_pdpa_request`

| Column | Notes |
|--------|--------|
| `id` | PK |
| `pid` | Nullable until matched |
| `type` | `access` \| `correction` |
| `status` | `received` → `in_progress` → `fulfilled` \| `refused` \| `withdrawn` |
| `received_at`, `due_at` | Default due = received + **30 calendar days** (configurable) |
| `requester_name`, `requester_contact`, `relationship` | Self / parent / guardian / other |
| `identity_verified`, `verified_by`, `verified_at` | Gate before export fulfil |
| `scope_notes` | What was asked |
| `correction_detail` | Correction type |
| `outcome_notes`, `refusal_reason` | |
| `export_id` | FK nullable to last export |
| `assigned_to`, `closed_at`, `created_by` | |

Optional: `sg_pdpa_request_status_log` for status transitions (who/when/from/to).

### 5.5 Export — `sg_pdpa_export`

| Column | Notes |
|--------|--------|
| `id`, `pid`, `request_id` | request_id nullable if ad-hoc |
| `created_by`, `created_at` | |
| `manifest_json` | Sections included |
| `storage_path` | Under authenticated storage (not public web root if possible) |
| `sha256` | File integrity |

**Minimum package sections**

1. Demographics (including SG ID type/number as stored)  
2. Consent event history  
3. Encounters list (date, provider, reason if available)  
4. `sg_receipt` summary if Phase 1 present  
5. Structured allergies / meds / problems if readily available from OpenEMR  

UI must list **what is included / not included** (e.g. free-text form blobs may be omitted in Phase 2).

### 5.6 Retention

**Settings** (keys in `sg_clinic_settings` or dedicated table):

| Key | Default |
|-----|---------|
| `pdpa_request_due_days` | `30` |
| `retention_adult_years` | `6` |
| `retention_paediatric_until_age` | `21` |
| `retention_anchor` | `last_encounter` (fallback patient create date) |
| `auto_delete` | **always false** (hard-coded off in code paths) |

**Hold flag:** `sg_pdpa_retention_hold` on patient (bool + reason + set_by/at) or table `sg_pdpa_retention_decision`.

**Decisions table `sg_pdpa_retention_decision`:**

| Column | Notes |
|--------|--------|
| `pid`, `decided_at`, `decided_by` | |
| `action` | `hold` \| `keep` \| `ready_to_archive` |
| `notes` | Offline destroy process is human/ops |

**Candidate queue:** query-only; patients past retention anchor rule and not on hold.

### 5.7 Breach — `sg_pdpa_breach`

| Column | Notes |
|--------|--------|
| `id`, `title` | |
| `discovered_at`, `occurred_at` | occurred may be approximate |
| `status` | `open` → `assessing` → `contained` → `closed` |
| `description`, `systems_affected` | |
| `data_categories` | JSON/multi: health, nric, contact, financial, other |
| `approx_individuals` | Integer estimate |
| `cause` | `accidental` \| `malicious` \| `unknown` |
| `checklist_json` | Yes/no/na + notes per item |
| `notifiable_pdpc` | `yes` \| `no` \| `unknown` |
| `notifiable_individuals` | `yes` \| `no` \| `unknown` |
| `notify_pdpc_by`, `notify_individuals_by` | Optional guidance timestamps |
| `actions_taken`, `lessons` | |
| `created_by`, `updated_at` | |

**Fixed checklist items (Phase 2):**

1. Contain / stop ongoing leak  
2. Preserve logs and evidence  
3. Identify personal data categories  
4. Estimate number of individuals  
5. Assess risk of significant harm  
6. Decide whether PDPC notification required  
7. Decide whether individual notification required  
8. Record decision date/time  
9. Assign incident lead  
10. Plan remediation / lessons  

---

## 6. Workflows

### 6.1 Consent capture

1. Front desk opens registration or patient PDPA panel.  
2. System shows **active policy** summary (+ link if any).  
3. Care purposes pre-checked per config; marketing unchecked.  
4. On save: write `grant`/`refuse` events with policy snapshot and staff id.  

### 6.2 Withdraw (e.g. marketing)

Staff opens patient PDPA panel → withdraw purpose → append `withdraw` event.

### 6.3 Access request

1. Create request (`received`).  
2. Verify identity → `identity_verified`.  
3. `in_progress` → run export → attach `export_id`.  
4. `fulfilled` or `refused` with notes.  
5. Desk highlights **overdue** when `now > due_at` and not closed.

### 6.4 Correction request

Same status flow; fulfilment notes what was corrected in OpenEMR (manual chart edits). Clinical opinion may justify refuse with reason.

### 6.5 Retention review

Periodic staff use of queue → `hold` / `keep` / `ready_to_archive`. Archive implies ops process outside system; system only records decision.

### 6.6 Breach

Create incident → complete checklist → set notifiability → record actions → close. UI shows guidance text about statutory timelines **without** auto-sending.

---

## 7. Screens / menu

| Screen | Path (module public) | ACL (intent) |
|--------|----------------------|--------------|
| PDPA policy | `pdpa_policy.php` | admin |
| PDPA settings | `pdpa_settings.php` | admin |
| Patient PDPA panel | `pdpa_patient.php?pid=` | patients read/write |
| Requests desk | `pdpa_requests.php` | patients / admin |
| Export | `pdpa_export.php` | elevated patients/admin |
| Retention queue | `pdpa_retention.php` | admin / clinical lead |
| Breaches | `pdpa_breach.php` | admin only |

Menu under **Singapore clinic → PDPA** (policy, settings, requests, retention, breaches). Patient summary: link **PDPA**.

Registration: consent block on create (thin hook / post-save redirect or embedded panel).

---

## 8. Security

- Authenticated downloads only for exports; prefer storage outside web root.  
- Breach list restricted to admin-class ACL.  
- CSRF on all POSTs; escape all output.  
- Prefer writing OpenEMR event audit log on consent grant/withdraw, request status change, export create, breach create/close.  
- Export generation should require verified identity when linked to an access request (enforce in service).

---

## 9. File plan

```text
src/Singapore/Pdpa/
  Policy/PolicyRepository.php
  Consent/Purpose.php
  Consent/ConsentService.php
  Consent/ConsentEvent.php
  Access/RequestService.php
  Access/RequestStatus.php
  Export/ExportBuilder.php
  Export/ExportManifest.php
  Retention/RetentionPolicy.php
  Retention/RetentionQueue.php
  Breach/BreachService.php
  Breach/BreachChecklist.php

sql/sg/
  010_pdpa_policy_consent.sql
  011_pdpa_access_requests.sql
  012_pdpa_export_retention.sql
  013_pdpa_breach.sql

interface/modules/custom_modules/oe-module-singapore/
  public/pdpa_policy.php
  public/pdpa_settings.php
  public/pdpa_patient.php
  public/pdpa_requests.php
  public/pdpa_export.php
  public/pdpa_retention.php
  public/pdpa_breach.php

tests/Tests/Isolated/Singapore/Pdpa/
  ConsentServiceTest.php
  RetentionPolicyTest.php
  RequestDueDateTest.php
  BreachChecklistTest.php

docs/superpowers/specs/2026-08-01-openemr-sg-phase2-pdpa-design.md
docs/superpowers/plans/phase2-pdpa-smoke-checklist.md
README-SG.md  # PDPA section + disclaimer
```

---

## 10. Implementation order

1. SQL foundations (policy, consent, purposes, settings)  
2. `ConsentService` + unit tests  
3. Admin policy + PDPA settings UI  
4. Registration/patient consent capture UI + thin hooks  
5. Access/correction request desk  
6. Export builder + download  
7. Retention policy + candidate queue + decisions  
8. Breach workbook  
9. Menu, ACL, audit polish  
10. Docs, smoke checklist; tag `8.2.0-sg.2` after smoke  

---

## 11. Testing bar

| Type | Coverage |
|------|----------|
| Unit | Current consent state from event stream; withdraw overrides grant |
| Unit | Due date = received + N days |
| Unit | Retention eligibility adult vs paediatric; hold excludes candidate |
| Unit | Breach checklist item keys stable |
| Smoke | Grant → withdraw marketing; access request → export → fulfil; retention decision; open/close breach |

---

## 12. Risks and mitigations

| Risk | Mitigation |
|------|------------|
| “Software means we’re PDPA compliant” | Persistent UI + README disclaimer |
| Auto-delete of records | Hard-coded `auto_delete = false`; queue only |
| Over-export / under-export | Manifest + explicit included/excluded list |
| Marketing without consent | Never pre-check marketing purposes |
| Breach deadlines missed | Guidance dates + overdue-style display; human owns notify |
| Scope creep into portal/NEHR | Hard non-goals list |

---

## 13. Decisions log

| Decision | Choice |
|----------|--------|
| Phase 2 MVP | Consent + access/correction + retention queue + breach workbook (C) |
| Architecture | Extend `oe-module-singapore` + `src/Singapore/Pdpa/` |
| Consent model | Append-only events |
| Marketing | Explicit opt-in only |
| Access SLA default | 30 calendar days (configurable) |
| Adult retention default | 6 years from last encounter |
| Paediatric default | Until age 21 (configurable) |
| Auto-delete | Forbidden in Phase 2 |
| PDPC notify | Manual process; software workbook only |

---

## 14. Approval

- Architecture (section 1): **approved**  
- Data model + workflows + screens (section 2): **approved**  
- Implementation order + files + DoD (section 3): **approved**  

**Next step after user review of this file:** write implementation plan via writing-plans skill, then implement on branch `sg/phase-2-pdpa`.
