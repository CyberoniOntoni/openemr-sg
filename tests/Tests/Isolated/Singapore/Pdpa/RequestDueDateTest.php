<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Access\RequestDueDate;
use PHPUnit\Framework\TestCase;

final class RequestDueDateTest extends TestCase
{
    public function testAddsCalendarDays(): void
    {
        $received = new \DateTimeImmutable('2026-08-01 09:00:00');
        $due = RequestDueDate::compute($received, 30);
        $this->assertSame('2026-08-31', $due->format('Y-m-d'));
    }
}
