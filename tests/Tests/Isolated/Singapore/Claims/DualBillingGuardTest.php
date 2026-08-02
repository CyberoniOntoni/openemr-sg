<?php

/**
 * Isolated DualBillingGuard tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use InvalidArgumentException;
use OpenEMR\Singapore\Claims\ClaimStatus;
use OpenEMR\Singapore\Claims\DualBillingGuard;
use OpenEMR\Singapore\Claims\SchemeType;
use PHPUnit\Framework\TestCase;

class DualBillingGuardTest extends TestCase
{
    public function testRefuseIfAlreadySettled(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DualBillingGuard::assertCanSettleClaim([
            'status' => ClaimStatus::READY,
            'patient_receipt_id' => 9,
        ]);
    }

    public function testAllowUnsettledReady(): void
    {
        DualBillingGuard::assertCanSettleClaim([
            'status' => ClaimStatus::READY,
            'patient_receipt_id' => null,
        ]);
        $this->assertTrue(true);
    }

    public function testOtherSettledOnEncounter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DualBillingGuard::assertNoOtherSettledClaimOnEncounter([
            ['id' => 1, 'status' => ClaimStatus::READY, 'patient_receipt_id' => null],
            ['id' => 2, 'status' => ClaimStatus::EXPORTED, 'patient_receipt_id' => 5],
        ], 1);
    }

    public function testWarnFullCashPay(): void
    {
        $this->assertTrue(DualBillingGuard::shouldWarnFullCashPay([
            ['status' => ClaimStatus::READY, 'scheme_type' => SchemeType::CHAS],
        ]));
        $this->assertFalse(DualBillingGuard::shouldWarnFullCashPay([
            ['status' => ClaimStatus::VOID, 'scheme_type' => SchemeType::CHAS],
        ]));
    }
}
