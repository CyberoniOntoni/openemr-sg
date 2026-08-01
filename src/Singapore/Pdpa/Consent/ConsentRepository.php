<?php

/**
 * Append-only consent event store (sg_pdpa_consent_event).
 *
 * Current purpose state is derived via ConsentService::currentState() over
 * listEvents() results — never mutate prior rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Consent;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Support\DbRow;

final class ConsentRepository
{
    private const ACTIONS = ['grant', 'withdraw', 'refuse'];

    /**
     * List all consent events for a patient in chronological order
     * (captured_at ASC, id ASC) for ConsentService::currentState().
     *
     * @return list<array<string, mixed>>
     */
    public function listEvents(int $pid): array
    {
        if ($pid < 1) {
            throw new InvalidArgumentException('pid must be a positive integer');
        }

        return DbRow::many(QueryUtils::fetchRecords(
            'SELECT `id`, `pid`, `purpose_code`, `action`, `policy_id`, `policy_version`,'
            . ' `channel`, `captured_by`, `captured_at`, `notes`, `source`'
            . ' FROM `sg_pdpa_consent_event`'
            . ' WHERE `pid` = ?'
            . ' ORDER BY `captured_at` ASC, `id` ASC',
            [$pid]
        ));
    }

    /**
     * Append a consent event. Never updates existing rows.
     *
     * @param array{
     *   pid: int|string,
     *   purpose_code: string,
     *   action: string,
     *   policy_id?: int|string|null,
     *   policy_version?: string,
     *   channel?: string,
     *   captured_by?: int|string,
     *   captured_at?: string,
     *   notes?: string|null,
     *   source?: string
     * } $event
     */
    public function appendEvent(array $event): int
    {
        $pid = $this->requirePositiveInt($event, 'pid');
        $purposeCode = $this->requireNonEmptyString($event, 'purpose_code', 64);
        $action = strtolower($this->requireNonEmptyString($event, 'action', 16));
        if (!in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('action must be grant, withdraw, or refuse');
        }

        $policyId = $this->optionalNullableInt($event, 'policy_id');
        $policyVersion = $this->optionalString($event, 'policy_version', 64);
        $channel = $this->optionalString($event, 'channel', 32);
        if ($channel === '') {
            $channel = 'in_person';
        }
        $capturedBy = $this->optionalNonNegativeInt($event, 'captured_by');
        $capturedAt = $this->optionalString($event, 'captured_at', 32);
        if ($capturedAt === '') {
            $capturedAt = date('Y-m-d H:i:s');
        }
        $notes = null;
        if (array_key_exists('notes', $event) && is_string($event['notes'])) {
            $notes = $event['notes'];
        } elseif (array_key_exists('notes', $event) && $event['notes'] !== null) {
            $notes = (string) $event['notes'];
        }
        $source = $this->optionalString($event, 'source', 32);
        if ($source === '') {
            $source = 'admin';
        }

        return (int) QueryUtils::sqlInsert(
            'INSERT INTO `sg_pdpa_consent_event` ('
            . '`pid`, `purpose_code`, `action`, `policy_id`, `policy_version`,'
            . ' `channel`, `captured_by`, `captured_at`, `notes`, `source`'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $pid,
                $purposeCode,
                $action,
                $policyId,
                $policyVersion,
                $channel,
                $capturedBy,
                $capturedAt,
                $notes,
                $source,
            ]
        );
    }

    /**
     * @param array<string, mixed> $event
     */
    private function requirePositiveInt(array $event, string $key): int
    {
        if (!isset($event[$key]) || !is_numeric($event[$key])) {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        $value = (int) $event[$key];
        if ($value < 1) {
            throw new InvalidArgumentException("{$key} must be a positive integer");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function optionalNonNegativeInt(array $event, string $key): int
    {
        if (!array_key_exists($key, $event) || $event[$key] === null || $event[$key] === '') {
            return 0;
        }
        if (!is_numeric($event[$key])) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = (int) $event[$key];
        if ($value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function optionalNullableInt(array $event, string $key): ?int
    {
        if (!array_key_exists($key, $event) || $event[$key] === null || $event[$key] === '') {
            return null;
        }
        if (!is_numeric($event[$key])) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = (int) $event[$key];
        if ($value < 1) {
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function requireNonEmptyString(array $event, string $key, int $maxLen): string
    {
        $raw = $event[$key] ?? null;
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
     * @param array<string, mixed> $event
     */
    private function optionalString(array $event, string $key, int $maxLen): string
    {
        if (!array_key_exists($key, $event) || $event[$key] === null) {
            return '';
        }
        $raw = $event[$key];
        if (!is_string($raw) && !is_numeric($raw)) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        $value = trim((string) $raw);
        if (strlen($value) > $maxLen) {
            throw new InvalidArgumentException("Invalid {$key}");
        }
        return $value;
    }
}
