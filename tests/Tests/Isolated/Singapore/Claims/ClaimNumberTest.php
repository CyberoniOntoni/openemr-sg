<?php

/**
 * Isolated ClaimNumber formatting tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use OpenEMR\Singapore\Claims\ClaimNumber;
use PHPUnit\Framework\TestCase;

class ClaimNumberTest extends TestCase
{
    public function testFormat(): void
    {
        $this->assertSame('CLM-2026-000001', ClaimNumber::format('CLM', 1, 2026));
        $this->assertSame('CLM-2026-000042', ClaimNumber::format('clm!', 42, 2026));
    }

    public function testEmptyPrefixDefaults(): void
    {
        $this->assertSame('CLM-2026-000007', ClaimNumber::format('***', 7, 2026));
    }
}
