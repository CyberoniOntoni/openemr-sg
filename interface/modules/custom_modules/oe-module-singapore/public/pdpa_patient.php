<?php

/**
 * SG PDPA patient consent capture panel.
 *
 * Capture grant/withdraw events for a patient against the active policy.
 * Marketing purposes are never pre-checked. Care purposes may pre-check
 * when the patient has no prior care_treatment grant.
 *
 * URL: pdpa_patient.php?pid=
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
use OpenEMR\Singapore\Pdpa\Consent\ConsentRepository;
use OpenEMR\Singapore\Pdpa\Consent\ConsentService;
use OpenEMR\Singapore\Pdpa\Consent\Purpose;
use OpenEMR\Singapore\Pdpa\Policy\PolicyRepository;
use InvalidArgumentException;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA patient consent');

$canRead = AclMain::aclCheckCore('patients', 'demo');
$canWrite = AclMain::aclCheckCore('patients', 'demo', '', 'write')
    || AclMain::aclCheckCore('patients', 'demo', '', 'addonly');

if (!$canRead) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for patients/demo: SG PDPA patient consent',
        $pageTitle
    );
}

$pid = (int) ($_GET['pid'] ?? $_POST['pid'] ?? 0);
if ($pid < 1) {
    AccessDeniedHelper::denyWithTemplate(
        'Missing or invalid pid for SG PDPA patient consent',
        $pageTitle
    );
}

$patient = loadPatientSummary($pid);
if ($patient === null) {
    AccessDeniedHelper::denyWithTemplate(
        'Patient not found for SG PDPA patient consent',
        $pageTitle
    );
}

$policyRepo = new PolicyRepository();
$consentRepo = new ConsentRepository();
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canWrite) {
        AccessDeniedHelper::denyWithTemplate(
            'ACL check failed for patients/demo write: SG PDPA patient consent',
            $pageTitle
        );
    }
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $parsed = parseConsentFormFromPost($_POST, $pid);
    if ($parsed['error'] !== null) {
        $error = $parsed['error'];
    } else {
        try {
            $active = $policyRepo->getActive();
            $policyId = $active !== null ? (int) ($active['id'] ?? 0) : null;
            if ($policyId !== null && $policyId < 1) {
                $policyId = null;
            }
            $policyVersion = $active !== null ? (string) ($active['version'] ?? '') : '';
            $capturedBy = (int) ($session->get('authUserID') ?? 0);
            $capturedAt = date('Y-m-d H:i:s');
            $count = 0;
            foreach ($parsed['purposes'] as $purposeCode) {
                $consentRepo->appendEvent([
                    'pid' => $pid,
                    'purpose_code' => $purposeCode,
                    'action' => $parsed['action'],
                    'policy_id' => $policyId,
                    'policy_version' => $policyVersion,
                    'channel' => $parsed['channel'],
                    'captured_by' => $capturedBy,
                    'captured_at' => $capturedAt,
                    'notes' => $parsed['notes'],
                    'source' => $parsed['source'],
                ]);
                $count++;
            }
            $success = xl('Consent events saved.') . ' (' . (string) $count . ')';
        } catch (InvalidArgumentException $e) {
            error_log('SG pdpa_patient validation failed: ' . $e->getMessage());
            $error = xl('Could not save consent. Check selected purposes and action.');
        } catch (Throwable $e) {
            error_log('SG pdpa_patient save failed: ' . $e->getMessage());
            $error = xl('Could not save consent. Ensure sql/sg/010_pdpa_policy_consent.sql has been applied.');
        }
    }
}

$activePolicy = null;
$events = [];
$currentState = [];
try {
    $activePolicy = $policyRepo->getActive();
    $events = $consentRepo->listEvents($pid);
    $currentState = ConsentService::currentState($events);
} catch (Throwable $e) {
    error_log('SG pdpa_patient load failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl('Could not load consent data. Ensure sql/sg/010_pdpa_policy_consent.sql has been applied.');
    }
}

$purposeLabels = purposeLabels();
$precheckCare = shouldPrecheckCare($events);
$defaultChecked = $precheckCare ? Purpose::defaultCarePrecheck() : [];
$history = array_reverse($events);

/**
 * @return array{fname: string, lname: string, DOB: string}|null
 */
