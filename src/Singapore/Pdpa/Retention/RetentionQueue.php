<?php

/**
 * PDPA retention review candidate queue (no automatic clinical deletion).
 *
 * Loads patients with retention anchor dates, filters via RetentionPolicy +
 * PdpaSettings, and excludes pids whose latest decision is hold or keep.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Retention;

use DateTimeImmutable;
use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Singapore\Pdpa\Settings\PdpaSettings;
use OpenEMR\Singapore\Support\DbRow;

final class RetentionQueue
{
    public const ACTION_HOLD = 'hold';
    public const ACTION_KEEP = 'keep';
    public const ACTION_READY_TO_ARCHIVE = 'ready_to_archive';

    /** @var list<string> */
    public const ACTIONS = [
        self::ACTION_HOLD,
        self::ACTION_KEEP,
        self::ACTION_READY_TO_ARCHIVE,
    ];

    /**
     * Patients past retention thresholds as of $asOf, not held/kept by latest decision.
     *
     * Eligibility: adult years after anchor always required; when DOB is known,
     * paediatric until-age must also be met (longer of the two). Reason is
     * paediatric when the age threshold is strictly later than the adult threshold.
     *
     * @return list<array{
     *   pid: int,
     *   name: string,
     *   nric: string,
     *   dob: ?string,
     *   last_encounter: ?string,
     *   anchor_date: string,
     *   reason: string,
     *   latest_action: ?string
     * }>
     */
    public static function candidates(DateTimeImmutable $asOf): array
    {
        $adultYears = PdpaSettings::getRetentionAdultYears();
        $untilAge = PdpaSettings::getRetentionPaediatricUntilAge();
        $anchorMode = PdpaSettings::getRetentionAnchor();

        $exclude = self::pidsExcludedByLatestDecision();
        $rows = self::loadPatientAnchorRows();

        $asOfDay = self::startOfDay($asOf);
        $out = [];

        foreach ($rows as $row) {
            $pid = DbRow::int($row['pid'] ?? null);
            if ($pid < 1 || isset($exclude[$pid])) {
                continue;
            }

            $lastEncounterRaw = self::nullableDateString($row['last_encounter_date'] ?? null);
            $createdRaw = self::nullableDateString($row['patient_created'] ?? null);

            $anchor = self::resolveAnchor($anchorMode, $lastEncounterRaw, $createdRaw);
            if ($anchor === null) {
                continue;
            }

            $dob = self::parseDate($row['DOB'] ?? null);
            $adultOk = RetentionPolicy::isAdultEligible($anchor, $asOfDay, $adultYears);

            if ($dob !== null) {
                $paedOk = RetentionPolicy::isPaediatricEligible($dob, $asOfDay, $untilAge);
                if (!$adultOk || !$paedOk) {
                    continue;
                }
                $adultThreshold = $anchor->modify('+' . max(1, $adultYears) . ' years');
                $paedThreshold = $dob->modify('+' . max(1, $untilAge) . ' years');
                $reason = $paedThreshold > $adultThreshold ? 'paediatric' : 'adult';
            } else {
                if (!$adultOk) {
                    continue;
                }
                $reason = 'adult';
            }

            $fname = trim(DbRow::str($row['fname'] ?? null));
            $mname = trim(DbRow::str($row['mname'] ?? null));
            $lname = trim(DbRow::str($row['lname'] ?? null));
            $nameParts = array_filter([$fname, $mname, $lname], static fn (string $p): bool => $p !== '');
            $name = $nameParts !== [] ? implode(' ', $nameParts) : ('#' . $pid);

            $nric = trim(DbRow::str($row['nric'] ?? null));
            $latestActionRaw = DbRow::strOrNull($row['latest_action'] ?? null);
            $latestAction = $latestActionRaw !== null && $latestActionRaw !== ''
                ? $latestActionRaw
                : null;

            $out[] = [
                'pid' => $pid,
                'name' => $name,
                'nric' => $nric,
                'dob' => $dob?->format('Y-m-d'),
                'last_encounter' => $lastEncounterRaw,
                'anchor_date' => $anchor->format('Y-m-d'),
                'reason' => $reason,
                'latest_action' => $latestAction,
            ];
        }

        usort(
            $out,
            static function (array $a, array $b): int {
                $cmp = strcmp((string) $a['anchor_date'], (string) $b['anchor_date']);
                if ($cmp !== 0) {
                    return $cmp;
                }
                return $a['pid'] <=> $b['pid'];
            }
        );

        return $out;
    }

    /**
     * Insert a human retention decision. Never deletes clinical data.
     *
     * @return int New decision id
     */
    public static function recordDecision(
        int $pid,
        string $action,
        ?string $notes,
        int $decidedBy,
        ?DateTimeImmutable $decidedAt = null
    ): int {
        if ($pid < 1) {
            throw new InvalidArgumentException('pid must be a positive integer');
        }

        $action = strtolower(trim($action));
        if (!in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('action must be hold, keep, or ready_to_archive');
        }

        $notesTrimmed = $notes !== null ? trim($notes) : '';
        $notesValue = $notesTrimmed !== '' ? $notesTrimmed : null;
        $by = max(0, $decidedBy);
        $at = ($decidedAt ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        return (int) QueryUtils::sqlInsert(
            'INSERT INTO `sg_pdpa_retention_decision`'
            . ' (`pid`, `action`, `notes`, `decided_by`, `decided_at`)'
            . ' VALUES (?, ?, ?, ?, ?)',
            [$pid, $action, $notesValue, $by, $at]
        );
    }

    /**
     * Pids whose latest decision action is hold or keep (excluded from queue).
     *
     * @return array<int, true>
     */
    private static function pidsExcludedByLatestDecision(): array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT d.`pid`, d.`action`'
                . ' FROM `sg_pdpa_retention_decision` d'
                . ' INNER JOIN ('
                . '   SELECT `pid`, MAX(`id`) AS `max_id`'
                . '   FROM `sg_pdpa_retention_decision`'
                . '   GROUP BY `pid`'
                . ' ) latest ON latest.`max_id` = d.`id`'
                . ' WHERE d.`action` IN (?, ?)',
                [self::ACTION_HOLD, self::ACTION_KEEP]
            );
        } catch (SqlQueryException) {
            // Table may not exist yet; treat as no exclusions
            return [];
        }

        $map = [];
        foreach (DbRow::many($rows) as $row) {
            $pid = DbRow::int($row['pid'] ?? null);
            if ($pid > 0) {
                $map[$pid] = true;
            }
        }
        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function loadPatientAnchorRows(): array
    {
        $hasSgId = self::patientDataHasColumn('sg_id_number');
        $nricSelect = $hasSgId
            ? 'COALESCE(pd.`sg_id_number`, \'\') AS `nric`'
            : 'COALESCE(pd.`ss`, \'\') AS `nric`';

        $hasEncounters = self::tableExists('form_encounter');
        $lastEncSelect = $hasEncounters
            ? '(SELECT MAX(fe.`date`) FROM `form_encounter` fe WHERE fe.`pid` = pd.`pid`) AS `last_encounter_date`'
            : 'NULL AS `last_encounter_date`';

        // Optional latest decision action for UI context (ready_to_archive still listed)
        $hasDecisions = self::tableExists('sg_pdpa_retention_decision');
        $latestActionSelect = $hasDecisions
            ? '(SELECT d.`action` FROM `sg_pdpa_retention_decision` d'
            . ' WHERE d.`pid` = pd.`pid` ORDER BY d.`id` DESC LIMIT 1) AS `latest_action`'
            : 'NULL AS `latest_action`';

        try {
            return DbRow::many(QueryUtils::fetchRecords(
                'SELECT pd.`pid`, pd.`fname`, pd.`mname`, pd.`lname`, pd.`DOB`,'
                . ' pd.`date` AS `patient_created`,'
                . ' ' . $lastEncSelect . ','
                . ' ' . $nricSelect . ','
                . ' ' . $latestActionSelect
                . ' FROM `patient_data` pd'
                . ' WHERE pd.`pid` > 0'
                . ' ORDER BY pd.`pid` ASC',
                []
            ));
        } catch (SqlQueryException) {
            return [];
        }
    }

    private static function resolveAnchor(
        string $anchorMode,
        ?string $lastEncounterRaw,
        ?string $createdRaw
    ): ?DateTimeImmutable {
        if ($anchorMode === 'patient_created') {
            return self::parseDate($createdRaw);
        }

        // last_encounter with fallback to patient create date
        $fromEncounter = self::parseDate($lastEncounterRaw);
        if ($fromEncounter !== null) {
            return $fromEncounter;
        }
        return self::parseDate($createdRaw);
    }

    private static function parseDate(mixed $raw): ?DateTimeImmutable
    {
        if ($raw === null || $raw === false) {
            return null;
        }
        $s = trim(DbRow::str($raw));
        if ($s === '' || str_starts_with($s, '0000-00-00')) {
            return null;
        }
        // Normalise datetime to date for policy thresholds
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) === 1) {
            $s = $m[1];
        }
        try {
            $dt = new DateTimeImmutable($s);
            return self::startOfDay($dt);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }

    private static function nullableDateString(mixed $raw): ?string
    {
        $dt = self::parseDate($raw);
        return $dt?->format('Y-m-d');
    }

    private static function startOfDay(DateTimeImmutable $dt): DateTimeImmutable
    {
        return $dt->setTime(0, 0, 0);
    }

    private static function patientDataHasColumn(string $column): bool
    {
        try {
            $fields = QueryUtils::listTableFields('patient_data');
            return in_array($column, $fields, true);
        } catch (SqlQueryException) {
            return false;
        }
    }

    private static function tableExists(string $table): bool
    {
        if ($table === '' || str_contains($table, '`') || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }

        try {
            $rows = QueryUtils::fetchRecordsNoLog(
                'SELECT 1 AS `ok` FROM `information_schema`.`tables`'
                . ' WHERE `table_schema` = DATABASE() AND `table_name` = ? LIMIT 1',
                [$table]
            );
            return $rows !== [];
        } catch (SqlQueryException) {
            return false;
        }
    }
}
