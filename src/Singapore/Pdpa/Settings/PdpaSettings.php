<?php

/**
 * PDPA clinic settings backed by sg_clinic_settings.
 *
 * Keys seeded in sql/sg/010_pdpa_policy_consent.sql:
 *   pdpa_request_due_days, retention_adult_years,
 *   retention_paediatric_until_age, retention_anchor
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Settings;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Singapore\Support\DbRow;

final class PdpaSettings
{
    public const KEY_DUE_DAYS = 'pdpa_request_due_days';
    public const KEY_RETENTION_ADULT_YEARS = 'retention_adult_years';
    public const KEY_RETENTION_PAEDIATRIC_UNTIL_AGE = 'retention_paediatric_until_age';
    public const KEY_RETENTION_ANCHOR = 'retention_anchor';

    public const DEFAULT_DUE_DAYS = 30;
    public const DEFAULT_RETENTION_ADULT_YEARS = 6;
    public const DEFAULT_RETENTION_PAEDIATRIC_UNTIL_AGE = 21;
    public const DEFAULT_RETENTION_ANCHOR = 'last_encounter';

    /** @var list<string> */
    public const ALLOWED_ANCHORS = ['last_encounter', 'patient_created'];

    /**
     * Access / correction request SLA in calendar days.
     */
    public static function getDueDays(): int
    {
        return self::getInt(self::KEY_DUE_DAYS, self::DEFAULT_DUE_DAYS, 1);
    }

    /**
     * Adult clinical record retention years after anchor date.
     */
    public static function getRetentionAdultYears(): int
    {
        return self::getInt(self::KEY_RETENTION_ADULT_YEARS, self::DEFAULT_RETENTION_ADULT_YEARS, 1);
    }

    /**
     * Paediatric records retained until this age (years).
     */
    public static function getRetentionPaediatricUntilAge(): int
    {
        return self::getInt(
            self::KEY_RETENTION_PAEDIATRIC_UNTIL_AGE,
            self::DEFAULT_RETENTION_PAEDIATRIC_UNTIL_AGE,
            1
        );
    }

    /**
     * Retention anchor: last_encounter | patient_created.
     */
    public static function getRetentionAnchor(): string
    {
        $raw = self::getRaw(self::KEY_RETENTION_ANCHOR);
        if ($raw === null || $raw === '') {
            return self::DEFAULT_RETENTION_ANCHOR;
        }
        $value = strtolower(trim($raw));
        if (!in_array($value, self::ALLOWED_ANCHORS, true)) {
            return self::DEFAULT_RETENTION_ANCHOR;
        }
        return $value;
    }

    /**
     * Persist a PDPA-related clinic setting (admin UI helper).
     * Uses INSERT … ON DUPLICATE KEY UPDATE like admin_settings.php.
     */
    public static function set(string $key, string $value): void
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 64) {
            throw new InvalidArgumentException('Invalid setting key');
        }

        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES (?, ?)'
            . ' ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)',
            [$key, $value]
        );
    }

    private static function getInt(string $key, int $default, int $min): int
    {
        $raw = self::getRaw($key);
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return $default;
        }
        $value = (int) $raw;
        if ($value < $min) {
            return $default;
        }
        return $value;
    }

    private static function getRaw(string $key): ?string
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT `setting_value` FROM `sg_clinic_settings` WHERE `setting_key` = ?',
                [$key]
            );
        } catch (SqlQueryException) {
            return null;
        }

        if ($row === false || $row === [] || !array_key_exists('setting_value', $row)) {
            return null;
        }

        return DbRow::str($row['setting_value']);
    }
}