function loadPatientSummary(int $pid): ?array
{
    try {
        $row = QueryUtils::querySingleRow(
            'SELECT `fname`, `lname`, `DOB` FROM `patient_data` WHERE `pid` = ?',
            [$pid]
        );
    } catch (Throwable) {
        return null;
    }
    if ($row === false || $row === []) {
        return null;
    }
    return [
        'fname' => (string) ($row['fname'] ?? ''),
        'lname' => (string) ($row['lname'] ?? ''),
        'DOB' => (string) ($row['DOB'] ?? ''),
    ];
}

/**
 * @return array<string, string> purpose_code => label
 */
function purposeLabels(): array
{
    return [
        Purpose::CARE_TREATMENT => xl('Care / Treatment'),
        Purpose::BILLING_ADMIN => xl('Billing / Administration'),
        Purpose::CARE_COORDINATION => xl('Care Coordination'),
        Purpose::MARKETING_SMS => xl('Marketing (SMS)'),
        Purpose::MARKETING_EMAIL => xl('Marketing (Email)'),
        Purpose::RESEARCH => xl('Research'),
    ];
}

/**
 * True when there is no prior care_treatment grant event (first-grant form).
 *
 * @param list<array<string, mixed>> $events
 */
function shouldPrecheckCare(array $events): bool
{
    foreach ($events as $event) {
        if (
            (string) ($event['purpose_code'] ?? '') === Purpose::CARE_TREATMENT
            && (string) ($event['action'] ?? '') === 'grant'
        ) {
            return false;
        }
    }
    return true;
}

/**
 * @param array<string, mixed> $post
 * @return array{
 *   purposes: list<string>,
 *   action: string,
 *   notes: string|null,
 *   source: string,
 *   channel: string,
 *   error: ?string
 * }
 */
function parseConsentFormFromPost(array $post, int $pid): array
{
    $allowedPurposes = Purpose::ALL();
    $rawPurposes = $post['purposes'] ?? [];
    if (!is_array($rawPurposes)) {
        $rawPurposes = [];
    }
    $purposes = [];
    foreach ($rawPurposes as $code) {
        $code = trim((string) $code);
        if ($code !== '' && in_array($code, $allowedPurposes, true) && !in_array($code, $purposes, true)) {
            $purposes[] = $code;
        }
    }

    $action = strtolower(trim((string) ($post['action'] ?? '')));
    $notesRaw = trim((string) ($post['notes'] ?? ''));
    $notes = $notesRaw === '' ? null : $notesRaw;
    $source = strtolower(trim((string) ($post['source'] ?? 'admin')));
    $channel = strtolower(trim((string) ($post['channel'] ?? 'in_person')));

    if ($purposes === []) {
        return [
            'purposes' => [],
            'action' => $action,
            'notes' => $notes,
            'source' => $source,
            'channel' => $channel,
            'error' => xl('Select at least one purpose.'),
        ];
    }
    if (!in_array($action, ['grant', 'withdraw'], true)) {
        return [
            'purposes' => $purposes,
            'action' => $action,
            'notes' => $notes,
            'source' => $source,
            'channel' => $channel,
            'error' => xl('Action must be grant or withdraw.'),
        ];
    }
    if (!in_array($source, ['admin', 'registration'], true)) {
        return [
            'purposes' => $purposes,
            'action' => $action,
            'notes' => $notes,
            'source' => $source,
            'channel' => $channel,
            'error' => xl('Source must be admin or registration.'),
        ];
    }
    if (!in_array($channel, ['in_person', 'phone', 'portal', 'other'], true)) {
        $channel = 'in_person';
    }

    // pid is validated by the page gate; keep in signature for clarity.
    unset($pid);

    return [
        'purposes' => $purposes,
        'action' => $action,
        'notes' => $notes,
        'source' => $source,
        'channel' => $channel,
        'error' => null,
    ];
}

/**
 * Human label for current consent action state.
 */
