# OpenEMR-SG Phase 1 — Docker / browser smoke checklist

Use this after a fresh enablement (see `README-SG.md`). Mark each item only when verified in a live browser session against a running OpenEMR 8.2.0 + SG stack.

**Release gate:** tag `8.2.0-sg.1` only after **all** items pass. Do not tag on isolated unit tests alone.

---

## Preconditions

- [ ] OpenEMR **8.2.0** running (e.g. `docker/development-easy` → http://localhost:8300/)
- [ ] Logged in as admin (`admin` / `pass` on default dev stack, or equivalent)

---

## Install / enable

1. [ ] Fresh install OpenEMR 8.2 (or clean site DB on this branch)
2. [ ] Apply `sql/sg/*.sql` in order:
   - [ ] `001_sg_patient_identity.sql`
   - [ ] `002_sg_billing_config_receipts.sql`
   - [ ] `003_sg_lists_fee_items.sql`
   - [ ] `004_sg_indexes_search.sql`
3. [ ] Enable module **Singapore GP Clinic** (`oe-module-singapore`) in Module Manager
4. [ ] (Optional) Run `\OpenEMR\Singapore\Setup\Defaults::applyGlobals()` for SGD / Asia/Singapore defaults
5. [ ] **Admin → Singapore clinic**: set UEN + GST rate/mode (+ GST reg no / receipt prefix as needed)

---

## Day path

6. [ ] **Register patient** with valid NRIC (or FIN) + phone
   - [ ] Demographics shows SG ID Type / Number fields
   - [ ] Invalid NRIC without override is rejected
7. [ ] **Search by NRIC** in patient finder → patient found
8. [ ] **Search by phone** in patient finder → patient found
9. [ ] Open **encounter** + add **fee** (Fee Sheet / `SGFEE` item)
10. [ ] Issue cash receipt via  
    `interface/modules/custom_modules/oe-module-singapore/public/cash_pay.php?pid=…&encounter=…`
11. [ ] **Print receipt** loads (`receipt_print.php?id=…`) with:
    - [ ] Clinic name / address
    - [ ] UEN (if set)
    - [ ] GST reg or “Not GST-registered”
    - [ ] Patient name + NRIC/FIN
    - [ ] Subtotal, GST %, total SGD
    - [ ] Payment method, receipt_no, issued_at, Paid
12. [ ] Confirm **`receipt_no` increments** on a second issue (sequence / unique format)

---

## Automated checks (no browser)

Run anytime; not a substitute for the browser steps above:

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\Tests\\Isolated\\Singapore"
```

Expected: all SG isolated tests PASS.

---

## Tag when smoke passes

```bash
git tag -a 8.2.0-sg.1 -m "OpenEMR-SG Phase 1 cash clinic MVP"
```

Push the tag only when the maintainer requests it.

**Status (this environment):** Docker browser smoke may be incomplete — run the checklist on a full stack before tagging.
