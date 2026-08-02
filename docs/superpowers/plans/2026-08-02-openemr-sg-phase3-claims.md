# OpenEMR-SG Phase 3 Claims Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship Phase 3.0 CHAS-first scheme claims (capture, settle patient top-up via ReceiptService, scheme recon, claim register export) on OpenEMR 8.2.0 as tag `8.2.0-sg.3`.

**Architecture:** Parallel SG domain under `src/Singapore/Claims/` + `sql/sg/020–022` + module pages; no US X12 `claims` reuse; no fake MOH APIs; gateway interface stub only.

**Tech Stack:** PHP 8.2+, MariaDB/MySQL 8, PHPUnit isolated tests, OpenEMR module `oe-module-singapore`.

**Spec:** `docs/superpowers/specs/2026-08-02-openemr-sg-phase3-claims-design.md` (**Approved**).

## Global Constraints

- Base OpenEMR **8.2.0** only
- Code under `src/Singapore/`, `sql/sg/`, `oe-module-singapore`, `tests/Tests/Isolated/Singapore/`
- TDD pure domain first; thin HTTP adapters
- No live MOH/CPF submission; pack = register/recon for manual portal re-entry
- MediSave: enum + stub columns only; **no create UI** in 3.0
- One full patient settlement only; dual-billing guards required
- CHAS rates verified-as-of **2026-08-02**; MG/PG chronic_simple = **85/340** and **90/360**

## File map

| Path | Role |
|------|------|
| `sql/sg/020_sg_claims_core.sql` | `sg_claim`, status_log, `sg_claim_pack`, settings keys |
| `sql/sg/021_sg_claims_lines_eligibility.sql` | lines + eligibility |
| `sql/sg/022_sg_claims_settings_lists.sql` | CHAS rate matrix seeds |
| `src/Singapore/Claims/*` | Domain + services |
| `interface/modules/.../public/claim_*.php` | UI |
| `tests/Tests/Isolated/Singapore/Claims/*` | Unit tests |

## Tasks (map to design PRs)

### Task 1: SQL foundation (PR 1)

**Files:** Create `sql/sg/020_*.sql`, `021_*.sql`, `022_*.sql`; update module `table.sql` comment order.

- [ ] Write `020_sg_claims_core.sql` per design (generated unique, recon cols, pack, settings)
- [ ] Write `021_sg_claims_lines_eligibility.sql`
- [ ] Write `022_sg_claims_settings_lists.sql` with full rate matrix
- [ ] Apply on sandbox and `SHOW TABLES LIKE 'sg_claim%'`
- [ ] Commit

### Task 2: Pure domain + gateway (PR 2)

**Files:** Create pure classes under `src/Singapore/Claims/`; tests under `tests/Tests/Isolated/Singapore/Claims/`.

- [ ] TDD MoneySplit, ClaimStatus, ClaimNumber, CardTier, VisitClass, SubsidyEstimator, DualBillingGuard
- [ ] ClaimGatewayInterface + NullClaimGateway
- [ ] `phpunit -c phpunit-isolated.xml --filter Singapore\\\\Claims` all green
- [ ] Commit

### Task 3: ClaimRepository + ClaimService (PR 3)

- [ ] Persist drafts, claim_no lock, FOR UPDATE uniqueness, finalize+consent, void, recon, clearPatientSettlement
- [ ] Integration-style tests where feasible; unit tests for transitions
- [ ] Commit

### Task 4: SettlementService (PR 4)

- [ ] settlePatientPortion via ReceiptService; dual-billing guards; two-step TX docs
- [ ] Commit

### Task 5a: claim_edit + Fees menu (PR 5a)

- [ ] `claim_edit.php`; Bootstrap attach under `feeimg`
- [ ] Mini-smoke: create → finalize → settle
- [ ] Commit

### Task 5b–9

Follow design PR plan: desk, export pack, settings, optional cash_pay/PDPA, docs + smoke checklist, tag `8.2.0-sg.3`.

---

## Done when

1. SQL 020–022 applied cleanly  
2. Isolated Claims tests pass  
3. Phase 3 smoke checklist green on sandbox  
4. README-SG Phase 3 enablement documented  
5. Tag `8.2.0-sg.3` after smoke  
