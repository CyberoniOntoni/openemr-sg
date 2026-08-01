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
}
