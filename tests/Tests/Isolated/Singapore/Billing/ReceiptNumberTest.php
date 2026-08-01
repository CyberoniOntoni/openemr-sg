<?php

/**
 * Isolated Singapore receipt number formatting tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Billing;

use OpenEMR\Singapore\Billing\ReceiptNumber;
use PHPUnit\Framework\TestCase;

class ReceiptNumberTest extends TestCase
{
    public function testFormatBasic(): void
    {
        $this->assertSame('RCP-2026-000001', ReceiptNumber::format('RCP', 1, 2026));
    }

    public function testFormatUppercasesPrefix(): void
    {
        $this->assertSame('INV-2026-000042', ReceiptNumber::format('inv', 42, 2026));
    }

    public function testFormatPadsSequence(): void
    {
        $this->assertSame('RCP-2026-000123', ReceiptNumber::format('RCP', 123, 2026));
    }

    public function testFormatSanitizesPrefix(): void
    {
        $this->assertSame('RCP2026-2026-000001', ReceiptNumber::format('RCP-2026!', 1, 2026));
    }

    public function testFormatEmptyPrefixDefaultsToRcp(): void
    {
        $this->assertSame('RCP-2026-000001', ReceiptNumber::format('', 1, 2026));
        $this->assertSame('RCP-2026-000002', ReceiptNumber::format('!!!', 2, 2026));
    }

    public function testFormatDefaultYear(): void
    {
        $year = (int) date('Y');
        $this->assertSame(
            sprintf('RCP-%d-000007', $year),
            ReceiptNumber::format('RCP', 7)
        );
    }
}
