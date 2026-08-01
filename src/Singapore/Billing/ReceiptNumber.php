<?php

/**
 * Singapore receipt number formatting (prefix-year-sequence).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Billing;

final class ReceiptNumber
{
    public static function format(string $prefix, int $seq, ?int $year = null): string
    {
        $year ??= (int) date('Y');
        $sanitized = preg_replace('/[^A-Za-z0-9]/', '', $prefix);
        $prefix = strtoupper($sanitized !== null && $sanitized !== '' ? $sanitized : 'RCP');
        return sprintf('%s-%d-%06d', $prefix, $year, $seq);
    }
}
