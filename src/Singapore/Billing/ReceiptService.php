<?php

/**
 * Issue Singapore GST receipts with atomic sequence numbers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Billing;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Support\DbRow;
use RuntimeException;

final class ReceiptService
{
    private const SETTING_KEYS = [
        'receipt_next_seq',
        'receipt_prefix',
        'gst_rate',
        'gst_mode',
    ];

    /**
     * Issue a receipt: lock sequence, split GST, insert row, advance sequence.
     *
     * @param array{pid:int,encounter:int,payment_id:int,payment_method:string,line_total:float,created_by:int} $input
     * @return array{receipt_no:string,id:int,subtotal:float,gst:float,total:float}
     */
    public function issue(array $input): array
    {
        $pid = $this->requirePositiveInt($input, 'pid');
        $encounter = $this->requireNonNegativeInt($input, 'encounter');
        $paymentId = $this->requireNonNegativeInt($input, 'payment_id');
        $createdBy = $this->requireNonNegativeInt($input, 'created_by');
        $lineTotal = $this->requirePositiveMoney($input, 'line_total');
        $paymentMethod = $this->requirePaymentMethod($input);

        /** @var array{receipt_no:string,id:int,subtotal:float,gst:float,total:float} */
        return QueryUtils::inTransaction(function () use (
            $pid,
            $encounter,
            $paymentId,
            $createdBy,
            $lineTotal,
            $paymentMethod
        ): array {
            $settings = $this->lockSettings();
            $seq = (int) ($settings['receipt_next_seq'] ?? 0);
            if ($seq < 1) {
                throw new RuntimeException('Invalid receipt_next_seq in sg_clinic_settings');
            }

            $prefix = (string) ($settings['receipt_prefix'] ?? 'RCP');
            $gstRate = (float) ($settings['gst_rate'] ?? 9);
            if ($gstRate < 0) {
                throw new RuntimeException('Invalid gst_rate in sg_clinic_settings');
            }

            $mode = strtolower(trim((string) ($settings['gst_mode'] ?? 'inclusive')));
            $split = $mode === 'exclusive'
                ? Gst::splitExclusive($lineTotal, $gstRate)
                : Gst::splitInclusive($lineTotal, $gstRate);

            $receiptNo = ReceiptNumber::format($prefix, $seq);
            $issuedAt = date('Y-m-d H:i:s');

            $id = (int) QueryUtils::sqlInsert(
                'INSERT INTO `sg_receipt` ('
                . '`pid`, `encounter`, `payment_id`, `receipt_no`, `issued_at`,'
                . ' `gst_rate`, `gst_amount`, `subtotal`, `total`, `payment_method`, `created_by`'
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $pid,
                    $encounter,
                    $paymentId,
                    $receiptNo,
                    $issuedAt,
                    $gstRate,
                    $split['gst'],
                    $split['subtotal'],
                    $split['total'],
                    $paymentMethod,
                    $createdBy,
                ]
            );

            QueryUtils::sqlStatementThrowException(
                'UPDATE `sg_clinic_settings` SET `setting_value` = ? WHERE `setting_key` = ?',
                [(string) ($seq + 1), 'receipt_next_seq']
            );

            return [
                'receipt_no' => $receiptNo,
                'id' => $id,
                'subtotal' => $split['subtotal'],
                'gst' => $split['gst'],
                'total' => $split['total'],
            ];
        });
    }

    /**
     * Lock clinic settings rows for the duration of the issue transaction.
     *
     * @return array<string, string>
     */
    private function lockSettings(): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::SETTING_KEYS), '?'));
        $rows = QueryUtils::fetchRecords(
            'SELECT `setting_key`, `setting_value` FROM `sg_clinic_settings`'
            . " WHERE `setting_key` IN ($placeholders) FOR UPDATE",
            self::SETTING_KEYS
        );

        $settings = [];
        foreach (DbRow::many($rows) as $row) {
            $key = DbRow::str($row['setting_key'] ?? null);
            if ($key === '') {
                continue;
            }
            $settings[$key] = DbRow::str($row['setting_value'] ?? null);
        }

        foreach (self::SETTING_KEYS as $required) {
            if (!array_key_exists($required, $settings)) {
                throw new RuntimeException(
                    'Missing sg_clinic_settings key: ' . $required
                    . ' (apply sql/sg/002_sg_billing_config_receipts.sql)'
                );
            }
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requirePositiveInt(array $input, string $key): int
    {
        if (!isset($input[$key]) || !is_numeric($input[$key])) {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        $value = (int) $input[$key];
        if ($value < 1) {
            throw new InvalidArgumentException("{$key} must be a positive integer");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requireNonNegativeInt(array $input, string $key): int
    {
        if (!isset($input[$key]) || !is_numeric($input[$key])) {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        $value = (int) $input[$key];
        if ($value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requirePositiveMoney(array $input, string $key): float
    {
        if (!isset($input[$key]) || !is_numeric($input[$key])) {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        $value = round((float) $input[$key], 2, PHP_ROUND_HALF_UP);
        if ($value <= 0) {
            throw new InvalidArgumentException("{$key} must be greater than zero");
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requirePaymentMethod(array $input): string
    {
        $raw = $input['payment_method'] ?? null;
        if (!is_string($raw) && !is_numeric($raw)) {
            throw new InvalidArgumentException('Missing or invalid payment_method');
        }
        $method = strtolower(trim((string) $raw));
        if ($method === '' || strlen($method) > 32 || !preg_match('/^[a-z0-9_\-]+$/', $method)) {
            throw new InvalidArgumentException('Invalid payment_method');
        }
        return $method;
    }
}
