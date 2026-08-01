<?php

/**
 * Patient finder input classification and SQL WHERE builder (Singapore).
 *
 * Classifies raw search input as NRIC/FIN, phone, or free-text name and
 * produces a parameterized WHERE fragment for patient_data queries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Search;

use OpenEMR\Singapore\Identity\NricFin;
use OpenEMR\Singapore\Identity\Phone;

final class PatientSearch
{
    /**
     * Classify raw finder input.
     *
     * @return array{type: 'nric'|'phone'|'text', value: string}
     */
    public static function classify(string $raw): array
    {
        $trim = trim($raw);
        $nric = NricFin::normalize($trim);
        if (preg_match('/^[STFG]\d{7}[A-Z]$/', $nric)) {
            return ['type' => 'nric', 'value' => $nric];
        }
        $phone = Phone::normalize($trim);
        if (preg_match('/^\d{8,}$/', $phone) || Phone::isValidSgMobile($trim)) {
            return ['type' => 'phone', 'value' => $phone];
        }
        return ['type' => 'text', 'value' => $trim];
    }

    /**
     * Build SQL fragment and bound params for patient_data.
     *
     * @return array{where: string, binds: list<string|int>}
     */
    public static function buildWhere(string $raw): array
    {
        $c = self::classify($raw);
        if ($c['type'] === 'nric') {
            return [
                'where' => 'sg_id_number = ?',
                'binds' => [$c['value']],
            ];
        }
        if ($c['type'] === 'phone') {
            // Normalized local digits (e.g. 91234567). Also match formatted storage
            // such as "+65 9123 4567" via separator-stripped column expressions.
            $like = '%' . $c['value'] . '%';
            $likeWithCc = '%65' . $c['value'] . '%';
            $parts = [];
            $binds = [];
            foreach (['phone_cell', 'phone_home', 'phone_biz'] as $col) {
                $stripped = "REPLACE(REPLACE(REPLACE({$col}, ' ', ''), '-', ''), '+', '')";
                $parts[] = "{$col} LIKE ?";
                $binds[] = $like;
                $parts[] = "{$col} LIKE ?";
                $binds[] = $likeWithCc;
                $parts[] = "{$stripped} LIKE ?";
                $binds[] = $like;
                $parts[] = "{$stripped} LIKE ?";
                $binds[] = $likeWithCc;
            }
            return [
                'where' => '(' . implode(' OR ', $parts) . ')',
                'binds' => $binds,
            ];
        }
        $like = '%' . $c['value'] . '%';
        return [
            'where' => '(lname LIKE ? OR fname LIKE ? OR mname LIKE ? OR CONCAT(fname, \' \', lname) LIKE ?)',
            'binds' => [$like, $like, $like, $like],
        ];
    }
}
