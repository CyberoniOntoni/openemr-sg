<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Access;

final class RequestDueDate
{
    public static function compute(\DateTimeImmutable $received, int $dueDays): \DateTimeImmutable
    {
        if ($dueDays < 1) {
            $dueDays = 30;
        }
        return $received->modify('+' . $dueDays . ' days');
    }
}
