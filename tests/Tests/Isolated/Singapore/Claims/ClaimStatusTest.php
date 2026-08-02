<?php

/**
 * Isolated ClaimStatus FSM tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use InvalidArgumentException;
use OpenEMR\Singapore\Claims\ClaimStatus;
use PHPUnit\Framework\TestCase;

class ClaimStatusTest extends TestCase
{
    public function testDraftToReady(): void
    {
        $this->assertTrue(ClaimStatus::canTransition(ClaimStatus::DRAFT, ClaimStatus::READY));
    }

    public function testPaidIsTerminal(): void
    {
        $this->assertTrue(ClaimStatus::isTerminal(ClaimStatus::PAID));
        $this->assertFalse(ClaimStatus::canTransition(ClaimStatus::PAID, ClaimStatus::READY));
    }

    public function testInvalidTransitionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ClaimStatus::assertCanTransition(ClaimStatus::DRAFT, ClaimStatus::PAID);
    }

    public function testFromSchemeReceived(): void
    {
        $this->assertSame(
            ClaimStatus::PAID,
            ClaimStatus::fromSchemeReceived(80.0, 80.0)
        );
        $this->assertSame(
            ClaimStatus::PARTIALLY_PAID,
            ClaimStatus::fromSchemeReceived(40.0, 80.0)
        );
        $this->assertSame(
            ClaimStatus::REJECTED,
            ClaimStatus::fromSchemeReceived(0.0, 80.0)
        );
        $this->assertSame(
            ClaimStatus::REJECTED,
            ClaimStatus::fromSchemeReceived(10.0, 80.0, true)
        );
    }
}
