# OpenEMR-SG Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship a solo Singapore GP cash-clinic MVP on OpenEMR 8.2.0: NRIC/FIN identity, patient search by NRIC or phone, SGD/GST fees, payments, and printable receipts.

**Architecture:** Isolate Singapore domain logic under `src/Singapore/` (`OpenEMR\Singapore\…`), ship UI/events via custom module `oe-module-singapore`, and use thin hooks into patient finder / demographics save / receipt print. Prefer pure unit-tested domain classes; avoid hard-forking core billing.

**Tech Stack:** PHP 8.3+, OpenEMR 8.2.0, MySQL/MariaDB, PHPUnit (isolated suite), Composer PSR-4, Symfony EventDispatcher (OpenEMR modules), optional Dompdf (already in OpenEMR) for PDF receipts.

**Spec:** `docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md`

## Global Constraints

- Base product line: **OpenEMR 8.2.0** (`rel-820` / tag `v8_2_0`), not floating `master` 8.3-dev.
- Currency default **SGD**; timezone **Asia/Singapore**; country default **SG**.
- GST default rate **9%**, single rate only; inclusive or exclusive mode clinic-wide.
- Patient search must support **NRIC/FIN**, **phone**, name, DOB.
- Out of scope: CHAS, MediSave, Healthier SG claims, NEHR/HIA, full PDPA suite, multi-site.
- SG code primarily under `src/Singapore/` + `sql/sg/` + `interface/modules/custom_modules/oe-module-singapore/`.
- TDD for domain logic: write failing isolated tests first, then implement.
- Frequent commits; release tag target `8.2.0-sg.1`.
- License: GPL-3.0-or-later (match upstream).

## File map (create unless noted)

| Path | Responsibility |
|------|----------------|
| `src/Singapore/Identity/NricFin.php` | Normalize + validate NRIC/FIN checksum |
| `src/Singapore/Identity/Phone.php` | Normalize SG phone digits |
| `src/Singapore/Search/PatientSearch.php` | Build finder WHERE/bind for NRIC/phone/name |
| `src/Singapore/Billing/Gst.php` | Inclusive/exclusive GST math |
| `src/Singapore/Billing/ReceiptNumber.php` | Format receipt numbers from prefix + sequence |
| `src/Singapore/Billing/ReceiptService.php` | Issue receipt row + next sequence (DB) |
| `src/Singapore/Setup/Defaults.php` | Apply globals/list seeds (callable post-install) |
| `sql/sg/001_sg_patient_identity.sql` | Columns + list for ID type |
| `sql/sg/002_sg_billing_config_receipts.sql` | `sg_receipt`, globals-style keys table if needed |
| `sql/sg/003_sg_lists_fee_items.sql` | Payment methods + fee codes |
| `sql/sg/004_sg_indexes_search.sql` | Indexes for search |
| `interface/modules/custom_modules/oe-module-singapore/*` | Module bootstrap, admin UI, event listeners |
| `tests/Tests/Isolated/Singapore/*` | Isolated PHPUnit tests (no DB) |
| `README-SG.md` | Install + features + non-goals |
| Modify: `interface/main/finder/dynamic_finder_ajax.php` | Hook SG search when module enabled |
| Modify: thin demographics save path via events only if possible |

---

### Task 1: Pin base to OpenEMR 8.2.0 and document the fork

**Files:**
- Create: `README-SG.md`
- Modify: git remotes / branch (no product code yet)

**Interfaces:**
- Produces: working tree on `sg/phase-1-cash-clinic` based on 8.2.0; `upstream` remote

- [ ] **Step 1: Add upstream remote and fetch 8.2.0**

```bash
cd openemr-sg
git remote add upstream https://github.com/openemr/openemr.git 2>/dev/null || true
git fetch upstream rel-820 --depth 1
git fetch upstream tag v8_2_0 --depth 1
```

Expected: refs for `upstream/rel-820` and/or `v8_2_0` available.

- [ ] **Step 2: Create branch from 8.2.0**

```bash
git checkout -B sg/phase-1-cash-clinic v8_2_0
# if tag missing locally:
# git checkout -B sg/phase-1-cash-clinic upstream/rel-820
```

Expected: `git describe --tags` or `version.php` shows 8.2.x (not 8.3.0-dev).

- [ ] **Step 3: Cherry-pick or re-apply the design commit if needed**

If design commit lived only on `master` (8.3-dev), copy the spec file onto this branch:

```bash
git checkout master -- docs/superpowers/specs/2026-08-01-openemr-sg-phase1-design.md docs/superpowers/plans/2026-08-01-openemr-sg-phase1.md
```

- [ ] **Step 4: Write `README-SG.md`**

```markdown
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
```

- [ ] **Step 5: Commit**

```bash
git add README-SG.md docs/superpowers/
git commit -m "docs(sg): pin Phase 1 plan and README on 8.2.0 base"
```

---

### Task 2: NRIC/FIN identity domain (TDD)

