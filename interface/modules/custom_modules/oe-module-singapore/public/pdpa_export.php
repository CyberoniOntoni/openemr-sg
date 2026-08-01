<?php

/**
 * SG PDPA scoped patient data export package builder and download.
 *
 * POST generate: pid + optional request_id (requires identity verified on request).
 * GET download: authenticated stream of export zip by id.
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
use OpenEMR\Singapore\Pdpa\Access\RequestRepository;
use OpenEMR\Singapore\Pdpa\Export\ExportBuilder;
use OpenEMR\Singapore\Pdpa\Export\ExportManifest;
use InvalidArgumentException;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA export');

$canAccess = AclMain::aclCheckCore('patients', 'med')
    || AclMain::aclCheckCore('admin', 'super');

if (!$canAccess) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for patients/med or admin/super: SG PDPA export',
        $pageTitle
    );
}

$builder = new ExportBuilder();
$requestRepo = new RequestRepository();
$userId = (int) ($session->get('authUserID') ?? 0);
$success = '';
$error = '';
$lastResult = null;

// --- Authenticated download (GET action=download) ---
if (($_GET['action'] ?? '') === 'download') {
    $exportId = (int) ($_GET['export_id'] ?? 0);
    if ($exportId < 1) {
        AccessDeniedHelper::denyWithTemplate(
            'Missing export_id for SG PDPA export download',
            $pageTitle
        );
    }
    try {
        $row = $builder->find($exportId);
        if ($row === null) {
            AccessDeniedHelper::denyWithTemplate(
                'Export not found for SG PDPA export download',
                $pageTitle
            );
        }
        $path = $builder->resolveAbsolutePath($row);
        if (!is_file($path) || !is_readable($path)) {
            http_response_code(404);
            echo xlt('Export package file is missing on the server.');
            exit;
        }

        $expectedSha = strtolower(trim((string) ($row['sha256'] ?? '')));
        if ($expectedSha !== '') {
            $actualSha = hash_file('sha256', $path);
            if ($actualSha === false || strtolower($actualSha) !== $expectedSha) {
                error_log('SG pdpa_export download integrity mismatch for export_id=' . $exportId);
                http_response_code(500);
                echo xlt('Export package integrity check failed. Contact an administrator.');
                exit;
            }
        }

        $filename = 'pdpa_export_' . $exportId . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    } catch (Throwable $e) {
        error_log('SG pdpa_export download failed: ' . $e->getMessage());
        http_response_code(500);
        echo xlt('Could not download export package.');
        exit;
    }
}

// Prefill from query
$pid = (int) ($_GET['pid'] ?? $_POST['pid'] ?? 0);
$requestId = (int) ($_GET['request_id'] ?? $_POST['request_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'generate') {
        $pid = (int) ($_POST['pid'] ?? 0);
        $requestIdRaw = trim((string) ($_POST['request_id'] ?? ''));
        $requestIdForBuild = null;
        if ($requestIdRaw !== '') {
            if (!ctype_digit($requestIdRaw) || (int) $requestIdRaw < 1) {
                $error = xl('Request ID must be a positive integer or empty.');
            } else {
                $requestIdForBuild = (int) $requestIdRaw;
                $requestId = $requestIdForBuild;
            }
        } else {
            $requestId = 0;
        }

        if ($error === '' && $pid < 1) {
            $error = xl('Patient ID is required and must be a positive integer.');
        }

        if ($error === '') {
            $patient = loadPatientName($pid);
            if ($patient === null) {
                $error = xl('Patient not found.');
            } else {
                try {
                    $lastResult = $builder->build($pid, $requestIdForBuild, $userId);
                    $success = xl('Export package created.')
                        . ' '
                        . xl('Export ID')
                        . ': '
                        . (string) $lastResult['export_id'];
                } catch (InvalidArgumentException $e) {
                    error_log('SG pdpa_export generate validation failed: ' . $e->getMessage());
                    $msg = $e->getMessage();
                    if (str_contains($msg, 'Identity must be verified')) {
                        $error = xl('Identity must be verified on the access request before generating an export.');
                    } elseif (str_contains($msg, 'Request not found')) {
                        $error = xl('Access request not found.');
                    } elseif (str_contains($msg, 'does not match')) {
                        $error = xl('Request patient does not match the selected patient ID.');
                    } else {
                        $error = xl('Could not generate export. Check patient ID and request identity verification.');
                    }
                } catch (Throwable $e) {
                    error_log('SG pdpa_export generate failed: ' . $e->getMessage());
                    $error = xl('Could not generate export. Ensure sql/sg/012_pdpa_export_retention.sql has been applied and ZipArchive is available.');
                }
            }
        }
    }
}

$patientSummary = $pid > 0 ? loadPatientName($pid) : null;
$requestSummary = null;
if ($requestId > 0) {
    try {
        $requestSummary = $requestRepo->find($requestId);
    } catch (Throwable $e) {
        error_log('SG pdpa_export load request failed: ' . $e->getMessage());
        $requestSummary = null;
    }
}

$recentExports = [];
if ($pid > 0) {
    try {
        $recentExports = $builder->listForPatient($pid);
    } catch (Throwable $e) {
        error_log('SG pdpa_export list failed: ' . $e->getMessage());
        if ($error === '') {
            $error = xl('Could not list prior exports. Ensure sql/sg/012_pdpa_export_retention.sql has been applied.');
        }
    }
}

$sectionLabels = ExportManifest::sectionLabels();
$exclusions = ExportManifest::defaultExclusions();

/**
 * @return array{fname: string, lname: string, DOB: string}|null
 */
