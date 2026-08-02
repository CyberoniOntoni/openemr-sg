<?php

/**
 * Claim money split: total = scheme + patient + write_off (till-basis gross SGD).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

use InvalidArgumentException;

final class MoneySplit
{
    /**
     * @return array{total: float, scheme: float, patient: float, write_off: float}
     */
    public static function normalize(
        float $total,
        float $scheme,
        float $patient,
        float $writeOff = 0.0
    ): array {
        $total = self::roundMoney($total);
        $scheme = self::roundMoney($scheme);
        $patient = self::roundMoney($patient);
        $writeOff = self::roundMoney($writeOff);

        if ($total < 0.0 || $scheme < 0.0 || $patient < 0.0 || $writeOff < 0.0) {
            throw new InvalidArgumentException('Claim money fields must be non-negative');
        }

        $sum = self::roundMoney($scheme + $patient + $writeOff);
        if (abs($sum - $total) > 0.009) {
            throw new InvalidArgumentException(
                "Claim money unbalanced: total={$total} vs scheme+patient+write_off={$sum}"
            );
        }

        return [
            'total' => $total,
            'scheme' => $scheme,
            'patient' => $patient,
            'write_off' => $writeOff,
        ];
    }

    public static function patientFromTotalAndScheme(
        float $total,
        float $scheme,
        float $writeOff = 0.0
    ): float {
        $total = self::roundMoney($total);
        $scheme = self::roundMoney($scheme);
        $writeOff = self::roundMoney($writeOff);
        $patient = self::roundMoney($total - $scheme - $writeOff);
        return max(0.0, $patient);
    }

    public static function roundMoney(float $amount): float
    {
        return round($amount, 2);
    }
}
