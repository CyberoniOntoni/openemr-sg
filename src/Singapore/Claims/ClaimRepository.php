<?php

/**
 * Persistence for SG scheme claim episodes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Support\DbRow;
use RuntimeException;

final class ClaimRepository
{
    private const CLAIM_SELECT = 'c.`id`, c.`claim_no`, c.`pid`, c.`encounter`, c.`scheme_type`,'
        . ' c.`visit_class`, c.`visit_date`, c.`status`,'
        . ' c.`total_charge`, c.`scheme_amount`, c.`patient_amount`, c.`write_off`,'
        . ' c.`suggested_scheme_amount`, c.`subsidy_override_reason`,'
        . ' c.`patient_receipt_id`, c.`patient_settled_at`,'
        . ' c.`scheme_received_amount`, c.`scheme_recon_notes`, c.`scheme_settled_at`,'
        . ' c.`diagnosis_notes`, c.`external_ref`, c.`pack_export_id`,'
        . ' c.`medisave_mcaf_on_file`, c.`medisave_withdraw_amount`,'
        . ' c.`void_reason`, c.`supersedes_claim_id`,'
        . ' c.`created_by`, c.`created_at`, c.`updated_by`, c.`updated_at`';

    /**
     * Allocate next claim_no under row lock (call inside transaction).
     */
    public function lockAndNextClaimNo(): string
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `setting_key`, `setting_value` FROM `sg_clinic_settings`'
            . ' WHERE `setting_key` IN (?, ?) FOR UPDATE',
            ['claim_next_seq', 'claim_prefix']
        );
        $settings = [];
        foreach (DbRow::many($rows) as $row) {
            $settings[DbRow::str($row['setting_key'] ?? null)] = DbRow::str($row['setting_value'] ?? null);
        }
        $seq = (int) ($settings['claim_next_seq'] ?? 0);
        if ($seq < 1) {
            throw new RuntimeException('Invalid claim_next_seq in sg_clinic_settings');
        }
        $prefix = $settings['claim_prefix'] ?? 'CLM';
        $claimNo = ClaimNumber::format($prefix, $seq);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_clinic_settings` SET `setting_value` = ? WHERE `setting_key` = ?',
            [(string) ($seq + 1), 'claim_next_seq']
        );
        return $claimNo;
    }

    /**
     * @param array<string, mixed> $claim
     * @param array<string, mixed>|null $eligibility
     * @param list<array<string, mixed>> $lines
     */
    public function insertDraft(array $claim, ?array $eligibility, array $lines): int
    {
        $id = (int) QueryUtils::sqlInsert(
            'INSERT INTO `sg_claim` ('
            . '`claim_no`, `pid`, `encounter`, `scheme_type`, `visit_class`, `visit_date`, `status`,'
            . ' `total_charge`, `scheme_amount`, `patient_amount`, `write_off`,'
            . ' `suggested_scheme_amount`, `subsidy_override_reason`,'
            . ' `diagnosis_notes`, `supersedes_claim_id`,'
            . ' `created_by`, `created_at`, `updated_by`, `updated_at`'
            . ') VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $claim['claim_no'],
                $claim['pid'],
                $claim['encounter'],
                $claim['scheme_type'],
                $claim['visit_class'],
                $claim['visit_date'],
                $claim['status'],
                $claim['total_charge'],
                $claim['scheme_amount'],
                $claim['patient_amount'],
                $claim['write_off'],
                $claim['suggested_scheme_amount'],
                $claim['subsidy_override_reason'],
                $claim['diagnosis_notes'],
                $claim['supersedes_claim_id'],
                $claim['created_by'],
                $claim['created_at'],
                $claim['updated_by'],
                $claim['updated_at'],
            ]
        );

        if ($eligibility !== null) {
            $this->upsertEligibility($id, $eligibility);
        }
        $this->replaceLines($id, $lines);
        return $id;
    }

    /**
     * @param array<string, mixed> $claim
     * @param array<string, mixed>|null $eligibility
     * @param list<array<string, mixed>> $lines
     */
    public function updateDraft(int $id, array $claim, ?array $eligibility, array $lines): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET'
            . ' `visit_class` = ?, `visit_date` = ?,'
            . ' `total_charge` = ?, `scheme_amount` = ?, `patient_amount` = ?, `write_off` = ?,'
            . ' `suggested_scheme_amount` = ?, `subsidy_override_reason` = ?,'
            . ' `diagnosis_notes` = ?, `updated_by` = ?, `updated_at` = ?'
            . ' WHERE `id` = ? AND `status` = ?',
            [
                $claim['visit_class'],
                $claim['visit_date'],
                $claim['total_charge'],
                $claim['scheme_amount'],
                $claim['patient_amount'],
                $claim['write_off'],
                $claim['suggested_scheme_amount'],
                $claim['subsidy_override_reason'],
                $claim['diagnosis_notes'],
                $claim['updated_by'],
                $claim['updated_at'],
                $id,
                ClaimStatus::DRAFT,
            ]
        );
        if ($eligibility !== null) {
            $this->upsertEligibility($id, $eligibility);
        }
        $this->replaceLines($id, $lines);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getById(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $row = DbRow::one(QueryUtils::querySingleRow(
            'SELECT ' . self::CLAIM_SELECT . ' FROM `sg_claim` c WHERE c.`id` = ?',
            [$id]
        ));
        if ($row === null) {
            return null;
        }
        $row['eligibility'] = $this->getEligibility($id);
        $row['lines'] = $this->getLines($id);
        return $row;
    }

    /**
     * Non-void claim for pid/encounter/scheme (optional FOR UPDATE).
     *
     * @return array<string, mixed>|null
     */
    public function findActiveByEncounterScheme(
        int $pid,
        int $encounter,
        string $scheme,
        bool $forUpdate = false
    ): ?array {
        $sql = 'SELECT ' . self::CLAIM_SELECT
            . ' FROM `sg_claim` c'
            . ' WHERE c.`pid` = ? AND c.`encounter` = ? AND c.`scheme_type` = ?'
            . " AND c.`status` <> '" . ClaimStatus::VOID . "'"
            . ' LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        return DbRow::one(QueryUtils::querySingleRow($sql, [$pid, $encounter, $scheme]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listByEncounter(int $pid, int $encounter): array
    {
        return DbRow::many(QueryUtils::fetchRecords(
            'SELECT ' . self::CLAIM_SELECT
            . ' FROM `sg_claim` c WHERE c.`pid` = ? AND c.`encounter` = ? ORDER BY c.`id` ASC',
            [$pid, $encounter]
        ));
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters = []): array
    {
        $where = ['1=1'];
        $binds = [];

        $status = DbRow::str($filters['status'] ?? null);
        if ($status !== '') {
            $where[] = 'c.`status` = ?';
            $binds[] = $status;
        }
        $scheme = DbRow::str($filters['scheme_type'] ?? null);
        if ($scheme !== '') {
            $where[] = 'c.`scheme_type` = ?';
            $binds[] = $scheme;
        }
        if (isset($filters['pid']) && $filters['pid'] !== '' && $filters['pid'] !== null) {
            $where[] = 'c.`pid` = ?';
            $binds[] = DbRow::int($filters['pid']);
        }
        $dateFrom = DbRow::str($filters['date_from'] ?? null);
        if ($dateFrom !== '') {
            $where[] = 'c.`visit_date` >= ?';
            $binds[] = $dateFrom;
        }
        $dateTo = DbRow::str($filters['date_to'] ?? null);
        if ($dateTo !== '') {
            $where[] = 'c.`visit_date` <= ?';
            $binds[] = $dateTo;
        }
        if (!empty($filters['patient_unpaid'])) {
            $where[] = 'c.`patient_amount` > 0 AND c.`patient_settled_at` IS NULL'
                . " AND c.`status` <> '" . ClaimStatus::VOID . "'";
        }

        $sql = 'SELECT ' . self::CLAIM_SELECT
            . ' FROM `sg_claim` c WHERE ' . implode(' AND ', $where)
            . ' ORDER BY c.`visit_date` DESC, c.`id` DESC';
        return DbRow::many(QueryUtils::fetchRecords($sql, $binds));
    }

    public function appendStatusLog(
        int $claimId,
        ?string $from,
        string $to,
        int $userId,
        string $notes = ''
    ): void {
        QueryUtils::sqlInsert(
            'INSERT INTO `sg_claim_status_log`'
            . ' (`claim_id`, `from_status`, `to_status`, `changed_by`, `changed_at`, `notes`)'
            . ' VALUES (?,?,?,?,?,?)',
            [$claimId, $from, $to, $userId, date('Y-m-d H:i:s'), $notes !== '' ? $notes : null]
        );
    }

    public function setStatus(int $claimId, string $status, int $userId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET `status` = ?, `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [$status, $userId, date('Y-m-d H:i:s'), $claimId]
        );
    }

    public function setVoid(int $claimId, string $reason, int $userId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET `status` = ?, `void_reason` = ?, `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [ClaimStatus::VOID, $reason, $userId, date('Y-m-d H:i:s'), $claimId]
        );
    }

    public function setPatientSettlement(int $claimId, ?int $receiptId, ?string $at, int $userId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET `patient_receipt_id` = ?, `patient_settled_at` = ?,'
            . ' `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [$receiptId, $at, $userId, date('Y-m-d H:i:s'), $claimId]
        );
    }

    /**
     * @param array{scheme_received_amount: float|null, scheme_recon_notes: ?string, scheme_settled_at: ?string, status: string} $recon
     */
    public function setSchemeRecon(int $claimId, array $recon, int $userId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET'
            . ' `scheme_received_amount` = ?, `scheme_recon_notes` = ?, `scheme_settled_at` = ?,'
            . ' `status` = ?, `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [
                $recon['scheme_received_amount'],
                $recon['scheme_recon_notes'],
                $recon['scheme_settled_at'],
                $recon['status'],
                $userId,
                date('Y-m-d H:i:s'),
                $claimId,
            ]
        );
    }

    public function setMoneyAndSuggested(
        int $claimId,
        float $total,
        float $scheme,
        float $patient,
        float $writeOff,
        ?float $suggested,
        ?string $overrideReason,
        int $userId
    ): void {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_claim` SET'
            . ' `total_charge` = ?, `scheme_amount` = ?, `patient_amount` = ?, `write_off` = ?,'
            . ' `suggested_scheme_amount` = ?, `subsidy_override_reason` = ?,'
            . ' `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [
                $total,
                $scheme,
                $patient,
                $writeOff,
                $suggested,
                $overrideReason,
                $userId,
                date('Y-m-d H:i:s'),
                $claimId,
            ]
        );
    }

    public function getSetting(string $key, string $default = ''): string
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `setting_value` FROM `sg_clinic_settings` WHERE `setting_key` = ?',
            [$key]
        );
        if ($row === false || $row === [] || !is_array($row)) {
            return $default;
        }
        return DbRow::str($row['setting_value'] ?? null, $default);
    }

    public function claimsEnabled(): bool
    {
        return $this->getSetting('claims_enabled', '1') === '1';
    }

    /**
     * Consent mode: 0 off, 1 warn, 2 block.
     */
    public function consentMode(): int
    {
        return max(0, min(2, (int) $this->getSetting('claims_require_billing_admin_consent', '1')));
    }

    /**
     * @return list<array{card_tier: string, visit_class: string, max_per_visit: ?float, max_per_year: ?float, effective_from: string}>
     */
    public function listChasRates(): array
    {
        $rows = DbRow::many(QueryUtils::fetchRecords(
            'SELECT `card_tier`, `visit_class`, `max_per_visit`, `max_per_year`, `effective_from`'
            . ' FROM `sg_chas_subsidy_rate` ORDER BY `effective_from` ASC, `id` ASC',
            []
        ));
        $out = [];
        foreach ($rows as $row) {
            $maxVisit = $row['max_per_visit'] ?? null;
            $maxYear = $row['max_per_year'] ?? null;
            $out[] = [
                'card_tier' => DbRow::str($row['card_tier'] ?? null),
                'visit_class' => DbRow::str($row['visit_class'] ?? null),
                'max_per_visit' => $maxVisit === null || $maxVisit === '' ? null : (float) $maxVisit,
                'max_per_year' => $maxYear === null || $maxYear === '' ? null : (float) $maxYear,
                'effective_from' => DbRow::str($row['effective_from'] ?? null, '1970-01-01'),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $eligibility
     */
    private function upsertEligibility(int $claimId, array $eligibility): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `sg_claim_eligibility` ('
            . '`claim_id`, `card_tier`, `is_pg`, `is_mg`, `card_last4`,'
            . ' `staff_asserted_cap_ok`, `staff_remaining_cap_notes`, `snapshot_json`,'
            . ' `captured_by`, `captured_at`'
            . ') VALUES (?,?,?,?,?,?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `card_tier` = VALUES(`card_tier`),'
            . ' `is_pg` = VALUES(`is_pg`),'
            . ' `is_mg` = VALUES(`is_mg`),'
            . ' `card_last4` = VALUES(`card_last4`),'
            . ' `staff_asserted_cap_ok` = VALUES(`staff_asserted_cap_ok`),'
            . ' `staff_remaining_cap_notes` = VALUES(`staff_remaining_cap_notes`),'
            . ' `snapshot_json` = VALUES(`snapshot_json`),'
            . ' `captured_by` = VALUES(`captured_by`),'
            . ' `captured_at` = VALUES(`captured_at`)',
            [
                $claimId,
                $eligibility['card_tier'],
                $eligibility['is_pg'],
                $eligibility['is_mg'],
                $eligibility['card_last4'],
                $eligibility['staff_asserted_cap_ok'],
                $eligibility['staff_remaining_cap_notes'],
                $eligibility['snapshot_json'],
                $eligibility['captured_by'],
                $eligibility['captured_at'],
            ]
        );
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function replaceLines(int $claimId, array $lines): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `sg_claim_line` WHERE `claim_id` = ?',
            [$claimId]
        );
        $lineNo = 1;
        foreach ($lines as $line) {
            $qty = (float) ($line['qty'] ?? 1);
            $unit = (float) ($line['unit_amount'] ?? 0);
            $total = isset($line['line_total'])
                ? (float) $line['line_total']
                : MoneySplit::roundMoney($qty * $unit);
            QueryUtils::sqlInsert(
                'INSERT INTO `sg_claim_line` ('
                . '`claim_id`, `line_no`, `code`, `description`, `qty`, `unit_amount`, `line_total`, `billing_id`'
                . ') VALUES (?,?,?,?,?,?,?,?)',
                [
                    $claimId,
                    $lineNo,
                    $line['code'] ?? null,
                    (string) ($line['description'] ?? ''),
                    $qty,
                    $unit,
                    $total,
                    isset($line['billing_id']) ? (int) $line['billing_id'] : null,
                ]
            );
            $lineNo++;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getEligibility(int $claimId): ?array
    {
        return DbRow::one(QueryUtils::querySingleRow(
            'SELECT `claim_id`, `card_tier`, `is_pg`, `is_mg`, `card_last4`,'
            . ' `staff_asserted_cap_ok`, `staff_remaining_cap_notes`, `snapshot_json`,'
            . ' `captured_by`, `captured_at`'
            . ' FROM `sg_claim_eligibility` WHERE `claim_id` = ?',
            [$claimId]
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getLines(int $claimId): array
    {
        return DbRow::many(QueryUtils::fetchRecords(
            'SELECT `id`, `claim_id`, `line_no`, `code`, `description`,'
            . ' `qty`, `unit_amount`, `line_total`, `billing_id`'
            . ' FROM `sg_claim_line` WHERE `claim_id` = ? ORDER BY `line_no` ASC',
            [$claimId]
        ));
    }
}
