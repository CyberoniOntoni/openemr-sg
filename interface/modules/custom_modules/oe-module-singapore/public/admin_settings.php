<?php

/**
 * Singapore clinic settings admin page.
 *
 * CRUD for sg_clinic_settings: UEN, GST, receipt prefix, unique NRIC toggle.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('Singapore clinic settings');

if (
    !AclMain::aclCheckCore('admin', 'super')
    && !AclMain::aclCheckCore('admin', 'users')
    && !AclMain::aclCheckCore('acct', 'bill', '', 'write')
) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for admin or acct/bill write: SG clinic settings',
        $pageTitle
    );
}

$success = '';
$error = '';
$settings = loadSgAdminSettings();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $parsed = parseSgAdminSettingsFromPost($_POST);
    if ($parsed['error'] !== null) {
        $error = $parsed['error'];
        $settings = array_merge($settings, $parsed['values']);
    } else {
        try {
            saveSgAdminSettings($parsed['values']);
            $settings = loadSgAdminSettings();
            $success = xl('Settings saved.');
        } catch (Throwable $e) {
            error_log('SG admin_settings save failed: ' . $e->getMessage());
            $error = xl('Could not save settings. Ensure sql/sg/002_sg_billing_config_receipts.sql has been applied.');
            $settings = array_merge($settings, $parsed['values']);
        }
    }
}

/**
 * Editable setting keys (excludes receipt_next_seq — system-managed).
 *
 * @return list<string>
 */
function sgAdminSettingKeys(): array
{
    return [
        'uen',
        'gst_reg_no',
        'gst_rate',
        'gst_mode',
        'receipt_prefix',
        'sg_unique_nric',
    ];
}

/**
 * @return array<string, string>
 */
function sgAdminSettingDefaults(): array
{
    return [
        'uen' => '',
        'gst_reg_no' => '',
        'gst_rate' => '9',
        'gst_mode' => 'inclusive',
        'receipt_prefix' => 'RCP',
        'sg_unique_nric' => '0',
    ];
}

/**
 * @return array<string, string>
 */
function loadSgAdminSettings(): array
{
    $keys = sgAdminSettingKeys();
    $out = sgAdminSettingDefaults();

    try {
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $rows = QueryUtils::fetchRecords(
            'SELECT `setting_key`, `setting_value` FROM `sg_clinic_settings`'
            . " WHERE `setting_key` IN ($placeholders)",
            $keys
        );
    } catch (Throwable) {
        return $out;
    }

    foreach ($rows as $row) {
        $key = (string) ($row['setting_key'] ?? '');
        if ($key === '' || !array_key_exists($key, $out)) {
            continue;
        }
        $out[$key] = (string) ($row['setting_value'] ?? '');
    }

    return $out;
}

/**
 * @param array<string, mixed> $post
 * @return array{values: array<string, string>, error: ?string}
 */
function parseSgAdminSettingsFromPost(array $post): array
{
    $uen = trim((string) ($post['uen'] ?? ''));
    $gstRegNo = trim((string) ($post['gst_reg_no'] ?? ''));
    $gstRateRaw = trim((string) ($post['gst_rate'] ?? ''));
    $gstMode = strtolower(trim((string) ($post['gst_mode'] ?? 'inclusive')));
    $receiptPrefix = trim((string) ($post['receipt_prefix'] ?? ''));
    $uniqueNric = !empty($post['sg_unique_nric']) ? '1' : '0';

    $values = [
        'uen' => $uen,
        'gst_reg_no' => $gstRegNo,
        'gst_rate' => $gstRateRaw,
        'gst_mode' => $gstMode,
        'receipt_prefix' => $receiptPrefix,
        'sg_unique_nric' => $uniqueNric,
    ];

    if (strlen($uen) > 32) {
        return ['values' => $values, 'error' => xl('UEN must be 32 characters or fewer.')];
    }
    if (strlen($gstRegNo) > 64) {
        return ['values' => $values, 'error' => xl('GST registration number must be 64 characters or fewer.')];
    }
    if ($gstRateRaw === '' || !is_numeric($gstRateRaw)) {
        return ['values' => $values, 'error' => xl('GST rate must be a number.')];
    }
    $gstRate = round((float) $gstRateRaw, 2, PHP_ROUND_HALF_UP);
    if ($gstRate < 0 || $gstRate > 100) {
        return ['values' => $values, 'error' => xl('GST rate must be between 0 and 100.')];
    }
    if (!in_array($gstMode, ['inclusive', 'exclusive'], true)) {
        return ['values' => $values, 'error' => xl('GST mode must be inclusive or exclusive.')];
    }
    if ($receiptPrefix === '' || strlen($receiptPrefix) > 16) {
        return ['values' => $values, 'error' => xl('Receipt prefix is required (max 16 characters).')];
    }
    if (!preg_match('/^[A-Za-z0-9_\-]+$/', $receiptPrefix)) {
        return [
            'values' => $values,
            'error' => xl('Receipt prefix may only contain letters, numbers, underscore, and hyphen.'),
        ];
    }

    $values['gst_rate'] = (string) $gstRate;
    $values['gst_mode'] = $gstMode;
    $values['receipt_prefix'] = $receiptPrefix;

    return ['values' => $values, 'error' => null];
}

