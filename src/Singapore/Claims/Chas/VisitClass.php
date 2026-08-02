<?php

/**
 * CHAS visit classification for subsidy estimation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims\Chas;

final class VisitClass
{
    public const ACUTE = 'acute';
    public const CHRONIC_SIMPLE = 'chronic_simple';
    public const CHRONIC_COMPLEX = 'chronic_complex';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::ACUTE,
            self::CHRONIC_SIMPLE,
            self::CHRONIC_COMPLEX,
        ];
    }

    public static function isValid(string $class): bool
    {
        return in_array($class, self::all(), true);
    }
}
