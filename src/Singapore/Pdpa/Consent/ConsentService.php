<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Consent;

final class ConsentService
{
    /**
     * @param list<array{purpose_code: string, action: string, captured_at: string, id: int|string}> $events
     * @return array<string, string> purpose_code => action
     */
    public static function currentState(array $events): array
    {
        usort($events, static function (array $a, array $b): int {
            $c = strcmp((string) $a['captured_at'], (string) $b['captured_at']);
            if ($c !== 0) {
                return $c;
            }
            return ((int) $a['id']) <=> ((int) $b['id']);
        });
        $state = [];
        foreach ($events as $e) {
            $state[(string) $e['purpose_code']] = (string) $e['action'];
        }
        return $state;
    }

    /**
     * @param list<array{purpose_code: string, action: string, captured_at: string, id: int|string}> $events
     */
    public static function isGranted(array $events, string $purpose): bool
    {
        $state = self::currentState($events);
        return ($state[$purpose] ?? '') === 'grant';
    }
}
