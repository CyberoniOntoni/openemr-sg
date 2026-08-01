<?php

/**
 * Isolated Singapore phone normalization tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Identity;

use OpenEMR\Singapore\Identity\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function testNormalizeStripsCountryAndPunctuation(): void
    {
        $this->assertSame('91234567', Phone::normalize('+65 9123 4567'));
        $this->assertSame('91234567', Phone::normalize('6591234567'));
        $this->assertSame('91234567', Phone::normalize('9123-4567'));
    }

    public function testValidMobile(): void
    {
        $this->assertTrue(Phone::isValidSgMobile('91234567'));
        $this->assertTrue(Phone::isValidSgMobile('+65 81234567'));
        $this->assertFalse(Phone::isValidSgMobile('61234567')); // landline-ish
        $this->assertFalse(Phone::isValidSgMobile('123'));
    }
}
