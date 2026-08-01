<?php

/**
 * Isolated PatientSearch query builder tests (Singapore).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Search;

use OpenEMR\Singapore\Search\PatientSearch;
use PHPUnit\Framework\TestCase;

class PatientSearchTest extends TestCase
{
    public function testClassifyNric(): void
    {
        $c = PatientSearch::classify('S1234567D');
        $this->assertSame('nric', $c['type']);
    }

    public function testClassifyPhone(): void
    {
        $c = PatientSearch::classify('+65 9123 4567');
        $this->assertSame('phone', $c['type']);
        $this->assertSame('91234567', $c['value']);
    }

    public function testBuildWhereNricExact(): void
    {
        $w = PatientSearch::buildWhere('S1234567D');
        $this->assertStringContainsString('sg_id_number', $w['where']);
        $this->assertContains('S1234567D', $w['binds']);
    }

    public function testBuildWherePhoneLike(): void
    {
        $w = PatientSearch::buildWhere('91234567');
        $this->assertStringContainsString('phone_cell', $w['where']);
        $this->assertStringContainsString('phone_home', $w['where']);
        $this->assertStringContainsString('phone_biz', $w['where']);
        // Formatted storage (spaces/dashes/+65) via REPLACE + country-code variants
        $this->assertStringContainsString('REPLACE', $w['where']);
        $this->assertContains('%91234567%', $w['binds']);
        $this->assertContains('%6591234567%', $w['binds']);
        // 3 phone columns × 4 patterns each
        $this->assertCount(12, $w['binds']);
    }

    public function testBuildWherePhoneFromInternationalInput(): void
    {
        $w = PatientSearch::buildWhere('+65 9123 4567');
        $this->assertStringContainsString('phone_cell', $w['where']);
        $this->assertContains('%91234567%', $w['binds']);
        $this->assertCount(12, $w['binds']);
    }

    public function testBuildWhereNameFallback(): void
    {
        $w = PatientSearch::buildWhere('Tan');
        $this->assertStringContainsString('lname', $w['where']);
        $this->assertStringContainsString('fname', $w['where']);
    }
}
