<?php

/**
 * Helpers to normalize QueryUtils row results for PHPStan level 10.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Support;

final class DbRow
{
    /**
     * @return array<string, mixed>|null
     */
    public static function one(mixed $row): ?array
    {
        if (!is_array($row) || $row === []) {
            return null;
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function many(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        /** @var list<array<string, mixed>> $out */
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Coerce a DB cell to string without casting mixed directly.
     */
    public static function str(mixed $value, string $default = ''): string
    {
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $default;
    }

    /**
     * Coerce a DB cell to int without casting mixed directly.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $default;
    }

    /**
     * Optional string: null stays null; otherwise same as str().
     */
    public static function strOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::str($value);
    }
}
