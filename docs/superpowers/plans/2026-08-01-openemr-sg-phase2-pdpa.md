# OpenEMR-SG Phase 2 PDPA Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship PDPA process tooling for solo SG GP clinics: consent events, access/correction desk, scoped export, retention review queue (no auto-delete), and breach workbook.

**Architecture:** Extend existing `oe-module-singapore` and add pure domain code under `src/Singapore/Pdpa/`. SQL under `sql/sg/010+`. Append-only consent events; human-only retention decisions; breach checklist without PDPC auto-notify.

**Tech Stack:** PHP 8.2+ (OpenEMR 8.2.0), MySQL/MariaDB, PHPUnit isolated suite, OpenEMR module bootstrap + ACL + QueryUtils patterns from Phase 1.

**Spec:** `docs/superpowers/specs/2026-08-01-openemr-sg-phase2-pdpa-design.md`

## Global Constraints

- Base: **OpenEMR 8.2.0**; branch from current product tip (`master` / Phase 1).
- Code under `src/Singapore/Pdpa/`, `sql/sg/010+`, `oe-module-singapore`.
- Consent: **append-only** events; marketing purposes **never pre-checked**.
- **No automatic clinical record deletion** (`auto_delete` hard-off).
- Access request default due: **30 calendar days** (configurable).
- Adult retention default: **6 years** from last encounter; paediatric until age **21** (configurable).
- UI/README disclaimer: tool aids process ≠ legal compliance / PDPA certificate.
- Out of scope: NEHR, CHAS/MediSave, portal self-service DSAR, auto-notify PDPC.
- TDD for pure domain (Consent current-state, RetentionPolicy, due dates, BreachChecklist).
- Follow Phase 1 module style: `declare(strict_types=1)`, CSRF, `text()`/`attr()`, parameterized SQL.
- Frequent commits; target tag `8.2.0-sg.2` only after smoke (not in this plan’s mandatory steps).

## File map

| Path | Responsibility |
|------|----------------|
| `src/Singapore/Pdpa/Consent/Purpose.php` | Purpose code constants |
| `src/Singapore/Pdpa/Consent/ConsentService.php` | Pure current-state from events; validate marketing not default |
| `src/Singapore/Pdpa/Access/RequestDueDate.php` | due = received + N days |
| `src/Singapore/Pdpa/Retention/RetentionPolicy.php` | Eligibility math |
| `src/Singapore/Pdpa/Breach/BreachChecklist.php` | Fixed checklist keys/labels |
| `src/Singapore/Pdpa/Export/ExportManifest.php` | Section list for packages |
| `sql/sg/010_pdpa_policy_consent.sql` | policy + consent_event + purposes |
| `sql/sg/011_pdpa_access_requests.sql` | requests + status log |
| `sql/sg/012_pdpa_export_retention.sql` | export + retention decision + settings seeds |
| `sql/sg/013_pdpa_breach.sql` | breach table |
| Module `public/pdpa_*.php` | Staff/admin UIs |
| `Bootstrap.php` | PDPA submenu |
| Isolated tests under `tests/Tests/Isolated/Singapore/Pdpa/` | |

---

### Task 1: Branch + pure domain TDD (Purpose, ConsentService, DueDate, Retention, Checklist)

**Files:**
- Create: `src/Singapore/Pdpa/Consent/Purpose.php`
- Create: `src/Singapore/Pdpa/Consent/ConsentService.php`
- Create: `src/Singapore/Pdpa/Access/RequestDueDate.php`
- Create: `src/Singapore/Pdpa/Retention/RetentionPolicy.php`
- Create: `src/Singapore/Pdpa/Breach/BreachChecklist.php`
- Create: `tests/Tests/Isolated/Singapore/Pdpa/ConsentServiceTest.php`
- Create: `tests/Tests/Isolated/Singapore/Pdpa/RequestDueDateTest.php`
- Create: `tests/Tests/Isolated/Singapore/Pdpa/RetentionPolicyTest.php`
- Create: `tests/Tests/Isolated/Singapore/Pdpa/BreachChecklistTest.php`

