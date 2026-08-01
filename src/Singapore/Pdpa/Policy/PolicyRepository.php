<?php

/**
 * Persistence for SG PDPA privacy notice versions (sg_pdpa_policy).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Policy;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Support\DbRow;

final class PolicyRepository
{
    /**
     * Return the currently active policy row, or null if none.
     *
     * @return array<string, mixed>|null
     */
    public function getActive(): ?array
    {
        return DbRow::one(QueryUtils::querySingleRow(
            'SELECT `id`, `version`, `title`, `summary_text`, `full_url`, `document_id`,'
            . ' `effective_from`, `is_active`, `created_by`, `created_at`'
            . ' FROM `sg_pdpa_policy`'
            . ' WHERE `is_active` = 1'
            . ' ORDER BY `id` DESC'
            . ' LIMIT 1',
            []
        ));
    }

    /**
     * Insert a policy version. When is_active is true, deactivate all others first
     * inside a single transaction so at most one active policy remains.
     *
     * @param array{
     *   version?: string,
     *   title?: string,
     *   summary_text?: string,
     *   full_url?: string,
     *   document_id?: int|string|null,
     *   effective_from?: string,
     *   is_active?: int|bool|string
     * } $data
     */
    public function save(array $data, int $userId): int
    {
        $version = $this->requireNonEmptyString($data, 'version', 64);
        $title = $this->optionalString($data, 'title', 255);
        if (array_key_exists('summary_text', $data) && is_string($data['summary_text'])) {
            $summaryText = $data['summary_text'];
        } elseif (array_key_exists('summary_text', $data) && $data['summary_text'] !== null) {
            $summaryText = (string) $data['summary_text'];
        } else {
            $summaryText = '';
        }
        $fullUrl = $this->optionalString($data, 'full_url', 512);
        $documentId = $this->optionalNullableInt($data, 'document_id');
        $effectiveFrom = $this->requireNonEmptyString($data, 'effective_from', 32);
        $isActive = $this->toBoolFlag($data['is_active'] ?? 0);
        $createdBy = max(0, $userId);
        $createdAt = date('Y-m-d H:i:s');

        /** @var int */
        return QueryUtils::inTransaction(function () use (
            $version,
            $title,
            $summaryText,
            $fullUrl,
            $documentId,
            $effectiveFrom,
            $isActive,
            $createdBy,
            $createdAt
        ): int {
            if ($isActive === 1) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `sg_pdpa_policy` SET `is_active` = 0 WHERE `is_active` = 1',
                    []
                );
            }

            return (int) QueryUtils::sqlInsert(
                'INSERT INTO `sg_pdpa_policy` ('
                . '`version`, `title`, `summary_text`, `full_url`, `document_id`,'
                . ' `effective_from`, `is_active`, `created_by`, `created_at`'
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $version,
                    $title,
                    $summaryText,
                    $fullUrl,
                    $documentId,
                    $effectiveFrom,
                    $isActive,
                    $createdBy,
                    $createdAt,
                ]
            );
        });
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
