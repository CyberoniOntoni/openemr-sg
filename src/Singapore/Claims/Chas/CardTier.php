<?php

/**
 * CHAS card tier constants.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims\Chas;

final class CardTier
{
    public const GREEN = 'green';
    public const ORANGE = 'orange';
    public const BLUE = 'blue';
    public const MG = 'mg';
    public const PG = 'pg';
    public const NONE = 'none';
    public const UNKNOWN = 'unknown';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::GREEN,
            self::ORANGE,
            self::BLUE,
            self::MG,
            self::PG,
            self::NONE,
            self::UNKNOWN,
        ];
    }

    public static function isValid(string $tier): bool
    {
        return in_array($tier, self::all(), true);
    }
}