**Interfaces:**
- Produces:
  - `Purpose::ALL`, `Purpose::MARKETING`, `Purpose::isMarketing(string $code): bool`, `Purpose::defaultCarePrecheck(): list<string>`
  - `ConsentService::currentState(array $events): array<string, string>` map purpose → latest action
  - `ConsentService::isGranted(array $events, string $purpose): bool`
  - `RequestDueDate::compute(\DateTimeImmutable $received, int $dueDays): \DateTimeImmutable` (calendar days)
  - `RetentionPolicy::isAdultEligible(\DateTimeImmutable $anchor, \DateTimeImmutable $asOf, int $adultYears): bool`
  - `RetentionPolicy::isPaediatricEligible(?\DateTimeImmutable $dob, \DateTimeImmutable $asOf, int $untilAge): bool`
  - `BreachChecklist::items(): array<string, string>` key → label (stable keys)

- [ ] **Step 1: Create branch**

```bash
cd openemr-sg
git checkout master
git pull origin master
git checkout -B sg/phase-2-pdpa
```

- [ ] **Step 2: Write failing unit tests**

`tests/Tests/Isolated/Singapore/Pdpa/ConsentServiceTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Consent\ConsentService;
use OpenEMR\Singapore\Pdpa\Consent\Purpose;
use PHPUnit\Framework\TestCase;

final class ConsentServiceTest extends TestCase
{
    public function testCurrentStateUsesLatestEventPerPurpose(): void
    {
        $events = [
            ['purpose_code' => 'marketing_sms', 'action' => 'grant', 'captured_at' => '2026-01-01 10:00:00', 'id' => 1],
            ['purpose_code' => 'marketing_sms', 'action' => 'withdraw', 'captured_at' => '2026-02-01 10:00:00', 'id' => 2],
            ['purpose_code' => 'care_treatment', 'action' => 'grant', 'captured_at' => '2026-01-01 10:00:00', 'id' => 3],
        ];
        $state = ConsentService::currentState($events);
        $this->assertSame('withdraw', $state['marketing_sms']);
        $this->assertSame('grant', $state['care_treatment']);
        $this->assertFalse(ConsentService::isGranted($events, 'marketing_sms'));
        $this->assertTrue(ConsentService::isGranted($events, 'care_treatment'));
    }

    public function testMarketingCodesIdentified(): void
    {
        $this->assertTrue(Purpose::isMarketing('marketing_sms'));
        $this->assertFalse(Purpose::isMarketing('care_treatment'));
        foreach (Purpose::defaultCarePrecheck() as $code) {
            $this->assertFalse(Purpose::isMarketing($code));
        }
    }
}
```

`RequestDueDateTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Access\RequestDueDate;
use PHPUnit\Framework\TestCase;

final class RequestDueDateTest extends TestCase
{
    public function testAddsCalendarDays(): void
    {
        $received = new \DateTimeImmutable('2026-08-01 09:00:00');
        $due = RequestDueDate::compute($received, 30);
        $this->assertSame('2026-08-31', $due->format('Y-m-d'));
    }
}
```

`RetentionPolicyTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Retention\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    public function testAdultEligibleAfterYears(): void
    {
        $anchor = new \DateTimeImmutable('2019-08-01');
        $asOf = new \DateTimeImmutable('2026-08-01');
        $this->assertTrue(RetentionPolicy::isAdultEligible($anchor, $asOf, 6));
        $this->assertFalse(RetentionPolicy::isAdultEligible($anchor, new \DateTimeImmutable('2025-07-31'), 6));
    }

    public function testPaediatricUntilAge(): void
    {
        $dob = new \DateTimeImmutable('2005-01-01');
        $this->assertTrue(RetentionPolicy::isPaediatricEligible($dob, new \DateTimeImmutable('2026-08-01'), 21));
        $this->assertFalse(RetentionPolicy::isPaediatricEligible($dob, new \DateTimeImmutable('2025-12-31'), 21));
    }
}
```

`BreachChecklistTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Breach\BreachChecklist;
use PHPUnit\Framework\TestCase;

final class BreachChecklistTest extends TestCase
{
    public function testHasStableKeys(): void
    {
        $items = BreachChecklist::items();
        $this->assertArrayHasKey('contain_leak', $items);
        $this->assertArrayHasKey('decide_pdpc_notify', $items);
        $this->assertCount(10, $items);
    }
}
```

- [ ] **Step 3: Run tests — expect fail**

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\\\Tests\\\\Isolated\\\\Singapore\\\\Pdpa"
```

Expected: class not found / FAIL.

- [ ] **Step 4: Implement domain classes**

`Purpose.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Consent;

