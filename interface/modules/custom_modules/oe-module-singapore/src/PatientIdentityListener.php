<?php

/**
 * Normalize and validate Singapore patient identity fields on create/update.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\SingaporeModule;

use OpenEMR\Singapore\Identity\NricFin;

final class PatientIdentityListener
{
    /**
     * Normalize sg_id_* fields and enforce NRIC/FIN checksum unless override is set.
     *
     * When neither sg_id_type nor sg_id_number is present (e.g. partial API update
     * of unrelated columns), data is returned unchanged so existing identity is
     * not cleared or re-validated incorrectly.
     *
     * @param array<string, mixed> $data patient_data row fragment
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when NRIC/FIN is invalid and override is empty
     */
    public function normalizeAndValidate(array $data): array
    {
        if (!array_key_exists('sg_id_type', $data) && !array_key_exists('sg_id_number', $data)) {
            return $data;
        }

        $type = strtoupper((string) ($data['sg_id_type'] ?? 'NRIC'));
        $raw = (string) ($data['sg_id_number'] ?? '');
        $override = trim((string) ($data['sg_id_override_reason'] ?? ''));

        if (in_array($type, ['NRIC', 'FIN'], true)) {
            $v = NricFin::validate($raw);
            $data['sg_id_number'] = $v['normalized'];
            $data['sg_id_validated'] = $v['ok'] ? 1 : 0;
            if (!$v['ok'] && $override === '') {
                throw new \InvalidArgumentException($v['error'] ?? 'Invalid NRIC/FIN');
            }
        } else {
            $data['sg_id_number'] = strtoupper(trim($raw));
            $data['sg_id_validated'] = 0;
        }

        $data['sg_id_type'] = $type;

        return $data;
    }
}
