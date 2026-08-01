<?php

/**
 * Data breach incident workbook persistence (sg_pdpa_breach).
 *
 * Status machine:
 *   open → assessing → contained → closed
 *
 * checklist_json defaults from BreachChecklist::items() as
 *   {key: {status: na|yes|no, note: ''}}
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Breach;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use OpenEMR\Common\Database\QueryUtils;

final class BreachRepository
{
    public const STATUS_OPEN = 'open';
    public const STATUS_ASSESSING = 'assessing';
    public const STATUS_CONTAINED = 'contained';
    public const STATUS_CLOSED = 'closed';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ASSESSING,
        self::STATUS_CONTAINED,
        self::STATUS_CLOSED,
    ];

    public const CAUSE_ACCIDENTAL = 'accidental';
    public const CAUSE_MALICIOUS = 'malicious';
    public const CAUSE_UNKNOWN = 'unknown';

    /** @var list<string> */
    public const CAUSES = [
        self::CAUSE_ACCIDENTAL,
        self::CAUSE_MALICIOUS,
        self::CAUSE_UNKNOWN,
    ];

    public const NOTIFIABLE_YES = 'yes';
    public const NOTIFIABLE_NO = 'no';
    public const NOTIFIABLE_UNKNOWN = 'unknown';

    /** @var list<string> */
    public const NOTIFIABLE_VALUES = [
        self::NOTIFIABLE_YES,
        self::NOTIFIABLE_NO,
        self::NOTIFIABLE_UNKNOWN,
    ];

    /** @var list<string> */
    public const CHECKLIST_ITEM_STATUSES = ['na', 'yes', 'no'];

    /** @var list<string> */
    public const DATA_CATEGORIES = ['health', 'nric', 'contact', 'financial', 'other'];

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::STATUS_OPEN => [self::STATUS_ASSESSING],
        self::STATUS_ASSESSING => [self::STATUS_CONTAINED],
        self::STATUS_CONTAINED => [self::STATUS_CLOSED],
        self::STATUS_CLOSED => [],
    ];

    private const SELECT_COLUMNS =
        '`id`, `title`, `discovered_at`, `occurred_at`, `status`, `description`,'
        . ' `systems_affected`, `data_categories`, `approx_individuals`, `cause`,'
        . ' `checklist_json`, `notifiable_pdpc`, `notifiable_individuals`,'
        . ' `notify_pdpc_by`, `notify_individuals_by`, `actions_taken`, `lessons`,'
        . ' `created_by`, `updated_at`';

    /**
     * Default checklist map: every BreachChecklist key → {status: na, note: ''}.
     *
     * @return array<string, array{status: string, note: string}>
     */
    public static function defaultChecklist(): array
    {
        $out = [];
        foreach (array_keys(BreachChecklist::items()) as $key) {
            $out[$key] = ['status' => 'na', 'note' => ''];
        }
        return $out;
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
     * Create a breach incident. Status starts as open; checklist defaults from BreachChecklist.
     *
     * @param array{
     *   title: string,
     *   discovered_at?: string,
     *   occurred_at?: string|null,
     *   description: string,
     *   systems_affected?: string|null,
     *   data_categories?: list<string>|string|null,
     *   approx_individuals?: int|string,
     *   cause?: string,
     *   checklist?: array<string, array{status?: string, note?: string}>|string|null,
     *   notifiable_pdpc?: string,
     *   notifiable_individuals?: string,
     *   notify_pdpc_by?: string|null,
     *   notify_individuals_by?: string|null,
     *   actions_taken?: string|null,
     *   lessons?: string|null,
     *   created_by?: int|string
     * } $data
     */
    public function create(array $data): int
    {
        $title = $this->requireNonEmptyString($data, 'title', 255);
        $description = $this->requireNonEmptyString($data, 'description', 65535);

        $discoveredRaw = $this->optionalString($data, 'discovered_at', 32);
        if ($discoveredRaw === '') {
            $discoveredRaw = date('Y-m-d H:i:s');
        }
        $discoveredAt = $this->parseDateTime($discoveredRaw, 'discovered_at');

        $occurredAt = $this->optionalNullableDateTime($data, 'occurred_at');
        $systemsAffected = $this->optionalNullableText($data, 'systems_affected');
        $dataCategoriesJson = $this->encodeDataCategories($data['data_categories'] ?? null);
        $approxIndividuals = $this->optionalNonNegativeInt($data, 'approx_individuals');
        $cause = $this->normalizeCause($data['cause'] ?? self::CAUSE_UNKNOWN);
        $checklistJson = $this->encodeChecklist($data['checklist'] ?? null);
        $notifiablePdpc = $this->normalizeNotifiable($data['notifiable_pdpc'] ?? self::NOTIFIABLE_UNKNOWN);
        $notifiableIndividuals = $this->normalizeNotifiable(
            $data['notifiable_individuals'] ?? self::NOTIFIABLE_UNKNOWN
        );
        $notifyPdpcBy = $this->optionalNullableDateTime($data, 'notify_pdpc_by');
        $notifyIndividualsBy = $this->optionalNullableDateTime($data, 'notify_individuals_by');
        $actionsTaken = $this->optionalNullableText($data, 'actions_taken');
        $lessons = $this->optionalNullableText($data, 'lessons');
        $createdBy = $this->optionalNonNegativeInt($data, 'created_by');
        $updatedAt = date('Y-m-d H:i:s');
        $status = self::STATUS_OPEN;

        return (int) QueryUtils::sqlInsert(
            'INSERT INTO `sg_pdpa_breach` ('
            . '`title`, `discovered_at`, `occurred_at`, `status`, `description`,'
            . ' `systems_affected`, `data_categories`, `approx_individuals`, `cause`,'
            . ' `checklist_json`, `notifiable_pdpc`, `notifiable_individuals`,'
            . ' `notify_pdpc_by`, `notify_individuals_by`, `actions_taken`, `lessons`,'
            . ' `created_by`, `updated_at`'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $title,
                $discoveredAt->format('Y-m-d H:i:s'),
                $occurredAt?->format('Y-m-d H:i:s'),
                $status,
                $description,
                $systemsAffected,
                $dataCategoriesJson,
                $approxIndividuals,
                $cause,
                $checklistJson,
                $notifiablePdpc,
                $notifiableIndividuals,
                $notifyPdpcBy?->format('Y-m-d H:i:s'),
                $notifyIndividualsBy?->format('Y-m-d H:i:s'),
                $actionsTaken,
                $lessons,
                $createdBy,
                $updatedAt,
            ]
        );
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
            . ' FROM `sg_pdpa_breach`'
            . ' WHERE `id` = ?',
            [$id]
        );

        if ($row === false || $row === []) {
            return null;
        }

        return $row;
    }

    /**
     * List breaches with optional status filter.
     *
     * @param array{status?: string} $filters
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

        $sql = 'SELECT ' . self::SELECT_COLUMNS . ' FROM `sg_pdpa_breach`';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY `discovered_at` DESC, `id` DESC';

        /** @var list<array<string, mixed>> */
        return QueryUtils::fetchRecords($sql, $binds);
    }

    /**
     * Update breach fields (not status — use transitionStatus for workflow).
     *
     * @param array{
     *   title?: string,
     *   discovered_at?: string,
     *   occurred_at?: string|null,
     *   description?: string,
     *   systems_affected?: string|null,
     *   data_categories?: list<string>|string|null,
     *   approx_individuals?: int|string,
     *   cause?: string,
     *   checklist?: array<string, array{status?: string, note?: string}>|string|null,
     *   notifiable_pdpc?: string,
     *   notifiable_individuals?: string,
     *   notify_pdpc_by?: string|null,
     *   notify_individuals_by?: string|null,
     *   actions_taken?: string|null,
     *   lessons?: string|null
     * } $data
     */
    public function updateDetails(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive integer');
        }

        $row = $this->find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Breach not found');
        }

        $title = array_key_exists('title', $data)
            ? $this->requireNonEmptyString($data, 'title', 255)
            : (string) ($row['title'] ?? '');

        $description = array_key_exists('description', $data)
            ? $this->requireNonEmptyString($data, 'description', 65535)
            : (string) ($row['description'] ?? '');

        if (array_key_exists('discovered_at', $data)) {
            $discoveredRaw = $this->optionalString($data, 'discovered_at', 32);
            if ($discoveredRaw === '') {
                throw new InvalidArgumentException('discovered_at is required');
            }
            $discoveredAt = $this->parseDateTime($discoveredRaw, 'discovered_at');
        } else {
            $discoveredAt = $this->parseDateTime((string) ($row['discovered_at'] ?? ''), 'discovered_at');
        }

        $occurredAt = array_key_exists('occurred_at', $data)
            ? $this->optionalNullableDateTime($data, 'occurred_at')
            : $this->optionalNullableDateTimeFromValue($row['occurred_at'] ?? null, 'occurred_at');

        $systemsAffected = array_key_exists('systems_affected', $data)
            ? $this->optionalNullableText($data, 'systems_affected')
            : ($row['systems_affected'] ?? null);

        $dataCategoriesJson = array_key_exists('data_categories', $data)
            ? $this->encodeDataCategories($data['data_categories'])
            : (string) ($row['data_categories'] ?? '[]');

        $approxIndividuals = array_key_exists('approx_individuals', $data)
            ? $this->optionalNonNegativeInt($data, 'approx_individuals')
            : (int) ($row['approx_individuals'] ?? 0);

        $cause = array_key_exists('cause', $data)
            ? $this->normalizeCause($data['cause'] ?? self::CAUSE_UNKNOWN)
            : $this->normalizeCause((string) ($row['cause'] ?? self::CAUSE_UNKNOWN));

        $checklistJson = array_key_exists('checklist', $data)
            ? $this->encodeChecklist($data['checklist'])
            : (string) ($row['checklist_json'] ?? $this->encodeChecklist(null));

        $notifiablePdpc = array_key_exists('notifiable_pdpc', $data)
            ? $this->normalizeNotifiable($data['notifiable_pdpc'] ?? self::NOTIFIABLE_UNKNOWN)
            : $this->normalizeNotifiable((string) ($row['notifiable_pdpc'] ?? self::NOTIFIABLE_UNKNOWN));

        $notifiableIndividuals = array_key_exists('notifiable_individuals', $data)
            ? $this->normalizeNotifiable($data['notifiable_individuals'] ?? self::NOTIFIABLE_UNKNOWN)
            : $this->normalizeNotifiable(
                (string) ($row['notifiable_individuals'] ?? self::NOTIFIABLE_UNKNOWN)
            );

        $notifyPdpcBy = array_key_exists('notify_pdpc_by', $data)
            ? $this->optionalNullableDateTime($data, 'notify_pdpc_by')
            : $this->optionalNullableDateTimeFromValue($row['notify_pdpc_by'] ?? null, 'notify_pdpc_by');

        $notifyIndividualsBy = array_key_exists('notify_individuals_by', $data)
            ? $this->optionalNullableDateTime($data, 'notify_individuals_by')
            : $this->optionalNullableDateTimeFromValue(
                $row['notify_individuals_by'] ?? null,
                'notify_individuals_by'
            );

        $actionsTaken = array_key_exists('actions_taken', $data)
            ? $this->optionalNullableText($data, 'actions_taken')
            : ($row['actions_taken'] ?? null);

        $lessons = array_key_exists('lessons', $data)
            ? $this->optionalNullableText($data, 'lessons')
            : ($row['lessons'] ?? null);

        $updatedAt = date('Y-m-d H:i:s');

        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_pdpa_breach` SET'
            . ' `title` = ?, `discovered_at` = ?, `occurred_at` = ?, `description` = ?,'
            . ' `systems_affected` = ?, `data_categories` = ?, `approx_individuals` = ?, `cause` = ?,'
            . ' `checklist_json` = ?, `notifiable_pdpc` = ?, `notifiable_individuals` = ?,'
            . ' `notify_pdpc_by` = ?, `notify_individuals_by` = ?, `actions_taken` = ?, `lessons` = ?,'
            . ' `updated_at` = ?'
            . ' WHERE `id` = ?',
            [
                $title,
                $discoveredAt->format('Y-m-d H:i:s'),
                $occurredAt?->format('Y-m-d H:i:s'),
                $description,
                $systemsAffected,
                $dataCategoriesJson,
                $approxIndividuals,
                $cause,
                $checklistJson,
                $notifiablePdpc,
                $notifiableIndividuals,
                $notifyPdpcBy?->format('Y-m-d H:i:s'),
                $notifyIndividualsBy?->format('Y-m-d H:i:s'),
                $actionsTaken,
                $lessons,
                $updatedAt,
                $id,
            ]
        );
    }

    /**
     * Transition status per the allowed state machine (open → assessing → contained → closed).
     */
    public function transitionStatus(int $id, string $toStatus): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive integer');
        }
        $toStatus = strtolower(trim($toStatus));
        if (!in_array($toStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid target status');
        }

        $row = $this->find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Breach not found');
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

        QueryUtils::sqlStatementThrowException(
            'UPDATE `sg_pdpa_breach` SET `status` = ?, `updated_at` = ? WHERE `id` = ?',
            [$toStatus, date('Y-m-d H:i:s'), $id]
        );
    }

    /**
     * Decode checklist_json into a full map (all known keys present).
     *
     * @return array<string, array{status: string, note: string}>
     */
    public static function decodeChecklist(mixed $jsonOrArray): array
    {
        $defaults = self::defaultChecklist();
        if ($jsonOrArray === null || $jsonOrArray === '') {
            return $defaults;
        }

        if (is_string($jsonOrArray)) {
            try {
                $decoded = json_decode($jsonOrArray, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return $defaults;
            }
        } elseif (is_array($jsonOrArray)) {
            $decoded = $jsonOrArray;
        } else {
            return $defaults;
        }

        if (!is_array($decoded)) {
            return $defaults;
        }

        foreach (array_keys($defaults) as $key) {
            if (!isset($decoded[$key]) || !is_array($decoded[$key])) {
                continue;
            }
            $status = strtolower(trim((string) ($decoded[$key]['status'] ?? 'na')));
            if (!in_array($status, self::CHECKLIST_ITEM_STATUSES, true)) {
                $status = 'na';
            }
            $note = (string) ($decoded[$key]['note'] ?? '');
            $defaults[$key] = ['status' => $status, 'note' => $note];
        }

        return $defaults;
    }

    /**
     * @return list<string>
     */
    public static function decodeDataCategories(mixed $jsonOrArray): array
    {
        if ($jsonOrArray === null || $jsonOrArray === '') {
            return [];
        }
        if (is_array($jsonOrArray)) {
            $list = $jsonOrArray;
        } elseif (is_string($jsonOrArray)) {
            try {
                $decoded = json_decode($jsonOrArray, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }
            if (!is_array($decoded)) {
                return [];
            }
            $list = $decoded;
        } else {
            return [];
        }

        $out = [];
        foreach ($list as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $cat = strtolower(trim((string) $item));
            if (in_array($cat, self::DATA_CATEGORIES, true) && !in_array($cat, $out, true)) {
                $out[] = $cat;
            }
        }
        return $out;
    }

    /**
     * @param array<string, array{status?: string, note?: string}>|string|null $input
     */
    private function encodeChecklist(array|string|null $input): string
    {
        $map = self::decodeChecklist($input);
        try {
            return json_encode($map, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid checklist_json', 0, $e);
        }
    }

    /**
     * @param list<string>|string|null $input
     */
    private function encodeDataCategories(array|string|null $input): string
    {
        $list = self::decodeDataCategories($input);
        try {
            return json_encode($list, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid data_categories', 0, $e);
        }
    }

    private function normalizeCause(mixed $value): string
    {
        $cause = strtolower(trim((string) $value));
        if (!in_array($cause, self::CAUSES, true)) {
            throw new InvalidArgumentException('cause must be accidental, malicious, or unknown');
        }
        return $cause;
    }

    private function normalizeNotifiable(mixed $value): string
    {
        $v = strtolower(trim((string) $value));
        if (!in_array($v, self::NOTIFIABLE_VALUES, true)) {
            throw new InvalidArgumentException('notifiable value must be yes, no, or unknown');
        }
        return $v;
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

    /**
     * @param array<string, mixed> $data
     */
    private function optionalNullableDateTime(array $data, string $key): ?DateTimeImmutable
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_string($data[$key]) && !is_numeric($data[$key])) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        return $this->parseDateTime(trim((string) $data[$key]), $key);
    }

    private function optionalNullableDateTimeFromValue(mixed $value, string $field): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->parseDateTime(trim((string) $value), $field);
    }

    private function parseDateTime(string $raw, string $field): DateTimeImmutable
    {
        $raw = trim($raw);
        $raw = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $raw .= ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw) === 1) {
            $raw .= ':00';
        }
        try {
            return new DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new InvalidArgumentException("Invalid {$field}");
        }
    }
}