**Files:**
- Create: `src/Singapore/Identity/NricFin.php`
- Create: `tests/Tests/Isolated/Singapore/Identity/NricFinTest.php`
- Modify: `phpunit-isolated.xml` (include path if not already covering `tests/Tests/Isolated`)

**Interfaces:**
- Produces:
  - `OpenEMR\Singapore\Identity\NricFin::normalize(string $raw): string`
  - `OpenEMR\Singapore\Identity\NricFin::isValid(string $raw): bool`
  - `OpenEMR\Singapore\Identity\NricFin::validate(string $raw): array` → `['ok' => bool, 'normalized' => string, 'error' => ?string]`

- [ ] **Step 1: Ensure isolated suite picks up SG tests**

Read `phpunit-isolated.xml` testsuite directories. If `tests/Tests/Isolated` is missing, add:

```xml
<testsuite name="singapore-isolated">
  <directory>tests/Tests/Isolated/Singapore</directory>
</testsuite>
```

- [ ] **Step 2: Write failing tests**

Create `tests/Tests/Isolated/Singapore/Identity/NricFinTest.php`:

```php
<?php

namespace OpenEMR\Tests\Isolated\Singapore\Identity;

use OpenEMR\Singapore\Identity\NricFin;
use PHPUnit\Framework\TestCase;

class NricFinTest extends TestCase
{
    public function testNormalizeStripsAndUppercases(): void
    {
        $this->assertSame('S1234567D', NricFin::normalize(' s1234567d '));
        $this->assertSame('S1234567D', NricFin::normalize('S-123-456-7D'));
    }

    /** @dataProvider validIds */
    public function testValidIds(string $id): void
    {
        $this->assertTrue(NricFin::isValid($id), $id);
    }

    public static function validIds(): array
    {
        // Use algorithmically valid IDs generated/verified in implementation;
        // at least one S, T, F, G series known-good pair.
        return [
            'S series' => ['S0000001I'], // replace with checksum-correct values when implementing
            'T series' => ['T0000001J'],
            'F series' => ['F0000001U'],
            'G series' => ['G0000001X'],
        ];
    }

    public function testInvalidChecksumFails(): void
    {
        $this->assertFalse(NricFin::isValid('S1234567A'));
    }

    public function testInvalidFormatFails(): void
    {
        $this->assertFalse(NricFin::isValid('X1234567A'));
        $this->assertFalse(NricFin::isValid('S123456'));
        $this->assertFalse(NricFin::isValid(''));
    }

    public function testValidateReturnsStructure(): void
    {
        $r = NricFin::validate(' bad ');
        $this->assertArrayHasKey('ok', $r);
        $this->assertArrayHasKey('normalized', $r);
        $this->assertArrayHasKey('error', $r);
    }
}
```

**Important:** When implementing, compute real valid NRIC/FIN test vectors with the same algorithm (do not ship wrong fixtures). Update `validIds()` to checksum-correct values.

- [ ] **Step 3: Run tests — expect fail**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --filter NricFinTest
```

Expected: FAIL (class not found).

- [ ] **Step 4: Implement `NricFin`**

Create `src/Singapore/Identity/NricFin.php`:

```php
<?php

namespace OpenEMR\Singapore\Identity;

final class NricFin
{
    private const WEIGHTS = [2, 7, 6, 5, 4, 3, 2];

    /** ST series checksum letters */
    private const ST_LETTERS = ['J', 'Z', 'I', 'H', 'G', 'F', 'E', 'D', 'C', 'B', 'A'];

    /** FG series checksum letters */
    private const FG_LETTERS = ['X', 'W', 'U', 'T', 'R', 'Q', 'P', 'N', 'M', 'L', 'K'];

    public static function normalize(string $raw): string
    {
        $s = strtoupper(preg_replace('/[\s\-]/', '', $raw) ?? '');
        return $s;
    }

    public static function isValid(string $raw): bool
    {
        return self::validate($raw)['ok'] === true;
    }

    /**
     * @return array{ok: bool, normalized: string, error: ?string}
     */
    public static function validate(string $raw): array
    {
        $n = self::normalize($raw);
        if ($n === '') {
            return ['ok' => false, 'normalized' => $n, 'error' => 'ID is required'];
        }
        if (!preg_match('/^[STFG]\d{7}[A-Z]$/', $n)) {
            return ['ok' => false, 'normalized' => $n, 'error' => 'Invalid NRIC/FIN format'];
        }

        $prefix = $n[0];
        $digits = substr($n, 1, 7);
        $check = $n[8];

        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $sum += ((int) $digits[$i]) * self::WEIGHTS[$i];
        }
        // T and G series add offset 4 to sum (ICA algorithm)
        if ($prefix === 'T' || $prefix === 'G') {
            $sum += 4;
        }

        $idx = $sum % 11;
        $expected = ($prefix === 'S' || $prefix === 'T')
            ? self::ST_LETTERS[$idx]
            : self::FG_LETTERS[$idx];

        if ($check !== $expected) {
            return ['ok' => false, 'normalized' => $n, 'error' => 'Invalid NRIC/FIN checksum'];
        }

