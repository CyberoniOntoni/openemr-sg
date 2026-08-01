<?php

/**
 * Access / correction request desk persistence (sg_pdpa_request).
 *
 * Status machine:
 *   received → in_progress|withdrawn|refused
 *   in_progress → fulfilled|refused|withdrawn
 *   fulfilled|refused|withdrawn → terminal
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Pdpa\Settings\PdpaSettings;

final class RequestRepository
{
    public const TYPE_ACCESS = 'access';
    public const TYPE_CORRECTION = 'correction';

    public const STATUS_RECEIVED = 'received';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_FULFILLED = 'fulfilled';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_WITHDRAWN = 'withdrawn';

    /** @var list<string> */
    public const TYPES = [self::TYPE_ACCESS, self::TYPE_CORRECTION];

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_FULFILLED,
        self::STATUS_REFUSED,
        self::STATUS_WITHDRAWN,
    ];

    /** @var list<string> */
    public const TERMINAL_STATUSES = [
        self::STATUS_FULFILLED,
        self::STATUS_REFUSED,
        self::STATUS_WITHDRAWN,
    ];

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::STATUS_RECEIVED => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_WITHDRAWN,
            self::STATUS_REFUSED,
        ],
        self::STATUS_IN_PROGRESS => [
            self::STATUS_FULFILLED,
            self::STATUS_REFUSED,
            self::STATUS_WITHDRAWN,
        ],
        self::STATUS_FULFILLED => [],
        self::STATUS_REFUSED => [],
        self::STATUS_WITHDRAWN => [],
    ];

    private const SELECT_COLUMNS =
        '`id`, `pid`, `type`, `status`, `received_at`, `due_at`,'
        . ' `requester_name`, `requester_contact`, `relationship`,'
        . ' `identity_verified`, `verified_by`, `verified_at`,'
        . ' `scope_notes`, `correction_detail`, `outcome_notes`, `refusal_reason`,'
        . ' `export_id`, `assigned_to`, `closed_at`, `created_by`';

    /**
     * Create a request. Status starts as received; due_at from RequestDueDate + PdpaSettings.
     *
     * @param array{
     *   pid?: int|string|null,
     *   type: string,
     *   received_at?: string,
     *   requester_name?: string,
     *   requester_contact?: string,
     *   relationship?: string,
     *   scope_notes?: string|null,
     *   correction_detail?: string|null,
     *   assigned_to?: int|string,
     *   created_by?: int|string
     * } $data
     */
    public function create(array $data): int
    {
        $type = strtolower($this->requireNonEmptyString($data, 'type', 16));
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('type must be access or correction');
        }

        $pid = $this->optionalNullableInt($data, 'pid');
        $receivedAtRaw = $this->optionalString($data, 'received_at', 32);
        if ($receivedAtRaw === '') {
            $receivedAtRaw = date('Y-m-d H:i:s');
        }
        $receivedAt = $this->parseDateTime($receivedAtRaw, 'received_at');
        $dueAt = RequestDueDate::compute($receivedAt, PdpaSettings::getDueDays());

        $requesterName = $this->optionalString($data, 'requester_name', 255);
        $requesterContact = $this->optionalString($data, 'requester_contact', 255);
        $relationship = $this->optionalString($data, 'relationship', 64);
        if ($relationship === '') {
            $relationship = 'self';
        }
        $scopeNotes = $this->optionalNullableText($data, 'scope_notes');
        $correctionDetail = $this->optionalNullableText($data, 'correction_detail');
        $assignedTo = $this->optionalNonNegativeInt($data, 'assigned_to');
        $createdBy = $this->optionalNonNegativeInt($data, 'created_by');

        $status = self::STATUS_RECEIVED;
        $receivedAtSql = $receivedAt->format('Y-m-d H:i:s');
        $dueAtSql = $dueAt->format('Y-m-d H:i:s');

        return QueryUtils::inTransaction(function () use (
            $pid,
            $type,
            $status,
            $receivedAtSql,
            $dueAtSql,
            $requesterName,
            $requesterContact,
            $relationship,
            $scopeNotes,
            $correctionDetail,
            $assignedTo,
            $createdBy
        ): int {
            $id = (int) QueryUtils::sqlInsert(
                'INSERT INTO `sg_pdpa_request` ('
                . '`pid`, `type`, `status`, `received_at`, `due_at`,'
                . ' `requester_name`, `requester_contact`, `relationship`,'
                . ' `scope_notes`, `correction_detail`, `assigned_to`, `created_by`'
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $pid,
                    $type,
                    $status,
                    $receivedAtSql,
                    $dueAtSql,
                    $requesterName,
                    $requesterContact,
                    $relationship,
                    $scopeNotes,
                    $correctionDetail,
                    $assignedTo,
                    $createdBy,
                ]
            );

            $this->logStatus($id, '', $status, $createdBy, 'Request created');

            return $id;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive integer');
        }

        $row = QueryUtils::querySingleRow(
            'SELECT ' . self::SELECT_COLUMNS
            . ' FROM `sg_pdpa_request`'
            . ' WHERE `id` = ?',
            [$id]
        );

        if ($row === false || $row === []) {
            return null;
        }

        return $row;
    }

    /**
     * List requests with optional filters.
     *
     * @param array{
     *   status?: string,
     *   type?: string,
     *   overdue?: bool|int|string,
     *   pid?: int|string
     * } $filters
     * @return list<array<string, mixed>>
     */
    public function listFilters(array $filters = []): array
    {
        $where = [];
        $binds = [];

        if (isset($filters['status']) && is_string($filters['status']) && $filters['status'] !== '') {
            $status = strtolower(trim($filters['status']));
            if (!in_array($status, self::STATUSES, true)) {
                throw new InvalidArgumentException('Invalid status filter');
            }
            $where[] = '`status` = ?';
            $binds[] = $status;
        }

        if (isset($filters['type']) && is_string($filters['type']) && $filters['type'] !== '') {
            $type = strtolower(trim($filters['type']));
            if (!in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException('Invalid type filter');
            }
            $where[] = '`type` = ?';
            $binds[] = $type;
        }

        if (isset($filters['pid']) && $filters['pid'] !== '' && $filters['pid'] !== null) {
            if (!is_numeric($filters['pid'])) {
                throw new InvalidArgumentException('Invalid pid filter');
            }
            $pid = (int) $filters['pid'];
            if ($pid > 0) {
                $where[] = '`pid` = ?';
                $binds[] = $pid;
            }
        }

        $overdue = $this->toBoolFlag($filters['overdue'] ?? false);
        if ($overdue === 1) {
            $placeholders = implode(',', array_fill(0, count(self::TERMINAL_STATUSES), '?'));
            $where[] = '`status` NOT IN (' . $placeholders . ')';
            foreach (self::TERMINAL_STATUSES as $terminal) {
                $binds[] = $terminal;
            }
            $where[] = '`due_at` < ?';
            $binds[] = date('Y-m-d H:i:s');
        }

        $sql = 'SELECT ' . self::SELECT_COLUMNS . ' FROM `sg_pdpa_request`';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY `due_at` ASC, `id` DESC';

        /** @var list<array<string, mixed>> */
        return QueryUtils::fetchRecords($sql, $binds);
    }

    /**
     * Transition request status per the allowed state machine and append a status log.
     * Terminal statuses set closed_at when not already set.
     */
    public function transitionStatus(int $id, string $toStatus, int $changedBy, ?string $note = null): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive integer');
        }
        $toStatus = strtolower(trim($toStatus));
        if (!in_array($toStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid target status');
        }
        $changedBy = max(0, $changedBy);

        QueryUtils::inTransaction(function () use ($id, $toStatus, $changedBy, $note): void {
            $row = $this->find($id);
            if ($row === null) {
                throw new InvalidArgumentException('Request not found');
            }

            $fromStatus = strtolower((string) ($row['status'] ?? ''));
            if ($fromStatus === $toStatus) {
                return;
            }

            $allowed = self::TRANSITIONS[$fromStatus] ?? [];
            if (!in_array($toStatus, $allowed, true)) {
                throw new InvalidArgumentException(
                    "Invalid status transition from {$fromStatus} to {$toStatus}"
                );
            }

            $closedAt = null;
            if (in_array($toStatus, self::TERMINAL_STATUSES, true)) {
                $existingClosed = $row['closed_at'] ?? null;
                if ($existingClosed === null || $existingClosed === '') {
                    $closedAt = date('Y-m-d H:i:s');
                } else {
                    $closedAt = (string) $existingClosed;
                }
            }

            if ($closedAt !== null) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `sg_pdpa_request` SET `status` = ?, `closed_at` = ? WHERE `id` = ?',
                    [$toStatus, $closedAt, $id]
                );
            } else {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `sg_pdpa_request` SET `status` = ?, `closed_at` = NULL WHERE `id` = ?',
                    [$toStatus, $id]
                );
            }

            $this->logStatus($id, $fromStatus, $toStatus, $changedBy, $note);
        });
    }

    /**
     * Append a row to sg_pdpa_request_status_log.
     */
    public function logStatus(
        int $requestId,
        string $fromStatus,
        string $toStatus,
        int $changedBy,
        ?string $note = null
    ): void {
        if ($requestId < 1) {
            throw new InvalidArgumentException('request_id must be a positive integer');
        }
        $toStatus = trim($toStatus);
        if ($toStatus === '' || strlen($toStatus) > 32) {
            throw new InvalidArgumentException('Invalid to_status');
        }
        $fromStatus = trim($fromStatus);
        if (strlen($fromStatus) > 32) {
            throw new InvalidArgumentException('Invalid from_status');
        }

        QueryUtils::sqlInsert(
            'INSERT INTO `sg_pdpa_request_status_log` ('
            . '`request_id`, `from_status`, `to_status`, `changed_by`, `changed_at`, `note`'
            . ') VALUES (?, ?, ?, ?, ?, ?)',
            [
                $requestId,
                $fromStatus,
                $toStatus,
                max(0, $changedBy),
                date('Y-m-d H:i:s'),
                $note,
            ]
        );
    }

    /**
     * Update identity verification and note fields (not status — use transitionStatus).
     *
     * @param array{
     *   pid?: int|string|null,
     *   requester_name?: string,
     *   requester_contact?: string,
     *   relationship?: string,
     *   identity_verified?: int|bool|string,
     *   scope_notes?: string|null,
     *   correction_detail?: string|null,
     *   outcome_notes?: string|null,
     *   refusal_reason?: string|null,
     *   assigned_to?: int|string
     * } $data
     */
    public function updateDetails(int $id, array $data, int $userId): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive integer');
        }

        $row = $this->find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Request not found');
        }

        $pid = array_key_exists('pid', $data)
            ? $this->optionalNullableInt($data, 'pid')
            : ($row['pid'] !== null && $row['pid'] !== '' ? (int) $row['pid'] : null);

        $requesterName = array_key_exists('requester_name', $data)
            ? $this->optionalString($data, 'requester_name', 255)
            : (string) ($row['requester_name'] ?? '');

        $requesterContact = array_key_exists('requester_contact', $data)
            ? $this->optionalString($data, 'requester_contact', 255)
            : (string) ($row['requester_contact'] ?? '');

        $relationship = array_key_exists('relationship', $data)
            ? $this->optionalString($data, 'relationship', 64)
            : (string) ($row['relationship'] ?? 'self');
        if ($relationship === '') {
            $relationship = 'self';
        }

        $identityVerified = array_key_exists('identity_verified', $data)
            ? $this->toBoolFlag($data['identity_verified'])
            : (int) ($row['identity_verified'] ?? 0);

        $verifiedBy = (int) ($row['verified_by'] ?? 0);
        $verifiedAt = $row['verified_at'] ?? null;
        $wasVerified = (int) ($row['identity_verified'] ?? 0) === 1;
        if ($identityVerified === 1 && !$wasVerified) {
            $verifiedBy = max(0, $userId);
            $verifiedAt = date('Y-m-d H:i:s');
        } elseif ($identityVerified === 0) {
            $verifiedBy = 0;
            $verifiedAt = null;
        }

        $scopeNotes = array_key_exists('scope_notes', $data)
            ? $this->optionalNullableText($data, 'scope_notes')
            : ($row['scope_notes'] ?? null);

        $correctionDetail = array_key_exists('correction_detail', $data)
            ? $this->optionalNullableText($data, 'correction_detail')
            : ($row['correction_detail'] ?? null);

        $outcomeNotes = array_key_exists('outcome_notes', $data)
            ? $this->optionalNullableText($data, 'outcome_notes')
            : ($row['outcome_notes'] ?? null);

        $refusalReason = array_key_exists('refusal_reason', $data)
            ? $this->optionalNullableText($data, 'refusal_reason')
            : ($row['refusal_reason'] ?? null);

        $assignedTo = array_key_exists('assigned_to', $data)
            ? $this->optionalNonNegativeInt($data, 'assigned_to')
            : (int) ($row['assigned_to'] ?? 0);

        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_pdpa_request` SET'
            . ' `pid` = ?, `requester_name` = ?, `requester_contact` = ?, `relationship` = ?,'
            . ' `identity_verified` = ?, `verified_by` = ?, `verified_at` = ?,'
            . ' `scope_notes` = ?, `correction_detail` = ?, `outcome_notes` = ?,'
            . ' `refusal_reason` = ?, `assigned_to` = ?'
            . ' WHERE `id` = ?',
            [
                $pid,
                $requesterName,
                $requesterContact,
                $relationship,
                $identityVerified,
                $verifiedBy,
                $verifiedAt,
                $scopeNotes,
                $correctionDetail,
                $outcomeNotes,
                $refusalReason,
                $assignedTo,
                $id,
            ]
        );
    }

    /**
     * Status log rows newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listStatusLog(int $requestId): array
    {
        if ($requestId < 1) {
            throw new InvalidArgumentException('request_id must be a positive integer');
        }

        /** @var list<array<string, mixed>> */
        return QueryUtils::fetchRecords(
            'SELECT `id`, `request_id`, `from_status`, `to_status`, `changed_by`, `changed_at`, `note`'
            . ' FROM `sg_pdpa_request_status_log`'
            . ' WHERE `request_id` = ?'
            . ' ORDER BY `changed_at` DESC, `id` DESC',
            [$requestId]
        );
    }

    public static function isTerminal(string $status): bool
    {
        return in_array(strtolower(trim($status)), self::TERMINAL_STATUSES, true);
    }

    public static function isOverdue(string $status, string $dueAt, ?DateTimeImmutable $now = null): bool
    {
        if (self::isTerminal($status)) {
            return false;
        }
        $now ??= new DateTimeImmutable('now');
        try {
            $due = new DateTimeImmutable($dueAt);
        } catch (\Throwable) {
            return false;
        }
        return $due < $now;
    }

    /**
     * @return list<string>
     */
    public static function allowedTransitions(string $fromStatus): array
    {
        $fromStatus = strtolower(trim($fromStatus));
        return self::TRANSITIONS[$fromStatus] ?? [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireNonEmptyString(array $data, string $key, int $maxLen): string
    {
        $raw = $data[$key] ?? null;
        if (!is_string($raw) && !is_numeric($raw)) {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        $value = trim((string) $raw);
        if ($value === '' || strlen($value) > $maxLen) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalString(array $data, string $key, int $maxLen): string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return '';
        }
        $raw = $data[$key];
        if (!is_string($raw) && !is_numeric($raw)) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = trim((string) $raw);
        if (strlen($value) > $maxLen) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalNullableText(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        $raw = $data[$key];
        if (!is_string($raw) && !is_numeric($raw)) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = (string) $raw;
        if (trim($value) === '') {
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalNullableInt(array $data, string $key): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key])) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = (int) $data[$key];
        if ($value < 1) {
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalNonNegativeInt(array $data, string $key): int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return 0;
        }
        if (!is_numeric($data[$key])) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = (int) $data[$key];
        if ($value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer");
        }
        return $value;
    }

    private function parseDateTime(string $raw, string $field): DateTimeImmutable
    {
        $raw = trim($raw);
        // Accept YYYY-MM-DD or YYYY-MM-DD HH:MM:SS
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $raw .= ' 00:00:00';
        }
        try {
            $dt = new DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new InvalidArgumentException("Invalid {$field}");
        }
        return $dt;
    }

    private function toBoolFlag(mixed $value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0 ? 1 : 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return 1;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return 0;
            }
        }
        return empty($value) ? 0 : 1;
    }
}
