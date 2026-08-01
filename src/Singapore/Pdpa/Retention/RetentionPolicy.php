<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Retention;

final class RetentionPolicy
{
    public static function isAdultEligible(
        \DateTimeImmutable $anchor,
        \DateTimeImmutable $asOf,
        int $adultYears
    ): bool {
        $threshold = $anchor->modify('+' . max(1, $adultYears) . ' years');
        return $asOf >= $threshold;
    }

    public static function isPaediatricEligible(
        ?\DateTimeImmutable $dob,
        \DateTimeImmutable $asOf,
        int $untilAge
    ): bool {
        if ($dob === null) {
            return false;
        }
        $threshold = $dob->modify('+' . max(1, $untilAge) . ' years');
        return $asOf >= $threshold;
    }
}