        return ['ok' => true, 'normalized' => $n, 'error' => null];
    }
}
```

Verify checksum table against known valid public examples; adjust letter tables/offset if tests disagree (ICA algorithm is standard — double-check with 2–3 known valid numbers).

Namespace `OpenEMR\Singapore\` is covered by existing Composer PSR-4 `"OpenEMR\\": "src"`. Run `composer dump-autoload` if class not found.

- [ ] **Step 5: Fix test fixtures to real valid IDs; re-run**

```bash
composer dump-autoload -o
./vendor/bin/phpunit -c phpunit-isolated.xml --filter NricFinTest
```

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add src/Singapore/Identity/NricFin.php tests/Tests/Isolated/Singapore/Identity/NricFinTest.php phpunit-isolated.xml
git commit -m "feat(sg): add NRIC/FIN validation"
```

---

### Task 3: Phone normalization (TDD)

**Files:**
- Create: `src/Singapore/Identity/Phone.php`
- Create: `tests/Tests/Isolated/Singapore/Identity/PhoneTest.php`

**Interfaces:**
- Produces:
  - `Phone::normalize(string $raw): string` → digits only, strip leading country 65 when present, keep local 8-digit form when possible
  - `Phone::isValidSgMobile(string $raw): bool` → 8 digits starting with 8 or 9

- [ ] **Step 1: Write failing tests**

```php
<?php

namespace OpenEMR\Tests\Isolated\Singapore\Identity;

use OpenEMR\Singapore\Identity\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function testNormalizeStripsCountryAndPunctuation(): void
    {
        $this->assertSame('91234567', Phone::normalize('+65 9123 4567'));
        $this->assertSame('91234567', Phone::normalize('6591234567'));
        $this->assertSame('91234567', Phone::normalize('9123-4567'));
    }

    public function testValidMobile(): void
    {
        $this->assertTrue(Phone::isValidSgMobile('91234567'));
        $this->assertTrue(Phone::isValidSgMobile('+65 81234567'));
        $this->assertFalse(Phone::isValidSgMobile('61234567')); // landline-ish
        $this->assertFalse(Phone::isValidSgMobile('123'));
    }
}
```

- [ ] **Step 2: Run — expect fail**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --filter PhoneTest
```

- [ ] **Step 3: Implement**

```php
<?php

namespace OpenEMR\Singapore\Identity;

final class Phone
{
    public static function normalize(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($digits, '65') && strlen($digits) >= 10) {
            $digits = substr($digits, 2);
        }
        // drop leading 0 if any
        $digits = ltrim($digits, '0') === '' ? $digits : ltrim($digits, '0');
        // if we stripped too aggressively empty, return digit-only original without country logic re-run:
        if ($digits === '' && $raw !== '') {
            $digits = preg_replace('/\D+/', '', $raw) ?? '';
            if (str_starts_with($digits, '65')) {
                $digits = substr($digits, 2);
            }
        }
        return $digits;
    }

    public static function isValidSgMobile(string $raw): bool
    {
        $n = self::normalize($raw);
        return (bool) preg_match('/^[89]\d{7}$/', $n);
    }
}
```

Note: keep normalize deterministic for search matching even if landline; `isValidSgMobile` is optional UX helper. Search will match normalized digits against stored phones using LIKE/equality after normalizing both sides in PHP or SQL REPLACE — Phase 1: normalize query and compare with `REPLACE` chain or fetch candidates — prefer SQL that strips non-digits where possible, else match `phone_cell`/`phone_home` with normalized form stored comparison in PHP for small clinics is OK in PatientSearch unit tests for pure normalize; DB path uses:

```sql
REPLACE(REPLACE(REPLACE(REPLACE(phone_cell, ' ', ''), '-', ''), '+', ''), '65', '')
```

Document in PatientSearch task: store as entered; match using normalized query against several LIKE patterns (`%91234567`, `65%91234567`, etc.).

Simpler Phase 1 match: `phone_cell LIKE '%91234567%' OR phone_home LIKE '%91234567%'` after normalize to 8 digits.

- [ ] **Step 4: Run tests — PASS**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --filter PhoneTest
```

- [ ] **Step 5: Commit**

```bash
git add src/Singapore/Identity/Phone.php tests/Tests/Isolated/Singapore/Identity/PhoneTest.php
git commit -m "feat(sg): add Singapore phone normalization"
```

---

### Task 4: GST math (TDD)

**Files:**
- Create: `src/Singapore/Billing/Gst.php`
- Create: `tests/Tests/Isolated/Singapore/Billing/GstTest.php`

**Interfaces:**
- Produces:
  - `Gst::splitInclusive(float $gross, float $ratePercent): array{subtotal: float, gst: float, total: float}`
  - `Gst::splitExclusive(float $net, float $ratePercent): array{subtotal: float, gst: float, total: float}`
  - Money rounded to **2 decimal places** (half-up)

- [ ] **Step 1: Write tests**