final class Purpose
{
    public const CARE_TREATMENT = 'care_treatment';
    public const BILLING_ADMIN = 'billing_admin';
    public const CARE_COORDINATION = 'care_coordination';
    public const MARKETING_SMS = 'marketing_sms';
    public const MARKETING_EMAIL = 'marketing_email';
    public const RESEARCH = 'research';

    /** @return list<string> */
    public static function ALL(): array
    {
        return [
            self::CARE_TREATMENT,
            self::BILLING_ADMIN,
            self::CARE_COORDINATION,
            self::MARKETING_SMS,
            self::MARKETING_EMAIL,
            self::RESEARCH,
        ];
    }

    /** @return list<string> */
    public static function defaultCarePrecheck(): array
    {
        return [self::CARE_TREATMENT, self::BILLING_ADMIN];
    }

    public static function isMarketing(string $code): bool
    {
        return in_array($code, [self::MARKETING_SMS, self::MARKETING_EMAIL], true);
    }
}
```

`ConsentService.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Consent;

final class ConsentService
{
    /**
     * @param list<array{purpose_code: string, action: string, captured_at: string, id: int|string}> $events
     * @return array<string, string> purpose_code => action
     */
    public static function currentState(array $events): array
    {
        usort($events, static function (array $a, array $b): int {
            $c = strcmp((string) $a['captured_at'], (string) $b['captured_at']);
            if ($c !== 0) {
                return $c;
            }
            return ((int) $a['id']) <=> ((int) $b['id']);
        });
        $state = [];
        foreach ($events as $e) {
            $state[(string) $e['purpose_code']] = (string) $e['action'];
        }
        return $state;
    }

    /**
     * @param list<array{purpose_code: string, action: string, captured_at: string, id: int|string}> $events
     */
    public static function isGranted(array $events, string $purpose): bool
    {
        $state = self::currentState($events);
        return ($state[$purpose] ?? '') === 'grant';
    }
}
```

`RequestDueDate.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Access;

final class RequestDueDate
{
    public static function compute(\DateTimeImmutable $received, int $dueDays): \DateTimeImmutable
    {
        if ($dueDays < 1) {
            $dueDays = 30;
        }
        return $received->modify('+' . $dueDays . ' days');
    }
}
```

`RetentionPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Retention;

final class RetentionPolicy
{
    public static function isAdultEligible(
        \DateTimeImmutable $anchor,
        \DateTimeImmutable $asOf,
        int $adultYears
    ): bool {
        $threshold = $anchor->modify('+' . max(1, $adultYears) . ' years');
        return $asOf >= $threshold;
    }

    public static function isPaediatricEligible(
        ?\DateTimeImmutable $dob,
        \DateTimeImmutable $asOf,
        int $untilAge
    ): bool {
        if ($dob === null) {
            return false;
        }
        $threshold = $dob->modify('+' . max(1, $untilAge) . ' years');
        return $asOf >= $threshold;
    }
}
```

`BreachChecklist.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Breach;

final class BreachChecklist
{
    /** @return array<string, string> */
    public static function items(): array
    {
        return [
            'contain_leak' => 'Contain / stop ongoing leak',
            'preserve_evidence' => 'Preserve logs and evidence',
            'identify_categories' => 'Identify personal data categories',
            'estimate_individuals' => 'Estimate number of individuals',
            'assess_significant_harm' => 'Assess risk of significant harm',
            'decide_pdpc_notify' => 'Decide whether PDPC notification required',
            'decide_individual_notify' => 'Decide whether individual notification required',
            'record_decision_time' => 'Record decision date/time',
            'assign_lead' => 'Assign incident lead',
            'plan_remediation' => 'Plan remediation / lessons',
        ];
    }
}
```

- [ ] **Step 5: Run tests — PASS**

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\\\Tests\\\\Isolated\\\\Singapore\\\\Pdpa"
```

Expected: OK (all Pdpa tests green).

- [ ] **Step 6: Commit**

```bash
git add src/Singapore/Pdpa tests/Tests/Isolated/Singapore/Pdpa
git commit -m "feat(sg-pdpa): domain services for consent, retention, due dates, checklist"
```

---

### Task 2: SQL — policy, consent, purposes

**Files:**
- Create: `sql/sg/010_pdpa_policy_consent.sql`
- Modify: `interface/modules/custom_modules/oe-module-singapore/table.sql` (comment apply order 010)

**Interfaces:**
- Produces tables: `sg_pdpa_policy`, `sg_pdpa_consent_event`; list_options purposes

