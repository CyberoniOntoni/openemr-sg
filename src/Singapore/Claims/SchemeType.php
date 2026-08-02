<?php

/**
 * Singapore scheme type constants for claim episodes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

final class SchemeType
{
    public const CHAS = 'chas';
    public const MEDISAVE = 'medisave';
    public const CDMP = 'cdmp';
    public const HEALTHIER_SG = 'healthier_sg';
    public const OTHER = 'other';

    /**
     * Phase 3.0 first-class UI create.
     *
     * @return list<string>
     */
    public static function phase30Creatable(): array
    {
        return [self::CHAS];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::CHAS,
            self::MEDISAVE,
            self::CDMP,
            self::HEALTHIER_SG,
            self::OTHER,
        ];
    }

    public static function isValid(string $type): bool
    {
        return in_array($type, self::all(), true);
    }

    public static function isCreatableInPhase30(string $type): bool
    {
        return in_array($type, self::phase30Creatable(), true);
    }
}
