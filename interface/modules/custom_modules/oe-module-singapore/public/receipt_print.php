<?php

/**
 * Singapore GST receipt print view.
 *
 * Load by ?id= (sg_receipt primary key). Print-friendly A4/A5 layout.
 * cash_pay.php redirects here after issue.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('GST Receipt');

if (
    !AclMain::aclCheckCore('acct', 'bill')
    && !AclMain::aclCheckCore('acct', 'eob')
    && !AclMain::aclCheckCore('patients', 'med')
) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for acct/bill, acct/eob, or patients/med: SG GST Receipt',
        $pageTitle
    );
}

$receiptId = (int) ($_GET['id'] ?? 0);
if ($receiptId < 1) {
    http_response_code(400);
    echo text(xl('Missing or invalid receipt id.'));
    exit;
}

$receipt = loadSgReceipt($receiptId);
if ($receipt === null) {
    http_response_code(404);
    echo text(xl('Receipt not found.'));
    exit;
}

$patient = loadSgPatient((int) $receipt['pid']);
$clinic = loadSgClinicInfo((int) $receipt['encounter']);
$settings = loadSgClinicSettings(['uen', 'gst_reg_no', 'gst_mode']);
$paymentLabel = resolveSgPaymentMethodLabel((string) $receipt['payment_method']);

$gstRate = (float) $receipt['gst_rate'];
$subtotal = (float) $receipt['subtotal'];
$gstAmount = (float) $receipt['gst_amount'];
$total = (float) $receipt['total'];
$issuedAt = (string) $receipt['issued_at'];
$receiptNo = (string) $receipt['receipt_no'];

$patientName = formatSgPatientName($patient);
$sgIdNumber = (string) ($patient['sg_id_number'] ?? '');
$uen = trim((string) ($settings['uen'] ?? ''));
$gstRegNo = trim((string) ($settings['gst_reg_no'] ?? ''));

$clinicName = (string) ($clinic['name'] ?? '');
if ($clinicName === '') {
    $clinicName = (string) (OEGlobalsBag::getInstance()->getString('openemr_name') ?: 'Clinic');
}

/**
 * @return array<string, mixed>|null
 */
function loadSgReceipt(int $id): ?array
{
    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `pid`, `encounter`, `payment_id`, `receipt_no`, `issued_at`,'
            . ' `gst_rate`, `gst_amount`, `subtotal`, `total`, `payment_method`, `created_by`'
            . ' FROM `sg_receipt` WHERE `id` = ? LIMIT 1',
            [$id]
        );
    } catch (Throwable) {
        return null;
    }

    if ($rows === [] || !is_array($rows[0])) {
        return null;
    }

    return $rows[0];
}

/**
 * @return array{fname?: string, mname?: string, lname?: string, sg_id_number?: string}
 */
function loadSgPatient(int $pid): array
{
    if ($pid < 1) {
        return [];
    }

    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `fname`, `mname`, `lname`, `sg_id_number` FROM `patient_data` WHERE `pid` = ? LIMIT 1',
            [$pid]
        );
    } catch (Throwable) {
        // Column may not exist if 001 SQL not applied; fall back without sg_id_number.
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT `fname`, `mname`, `lname` FROM `patient_data` WHERE `pid` = ? LIMIT 1',
                [$pid]
            );
        } catch (Throwable) {
            return [];
        }
    }

    if ($rows === [] || !is_array($rows[0])) {
        return [];
    }

    /** @var array{fname?: string, mname?: string, lname?: string, sg_id_number?: string} */
    return $rows[0];
}

/**
 * Clinic name / address / phone from encounter facility, else primary business entity.
 *
 * @return array{name?: string, street?: string, city?: string, state?: string, postal_code?: string, phone?: string, country_code?: string}
 */
