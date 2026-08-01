<?php

/**
 * Singapore clinic default globals (callable post-install).
 *
 * Writes safe currency/timezone settings into the `globals` table and the
 * live OEGlobalsBag / $GLOBALS bag. Clinic-specific values (UEN, GST reg)
 * live in `sg_clinic_settings` (see sql/sg/002_sg_billing_config_receipts.sql).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Setup;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use Throwable;

final class Defaults
{
    /**
     * Safe global keys and values for a Singapore cash clinic.
     *
     * @return array<string, string>
     */
    public static function globalDefaults(): array
    {
        return [
            'gbl_currency_symbol' => '$',
            'currency_decimals' => '2',
            'gbl_time_zone' => 'Asia/Singapore',
            'phone_country_code' => '65',
        ];
    }

    /**
     * Manual Admin → Globals / Config steps that are not auto-applied.
     *
     * Prefer human review for locale/display choices that can surprise
     * multi-user installs or break existing staff habits.
     *
     * @return list<string>
     */
    public static function manualConfigNotes(): array
    {
        return [
            'Admin → Config → Locale: set Date Display Format to DD/MM/YYYY if desired (not auto-set).',
            'Admin → Config → Locale: Currency Designator may be changed to S$ or SGD if $ is ambiguous.',
            'Admin → Config → Locale: confirm Currency Decimal Point (.) and Thousands Separator (,).',
            'Admin → Practice → Facilities: set clinic name, address, phone for receipts.',
            'SG clinic settings (UEN, GST reg no, GST rate/mode, receipt prefix): use module SG settings'
                . ' page (or edit sg_clinic_settings) — not Admin → Globals.',
            'Fee prices: Admin → Codes (code type SGFEE) to adjust Consultation / Follow-up / etc.',
            'Payment methods list: Admin → Lists → SG Payment Method (sg_payment_method).',
        ];
    }

    /**
     * Persist sensible Singapore globals when the DB is writable.
     *
     * Updates `globals` (gl_index = 0) via INSERT … ON DUPLICATE KEY UPDATE,
     * then mirrors into OEGlobalsBag / $GLOBALS for the current request.
     * Failures on individual keys are swallowed so partial installs still apply
     * remaining keys (DB may be unavailable during isolated unit tests).
     */
    public static function applyGlobals(): void
    {
        foreach (self::globalDefaults() as $name => $value) {
            self::writeGlobal($name, $value);
        }
    }

    /**
     * Write one global to DB and runtime bag.
     */
    private static function writeGlobal(string $name, string $value): bool
    {
        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`) VALUES (?, 0, ?)'
                . ' ON DUPLICATE KEY UPDATE `gl_value` = ?',
                [$name, $value, $value]
            );
        } catch (Throwable) {
            return false;
        }

        try {
            OEGlobalsBag::getInstance()->set($name, $value);
        } catch (Throwable) {
            // Fallback for early bootstrap without singleton kernel wiring.
            $GLOBALS[$name] = $value;
        }

        return true;
    }
}
