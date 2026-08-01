<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Consent;

final class Purpose
{
    public const CARE_TREATMENT = 'care_treatment';
    public const BILLING_ADMIN = 'billing_admin';
    public const CARE_COORDINATION = 'care_coordination';
    public const MARKETING_SMS = 'marketing_sms';
    public const MARKETING_EMAIL = 'marketing_email';
    public const RESEARCH = 'research';

    /** @return list<string> */
    public static function ALL(): array
    {
        return [
            self::CARE_TREATMENT,
            self::BILLING_ADMIN,
            self::CARE_COORDINATION,
            self::MARKETING_SMS,
            self::MARKETING_EMAIL,
            self::RESEARCH,
        ];
    }

    /** @return list<string> */
    public static function defaultCarePrecheck(): array
    {
        return [self::CARE_TREATMENT, self::BILLING_ADMIN];
    }

    public static function isMarketing(string $code): bool
    {
        return in_array($code, [self::MARKETING_SMS, self::MARKETING_EMAIL], true);
    }
}