function loadSgClinicInfo(int $encounter): array
{
    try {
        $facilityService = new FacilityService();
        $facility = null;
        if ($encounter > 0) {
            $facility = $facilityService->getFacilityForEncounter($encounter);
        }
        if (empty($facility) || !is_array($facility)) {
            $facility = $facilityService->getPrimaryBusinessEntity();
        }
        if (empty($facility) || !is_array($facility)) {
            $facility = $facilityService->getPrimaryBusinessEntity(['useLegacyImplementation' => true]);
        }
        if (is_array($facility) && $facility !== []) {
            return $facility;
        }
    } catch (Throwable) {
        // fall through to SQL fallback
    }

    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `name`, `street`, `city`, `state`, `postal_code`, `phone`, `country_code`'
            . ' FROM `facility` ORDER BY `billing_location` DESC, `primary_business_entity` DESC, `id` ASC LIMIT 1'
        );
        if ($rows !== [] && is_array($rows[0])) {
            return $rows[0];
        }
    } catch (Throwable) {
        // ignore
    }

    return [];
}

/**
 * @param list<string> $keys
 * @return array<string, string>
 */
function loadSgClinicSettings(array $keys): array
{
    if ($keys === []) {
        return [];
    }

    try {
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $rows = QueryUtils::fetchRecords(
            'SELECT `setting_key`, `setting_value` FROM `sg_clinic_settings`'
            . " WHERE `setting_key` IN ($placeholders)",
            $keys
        );
    } catch (Throwable) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $key = (string) ($row['setting_key'] ?? '');
        if ($key === '') {
            continue;
        }
        $out[$key] = (string) ($row['setting_value'] ?? '');
    }

    return $out;
}

function resolveSgPaymentMethodLabel(string $optionId): string
{
    $optionId = strtolower(trim($optionId));
    if ($optionId === '') {
        return '';
    }

    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `title` FROM `list_options`'
            . " WHERE `list_id` = 'sg_payment_method' AND `option_id` = ? AND `activity` = 1 LIMIT 1",
            [$optionId]
        );
        if ($rows !== [] && !empty($rows[0]['title'])) {
            return (string) $rows[0]['title'];
        }
    } catch (Throwable) {
        // list may be missing
    }

    $fallback = [
        'cash' => 'Cash',
        'paynow' => 'PayNow',
        'nets' => 'NETS',
        'card' => 'Card',
        'cheque' => 'Cheque',
        'other' => 'Other',
    ];

    return $fallback[$optionId] ?? ucfirst($optionId);
}

/**
 * @param array{fname?: string, mname?: string, lname?: string} $patient
 */
function formatSgPatientName(array $patient): string
{
    $parts = array_filter(
        [
            trim((string) ($patient['fname'] ?? '')),
            trim((string) ($patient['mname'] ?? '')),
            trim((string) ($patient['lname'] ?? '')),
        ],
        static fn(string $p): bool => $p !== ''
    );

    return implode(' ', $parts);
}

/**
 * Format SGD money for display (2 dp).
 */
function formatSgMoney(float $amount): string
{
    return number_format($amount, 2, '.', ',');
}

/**
 * Build multi-line clinic address for display.
 *
 * @param array<string, mixed> $clinic
 * @return list<string>
 */
function formatSgClinicAddressLines(array $clinic): array
{
    $lines = [];
    $street = trim((string) ($clinic['street'] ?? ''));
    if ($street !== '') {
        $lines[] = $street;
    }

    $cityLine = array_filter(
        [
            trim((string) ($clinic['city'] ?? '')),
            trim((string) ($clinic['state'] ?? '')),
            trim((string) ($clinic['postal_code'] ?? '')),
        ],
        static fn(string $p): bool => $p !== ''
    );
    if ($cityLine !== []) {
        $lines[] = implode(', ', $cityLine);
    }

    $country = trim((string) ($clinic['country_code'] ?? ''));
    if ($country !== '') {
        $lines[] = $country;
    }

    return $lines;
}