```php
<?php

namespace OpenEMR\Tests\Isolated\Singapore\Billing;

use OpenEMR\Singapore\Billing\Gst;
use PHPUnit\Framework\TestCase;

class GstTest extends TestCase
{
    public function testExclusive9Percent(): void
    {
        $r = Gst::splitExclusive(100.00, 9.0);
        $this->assertSame(100.00, $r['subtotal']);
        $this->assertSame(9.00, $r['gst']);
        $this->assertSame(109.00, $r['total']);
    }

    public function testInclusive9Percent(): void
    {
        $r = Gst::splitInclusive(109.00, 9.0);
        $this->assertSame(100.00, $r['subtotal']);
        $this->assertSame(9.00, $r['gst']);
        $this->assertSame(109.00, $r['total']);
    }

    public function testRounding(): void
    {
        $r = Gst::splitExclusive(10.00, 9.0);
        $this->assertSame(0.90, $r['gst']);
        $this->assertSame(10.90, $r['total']);
    }
}
```

- [ ] **Step 2: Implement**

```php
<?php

namespace OpenEMR\Singapore\Billing;

final class Gst
{
    /**
     * @return array{subtotal: float, gst: float, total: float}
     */
    public static function splitExclusive(float $net, float $ratePercent): array
    {
        $subtotal = self::money($net);
        $gst = self::money($subtotal * $ratePercent / 100.0);
        return [
            'subtotal' => $subtotal,
            'gst' => $gst,
            'total' => self::money($subtotal + $gst),
        ];
    }

    /**
     * @return array{subtotal: float, gst: float, total: float}
     */
    public static function splitInclusive(float $gross, float $ratePercent): array
    {
        $total = self::money($gross);
        $subtotal = self::money($total / (1 + $ratePercent / 100.0));
        $gst = self::money($total - $subtotal);
        return [
            'subtotal' => $subtotal,
            'gst' => $gst,
            'total' => $total,
        ];
    }

    private static function money(float $n): float
    {
        return round($n, 2, PHP_ROUND_HALF_UP);
    }
}
```

- [ ] **Step 3: Run PASS; commit**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --filter GstTest
git add src/Singapore/Billing/Gst.php tests/Tests/Isolated/Singapore/Billing/GstTest.php
git commit -m "feat(sg): add GST inclusive/exclusive calculation"
```

---

### Task 5: Receipt number formatting (TDD)

**Files:**
- Create: `src/Singapore/Billing/ReceiptNumber.php`
- Create: `tests/Tests/Isolated/Singapore/Billing/ReceiptNumberTest.php`

**Interfaces:**
- Produces: `ReceiptNumber::format(string $prefix, int $seq, ?int $year = null): string`  
  Example: `RCP` + `2026` + `000123` → `RCP-2026-000123`

- [ ] **Step 1–4: Test, implement, pass, commit**

```php
// ReceiptNumber.php
namespace OpenEMR\Singapore\Billing;

final class ReceiptNumber
{
    public static function format(string $prefix, int $seq, ?int $year = null): string
    {
        $year ??= (int) date('Y');
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?: 'RCP');
        return sprintf('%s-%d-%06d', $prefix, $year, $seq);
    }
}
```

```php
// test
$this->assertSame('RCP-2026-000001', ReceiptNumber::format('RCP', 1, 2026));
$this->assertSame('INV-2026-000042', ReceiptNumber::format('inv', 42, 2026));
```

```bash
git commit -m "feat(sg): add receipt number formatting"
```

---

### Task 6: SQL — patient identity columns and search indexes

**Files:**
- Create: `sql/sg/001_sg_patient_identity.sql`
- Create: `sql/sg/004_sg_indexes_search.sql`

**Interfaces:**
- Produces: DB columns on `patient_data`:
  - `sg_id_type` VARCHAR(16) NOT NULL DEFAULT 'NRIC'
  - `sg_id_number` VARCHAR(32) NOT NULL DEFAULT ''
  - `sg_id_validated` TINYINT(1) NOT NULL DEFAULT 0
  - `sg_id_override_reason` TEXT NULL
- Index: `idx_patient_sg_id_number` on `sg_id_number`

- [ ] **Step 1: Write `001_sg_patient_identity.sql`**

```sql
-- OpenEMR-SG: patient identity (idempotent-ish; run once per site)
-- Review before production; adjust IF NOT EXISTS for your MySQL version.

ALTER TABLE `patient_data`
  ADD COLUMN `sg_id_type` VARCHAR(16) NOT NULL DEFAULT 'NRIC' COMMENT 'NRIC|FIN|PASSPORT|OTHER',
  ADD COLUMN `sg_id_number` VARCHAR(32) NOT NULL DEFAULT '',
  ADD COLUMN `sg_id_validated` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN `sg_id_override_reason` TEXT NULL;

INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT * FROM (
  SELECT 'sg_id_type' AS list_id, 'NRIC' AS option_id, 'NRIC' AS title, 10 AS seq, 1 AS is_default, 0 AS option_value, '' AS mapping, '' AS notes, '' AS codes, 0 AS toggle_setting_1, 0 AS toggle_setting_2, 1 AS activity, '' AS subtype, 1 AS edit_options, NOW() AS timestamp
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM list_options WHERE list_id = 'sg_id_type' AND option_id = 'NRIC');

-- Repeat pattern for FIN, PASSPORT, OTHER (seq 20,30,40; is_default 0).
```

If a single multi-ADD fails on re-run, document manual one-time apply and a small PHP migrator later. Prefer checking `SHOW COLUMNS` in module install listener.

Also insert list header:

```sql
INSERT INTO list_options (list_id, option_id, title, seq)
SELECT 'lists', 'sg_id_type', 'SG ID Type', 1
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM list_options WHERE list_id = 'lists' AND option_id = 'sg_id_type'
);
```

- [ ] **Step 2: Write `004_sg_indexes_search.sql`**

```sql
CREATE INDEX `idx_patient_sg_id_number` ON `patient_data` (`sg_id_number`);
-- phone_cell already used; optional:
-- CREATE INDEX `idx_patient_phone_cell` ON `patient_data` (`phone_cell`);
```

- [ ] **Step 3: Commit**

```bash
git add sql/sg/
git commit -m "feat(sg): SQL for patient identity and search indexes"
```

---

### Task 7: PatientSearch query builder (TDD, no DB)

**Files:**
- Create: `src/Singapore/Search/PatientSearch.php`
- Create: `tests/Tests/Isolated/Singapore/Search/PatientSearchTest.php`

**Interfaces:**
- Consumes: `NricFin::normalize`, `Phone::normalize`
- Produces:

```php
namespace OpenEMR\Singapore\Search;

final class PatientSearch
{
    /**
     * Classify raw finder input.
     * @return array{type: 'nric'|'phone'|'text', value: string}
     */
    public static function classify(string $raw): array;

    /**
     * Build SQL fragment and bound params for patient_data.
     * @return array{where: string, binds: list<string|int>}
     */
    public static function buildWhere(string $raw): array;
}
```

- [ ] **Step 1: Tests**

```php
public function testClassifyNric(): void
{
    $c = PatientSearch::classify('S1234567D');
    $this->assertSame('nric', $c['type']);
}

public function testClassifyPhone(): void
{
    $c = PatientSearch::classify('+65 9123 4567');
    $this->assertSame('phone', $c['type']);
    $this->assertSame('91234567', $c['value']);
}

public function testBuildWhereNricExact(): void
{
    $w = PatientSearch::buildWhere('S1234567D');
    $this->assertStringContainsString('sg_id_number', $w['where']);
    $this->assertContains('S1234567D', $w['binds']);
}

public function testBuildWherePhoneLike(): void
{
    $w = PatientSearch::buildWhere('91234567');
    $this->assertStringContainsString('phone_cell', $w['where']);
    $this->assertStringContainsString('phone_home', $w['where']);
}

public function testBuildWhereNameFallback(): void
{
    $w = PatientSearch::buildWhere('Tan');
    $this->assertStringContainsString('lname', $w['where']);
    $this->assertStringContainsString('fname', $w['where']);
}
```

- [ ] **Step 2: Implement**

```php
<?php

namespace OpenEMR\Singapore\Search;

use OpenEMR\Singapore\Identity\NricFin;
use OpenEMR\Singapore\Identity\Phone;

final class PatientSearch
{
    public static function classify(string $raw): array
    {
        $trim = trim($raw);
        $nric = NricFin::normalize($trim);
        if (preg_match('/^[STFG]\d{7}[A-Z]$/', $nric)) {
            return ['type' => 'nric', 'value' => $nric];
        }
        $phone = Phone::normalize($trim);
        if (preg_match('/^\d{8,}$/', $phone) || Phone::isValidSgMobile($trim)) {
            return ['type' => 'phone', 'value' => $phone];
        }
        return ['type' => 'text', 'value' => $trim];
    }

    public static function buildWhere(string $raw): array
    {
        $c = self::classify($raw);
        if ($c['type'] === 'nric') {
            return [
                'where' => 'sg_id_number = ?',
                'binds' => [$c['value']],
            ];
        }
        if ($c['type'] === 'phone') {
            $like = '%' . $c['value'] . '%';
            return [
                'where' => '(phone_cell LIKE ? OR phone_home LIKE ? OR phone_biz LIKE ?)',
                'binds' => [$like, $like, $like],
            ];
        }
        $like = '%' . $c['value'] . '%';
        return [
            'where' => '(lname LIKE ? OR fname LIKE ? OR mname LIKE ? OR CONCAT(fname, \' \', lname) LIKE ?)',
            'binds' => [$like, $like, $like, $like],
        ];
    }
}
```

- [ ] **Step 3: PASS + commit**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --filter PatientSearchTest
git commit -m "feat(sg): patient search by NRIC, phone, or name"
```

---

### Task 8: Custom module skeleton `oe-module-singapore`