- [ ] **Step 1: Write SQL**

```sql
-- sql/sg/010_pdpa_policy_consent.sql
-- OpenEMR-SG Phase 2 PDPA: policy + consent events + purpose list
-- Apply once after Phase 1 sql/sg/001-004.

CREATE TABLE IF NOT EXISTS `sg_pdpa_policy` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(64) NOT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `summary_text` TEXT NOT NULL,
  `full_url` VARCHAR(512) NOT NULL DEFAULT '',
  `document_id` BIGINT NULL,
  `effective_from` DATE NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sg_pdpa_policy_version` (`version`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_consent_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `purpose_code` VARCHAR(64) NOT NULL,
  `action` VARCHAR(16) NOT NULL COMMENT 'grant|withdraw|refuse',
  `policy_id` BIGINT UNSIGNED NULL,
  `policy_version` VARCHAR(64) NOT NULL DEFAULT '',
  `channel` VARCHAR(32) NOT NULL DEFAULT 'in_person',
  `captured_by` BIGINT NOT NULL DEFAULT 0,
  `captured_at` DATETIME NOT NULL,
  `notes` TEXT NULL,
  `source` VARCHAR(32) NOT NULL DEFAULT 'admin',
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_consent_pid` (`pid`),
  KEY `idx_sg_pdpa_consent_pid_purpose` (`pid`, `purpose_code`)
) ENGINE=InnoDB;

-- lists header
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `toggle_setting_1`, `toggle_setting_2`, `activity`, `subtype`, `edit_options`, `timestamp`)
SELECT 'lists', 'sg_pdpa_purpose', 'SG PDPA Purposes', 1, 0, 0, '', '', '', 0, 0, 1, '', 1, NOW()
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM list_options WHERE list_id = 'lists' AND option_id = 'sg_pdpa_purpose'
);

-- purposes: care_treatment, billing_admin, care_coordination, marketing_sms, marketing_email, research
-- (repeat INSERT … WHERE NOT EXISTS pattern per option_id; seq 10..60)
```

Seed one default inactive policy is optional; admin will create active policy.

Also seed `sg_clinic_settings`:

```sql
INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES
 ('pdpa_request_due_days', '30'),
 ('retention_adult_years', '6'),
 ('retention_paediatric_until_age', '21'),
 ('retention_anchor', 'last_encounter')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
```

- [ ] **Step 2: Commit**

```bash
git add sql/sg/010_pdpa_policy_consent.sql interface/modules/custom_modules/oe-module-singapore/table.sql
git commit -m "feat(sg-pdpa): SQL for policy and consent events"
```

---

### Task 3: SQL — access requests, export, retention, breach

**Files:**
- Create: `sql/sg/011_pdpa_access_requests.sql`
- Create: `sql/sg/012_pdpa_export_retention.sql`
- Create: `sql/sg/013_pdpa_breach.sql`

- [ ] **Step 1: Write 011**

```sql
CREATE TABLE IF NOT EXISTS `sg_pdpa_request` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NULL,
  `type` VARCHAR(16) NOT NULL COMMENT 'access|correction',
  `status` VARCHAR(32) NOT NULL DEFAULT 'received',
  `received_at` DATETIME NOT NULL,
  `due_at` DATETIME NOT NULL,
  `requester_name` VARCHAR(255) NOT NULL DEFAULT '',
  `requester_contact` VARCHAR(255) NOT NULL DEFAULT '',
  `relationship` VARCHAR(64) NOT NULL DEFAULT 'self',
  `identity_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `verified_by` BIGINT NOT NULL DEFAULT 0,
  `verified_at` DATETIME NULL,
  `scope_notes` TEXT NULL,
  `correction_detail` TEXT NULL,
  `outcome_notes` TEXT NULL,
  `refusal_reason` TEXT NULL,
  `export_id` BIGINT UNSIGNED NULL,
  `assigned_to` BIGINT NOT NULL DEFAULT 0,
  `closed_at` DATETIME NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_request_status` (`status`),
  KEY `idx_sg_pdpa_request_due` (`due_at`),
  KEY `idx_sg_pdpa_request_pid` (`pid`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_request_status_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `from_status` VARCHAR(32) NOT NULL DEFAULT '',
  `to_status` VARCHAR(32) NOT NULL,
  `changed_by` BIGINT NOT NULL DEFAULT 0,
  `changed_at` DATETIME NOT NULL,
  `note` TEXT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_reqlog_req` (`request_id`)
) ENGINE=InnoDB;
```

- [ ] **Step 2: Write 012**

```sql
CREATE TABLE IF NOT EXISTS `sg_pdpa_export` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `request_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `manifest_json` TEXT NOT NULL,
  `storage_path` VARCHAR(512) NOT NULL DEFAULT '',
  `sha256` VARCHAR(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_export_pid` (`pid`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `sg_pdpa_retention_decision` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT NOT NULL,
  `action` VARCHAR(32) NOT NULL COMMENT 'hold|keep|ready_to_archive',
  `notes` TEXT NULL,
  `decided_by` BIGINT NOT NULL DEFAULT 0,
  `decided_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_retdec_pid` (`pid`)
) ENGINE=InnoDB;