$addressLines = formatSgClinicAddressLines($clinic);
$phone = trim((string) ($clinic['phone'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($pageTitle); ?> <?php echo text($receiptNo); ?></title>
    <style>
        :root {
            --receipt-ink: #111;
            --receipt-muted: #444;
            --receipt-rule: #ccc;
        }

        body.sg-receipt-page {
            background: #f0f0f0;
            color: var(--receipt-ink);
        }

        .sg-receipt-toolbar {
            max-width: 148mm;
            margin: 1rem auto;
            display: flex;
            gap: 0.5rem;
            justify-content: flex-end;
        }

        .sg-receipt {
            max-width: 148mm; /* A5 width; also fine on A4 */
            margin: 0 auto 2rem;
            padding: 12mm 14mm;
            background: #fff;
            box-shadow: 0 1px 6px rgba(0, 0, 0, 0.12);
            font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
            font-size: 11pt;
            line-height: 1.4;
        }

        .sg-receipt h1 {
            font-size: 14pt;
            font-weight: 700;
            margin: 0 0 0.25rem;
        }

        .sg-receipt .clinic-meta {
            color: var(--receipt-muted);
            font-size: 10pt;
            margin-bottom: 0.75rem;
        }

        .sg-receipt .doc-title {
            text-align: center;
            font-size: 12pt;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 1rem 0 0.75rem;
            border-top: 1px solid var(--receipt-rule);
            border-bottom: 1px solid var(--receipt-rule);
            padding: 0.4rem 0;
        }

        .sg-receipt .meta-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 1rem;
            font-size: 10pt;
        }

        .sg-receipt .meta-grid th {
            text-align: left;
            font-weight: 600;
            width: 32%;
            padding: 0.15rem 0.4rem 0.15rem 0;
            vertical-align: top;
            color: var(--receipt-muted);
        }

        .sg-receipt .meta-grid td {
            padding: 0.15rem 0;
            vertical-align: top;
        }

        .sg-receipt .paid-badge {
            display: inline-block;
            font-weight: 700;
            font-size: 11pt;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            border: 2px solid var(--receipt-ink);
            padding: 0.15rem 0.6rem;
            margin: 0.25rem 0 0.75rem;
        }

        .sg-receipt table.lines {
            width: 100%;
            border-collapse: collapse;
            margin: 0.5rem 0 1rem;
        }

        .sg-receipt table.lines th,
        .sg-receipt table.lines td {
            padding: 0.35rem 0.25rem;
            border-bottom: 1px solid var(--receipt-rule);
            text-align: left;
        }

        .sg-receipt table.lines th.num,
        .sg-receipt table.lines td.num {
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .sg-receipt table.lines tfoot td {
            border-bottom: none;
            padding-top: 0.35rem;
        }

        .sg-receipt table.lines tfoot tr.total td {
            font-weight: 700;
            font-size: 12pt;
            border-top: 2px solid var(--receipt-ink);
            padding-top: 0.5rem;
        }

        .sg-receipt .footer-note {
            margin-top: 1.25rem;
            font-size: 9pt;
            color: var(--receipt-muted);
            border-top: 1px dashed var(--receipt-rule);
            padding-top: 0.5rem;
        }

        @media print {
            body.sg-receipt-page {
                background: #fff;
            }

            .sg-receipt-toolbar,
            .d-print-none {
                display: none !important;
            }

            .sg-receipt {
                max-width: none;
                width: 100%;
                margin: 0;
                padding: 8mm 10mm;
                box-shadow: none;
            }

            @page {
                size: A5 portrait;
                margin: 10mm;
            }
        }

        @media screen and (min-width: 210mm) {
            .sg-receipt {
                max-width: 180mm; /* closer to usable A4 content width on screen */
            }

            .sg-receipt-toolbar {
                max-width: 180mm;
            }
        }
    </style>
</head>
<body class="sg-receipt-page">
    <div class="sg-receipt-toolbar d-print-none">
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print();">
            <?php echo xlt('Print'); ?>
        </button>
        <a class="btn btn-secondary btn-sm" href="cash_pay.php?pid=<?php echo attr((string) (int) $receipt['pid']); ?>&amp;encounter=<?php echo attr((string) (int) $receipt['encounter']); ?>">
            <?php echo xlt('New receipt'); ?>
        </a>
    </div>

    <article class="sg-receipt" aria-label="<?php echo attr(xl('GST Receipt')); ?>">
        <header>
            <h1><?php echo text($clinicName); ?></h1>
            <div class="clinic-meta">
                <?php foreach ($addressLines as $line) { ?>
                    <div><?php echo text($line); ?></div>
                <?php } ?>
                <?php if ($phone !== '') { ?>
                    <div><?php echo xlt('Tel'); ?>: <?php echo text($phone); ?></div>
                <?php } ?>
                <?php if ($uen !== '') { ?>
                    <div><?php echo xlt('UEN'); ?>: <?php echo text($uen); ?></div>
                <?php } ?>
                <?php if ($gstRegNo !== '') { ?>
                    <div><?php echo xlt('GST Reg. No.'); ?>: <?php echo text($gstRegNo); ?></div>
                <?php } else { ?>
                    <div><?php echo xlt('Not GST-registered'); ?></div>
                <?php } ?>
            </div>
        </header>

        <div class="doc-title"><?php echo xlt('Tax Invoice / Receipt'); ?></div>
        <div class="paid-badge"><?php echo xlt('Paid'); ?></div>

        <table class="meta-grid">
            <tr>
                <th><?php echo xlt('Receipt No.'); ?></th>
                <td><?php echo text($receiptNo); ?></td>
            </tr>
            <tr>
                <th><?php echo xlt('Issued at'); ?></th>
                <td><?php echo text($issuedAt); ?></td>
            </tr>
            <tr>
                <th><?php echo xlt('Patient'); ?></th>
                <td><?php echo text($patientName !== '' ? $patientName : xl('Unknown')); ?></td>
            </tr>
            <?php if ($sgIdNumber !== '') { ?>
            <tr>
                <th><?php echo xlt('NRIC / FIN'); ?></th>
                <td><?php echo text($sgIdNumber); ?></td>
            </tr>
            <?php } ?>
            <tr>
                <th><?php echo xlt('Payment method'); ?></th>
                <td><?php echo text($paymentLabel); ?></td>
            </tr>
            <?php if ((int) $receipt['encounter'] > 0) { ?>
            <tr>
                <th><?php echo xlt('Encounter'); ?></th>
                <td><?php echo text((string) (int) $receipt['encounter']); ?></td>
            </tr>
            <?php } ?>
        </table>

        <table class="lines">
            <thead>
                <tr>
                    <th><?php echo xlt('Description'); ?></th>
                    <th class="num"><?php echo xlt('Amount (SGD)'); ?></th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><?php echo xlt('Medical services'); ?></td>
                    <td class="num"><?php echo text(formatSgMoney($subtotal)); ?></td>
                </tr>
            </tbody>
            <tfoot>
                <tr>
                    <td><?php echo xlt('Subtotal'); ?></td>
                    <td class="num"><?php echo text(formatSgMoney($subtotal)); ?></td>
                </tr>
                <tr>
                    <td>
                        <?php
                        echo text(
                            xl('GST') . ' (' . rtrim(rtrim(number_format($gstRate, 2, '.', ''), '0'), '.') . '%)'
                        );
                        ?>
                    </td>
                    <td class="num"><?php echo text(formatSgMoney($gstAmount)); ?></td>
                </tr>
                <tr class="total">
                    <td><?php echo xlt('Total (SGD)'); ?></td>
                    <td class="num"><?php echo text(formatSgMoney($total)); ?></td>
                </tr>
            </tfoot>
        </table>

        <div class="footer-note">
            <?php echo xlt('All amounts in Singapore Dollars (SGD).'); ?>
            <?php if ($gstRegNo !== '') { ?>
                <?php echo xlt('This is a computer-generated tax invoice / receipt.'); ?>
            <?php } else { ?>
                <?php echo xlt('This is a computer-generated receipt.'); ?>
            <?php } ?>
        </div>
    </article>
</body>
</html>
