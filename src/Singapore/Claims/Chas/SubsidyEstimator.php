<?php

/**
 * CHAS subsidy estimate from config rate rows (advisory only — never auto-finalize).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims\Chas;

use OpenEMR\Singapore\Claims\MoneySplit;

final class SubsidyEstimator
{
    /**
     * @param list<array{
     *   card_tier: string,
     *   visit_class: string,
     *   max_per_visit: float|int|string|null,
     *   max_per_year?: float|int|string|null,
     *   effective_from?: string
     * }> $rateRows
     * @return array{suggested: float, max_per_visit: ?float, reason: string}
     */
    public static function estimate(
        string $cardTier,
        string $visitClass,
        float $chargeTotal,
        array $rateRows,
        ?string $asOfDate = null
    ): array {
        $chargeTotal = MoneySplit::roundMoney($chargeTotal);
        $asOfDate ??= date('Y-m-d');

        if (!CardTier::isValid($cardTier) || !VisitClass::isValid($visitClass)) {
            return [
                'suggested' => 0.0,
                'max_per_visit' => null,
                'reason' => 'Invalid card tier or visit class',
            ];
        }

        $match = null;
        foreach ($rateRows as $row) {
            if (($row['card_tier'] ?? '') !== $cardTier) {
                continue;
            }
            if (($row['visit_class'] ?? '') !== $visitClass) {
                continue;
            }
            $from = (string) ($row['effective_from'] ?? '1970-01-01');
            if ($from > $asOfDate) {
                continue;
            }
            if ($match === null || $from >= (string) ($match['effective_from'] ?? '')) {
                $match = $row;
            }
        }

        if ($match === null) {
            return [
                'suggested' => 0.0,
                'max_per_visit' => null,
                'reason' => 'No rate row for tier/class',
            ];
        }

        $maxRaw = $match['max_per_visit'] ?? null;
        if ($maxRaw === null || $maxRaw === '') {
            $reason = $cardTier === CardTier::GREEN && $visitClass === VisitClass::ACUTE
                ? 'N/A for CHAS Green common illness'
                : 'No per-visit subsidy for this tier/class';
            return [
                'suggested' => 0.0,
                'max_per_visit' => null,
                'reason' => $reason,
            ];
        }

        $max = MoneySplit::roundMoney((float) $maxRaw);
        $suggested = MoneySplit::roundMoney(min($chargeTotal, $max));

        return [
            'suggested' => $suggested,
            'max_per_visit' => $max,
            'reason' => 'Suggested subsidy — confirm with current MOH schedule / remaining cap',
        ];
    }
}
