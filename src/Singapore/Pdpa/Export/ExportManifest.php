<?php

/**
 * Default section list for PDPA patient data export packages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Export;

final class ExportManifest
{
    /**
     * Sections attempted in Phase 2 export packages.
     *
     * @return list<string>
     */
    public static function defaultSections(): array
    {
        return [
            'demographics',
            'consent_events',
            'encounters',
            'sg_receipts',
            'allergies',
            'medications',
            'problems',
        ];
    }

    /**
     * Human-readable labels for UI / README.
     *
     * @return array<string, string>
     */
    public static function sectionLabels(): array
    {
        return [
            'demographics' => 'Patient demographics (including SG ID fields when present)',
            'consent_events' => 'PDPA consent event history (append-only log)',
            'encounters' => 'Encounter list (date, provider, reason)',
            'sg_receipts' => 'Singapore GST receipt summary (if sg_receipt table exists)',
            'allergies' => 'Structured allergies from lists',
            'medications' => 'Structured medications from lists',
            'problems' => 'Structured medical problems from lists',
        ];
    }

    /**
     * Known exclusions for Phase 2 scoped packages (document in README / UI).
     *
     * @return list<string>
     */
    public static function defaultExclusions(): array
    {
        return [
            'Free-text clinical form blobs and scanned document binaries',
            'Full SOAP / encounter form narrative content',
            'Lab results attachments and imaging files',
            'Portal messages and external messaging history',
            'Audit log / security event dumps',
            'Other patients\' data and multi-patient reports',
        ];
    }
}