-- optional hold flag on patient_data if preferred:
-- ALTER TABLE patient_data ADD COLUMN sg_pdpa_retention_hold TINYINT(1) NOT NULL DEFAULT 0;
```

- [ ] **Step 3: Write 013**

```sql
CREATE TABLE IF NOT EXISTS `sg_pdpa_breach` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL,
  `discovered_at` DATETIME NOT NULL,
  `occurred_at` DATETIME NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'open',
  `description` TEXT NOT NULL,
  `systems_affected` TEXT NULL,
  `data_categories` TEXT NULL COMMENT 'JSON array',
  `approx_individuals` INT NOT NULL DEFAULT 0,
  `cause` VARCHAR(32) NOT NULL DEFAULT 'unknown',
  `checklist_json` TEXT NOT NULL,
  `notifiable_pdpc` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `notifiable_individuals` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `notify_pdpc_by` DATETIME NULL,
  `notify_individuals_by` DATETIME NULL,
  `actions_taken` TEXT NULL,
  `lessons` TEXT NULL,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sg_pdpa_breach_status` (`status`)
) ENGINE=InnoDB;
```

- [ ] **Step 4: Commit**

```bash
git add sql/sg/011_pdpa_access_requests.sql sql/sg/012_pdpa_export_retention.sql sql/sg/013_pdpa_breach.sql
git commit -m "feat(sg-pdpa): SQL for requests, export, retention, breach"
```

---

### Task 4: Persistence repositories + Consent recorder (DB)

**Files:**
- Create: `src/Singapore/Pdpa/Policy/PolicyRepository.php`
- Create: `src/Singapore/Pdpa/Consent/ConsentRepository.php`
- Create: `src/Singapore/Pdpa/Settings/PdpaSettings.php`

**Interfaces:**
- Consumes: `ConsentService`, `Purpose`, QueryUtils / sqlQuery patterns from `ReceiptService`
- Produces:
  - `PolicyRepository::getActive(): ?array`
  - `PolicyRepository::save(array $data, int $userId): int` (deactivates others if is_active)
  - `ConsentRepository::listEvents(int $pid): array`
  - `ConsentRepository::appendEvent(array $event): int`
  - `PdpaSettings::getDueDays(): int` default 30
  - `PdpaSettings::getRetentionAdultYears(): int` etc.

- [ ] **Step 1: Implement repositories** using parameterized queries only. Match Phase 1 `ReceiptService` / `admin_settings.php` style for `sg_clinic_settings`.

- [ ] **Step 2: Commit**

```bash
git commit -m "feat(sg-pdpa): policy and consent repositories"
```

---

### Task 5: Admin UI — policy + PDPA settings

**Files:**
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_policy.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_settings.php`
- Modify: `interface/modules/custom_modules/oe-module-singapore/src/Bootstrap.php` (submenu)

**Interfaces:**
- Consumes: PolicyRepository, PdpaSettings

- [ ] **Step 1: Implement `pdpa_policy.php`**

- Auth: `admin/super` (or same as admin_settings)
- CSRF on POST
- Form: version, title, summary_text, full_url, effective_from, is_active checkbox
- List existing policies
- Disclaimer banner: xl('This tool supports your PDPA processes; it is not a legal compliance certificate.')

- [ ] **Step 2: Implement `pdpa_settings.php`**

- Fields: `pdpa_request_due_days`, `retention_adult_years`, `retention_paediatric_until_age`, `retention_anchor` (select last_encounter|patient_created)
- Do **not** expose auto_delete as true

- [ ] **Step 3: Extend Bootstrap menu**

Replace single Singapore clinic link with parent item **Singapore clinic** children:

- Clinic settings → `admin_settings.php`
- PDPA policy → `pdpa_policy.php`
- PDPA settings → `pdpa_settings.php`
- (later tasks add Requests, Retention, Breaches)

Pattern: set `$menuItem->children` array of stdClass links (see other OpenEMR modules with nested menus; if nested unsupported, add multiple sibling Admin items labeled `SG: PDPA policy` etc.).

- [ ] **Step 4: Commit**

```bash
git commit -m "feat(sg-pdpa): admin policy and settings UI"
```

---

### Task 6: Patient consent panel + registration capture

**Files:**
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_patient.php`
- Optional: thin include for demographics

