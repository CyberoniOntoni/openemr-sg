<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Singapore\Pdpa;

use OpenEMR\Singapore\Pdpa\Consent\ConsentService;
use OpenEMR\Singapore\Pdpa\Consent\Purpose;
use PHPUnit\Framework\TestCase;

final class ConsentServiceTest extends TestCase
{
    public function testCurrentStateUsesLatestEventPerPurpose(): void
    {
        $events = [
            ['purpose_code' => 'marketing_sms', 'action' => 'grant', 'captured_at' => '2026-01-01 10:00:00', 'id' => 1],
            ['purpose_code' => 'marketing_sms', 'action' => 'withdraw', 'captured_at' => '2026-02-01 10:00:00', 'id' => 2],
            ['purpose_code' => 'care_treatment', 'action' => 'grant', 'captured_at' => '2026-01-01 10:00:00', 'id' => 3],
        ];
        $state = ConsentService::currentState($events);
        $this->assertSame('withdraw', $state['marketing_sms']);
        $this->assertSame('grant', $state['care_treatment']);
        $this->assertFalse(ConsentService::isGranted($events, 'marketing_sms'));
        $this->assertTrue(ConsentService::isGranted($events, 'care_treatment'));
    }

    public function testMarketingCodesIdentified(): void
    {
        $this->assertTrue(Purpose::isMarketing('marketing_sms'));
        $this->assertFalse(Purpose::isMarketing('care_treatment'));
        foreach (Purpose::defaultCarePrecheck() as $code) {
            $this->assertFalse(Purpose::isMarketing($code));
        }
    }
}
