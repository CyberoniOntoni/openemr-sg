# OpenEMR-SG Phase 2 — PDPA Docker / browser smoke checklist

Use this after Phase 1 enablement **and** Phase 2 SQL/module steps (see `README-SG.md` Phase 2 section). Mark each item only when verified in a live browser session against a running OpenEMR 8.2.0 + SG stack.

**Release gate:** tag `8.2.0-sg.2` only after **all** items pass. Do not tag on isolated unit tests alone.

**Disclaimer:** This tooling supports clinic PDPA *processes*; it is **not** a legal compliance certificate or substitute for legal advice / organisational policy.

---

## Preconditions

- [ ] OpenEMR **8.2.0** running (e.g. `docker/development-easy` → http://localhost:8300/)
- [ ] Phase 1 smoke path already viable (module enabled; `sql/sg/001`–`004` applied)
- [ ] Logged in as admin (`admin` / `pass` on default dev stack, or equivalent)

---

## Install / enable (Phase 2)

1. [ ] Apply `sql/sg/` PDPA scripts **after** 001–004, in order:
   - [ ] `010_pdpa_policy_consent.sql`
   - [ ] `011_pdpa_access_requests.sql`
   - [ ] `012_pdpa_export_retention.sql`
   - [ ] `013_pdpa_breach.sql`
2. [ ] Module **Singapore GP Clinic** (`oe-module-singapore`) is **Enabled**
3. [ ] **Admin → Singapore clinic** menu shows:
   - [ ] Clinic settings
   - [ ] PDPA policy
   - [ ] PDPA settings
   - [ ] PDPA requests
   - [ ] PDPA export
   - [ ] PDPA retention
   - [ ] PDPA breaches
4. [ ] Patient demographics shows **PDPA → Consent panel** link (patient consent is not a separate Admin menu item)

---

## Day path (PDPA)

### 1. Active policy

5. [ ] **Admin → Singapore clinic → PDPA policy**: create a policy version and set it **active**
6. [ ] Confirm policy list shows the active version (consent capture will fail or warn without one)

### 2. Capture care grant + marketing refuse

7. [ ] Open a patient → **Consent panel**
8. [ ] Grant **care-related** purpose(s)
9. [ ] Leave marketing purposes **unchecked / refuse** (marketing must not be pre-checked)
10. [ ] Save; history / current state reflects grant for care and refuse (or no grant) for marketing

### 3. Withdraw marketing

11. [ ] If marketing was previously granted on another test patient, **withdraw** marketing purpose
12. [ ] Current state shows marketing as withdrawn (append-only history preserved)

### 4. Access request → verify → export → fulfilllment

13. [ ] **Admin → Singapore clinic → PDPA requests**: create an **access** request for a patient
14. [ ] Verify identity / move through status workflow as designed (due date defaults to ~30 calendar days)
15. [ ] Generate **scoped export** (from request desk or PDPA export); download package
16. [ ] UI lists included / excluded sections; integrity / download works
17. [ ] Fulfil / close the request

### 5. Retention queue

18. [ ] **Admin → Singapore clinic → PDPA retention**: queue loads (or empty with clear message)
19. [ ] Decision actions available: e.g. hold / keep / ready_to_archive (labels as implemented)
20. [ ] Record a decision; queue behaviour updates (no automatic clinical purge)

### 6. Breach workbook

21. [ ] **Admin → Singapore clinic → PDPA breaches**: create a breach incident
22. [ ] Complete the fixed checklist items
23. [ ] Move status through open → assessing → contained → **closed** (or equivalent implemented path)
24. [ ] Guidance-only notifiability / timeline fields present (no auto-notify to PDPC)

### 7. No clinical purge delete path

25. [ ] Confirm **no** UI button or staff API that hard-deletes clinical records for PDPA retention
26. [ ] Retention decisions are human review only; auto-delete remains hard-off

---

## Automated checks (no browser)

Run anytime; not a substitute for the browser steps above:

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\Tests\\Isolated\\Singapore"
```

Expected: all SG isolated tests PASS (Phase 1 + Phase 2 domain tests).

---

## Tag when smoke passes

```bash
git tag -a 8.2.0-sg.2 -m "OpenEMR-SG Phase 2 PDPA process tooling"
```

Push the tag only when the maintainer requests it.

**Status (this environment):** Docker browser smoke may be incomplete — run the checklist on a full stack before tagging.