/**
 * Upsert editable clinic settings. Does not touch receipt_next_seq.
 *
 * @param array<string, string> $values
 */
function saveSgAdminSettings(array $values): void
{
    foreach (sgAdminSettingKeys() as $key) {
        if (!array_key_exists($key, $values)) {
            continue;
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `sg_clinic_settings` (`setting_key`, `setting_value`) VALUES (?, ?)'
            . ' ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)',
            [$key, $values[$key]]
        );
    }
}

$gstMode = $settings['gst_mode'] === 'exclusive' ? 'exclusive' : 'inclusive';
$uniqueNricChecked = $settings['sg_unique_nric'] === '1' || $settings['sg_unique_nric'] === 'true';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($pageTitle); ?></title>
</head>
<body class="container-fluid mt-3">
    <div class="row">
        <div class="col-md-8 col-lg-6">
            <h3><?php echo xlt('Singapore clinic settings'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Clinic UEN, GST, receipt numbering prefix, and patient NRIC uniqueness for cash clinic Phase 1.'); ?>
            </p>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status"><?php echo text($success); ?></div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <form method="post" action="admin_settings.php" class="card card-body">
                <input type="hidden" name="csrf_token_form"
                       value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />

                <div class="form-group mb-3">
                    <label for="uen"><?php echo xlt('UEN'); ?></label>
                    <input type="text" class="form-control" id="uen" name="uen" maxlength="32"
                           value="<?php echo attr($settings['uen']); ?>"
                           autocomplete="off" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Business Unique Entity Number printed on receipts.'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="gst_reg_no"><?php echo xlt('GST registration number'); ?></label>
                    <input type="text" class="form-control" id="gst_reg_no" name="gst_reg_no" maxlength="64"
                           value="<?php echo attr($settings['gst_reg_no']); ?>"
                           autocomplete="off" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Leave blank if not GST-registered (receipt will show “Not GST-registered”).'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="gst_rate"><?php echo xlt('GST rate (%)'); ?></label>
                    <input type="number" min="0" max="100" step="0.01" class="form-control" id="gst_rate"
                           name="gst_rate" required
                           value="<?php echo attr($settings['gst_rate']); ?>" />
                </div>

                <div class="form-group mb-3">
                    <label for="gst_mode"><?php echo xlt('GST mode'); ?></label>
                    <select class="form-control" id="gst_mode" name="gst_mode" required>
                        <option value="inclusive"<?php echo $gstMode === 'inclusive' ? ' selected' : ''; ?>>
                            <?php echo xlt('Inclusive (amount includes GST)'); ?>
                        </option>
                        <option value="exclusive"<?php echo $gstMode === 'exclusive' ? ' selected' : ''; ?>>
                            <?php echo xlt('Exclusive (GST added on top)'); ?>
                        </option>
                    </select>
                </div>

                <div class="form-group mb-3">
                    <label for="receipt_prefix"><?php echo xlt('Receipt prefix'); ?></label>
                    <input type="text" class="form-control" id="receipt_prefix" name="receipt_prefix"
                           maxlength="16" required
                           value="<?php echo attr($settings['receipt_prefix']); ?>"
                           autocomplete="off" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Used with the sequential counter (e.g. RCP-000001). Changing the prefix does not reset the sequence.'); ?>
                    </small>
                </div>

                <div class="form-group mb-3 form-check">
                    <input type="checkbox" class="form-check-input" id="sg_unique_nric" name="sg_unique_nric"
                           value="1"<?php echo $uniqueNricChecked ? ' checked' : ''; ?> />
                    <label class="form-check-label" for="sg_unique_nric">
                        <?php echo xlt('Enforce unique NRIC/FIN among patients'); ?>
                    </label>
                    <small class="form-text text-muted d-block">
                        <?php echo xlt('When enabled, validated NRIC/FIN values must be unique across active patients (hard block). When off, duplicates may only warn (future patient UI).'); ?>
                    </small>
                </div>

                <button type="submit" class="btn btn-primary">
                    <?php echo xlt('Save settings'); ?>
                </button>
            </form>
        </div>
    </div>
</body>
</html>
