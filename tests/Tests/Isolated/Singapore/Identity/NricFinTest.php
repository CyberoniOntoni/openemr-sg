<?php

/**
 * Isolated NRIC/FIN identity validation tests (Singapore).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Identity;

use OpenEMR\Singapore\Identity\NricFin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NricFinTest extends TestCase
{
    public function testNormalizeStripsAndUppercases(): void
    {
        $this->assertSame('S1234567D', NricFin::normalize(' s1234567d '));
        $this->assertSame('S1234567D', NricFin::normalize('S-123-456-7D'));
    }

    #[DataProvider('validIds')]
    public function testValidIds(string $id): void
    {
        $this->assertTrue(NricFin::isValid($id), $id);
    }

    /**
     * Checksum-correct vectors computed with the ICA weight algorithm
     * (weights 2,7,6,5,4,3,2; T/G offset +4; ST vs FG letter tables).
     *
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function validIds(): array
    {
        return [
            'S series' => ['S0000001I'],
            'T series' => ['T0000001E'],
            'F series' => ['F0000001U'],
            'G series' => ['G0000001P'],
            'S series common example' => ['S1234567D'],
        ];
    }

    public function testInvalidChecksumFails(): void
    {
        $this->assertFalse(NricFin::isValid('S1234567A'));
    }

    public function testInvalidFormatFails(): void
    {
        $this->assertFalse(NricFin::isValid('X1234567A'));
        $this->assertFalse(NricFin::isValid('S123456'));
        $this->assertFalse(NricFin::isValid(''));
    }

    public function testValidateReturnsStructure(): void
    {
        $r = NricFin::validate(' bad ');
        $this->assertArrayHasKey('ok', $r);
        $this->assertArrayHasKey('normalized', $r);
        $this->assertArrayHasKey('error', $r);
        $this->assertFalse($r['ok']);
        $this->assertSame('BAD', $r['normalized']);
        $this->assertNotNull($r['error']);
    }

    public function testValidateAcceptsValidId(): void
    {
        $r = NricFin::validate(' s1234567d ');
        $this->assertTrue($r['ok']);
        $this->assertSame('S1234567D', $r['normalized']);
        $this->assertNull($r['error']);
    }
}
