<?php

/**
 * Singapore phone number normalization and mobile validation.
 *
 * Strips punctuation and leading country code 65 to a local digit form
 * for search matching; optional UX helper for 8-digit mobile (8/9 prefix).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Identity;

final class Phone
{
    public static function normalize(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($digits, '65') && strlen($digits) >= 10) {
            $digits = substr($digits, 2);
        }
        // drop leading 0 if any
        $digits = ltrim($digits, '0') === '' ? $digits : ltrim($digits, '0');
        // if we stripped too aggressively empty, return digit-only original without country logic re-run:
        if ($digits === '' && $raw !== '') {
            $digits = preg_replace('/\D+/', '', $raw) ?? '';
            if (str_starts_with($digits, '65')) {
                $digits = substr($digits, 2);
            }
        }
        return $digits;
    }

    public static function isValidSgMobile(string $raw): bool
    {
        $n = self::normalize($raw);
        return (bool) preg_match('/^[89]\d{7}$/', $n);
    }
}