**Interfaces:**
- Consumes: ConsentRepository, PolicyRepository, Purpose, ConsentService

- [ ] **Step 1: `pdpa_patient.php?pid=`**

- Show active policy summary
- Show current state table (purpose → granted/withdrawn/none)
- Form: multi-select purposes + action grant/withdraw + notes
- Marketing checkboxes **unchecked** by default
- Care purposes can default checked on first grant form only if no prior care_treatment grant
- POST appends events with `captured_by` = session user, `captured_at` = now, policy snapshot

- [ ] **Step 2: Link from patient summary**

Use patient demographics render event if available (like other modules), or document manual URL. Prefer `PatientDemographics\RenderEvent` listener in Bootstrap if low effort; else README: open PDPA panel URL.

- [ ] **Step 3: Commit**

```bash
git commit -m "feat(sg-pdpa): patient consent capture panel"
```

---

### Task 7: Access / correction request desk

**Files:**
- Create: `src/Singapore/Pdpa/Access/RequestRepository.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_requests.php`

**Interfaces:**
- Consumes: RequestDueDate, PdpaSettings
- Produces: create, update status, list overdue

- [ ] **Step 1: RequestRepository**

Methods: `create`, `find`, `listFilters`, `transitionStatus`, `logStatus`.

On create: `due_at = RequestDueDate::compute(received, PdpaSettings::getDueDays())`.

Valid transitions:

```
received → in_progress|withdrawn|refused
in_progress → fulfilled|refused|withdrawn
fulfilled|refused|withdrawn → (terminal)
```

- [ ] **Step 2: UI list + form**

- Filters: status, overdue only, type
- Create access/correction
- Edit: verify identity, change status, notes
- Overdue badge: status not terminal AND due_at < now

- [ ] **Step 3: Menu link + commit**

```bash
git commit -m "feat(sg-pdpa): access and correction request desk"
```

---

### Task 8: Export package builder

**Files:**
- Create: `src/Singapore/Pdpa/Export/ExportManifest.php`
- Create: `src/Singapore/Pdpa/Export/ExportBuilder.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_export.php`

**Interfaces:**
- Produces: `ExportBuilder::build(int $pid, ?int $requestId, int $userId): array{export_id, path, sha256, manifest}`

- [ ] **Step 1: ExportManifest**

```php
final class ExportManifest
{
    /** @return list<string> */
    public static function defaultSections(): array
    {
        return [
            'demographics',
            'consent_events',
            'encounters',
            'sg_receipts',
            'allergies',
            'medications',
            'problems',
        ];
    }
}
```

- [ ] **Step 2: ExportBuilder**

- Create temp dir under `sites/default/documents/sg_pdpa/` (ensure exists; not web-listable)
- Write `demographics.csv`, `consent_events.csv`, `encounters.csv`, etc. via SQL queries with binds
- Zip files (ZipArchive) or single combined CSV + README.txt listing inclusions/exclusions
- sha256_file zip
- Insert `sg_pdpa_export` row
- If requestId set and identity not verified → throw InvalidArgumentException
- Link export_id onto request if provided

- [ ] **Step 3: pdpa_export.php**

- GET download by export id with ACL check
- POST generate for pid + optional request_id
- Show disclaimer + section list before generate

- [ ] **Step 4: Commit**

```bash
git commit -m "feat(sg-pdpa): scoped patient data export package"
```

---

### Task 9: Retention queue

**Files:**
- Create: `src/Singapore/Pdpa/Retention/RetentionQueue.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_retention.php`

**Interfaces:**
- Consumes: RetentionPolicy, PdpaSettings
- Produces: `RetentionQueue::candidates(\DateTimeImmutable $asOf): list<array>`

- [ ] **Step 1: Implement candidate query**

Logic:

