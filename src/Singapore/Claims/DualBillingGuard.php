<?php

/**
 * Guards against double collection of patient money on scheme claims.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

use InvalidArgumentException;

final class DualBillingGuard
{
    /**
     * @param array{patient_receipt_id?: int|string|null, status?: string} $claim
     */
    public static function assertCanSettleClaim(array $claim): void
    {
        $status = (string) ($claim['status'] ?? '');
        if (in_array($status, [ClaimStatus::VOID, ClaimStatus::PAID, ClaimStatus::REJECTED], true)) {
            throw new InvalidArgumentException('Cannot settle patient portion on void/paid/rejected claim');
        }
        $receiptId = $claim['patient_receipt_id'] ?? null;
        if ($receiptId !== null && $receiptId !== '' && (int) $receiptId > 0) {
            throw new InvalidArgumentException('Claim already has a patient receipt linked');
        }
    }

    /**
     * G2: another non-void claim on same encounter already settled patient portion.
     *
     * @param list<array{id?: int|string, patient_receipt_id?: int|string|null, status?: string}> $otherClaims
     */
    public static function assertNoOtherSettledClaimOnEncounter(
        array $otherClaims,
        int $excludeClaimId
    ): void {
        foreach ($otherClaims as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id === $excludeClaimId) {
                continue;
            }
            if (($row['status'] ?? '') === ClaimStatus::VOID) {
                continue;
            }
            $rid = $row['patient_receipt_id'] ?? null;
            if ($rid !== null && $rid !== '' && (int) $rid > 0) {
                throw new InvalidArgumentException(
                    'Another claim on this encounter already has a patient settlement'
                );
            }
        }
    }

    /**
     * G3: open non-void CHAS claim exists — warn on full cash_pay without claim_id.
     *
     * @param list<array{status?: string, scheme_type?: string}> $openClaims
     */
    public static function shouldWarnFullCashPay(array $openClaims): bool
    {
        foreach ($openClaims as $row) {
            if (($row['status'] ?? '') === ClaimStatus::VOID) {
                continue;
            }
            if (($row['scheme_type'] ?? '') === SchemeType::CHAS) {
                return true;
            }
        }
        return false;
    }
}
