<?php

/**
 * Isolated MoneySplit tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use InvalidArgumentException;
use OpenEMR\Singapore\Claims\MoneySplit;
use PHPUnit\Framework\TestCase;

class MoneySplitTest extends TestCase
{
    public function testNormalizeBalanced(): void
    {
        $r = MoneySplit::normalize(100.0, 80.0, 20.0, 0.0);
        $this->assertSame(100.0, $r['total']);
        $this->assertSame(80.0, $r['scheme']);
        $this->assertSame(20.0, $r['patient']);
        $this->assertSame(0.0, $r['write_off']);
    }

    public function testPatientFromTotalAndScheme(): void
    {
        $this->assertSame(20.0, MoneySplit::patientFromTotalAndScheme(100.0, 80.0));
        $this->assertSame(0.0, MoneySplit::patientFromTotalAndScheme(50.0, 80.0));
    }

    public function testUnbalancedThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneySplit::normalize(100.0, 50.0, 40.0, 0.0);
    }

    public function testNegativeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneySplit::normalize(100.0, -1.0, 101.0, 0.0);
    }
}
