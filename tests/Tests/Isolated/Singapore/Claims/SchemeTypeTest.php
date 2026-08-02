<?php

/**
 * Isolated SchemeType tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Claims;

use OpenEMR\Singapore\Claims\SchemeType;
use PHPUnit\Framework\TestCase;

class SchemeTypeTest extends TestCase
{
    public function testPhase30CreatableOnlyChas(): void
    {
        $this->assertTrue(SchemeType::isCreatableInPhase30(SchemeType::CHAS));
        $this->assertFalse(SchemeType::isCreatableInPhase30(SchemeType::MEDISAVE));
        $this->assertSame([SchemeType::CHAS], SchemeType::phase30Creatable());
    }
}
