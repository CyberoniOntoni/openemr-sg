<?php

/**
 * Singapore NRIC/FIN identity number normalization and checksum validation.
 *
 * Implements the Immigration & Checkpoints Authority (ICA) algorithm for
 * S/T (NRIC) and F/G (FIN) series identity numbers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Identity;

final class NricFin
{
    /** @var list<int> */
    private const WEIGHTS = [2, 7, 6, 5, 4, 3, 2];

    /** ST series checksum letters (index = weighted sum mod 11). */
    private const ST_LETTERS = ['J', 'Z', 'I', 'H', 'G', 'F', 'E', 'D', 'C', 'B', 'A'];

    /** FG series checksum letters (index = weighted sum mod 11). */
    private const FG_LETTERS = ['X', 'W', 'U', 'T', 'R', 'Q', 'P', 'N', 'M', 'L', 'K'];

    public static function normalize(string $raw): string
    {
        $s = strtoupper(preg_replace('/[\s\-]/', '', $raw) ?? '');
        return $s;
    }

    public static function isValid(string $raw): bool
    {
        return self::validate($raw)['ok'] === true;
    }

    /**
     * @return array{ok: bool, normalized: string, error: ?string}
     */
    public static function validate(string $raw): array
    {
        $n = self::normalize($raw);
        if ($n === '') {
            return ['ok' => false, 'normalized' => $n, 'error' => 'ID is required'];
        }
        if (!preg_match('/^[STFG]\d{7}[A-Z]$/', $n)) {
            return ['ok' => false, 'normalized' => $n, 'error' => 'Invalid NRIC/FIN format'];
        }

        $prefix = $n[0];
        $digits = substr($n, 1, 7);
        $check = $n[8];

        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $sum += ((int) $digits[$i]) * self::WEIGHTS[$i];
        }
        // T and G series add offset 4 to sum (ICA algorithm)
        if ($prefix === 'T' || $prefix === 'G') {
            $sum += 4;
        }

        $idx = $sum % 11;
        $expected = ($prefix === 'S' || $prefix === 'T')
            ? self::ST_LETTERS[$idx]
            : self::FG_LETTERS[$idx];

        if ($check !== $expected) {
            return ['ok' => false, 'normalized' => $n, 'error' => 'Invalid NRIC/FIN checksum'];
        }

        return ['ok' => true, 'normalized' => $n, 'error' => null];
    }
}
