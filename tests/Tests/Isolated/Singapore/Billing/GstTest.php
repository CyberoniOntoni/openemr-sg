<?php

/**
 * Isolated Singapore GST inclusive/exclusive calculation tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Billing;

use OpenEMR\Singapore\Billing\Gst;
use PHPUnit\Framework\TestCase;

class GstTest extends TestCase
{
    public function testExclusive9Percent(): void
    {
        $r = Gst::splitExclusive(100.00, 9.0);
        $this->assertSame(100.00, $r['subtotal']);
        $this->assertSame(9.00, $r['gst']);
        $this->assertSame(109.00, $r['total']);
    }

    public function testInclusive9Percent(): void
    {
        $r = Gst::splitInclusive(109.00, 9.0);
        $this->assertSame(100.00, $r['subtotal']);
        $this->assertSame(9.00, $r['gst']);
        $this->assertSame(109.00, $r['total']);
    }

    public function testRounding(): void
    {
        $r = Gst::splitExclusive(10.00, 9.0);
        $this->assertSame(0.90, $r['gst']);
        $this->assertSame(10.90, $r['total']);
    }
}