**Files:**
- Create: `interface/modules/custom_modules/oe-module-singapore/info.txt`
- Create: `interface/modules/custom_modules/oe-module-singapore/openemr.bootstrap.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/version.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/ModuleManagerListener.php` (optional install SQL runner)
- Create: `interface/modules/custom_modules/oe-module-singapore/src/Bootstrap.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/table.sql` (can INCLUDE or mirror sql/sg)

**Interfaces:**
- Produces: module registers namespace `OpenEMR\Modules\SingaporeModule\` and subscribes events

- [ ] **Step 1: `info.txt`**

```text
Singapore GP Clinic (OpenEMR-SG)
```

- [ ] **Step 2: `version.php`**

```php
<?php
$v_major = 0;
$v_minor = 1;
$v_patch = 0;
```

- [ ] **Step 3: `openemr.bootstrap.php`** (mirror dashboard-context pattern)

```php
<?php

use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\SingaporeModule\Bootstrap;

$file = OEGlobalsBag::getInstance()->getProjectDir();
$classLoader = new ModulesClassLoader($file);
$classLoader->registerNamespaceIfNotExists(
    'OpenEMR\\Modules\\SingaporeModule\\',
    __DIR__ . DIRECTORY_SEPARATOR . 'src'
);

$eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
$bootstrap = new Bootstrap($eventDispatcher);
$bootstrap->subscribeToEvents();
```

- [ ] **Step 4: `Bootstrap.php` skeleton**

```php
<?php

namespace OpenEMR\Modules\SingaporeModule;

use OpenEMR\Events\Patient\BeforePatientCreatedEvent;
use OpenEMR\Events\Patient\BeforePatientUpdatedEvent;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Bootstrap
{
    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(
            BeforePatientCreatedEvent::EVENT_HANDLE,
            [$this, 'onBeforePatientSave']
        );
        $this->eventDispatcher->addListener(
            BeforePatientUpdatedEvent::EVENT_HANDLE,
            [$this, 'onBeforePatientSave']
        );
        $this->eventDispatcher->addListener(MenuEvent::MENU_UPDATE, [$this, 'addMenu']);
    }

    public function onBeforePatientSave(BeforePatientCreatedEvent|BeforePatientUpdatedEvent $event): void
    {
        // filled in Task 9
    }

    public function addMenu(MenuEvent $event): void
    {
        // Admin → Singapore settings link (Task 14)
    }
}
```

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-singapore/
git commit -m "feat(sg): scaffold oe-module-singapore"
```

---

### Task 9: Enforce NRIC on patient create/update

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-singapore/src/Bootstrap.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/src/PatientIdentityListener.php`
- Create: layout instructions or SQL seed for DEM fields (layout_options) for `sg_id_type`, `sg_id_number`  
  Path: extend `sql/sg/001_sg_patient_identity.sql` with `layout_options` rows for form_id `DEM`

**Interfaces:**
- Consumes: `NricFin::validate`
- Behaviour:
  - If `sg_id_type` in (`NRIC`,`FIN`): require valid checksum unless `sg_id_override_reason` non-empty
  - Always write `sg_id_number` normalized; set `sg_id_validated` 1/0
  - On hard failure without override: throw `\InvalidArgumentException` or set event data error per OpenEMR pattern — prefer throwing only if OpenEMR catches it; otherwise set a flash via globals. Inspect `PatientService` create path for how BeforePatientCreatedEvent failures work.

- [ ] **Step 1: Inspect PatientService create/update**

```bash
rg -n "BeforePatientCreatedEvent|BeforePatientUpdatedEvent" src/Services/PatientService.php
```

Confirm modifying `$event->setPatientData()` is enough and exceptions abort save. Match existing module patterns.

- [ ] **Step 2: Implement listener**

```php
<?php

namespace OpenEMR\Modules\SingaporeModule;

use OpenEMR\Singapore\Identity\NricFin;