1. Load settings years/age/anchor  
2. SQL: patients with last encounter date (or reg date)  
3. PHP filter with RetentionPolicy  
4. Exclude pid with latest decision action `hold` still active OR keep within review window  
5. Simple rule: exclude if latest decision is `hold` or `keep` (keep means reviewed — re-list only after new encounter? Phase 2: exclude `hold` and `keep`; include `ready_to_archive` only if re-opened — for v1 exclude all with any decision unless action was clear and years passed again).  

**Phase 2 simple rule:** candidates = eligible by policy AND no row in `sg_pdpa_retention_decision` with action `hold` without later release. Even simpler: exclude pid if latest decision is `hold` or `keep`.

- [ ] **Step 2: UI**

- Table of candidates (pid, name, NRIC, last encounter, reason adult/paediatric)
- Actions: Hold / Keep / Ready to archive + notes
- Banner: no automatic deletion

- [ ] **Step 3: Commit**

```bash
git commit -m "feat(sg-pdpa): retention review queue without auto-delete"
```

---

### Task 10: Breach workbook

**Files:**
- Create: `src/Singapore/Pdpa/Breach/BreachRepository.php`
- Create: `interface/modules/custom_modules/oe-module-singapore/public/pdpa_breach.php`

**Interfaces:**
- Consumes: BreachChecklist
- Produces: CRUD breach; checklist_json defaults from BreachChecklist::items() as `{key: {status: na|yes|no, note: ''}}`

- [ ] **Step 1: UI list + create/edit**

- Admin ACL only
- Checklist form fields
- notifiable_pdpc / notifiable_individuals selects
- When notifiable_pdpc=yes, show guidance text: consider statutory timelines; fields notify_*_by optional date pickers (no email)
- Status workflow open → assessing → contained → closed

- [ ] **Step 2: Commit**

```bash
git commit -m "feat(sg-pdpa): data breach incident workbook"
```

---

### Task 11: Menu complete, README, smoke checklist, isolated test re-run

**Files:**
- Modify: `Bootstrap.php` — all PDPA menu entries
- Modify: `README-SG.md` — Phase 2 section + disclaimer + apply 010–013
- Create: `docs/superpowers/plans/phase2-pdpa-smoke-checklist.md`
- Modify: `interface/modules/custom_modules/oe-module-singapore/table.sql` comments

- [ ] **Step 1: README section**

Include:

- Apply SQL 010–013 after 001–004  
- Enable module  
- Configure PDPA policy before capturing consent  
- Disclaimer  
- Non-goals (NEHR, auto-notify, auto-delete)  
- Tag `8.2.0-sg.2` after smoke only  

- [ ] **Step 2: Smoke checklist**

1. Create active policy  
2. Capture care grant + marketing refuse  
3. Withdraw marketing  
4. Create access request, verify, export, fulfil  
5. Retention queue shows decision actions  
6. Create breach, complete checklist, close  
7. Confirm no delete API/button for clinical purge  

- [ ] **Step 3: Run all SG isolated tests**

```bash
php vendor/bin/phpunit -c phpunit-isolated.xml --filter "OpenEMR\\\\Tests\\\\Isolated\\\\Singapore"
```

Expected: all PASS (Phase 1 + Phase 2).

- [ ] **Step 4: Commit**

```bash
git commit -m "docs(sg-pdpa): Phase 2 enablement and smoke checklist"
```

---

## Spec coverage checklist

| Spec DoD / feature | Task |
|--------------------|------|
| Policy version + snapshot on consent | 2, 4, 5, 6 |
| Grant/withdraw; marketing not pre-checked | 1, 6 |
| Access/correction + due/overdue | 1, 3, 7 |
| Scoped export | 8 |
| Retention queue; no auto-delete | 1, 3, 9 |
| Breach + checklist + guidance | 1, 3, 10 |
| Unit tests | 1, 11 |
| Docs + disclaimer | 11 |
| 8.2.0 / module pack | Global |

## Placeholder / consistency scan

- Purpose codes match design.  
- Due days default 30.  
- Retention 6 / 21.  
- Checklist 10 items stable keys.  
- No auto-delete path in any task.

---

## Execution handoff

Plan complete and saved to `docs/superpowers/plans/2026-08-01-openemr-sg-phase2-pdpa.md`.

**Two execution options:**

1. **Subagent-Driven (recommended)** — fresh subagent per task, review between tasks  
2. **Inline Execution** — implement in this session with checkpoints  

**Which approach?**
