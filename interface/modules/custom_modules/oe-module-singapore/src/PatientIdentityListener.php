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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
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
     * When clinic setting `sg_unique_nric` is enabled and the NRIC/FIN validates,
     * rejects duplicates already stored on another patient.
     *
     * @param array<string, mixed> $data patient_data row fragment
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when NRIC/FIN is invalid and override is empty,
     *                                   or when unique NRIC is required and a duplicate exists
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
                $msg = $v['error'];
                throw new \InvalidArgumentException(is_string($msg) && $msg !== '' ? $msg : 'Invalid NRIC/FIN');
            }
            if ($v['ok'] && is_string($data['sg_id_number']) && $data['sg_id_number'] !== '') {
                $this->assertUniqueNricIfRequired($data['sg_id_number'], $data);
            }
        } else {
            $data['sg_id_number'] = strtoupper(trim($raw));
            $data['sg_id_validated'] = 0;
        }

        $data['sg_id_type'] = $type;

        return $data;
    }

    /**
     * When `sg_unique_nric` clinic setting is on, ensure no other patient has this ID.
     *
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException
     */
    private function assertUniqueNricIfRequired(string $normalizedId, array $data): void
    {
        if (!$this->isUniqueNricEnabled()) {
            return;
        }

        $currentPid = isset($data['pid']) ? (int) $data['pid'] : 0;
        try {
            if ($currentPid > 0) {
                $row = QueryUtils::querySingleRow(
                    'SELECT `pid` FROM `patient_data` WHERE `sg_id_number` = ? AND `pid` != ? LIMIT 1',
                    [$normalizedId, $currentPid]
                );
            } else {
                $row = QueryUtils::querySingleRow(
                    'SELECT `pid` FROM `patient_data` WHERE `sg_id_number` = ? LIMIT 1',
                    [$normalizedId]
                );
            }
        } catch (SqlQueryException) {
            // Schema/settings not applied yet — do not block patient save.
            return;
        }

        if (is_array($row) && isset($row['pid']) && (int) $row['pid'] > 0) {
            throw new \InvalidArgumentException('NRIC/FIN already registered to another patient');
        }
    }

    private function isUniqueNricEnabled(): bool
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT `setting_value` FROM `sg_clinic_settings` WHERE `setting_key` = ? LIMIT 1',
                ['sg_unique_nric']
            );
        } catch (SqlQueryException) {
            return false;
        }

        if (!is_array($row)) {
            return false;
        }

        $val = strtolower(trim((string) ($row['setting_value'] ?? '0')));
        return $val === '1' || $val === 'true';
    }
}