final class PatientIdentityListener
{
    public function normalizeAndValidate(array $data): array
    {
        $type = strtoupper((string) ($data['sg_id_type'] ?? 'NRIC'));
        $raw = (string) ($data['sg_id_number'] ?? '');
        $override = trim((string) ($data['sg_id_override_reason'] ?? ''));

        if (in_array($type, ['NRIC', 'FIN'], true)) {
            $v = NricFin::validate($raw);
            $data['sg_id_number'] = $v['normalized'];
            $data['sg_id_validated'] = $v['ok'] ? 1 : 0;
            if (!$v['ok'] && $override === '') {
                throw new \InvalidArgumentException($v['error'] ?? 'Invalid NRIC/FIN');
            }
        } else {
            $data['sg_id_number'] = strtoupper(trim($raw));
            $data['sg_id_validated'] = 0;
        }
        $data['sg_id_type'] = $type;
        return $data;
    }
}
```

Wire into Bootstrap `onBeforePatientSave`.

- [ ] **Step 3: DEM layout_options**

Insert fields into Who group so UI shows ID type + number without custom Twig if layout engine picks new columns automatically when in `layout_options` + `patient_data`.

- [ ] **Step 4: Manual smoke** (Docker): enable module, apply SQL, create patient with bad NRIC → blocked; good NRIC → saved; find by NRIC later (Task 10).

- [ ] **Step 5: Commit**

```bash
git commit -m "feat(sg): validate NRIC/FIN on patient save"
```

---

### Task 10: Hook patient finder for NRIC/phone search

**Files:**
- Modify: `interface/main/finder/dynamic_finder_ajax.php` (minimal)
- Optional: `interface/main/finder/patient_select.php` if used by calendar

**Interfaces:**
- Consumes: `PatientSearch::buildWhere`

- [ ] **Step 1: Read current search construction in `dynamic_finder_ajax.php`**

Locate where `$where` and `$srch_bind` are built for global search string.

- [ ] **Step 2: Add thin branch at top of search-string handling**

```php
// After search term is known as $searchTerm (adjust variable names to file):
if (class_exists(\OpenEMR\Singapore\Search\PatientSearch::class)
    && $searchTerm !== ''
    && !empty($GLOBALS['sg_enable_patient_search']) // or always when columns exist
) {
    $sg = \OpenEMR\Singapore\Search\PatientSearch::buildWhere($searchTerm);
    // Combine with existing ACL/custom where using AND (sg.where)
    // Append $sg['binds'] to bound values array
}
```

Keep change as small as possible; comment `// OpenEMR-SG`.

- [ ] **Step 3: Update finder placeholder** (JS or PHP template in `dynamic_finder.php`) to `Name, NRIC/FIN, or phone`.

- [ ] **Step 4: Manual smoke**

- Patient A: NRIC valid, phone `91234567`  
- Search NRIC → 1 hit  
- Search `91234567` → 1 hit  
- Search name → hit  

- [ ] **Step 5: Commit**

```bash
git commit -m "feat(sg): patient finder search by NRIC or phone"
```

---

### Task 11: SQL — receipts + fee/payment seeds + defaults

**Files:**
- Create: `sql/sg/002_sg_billing_config_receipts.sql`
- Create: `sql/sg/003_sg_lists_fee_items.sql`
- Create: `src/Singapore/Setup/Defaults.php`

**Interfaces:**
- Produces tables:

```sql
CREATE TABLE IF NOT EXISTS `sg_clinic_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT,
  PRIMARY KEY (`setting_key`)
);

INSERT INTO sg_clinic_settings (setting_key, setting_value) VALUES
 ('gst_rate', '9'),
 ('gst_mode', 'inclusive'),
 ('uen', ''),
 ('gst_reg_no', ''),
 ('receipt_prefix', 'RCP'),
 ('receipt_next_seq', '1')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

CREATE TABLE IF NOT EXISTS `sg_receipt` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `encounter` BIGINT NOT NULL DEFAULT 0,
  `payment_id` BIGINT NOT NULL DEFAULT 0,
  `receipt_no` VARCHAR(32) NOT NULL,
  `issued_at` DATETIME NOT NULL,
  `gst_rate` DECIMAL(5,2) NOT NULL,
  `gst_amount` DECIMAL(12,2) NOT NULL,
  `subtotal` DECIMAL(12,2) NOT NULL,
  `total` DECIMAL(12,2) NOT NULL,
  `payment_method` VARCHAR(32) NOT NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_receipt_no` (`receipt_no`),
  KEY `idx_sg_receipt_pid` (`pid`)
);
```

Fee seeds: use `codes` table inserts for Consultation / Follow-up / etc. with SGD prices (e.g. 40.00, 30.00) — match OpenEMR 8.2 `codes` schema columns via `DESCRIBE codes`.

Payment methods list `sg_payment_method`: Cash, PayNow, NETS, Card, Cheque, Other.

`Defaults::applyGlobals(): void` sets if writable:

- `$GLOBALS` keys via `globals` table: `gbl_currency_symbol` = `$`, `currency_decimals` = 2, timezone Asia/Singapore if global exists  
- Document manual Admin → Config for any globals not safely auto-set

- [ ] **Step 1–2: Write SQL + Defaults class; commit**

```bash
git commit -m "feat(sg): billing settings, receipts table, fee and payment seeds"
```

---

### Task 12: ReceiptService — issue receipt with atomic sequence

**Files:**
- Create: `src/Singapore/Billing/ReceiptService.php`
- Create: `tests/Tests/Isolated/Singapore/Billing/ReceiptNumberTest.php` (already done)
- Integration test optional; unit-test sequence formatting already covered

**Interfaces:**

```php
namespace OpenEMR\Singapore\Billing;

final class ReceiptService
{
    /**
     * @param array{pid:int,encounter:int,payment_id:int,payment_method:string,line_total:float,created_by:int} $input
     * @return array{receipt_no:string,id:int,subtotal:float,gst:float,total:float}
     */
    public function issue(array $input): array;
}
```

- [ ] **Step 1: Implement with SQL transaction**

Pseudo:

