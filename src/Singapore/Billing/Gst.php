<?php

/**
 * Singapore GST inclusive/exclusive amount splitting.
 *
 * Money values rounded to 2 decimal places (half-up).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Billing;

final class Gst
{
    /**
     * @return array{subtotal: float, gst: float, total: float}
     */
    public static function splitExclusive(float $net, float $ratePercent): array
    {
        $subtotal = self::money($net);
        $gst = self::money($subtotal * $ratePercent / 100.0);
        return [
            'subtotal' => $subtotal,
            'gst' => $gst,
            'total' => self::money($subtotal + $gst),
        ];
    }

    /**
     * @return array{subtotal: float, gst: float, total: float}
     */
    public static function splitInclusive(float $gross, float $ratePercent): array
    {
        $total = self::money($gross);
        $subtotal = self::money($total / (1 + $ratePercent / 100.0));
        $gst = self::money($total - $subtotal);
        return [
            'subtotal' => $subtotal,
            'gst' => $gst,
            'total' => $total,
        ];
    }

    private static function money(float $n): float
    {
        return round($n, 2, PHP_ROUND_HALF_UP);
    }
}
