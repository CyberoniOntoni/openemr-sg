<?php

/**
 * Isolated NullClaimGateway tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use OpenEMR\Singapore\Claims\Gateway\NullClaimGateway;
use PHPUnit\Framework\TestCase;

class NullClaimGatewayTest extends TestCase
{
    public function testUnsupported(): void
    {
        $gw = new NullClaimGateway();
        $d = $gw->describe();
        $this->assertFalse($d['configured']);
        $this->assertFalse($gw->checkEligibility([])['supported']);
        $this->assertFalse($gw->submitClaim(1)['supported']);
    }
}