function stateLabel(?string $action): string
{
    return match ($action) {
        'grant' => xl('Granted'),
        'withdraw' => xl('Withdrawn'),
        'refuse' => xl('Refused'),
        default => xl('None'),
    };
}

$patientName = trim($patient['lname'] . ', ' . $patient['fname']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($pageTitle); ?></title>
</head>
<body class="container-fluid mt-3">
    <div class="row">
        <div class="col-lg-10 col-xl-8">
            <h3><?php echo xlt('SG PDPA patient consent'); ?></h3>
            <p class="mb-1">
                <strong><?php echo xlt('Patient'); ?>:</strong>
                <?php echo text($patientName); ?>
                (<?php echo xlt('PID'); ?> <?php echo text((string) $pid); ?>)
                <?php if ($patient['DOB'] !== '') { ?>
                    — <?php echo xlt('DOB'); ?>: <?php echo text($patient['DOB']); ?>
                <?php } ?>
            </p>
            <p class="text-muted">
                <?php echo xlt('Record purpose-level consent grants and withdrawals against the active privacy notice.'); ?>
            </p>

            <div class="alert alert-warning" role="status">
                <?php echo xlt('This tool supports your PDPA processes; it is not a legal compliance certificate.'); ?>
            </div>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status"><?php echo text($success); ?></div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <div class="card mb-4">
                <div class="card-header"><?php echo xlt('Active policy'); ?></div>
                <div class="card-body">
                    <?php if ($activePolicy === null) { ?>
                        <p class="text-muted mb-0">
                            <?php echo xlt('No active policy. Create and activate a version under Admin → Singapore clinic → PDPA policy before capturing consent.'); ?>
                        </p>
                    <?php } else { ?>
                        <p class="mb-1">
                            <strong><?php echo text((string) ($activePolicy['version'] ?? '')); ?></strong>
                            — <?php echo text((string) ($activePolicy['title'] ?? '')); ?>
                        </p>
                        <p class="mb-1 text-muted">
                            <?php echo xlt('Effective'); ?>:
                            <?php echo text((string) ($activePolicy['effective_from'] ?? '')); ?>
                        </p>
                        <?php
                        $summary = trim((string) ($activePolicy['summary_text'] ?? ''));
                        $fullUrl = trim((string) ($activePolicy['full_url'] ?? ''));
                        ?>
                        <?php if ($summary !== '') { ?>
                            <div class="border rounded p-2 bg-light mb-2" style="white-space: pre-wrap;"><?php
                                echo text($summary);
                            ?></div>
                        <?php } ?>
                        <?php if ($fullUrl !== '') { ?>
                            <p class="mb-0">
                                <a href="<?php echo attr($fullUrl); ?>" target="_blank" rel="noopener noreferrer">
                                    <?php echo xlt('Full policy'); ?>
                                </a>
                            </p>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>

            <h5><?php echo xlt('Current consent state'); ?></h5>
            <div class="table-responsive mb-4">
                <table class="table table-sm table-striped table-bordered">
                    <thead>
                    <tr>
                        <th><?php echo xlt('Purpose'); ?></th>
                        <th><?php echo xlt('State'); ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach (Purpose::ALL() as $code) { ?>
                        <tr>
                            <td><?php echo text($purposeLabels[$code] ?? $code); ?></td>
                            <td><?php echo text(stateLabel($currentState[$code] ?? null)); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>

            <?php if ($canWrite) { ?>
                <form method="post" action="pdpa_patient.php?pid=<?php echo attr_url((string) $pid); ?>"
                      class="card card-body mb-4">
                    <h5 class="mb-3"><?php echo xlt('Capture consent'); ?></h5>
                    <input type="hidden" name="csrf_token_form"
                           value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                    <input type="hidden" name="pid" value="<?php echo attr((string) $pid); ?>" />

                    <fieldset class="mb-3">
                        <legend class="col-form-label pt-0"><?php echo xlt('Purposes'); ?></legend>
                        <p class="small text-muted mb-2">
                            <?php echo xlt('Marketing options are never selected by default. Care-related options are pre-checked only when there is no prior care/treatment grant.'); ?>
                        </p>
                        <?php foreach (Purpose::ALL() as $code) {
                            $label = $purposeLabels[$code] ?? $code;
                            $isMarketing = Purpose::isMarketing($code);
                            $checked = !$isMarketing && in_array($code, $defaultChecked, true);
                            $inputId = 'purpose_' . $code;
                            ?>
                            <div class="form-check">
                                <input type="checkbox" class="form-check-input" id="<?php echo attr($inputId); ?>"
                                       name="purposes[]" value="<?php echo attr($code); ?>"
                                    <?php echo $checked ? ' checked' : ''; ?> />
                                <label class="form-check-label" for="<?php echo attr($inputId); ?>">
                                    <?php echo text($label); ?>
                                    <?php if ($isMarketing) { ?>
                                        <span class="badge badge-warning"><?php echo xlt('optional'); ?></span>
                                    <?php } ?>
                                </label>
                            </div>
                        <?php } ?>
                    </fieldset>

                    <div class="form-group mb-3">
                        <label for="action"><?php echo xlt('Action'); ?></label>
                        <select class="form-control" id="action" name="action" required>
                            <option value="grant"><?php echo xlt('Grant'); ?></option>
                            <option value="withdraw"><?php echo xlt('Withdraw'); ?></option>
                        </select>
                    </div>

                    <div class="form-group mb-3">
                        <label for="source"><?php echo xlt('Source'); ?></label>
                        <select class="form-control" id="source" name="source" required>
                            <option value="admin"><?php echo xlt('Admin / chart'); ?></option>
                            <option value="registration"><?php echo xlt('Registration'); ?></option>
                        </select>
                    </div>

                    <div class="form-group mb-3">
                        <label for="channel"><?php echo xlt('Channel'); ?></label>
                        <select class="form-control" id="channel" name="channel">
                            <option value="in_person"><?php echo xlt('In person'); ?></option>
                            <option value="phone"><?php echo xlt('Phone'); ?></option>
                            <option value="portal"><?php echo xlt('Portal'); ?></option>
                            <option value="other"><?php echo xlt('Other'); ?></option>
                        </select>
                    </div>

                    <div class="form-group mb-3">
                        <label for="notes"><?php echo xlt('Notes'); ?></label>
                        <textarea class="form-control" id="notes" name="notes" rows="3"></textarea>
                    </div>

                    <?php if ($activePolicy === null) { ?>
                        <div class="alert alert-warning py-2" role="status">
                            <?php echo xlt('No active policy: events will be stored without a policy version snapshot. Activate a policy under Admin when ready.'); ?>
                        </div>
                    <?php } ?>
                    <button type="submit" class="btn btn-primary">
                        <?php echo xlt('Save consent events'); ?>
                    </button>
                </form>
            <?php } else { ?>
                <div class="alert alert-info" role="status">
                    <?php echo xlt('You have read-only access. Contact an administrator to grant patients demographics write permission to capture consent.'); ?>
                </div>
            <?php } ?>

            <h5><?php echo xlt('Event history'); ?></h5>
            <?php if ($history === []) { ?>
                <p class="text-muted"><?php echo xlt('No consent events recorded for this patient.'); ?></p>
            <?php } else { ?>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-striped table-bordered">
                        <thead>
                        <tr>
                            <th><?php echo xlt('When'); ?></th>
                            <th><?php echo xlt('Purpose'); ?></th>
                            <th><?php echo xlt('Action'); ?></th>
                            <th><?php echo xlt('Policy'); ?></th>
                            <th><?php echo xlt('Source'); ?></th>
                            <th><?php echo xlt('By'); ?></th>
                            <th><?php echo xlt('Notes'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($history as $row) {
                            $pCode = (string) ($row['purpose_code'] ?? '');
                            ?>
                            <tr>
                                <td><?php echo text((string) ($row['captured_at'] ?? '')); ?></td>
                                <td><?php echo text($purposeLabels[$pCode] ?? $pCode); ?></td>
                                <td><?php echo text(stateLabel((string) ($row['action'] ?? ''))); ?></td>
                                <td><?php echo text((string) ($row['policy_version'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['source'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['captured_by'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['notes'] ?? '')); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </div>
</body>
</html>