function loadPatientName(int $pid): ?array
{
    if ($pid < 1) {
        return null;
    }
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($pageTitle); ?></title>
</head>
<body class="container-fluid mt-3">
    <div class="row">
        <div class="col-lg-10 col-xl-9">
            <h3><?php echo xlt('SG PDPA export'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Generate a scoped CSV package for a patient access request. Downloads require an authenticated session.'); ?>
            </p>

            <div class="alert alert-warning" role="status">
                <?php echo xlt('This tool supports your PDPA processes; it is not a legal compliance certificate.'); ?>
                <?php echo ' '; ?>
                <?php echo xlt('When linked to an access request, identity must be verified first.'); ?>
            </div>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status">
                    <?php echo text($success); ?>
                    <?php if (is_array($lastResult) && !empty($lastResult['export_id'])) { ?>
                        <div class="mt-2">
                            <a class="btn btn-sm btn-success"
                               href="pdpa_export.php?action=download&amp;export_id=<?php echo attr_url(
                                   (string) $lastResult['export_id']
                               ); ?>"
                               onclick="top.restoreSession()">
                                <?php echo xlt('Download package'); ?>
                            </a>
                            <?php if (!empty($lastResult['sha256'])) { ?>
                                <div class="small text-muted mt-1">
                                    SHA-256: <code><?php echo text((string) $lastResult['sha256']); ?></code>
                                </div>
                            <?php } ?>
                        </div>
                    <?php } ?>
                </div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <div class="card card-body mb-4">
                <h5 class="mb-3"><?php echo xlt('Package contents'); ?></h5>
                <p class="mb-2"><?php echo xlt('Included when available:'); ?></p>
                <ul>
                    <?php foreach (ExportManifest::defaultSections() as $section) { ?>
                        <li>
                            <strong><?php echo text($section); ?></strong>
                            — <?php echo text($sectionLabels[$section] ?? $section); ?>
                        </li>
                    <?php } ?>
                </ul>
                <p class="mb-2"><?php echo xlt('Not included in Phase 2:'); ?></p>
                <ul class="mb-0">
                    <?php foreach ($exclusions as $item) { ?>
                        <li><?php echo text($item); ?></li>
                    <?php } ?>
                </ul>
            </div>

            <form method="post" action="pdpa_export.php" class="card card-body mb-4">
                <h5 class="mb-3"><?php echo xlt('Generate export'); ?></h5>
                <input type="hidden" name="csrf_token_form"
                       value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                <input type="hidden" name="action" value="generate" />

                <div class="row">
                    <div class="col-md-4 form-group mb-3">
                        <label for="pid"><?php echo xlt('Patient ID'); ?> <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="pid" name="pid" min="1" required
                               value="<?php echo attr($pid > 0 ? (string) $pid : ''); ?>" />
                        <?php if ($patientSummary !== null) { ?>
                            <small class="form-text text-muted">
                                <?php echo text(
                                    trim($patientSummary['lname'] . ', ' . $patientSummary['fname'])
                                    . ($patientSummary['DOB'] !== '' ? ' · DOB ' . $patientSummary['DOB'] : '')
                                ); ?>
                            </small>
                        <?php } ?>
                    </div>
                    <div class="col-md-4 form-group mb-3">
                        <label for="request_id"><?php echo xlt('Access request ID'); ?></label>
                        <input type="number" class="form-control" id="request_id" name="request_id" min="1"
                               value="<?php echo attr($requestId > 0 ? (string) $requestId : ''); ?>" />
                        <small class="form-text text-muted">
                            <?php echo xlt('Optional for ad-hoc export. Required identity verification when set.'); ?>
                        </small>
                        <?php if ($requestSummary !== null) { ?>
                            <small class="form-text d-block">
                                <?php echo xlt('Status'); ?>:
                                <?php echo text((string) ($requestSummary['status'] ?? '')); ?>
                                ·
                                <?php echo xlt('Verified'); ?>:
                                <?php echo text(
                                    ((int) ($requestSummary['identity_verified'] ?? 0) === 1)
                                        ? xl('Yes')
                                        : xl('No')
                                ); ?>
                            </small>
                        <?php } ?>
                    </div>
                    <div class="col-md-4 form-group mb-3 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary">
                            <?php echo xlt('Generate package'); ?>
                        </button>
                    </div>
                </div>
            </form>

            <?php if ($pid > 0) { ?>
                <h5><?php echo xlt('Prior exports for this patient'); ?></h5>
                <?php if ($recentExports === []) { ?>
                    <p class="text-muted"><?php echo xlt('No exports recorded for this patient yet.'); ?></p>
                <?php } else { ?>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm table-striped table-bordered">
                            <thead>
                            <tr>
                                <th><?php echo xlt('Export ID'); ?></th>
                                <th><?php echo xlt('Created'); ?></th>
                                <th><?php echo xlt('Request'); ?></th>
                                <th><?php echo xlt('By'); ?></th>
                                <th><?php echo xlt('SHA-256'); ?></th>
                                <th><?php echo xlt(''); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentExports as $ex) { ?>
                                <tr>
                                    <td><?php echo text((string) ($ex['id'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($ex['created_at'] ?? '')); ?></td>
                                    <td><?php echo text(
                                        $ex['request_id'] !== null && $ex['request_id'] !== ''
                                            ? (string) $ex['request_id']
                                            : '—'
                                    ); ?></td>
                                    <td><?php echo text((string) ($ex['created_by'] ?? '')); ?></td>
                                    <td class="small"><code><?php echo text(
                                        substr((string) ($ex['sha256'] ?? ''), 0, 16)
                                        . (strlen((string) ($ex['sha256'] ?? '')) > 16 ? '…' : '')
                                    ); ?></code></td>
                                    <td>
                                        <a href="pdpa_export.php?action=download&amp;export_id=<?php echo attr_url(
                                            (string) ($ex['id'] ?? '')
                                        ); ?>"
                                           onclick="top.restoreSession()">
                                            <?php echo xlt('Download'); ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            <?php } ?>

            <p class="text-muted">
                <a href="pdpa_requests.php" onclick="top.restoreSession()">
                    <?php echo xlt('Back to PDPA requests'); ?>
                </a>
            </p>
        </div>
    </div>
</body>
</html>
