<?php

/**
 * Isolated CHAS SubsidyEstimator tests (rates as of 2026-08-02 matrix).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use OpenEMR\Singapore\Claims\Chas\CardTier;
use OpenEMR\Singapore\Claims\Chas\SubsidyEstimator;
use OpenEMR\Singapore\Claims\Chas\VisitClass;
use PHPUnit\Framework\TestCase;

class SubsidyEstimatorTest extends TestCase
{
    /**
     * @return list<array{card_tier: string, visit_class: string, max_per_visit: ?float, effective_from: string}>
     */
    private function seedMatrix(): array
    {
        return [
            ['card_tier' => 'green', 'visit_class' => 'acute', 'max_per_visit' => null, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'orange', 'visit_class' => 'acute', 'max_per_visit' => 10.0, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'blue', 'visit_class' => 'acute', 'max_per_visit' => 18.5, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'mg', 'visit_class' => 'acute', 'max_per_visit' => 23.5, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'pg', 'visit_class' => 'acute', 'max_per_visit' => 28.5, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'blue', 'visit_class' => 'chronic_simple', 'max_per_visit' => 80.0, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'mg', 'visit_class' => 'chronic_simple', 'max_per_visit' => 85.0, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'pg', 'visit_class' => 'chronic_simple', 'max_per_visit' => 90.0, 'effective_from' => '2025-01-01'],
            ['card_tier' => 'pg', 'visit_class' => 'chronic_complex', 'max_per_visit' => 135.0, 'effective_from' => '2025-01-01'],
        ];
    }

    public function testGreenAcuteNa(): void
    {
        $r = SubsidyEstimator::estimate(
            CardTier::GREEN,
            VisitClass::ACUTE,
            50.0,
            $this->seedMatrix()
        );
        $this->assertSame(0.0, $r['suggested']);
        $this->assertNull($r['max_per_visit']);
        $this->assertStringContainsString('Green', $r['reason']);
    }

    public function testBlueAcuteCap(): void
    {
        $r = SubsidyEstimator::estimate(CardTier::BLUE, VisitClass::ACUTE, 100.0, $this->seedMatrix());
        $this->assertSame(18.5, $r['suggested']);
        $this->assertSame(18.5, $r['max_per_visit']);
    }

    public function testBlueAcuteBelowCap(): void
    {
        $r = SubsidyEstimator::estimate(CardTier::BLUE, VisitClass::ACUTE, 10.0, $this->seedMatrix());
        $this->assertSame(10.0, $r['suggested']);
    }

    public function testMgPgChronicSimpleRates(): void
    {
        $mg = SubsidyEstimator::estimate(CardTier::MG, VisitClass::CHRONIC_SIMPLE, 200.0, $this->seedMatrix());
        $this->assertSame(85.0, $mg['suggested']);
        $pg = SubsidyEstimator::estimate(CardTier::PG, VisitClass::CHRONIC_SIMPLE, 200.0, $this->seedMatrix());
        $this->assertSame(90.0, $pg['suggested']);
        $blue = SubsidyEstimator::estimate(CardTier::BLUE, VisitClass::CHRONIC_SIMPLE, 200.0, $this->seedMatrix());
        $this->assertSame(80.0, $blue['suggested']);
    }
}
