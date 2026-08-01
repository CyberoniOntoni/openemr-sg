<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Breach\BreachChecklist;
use PHPUnit\Framework\TestCase;

final class BreachChecklistTest extends TestCase
{
    public function testHasStableKeys(): void
    {
        $items = BreachChecklist::items();
        $this->assertArrayHasKey('contain_leak', $items);
        $this->assertArrayHasKey('decide_pdpc_notify', $items);
        $this->assertCount(10, $items);
    }
}