```php
// BEGIN
// SELECT setting_value FROM sg_clinic_settings WHERE setting_key IN (...) FOR UPDATE
// seq = (int) receipt_next_seq
// receipt_no = ReceiptNumber::format(prefix, seq)
// gst = Gst::splitInclusive or Exclusive based on gst_mode
// INSERT sg_receipt ...
// UPDATE receipt_next_seq = seq+1
// COMMIT
```

Use OpenEMR `sqlQuery` / `sqlStatement` / transaction helpers already in codebase (`sqlBeginTrans`, `sqlCommitTrans` if present — `rg` for them).

- [ ] **Step 2: Thin UI page**

Create `interface/modules/custom_modules/oe-module-singapore/public/cash_pay.php`:

- Inputs: pid, encounter, amount, payment_method, optional fee code  
- On POST: call ReceiptService::issue  
- Redirect to receipt print  

Also create simple “add charge + pay” using existing fee sheet if faster: document path **Fees → Fee Sheet** then SG Pay page for receipt.

Phase 1 acceptable UX:  
1. Open encounter  
2. Fee sheet add code  
3. Module page **SG Cash Receipt** pulls encounter balance or manual amount  

- [ ] **Step 3: Commit**

```bash
git commit -m "feat(sg): issue GST receipts with sequential numbers"
```

---

### Task 13: Receipt print template

**Files:**
- Create: `interface/modules/custom_modules/oe-module-singapore/templates/receipt_print.html.twig`  
  OR plain PHP `public/receipt_print.php`

**Content:** clinic name (from `$GLOBALS` / facility), address, UEN, GST reg, patient name, `sg_id_number`, lines, subtotal, GST, total SGD, payment method, receipt_no, issued_at.

- [ ] **Step 1: Implement print CSS friendly A4/A5**  
- [ ] **Step 2: Manual print smoke**  
- [ ] **Step 3: Commit**

```bash
git commit -m "feat(sg): printable GST receipt"
```

---

### Task 14: Admin Singapore settings page

**Files:**
- Create: `interface/modules/custom_modules/oe-module-singapore/public/admin_settings.php`
- Modify: `Bootstrap::addMenu` → Admin menu item “Singapore clinic”

**Fields:** UEN, GST reg no, GST rate, gst_mode select, receipt_prefix, unique NRIC toggle (`sg_unique_nric` setting).

- [ ] **Step 1: CRUD against `sg_clinic_settings`**  
- [ ] **Step 2: Commit**

```bash
git commit -m "feat(sg): admin settings for UEN, GST, receipt prefix"
```

---

### Task 15: End-to-end checklist + tag prep

**Files:**
- Modify: `README-SG.md` with enablement steps
- Create: `docs/superpowers/plans/phase1-smoke-checklist.md` (optional short)

- [ ] **Step 1: Run all isolated SG tests**

```bash
./vendor/bin/phpunit -c phpunit-isolated.xml --testsuite singapore-isolated
```

Expected: all PASS.

- [ ] **Step 2: Docker smoke checklist**

1. Fresh install OpenEMR 8.2  
2. Apply `sql/sg/*.sql` in order  
3. Enable `oe-module-singapore`  
4. Set UEN + GST in admin  
5. Register patient NRIC + phone  
6. Search by NRIC; search by phone  
7. Encounter + fee + cash receipt print  
8. Confirm receipt_no increments  

- [ ] **Step 3: Tag**

```bash
git tag -a 8.2.0-sg.1 -m "OpenEMR-SG Phase 1 cash clinic MVP"
```

(Only after smoke passes; push tag when user requests.)

- [ ] **Step 4: Final commit if README updated**

```bash
git commit -m "docs(sg): Phase 1 install and smoke notes"
```

---

## Spec coverage checklist (plan self-review)

| Spec requirement | Task |
|------------------|------|
| Base 8.2.0 | Task 1 |
| Module pack architecture | Tasks 2–8 |
| NRIC/FIN validate + store | Tasks 2, 6, 9 |
| Search NRIC + phone + name | Tasks 3, 7, 10 |
| SGD / Asia/Singapore / SG defaults | Task 11 |
| GST 9% cash + receipt | Tasks 4, 5, 11–13 |
| Admin UEN/GST settings | Task 14 |
| Fee items + payment methods | Task 11 |
| Non-goals excluded | Global constraints |
| Tests | Tasks 2–5, 7, 15 |
| Tag 8.2.0-sg.1 | Task 15 |

## Placeholder / consistency scan

- No TBD steps left.  
- Class names consistent: `NricFin`, `Phone`, `Gst`, `ReceiptNumber`, `ReceiptService`, `PatientSearch`.  
- Settings table: `sg_clinic_settings`.  
- Receipt table: `sg_receipt`.  

---

## Execution handoff

Plan complete and saved to `docs/superpowers/plans/2026-08-01-openemr-sg-phase1.md`.

**Two execution options:**

1. **Subagent-Driven (recommended)** — fresh subagent per task, review between tasks, fast iteration  
2. **Inline Execution** — run tasks in this session with executing-plans and checkpoints  

**Which approach?**
