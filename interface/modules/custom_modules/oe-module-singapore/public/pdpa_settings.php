<?php

/**
 * SG PDPA clinic settings admin page.
 *
 * Due days and retention parameters via PdpaSettings (sg_clinic_settings).
 * Does not expose auto-delete of clinical records.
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
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Singapore\Pdpa\Settings\PdpaSettings;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA settings');

if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for admin/super: SG PDPA settings',
        $pageTitle
    );
}

$success = '';
$error = '';
$settings = loadPdpaAdminSettings();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $parsed = parsePdpaSettingsFromPost($_POST);
    if ($parsed['error'] !== null) {
        $error = $parsed['error'];
        $settings = array_merge($settings, $parsed['values']);
    } else {
        try {
            PdpaSettings::set(PdpaSettings::KEY_DUE_DAYS, $parsed['values']['pdpa_request_due_days']);
            PdpaSettings::set(
                PdpaSettings::KEY_RETENTION_ADULT_YEARS,
                $parsed['values']['retention_adult_years']
            );
            PdpaSettings::set(
                PdpaSettings::KEY_RETENTION_PAEDIATRIC_UNTIL_AGE,
                $parsed['values']['retention_paediatric_until_age']
            );
            PdpaSettings::set(
                PdpaSettings::KEY_RETENTION_ANCHOR,
                $parsed['values']['retention_anchor']
            );
            $settings = loadPdpaAdminSettings();
            $success = xl('PDPA settings saved.');
        } catch (Throwable $e) {
            error_log('SG pdpa_settings save failed: ' . $e->getMessage());
            $error = xl('Could not save settings. Ensure sql/sg/010_pdpa_policy_consent.sql has been applied.');
            $settings = array_merge($settings, $parsed['values']);
        }
    }
}

/**
 * @return array{
 *   pdpa_request_due_days: string,
 *   retention_adult_years: string,
 *   retention_paediatric_until_age: string,
 *   retention_anchor: string
 * }
 */
function loadPdpaAdminSettings(): array
{
    return [
        'pdpa_request_due_days' => (string) PdpaSettings::getDueDays(),
        'retention_adult_years' => (string) PdpaSettings::getRetentionAdultYears(),
        'retention_paediatric_until_age' => (string) PdpaSettings::getRetentionPaediatricUntilAge(),
        'retention_anchor' => PdpaSettings::getRetentionAnchor(),
    ];
}

/**
 * @param array<string, mixed> $post
 * @return array{
 *   values: array{
 *     pdpa_request_due_days: string,
 *     retention_adult_years: string,
 *     retention_paediatric_until_age: string,
 *     retention_anchor: string
 *   },
 *   error: ?string
 * }
 */
function parsePdpaSettingsFromPost(array $post): array
{
    $dueDaysRaw = trim((string) ($post['pdpa_request_due_days'] ?? ''));
    $adultYearsRaw = trim((string) ($post['retention_adult_years'] ?? ''));
    $paediatricAgeRaw = trim((string) ($post['retention_paediatric_until_age'] ?? ''));
    $anchor = strtolower(trim((string) ($post['retention_anchor'] ?? '')));

    $values = [
        'pdpa_request_due_days' => $dueDaysRaw,
        'retention_adult_years' => $adultYearsRaw,
        'retention_paediatric_until_age' => $paediatricAgeRaw,
        'retention_anchor' => $anchor,
    ];

    if ($dueDaysRaw === '' || !ctype_digit($dueDaysRaw) || (int) $dueDaysRaw < 1) {
        return [
            'values' => $values,
            'error' => xl('Access / correction request due days must be a positive whole number.'),
        ];
    }
    if ($adultYearsRaw === '' || !ctype_digit($adultYearsRaw) || (int) $adultYearsRaw < 1) {
        return [
            'values' => $values,
            'error' => xl('Adult retention years must be a positive whole number.'),
        ];
    }
    if ($paediatricAgeRaw === '' || !ctype_digit($paediatricAgeRaw) || (int) $paediatricAgeRaw < 1) {
        return [
            'values' => $values,
            'error' => xl('Paediatric retention until age must be a positive whole number.'),
        ];
    }
    if (!in_array($anchor, PdpaSettings::ALLOWED_ANCHORS, true)) {
        return [
            'values' => $values,
            'error' => xl('Retention anchor must be last encounter or patient created date.'),
        ];
    }

    $values['pdpa_request_due_days'] = (string) (int) $dueDaysRaw;
    $values['retention_adult_years'] = (string) (int) $adultYearsRaw;
    $values['retention_paediatric_until_age'] = (string) (int) $paediatricAgeRaw;
    $values['retention_anchor'] = $anchor;

    return ['values' => $values, 'error' => null];
}

$anchor = in_array($settings['retention_anchor'], PdpaSettings::ALLOWED_ANCHORS, true)
    ? $settings['retention_anchor']
    : PdpaSettings::DEFAULT_RETENTION_ANCHOR;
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
            <h3><?php echo xlt('SG PDPA settings'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Request SLA and clinical record retention parameters for Singapore PDPA workflows.'); ?>
            </p>

            <div class="alert alert-warning" role="status">
                <?php echo xlt('This tool supports your PDPA processes; it is not a legal compliance certificate.'); ?>
            </div>

            <div class="alert alert-info" role="status">
                <?php echo xlt('Retention settings support review and hold decisions only. Automatic deletion of clinical records is not available.'); ?>
            </div>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status"><?php echo text($success); ?></div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <form method="post" action="pdpa_settings.php" class="card card-body">
                <input type="hidden" name="csrf_token_form"
                       value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />

                <div class="form-group mb-3">
                    <label for="pdpa_request_due_days">
                        <?php echo xlt('Access / correction request due days'); ?>
                    </label>
                    <input type="number" min="1" step="1" class="form-control" id="pdpa_request_due_days"
                           name="pdpa_request_due_days" required
                           value="<?php echo attr($settings['pdpa_request_due_days']); ?>" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Calendar days after received date for access and correction request SLA (default 30).'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="retention_adult_years">
                        <?php echo xlt('Adult retention (years)'); ?>
                    </label>
                    <input type="number" min="1" step="1" class="form-control" id="retention_adult_years"
                           name="retention_adult_years" required
                           value="<?php echo attr($settings['retention_adult_years']); ?>" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Years after the retention anchor for adult clinical records (default 6).'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="retention_paediatric_until_age">
                        <?php echo xlt('Paediatric retention until age'); ?>
                    </label>
                    <input type="number" min="1" step="1" class="form-control"
                           id="retention_paediatric_until_age"
                           name="retention_paediatric_until_age" required
                           value="<?php echo attr($settings['retention_paediatric_until_age']); ?>" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Retain paediatric records until this age in years (default 21).'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="retention_anchor"><?php echo xlt('Retention anchor'); ?></label>
                    <select class="form-control" id="retention_anchor" name="retention_anchor" required>
                        <option value="last_encounter"<?php echo $anchor === 'last_encounter' ? ' selected' : ''; ?>>
                            <?php echo xlt('Last encounter'); ?>
                        </option>
                        <option value="patient_created"<?php echo $anchor === 'patient_created' ? ' selected' : ''; ?>>
                            <?php echo xlt('Patient created date'); ?>
                        </option>
                    </select>
                    <small class="form-text text-muted">
                        <?php echo xlt('Date used as the start of the adult retention period.'); ?>
                    </small>
                </div>

                <button type="submit" class="btn btn-primary">
                    <?php echo xlt('Save PDPA settings'); ?>
                </button>
            </form>
        </div>
    </div>
</body>
</html>
