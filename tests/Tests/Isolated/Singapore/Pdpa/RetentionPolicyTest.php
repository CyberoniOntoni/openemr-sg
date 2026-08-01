<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Retention\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    public function testAdultEligibleAfterYears(): void
    {
        $anchor = new \DateTimeImmutable('2019-08-01');
        $asOf = new \DateTimeImmutable('2026-08-01');
        $this->assertTrue(RetentionPolicy::isAdultEligible($anchor, $asOf, 6));
        $this->assertFalse(RetentionPolicy::isAdultEligible($anchor, new \DateTimeImmutable('2025-07-31'), 6));
    }

    public function testPaediatricUntilAge(): void
    {
        $dob = new \DateTimeImmutable('2005-01-01');
        $this->assertTrue(RetentionPolicy::isPaediatricEligible($dob, new \DateTimeImmutable('2026-08-01'), 21));
        $this->assertFalse(RetentionPolicy::isPaediatricEligible($dob, new \DateTimeImmutable('2025-12-31'), 21));
    }
}
