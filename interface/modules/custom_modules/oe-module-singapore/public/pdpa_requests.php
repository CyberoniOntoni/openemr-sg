<?php

/**
 * SG PDPA access / correction request desk.
 *
 * List, filter, create, and update identity / status / notes for
 * sg_pdpa_request rows via RequestRepository.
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
use OpenEMR\Singapore\Pdpa\Access\RequestRepository;
use InvalidArgumentException;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA requests');

$canAccess = AclMain::aclCheckCore('patients', 'med')
    || AclMain::aclCheckCore('admin', 'super');

if (!$canAccess) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for patients/med or admin/super: SG PDPA requests',
        $pageTitle
    );
}

$repo = new RequestRepository();
$success = '';
$error = '';
$userId = (int) ($session->get('authUserID') ?? 0);

$editId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

// Filters from GET
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$filterType = trim((string) ($_GET['type'] ?? ''));
$filterOverdue = !empty($_GET['overdue']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $parsed = parseCreateFormFromPost($_POST);
        if ($parsed['error'] !== null) {
            $error = $parsed['error'];
        } else {
            try {
                $newId = $repo->create(array_merge($parsed['values'], [
                    'created_by' => $userId,
                ]));
                $success = xl('Request created.');
                header(
                    'Location: pdpa_requests.php?id=' . rawurlencode((string) $newId)
                    . '&created=1'
                );
                exit;
            } catch (InvalidArgumentException $e) {
                error_log('SG pdpa_requests create validation failed: ' . $e->getMessage());
                $error = xl('Could not create request. Check type, dates, and field lengths.');
            } catch (Throwable $e) {
                error_log('SG pdpa_requests create failed: ' . $e->getMessage());
                $error = xl('Could not create request. Ensure sql/sg/011_pdpa_access_requests.sql has been applied.');
            }
        }
    } elseif ($action === 'update') {
        $editId = (int) ($_POST['id'] ?? 0);
        $parsed = parseUpdateFormFromPost($_POST);
        if ($editId < 1) {
            $error = xl('Missing request id.');
        } elseif ($parsed['error'] !== null) {
            $error = $parsed['error'];
        } else {
            try {
                $existing = $repo->find($editId);
                if ($existing === null) {
                    $error = xl('Request not found.');
                } else {
                    $repo->updateDetails($editId, $parsed['values'], $userId);

                    $newStatus = $parsed['new_status'];
                    $currentStatus = strtolower((string) ($existing['status'] ?? ''));
                    if ($newStatus !== '' && $newStatus !== $currentStatus) {
                        $repo->transitionStatus(
                            $editId,
                            $newStatus,
                            $userId,
                            $parsed['status_note']
                        );
                    }

                    $success = xl('Request updated.');
                }
            } catch (InvalidArgumentException $e) {
                error_log('SG pdpa_requests update validation failed: ' . $e->getMessage());
                $error = xl('Could not update request. Check status transition and field values.');
            } catch (Throwable $e) {
                error_log('SG pdpa_requests update failed: ' . $e->getMessage());
                $error = xl('Could not update request. Ensure sql/sg/011_pdpa_access_requests.sql has been applied.');
            }
        }
    }
}

if (!empty($_GET['created']) && $success === '') {
    $success = xl('Request created.');
}

$editRow = null;
$statusLog = [];
if ($editId > 0) {
    try {
        $editRow = $repo->find($editId);
        if ($editRow !== null) {
            $statusLog = $repo->listStatusLog($editId);
        } else {
            if ($error === '') {
                $error = xl('Request not found.');
            }
            $editId = 0;
        }
    } catch (Throwable $e) {
        error_log('SG pdpa_requests load failed: ' . $e->getMessage());
        if ($error === '') {
            $error = xl('Could not load request. Ensure sql/sg/011_pdpa_access_requests.sql has been applied.');
        }
        $editId = 0;
    }
}

$listRows = [];
try {
    $filters = [];
    if ($filterStatus !== '') {
        $filters['status'] = $filterStatus;
    }
    if ($filterType !== '') {
        $filters['type'] = $filterType;
    }
    if ($filterOverdue) {
        $filters['overdue'] = true;
    }
    $listRows = $repo->listFilters($filters);
} catch (InvalidArgumentException $e) {
    error_log('SG pdpa_requests list filter failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl('Invalid filter values.');
    }
} catch (Throwable $e) {
    error_log('SG pdpa_requests list failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl('Could not list requests. Ensure sql/sg/011_pdpa_access_requests.sql has been applied.');
    }
}

/**
 * @param array<string, mixed> $post
 * @return array{
 *   values: array{
 *     pid: int|null,
 *     type: string,
 *     received_at: string,
 *     requester_name: string,
 *     requester_contact: string,
 *     relationship: string,
 *     scope_notes: string|null,
 *     correction_detail: string|null
 *   },
 *   error: ?string
 * }
 */
function parseCreateFormFromPost(array $post): array
{
    $type = strtolower(trim((string) ($post['type'] ?? '')));
    $pidRaw = trim((string) ($post['pid'] ?? ''));
    $receivedAt = trim((string) ($post['received_at'] ?? ''));
    $requesterName = trim((string) ($post['requester_name'] ?? ''));
    $requesterContact = trim((string) ($post['requester_contact'] ?? ''));
    $relationship = trim((string) ($post['relationship'] ?? 'self'));
    $scopeNotes = trim((string) ($post['scope_notes'] ?? ''));
    $correctionDetail = trim((string) ($post['correction_detail'] ?? ''));

    $pid = null;
    if ($pidRaw !== '') {
        if (!ctype_digit($pidRaw) || (int) $pidRaw < 1) {
            return [
                'values' => defaultCreateForm(),
                'error' => xl('Patient ID must be a positive integer or empty.'),
            ];
        }
        $pid = (int) $pidRaw;
    }

    $receivedAtSql = date('Y-m-d H:i:s');
    if ($receivedAt !== '') {
        if (!isValidDateTimeInput($receivedAt)) {
            return [
                'values' => defaultCreateForm(),
                'error' => xl('Received date/time is invalid.'),
            ];
        }
        $normalized = str_replace('T', ' ', $receivedAt);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
            $normalized .= ':00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $normalized) === 1) {
            $normalized .= ' 00:00:00';
        }
        $receivedAtSql = $normalized;
    }

    $values = [
        'pid' => $pid,
        'type' => $type,
        'received_at' => $receivedAtSql,
        'requester_name' => $requesterName,
        'requester_contact' => $requesterContact,
        'relationship' => $relationship !== '' ? $relationship : 'self',
        'scope_notes' => $scopeNotes !== '' ? $scopeNotes : null,
        'correction_detail' => $correctionDetail !== '' ? $correctionDetail : null,
    ];

    if (!in_array($type, RequestRepository::TYPES, true)) {
        return ['values' => $values, 'error' => xl('Type must be access or correction.')];
    }
    if (strlen($requesterName) > 255 || strlen($requesterContact) > 255) {
        return ['values' => $values, 'error' => xl('Requester fields must be 255 characters or fewer.')];
    }
    if (strlen($relationship) > 64) {
        return ['values' => $values, 'error' => xl('Relationship must be 64 characters or fewer.')];
    }

    return ['values' => $values, 'error' => null];
}

/**
 * @param array<string, mixed> $post
 * @return array{
 *   values: array{
 *     pid: int|null,
 *     requester_name: string,
 *     requester_contact: string,
 *     relationship: string,
 *     identity_verified: int,
 *     scope_notes: string|null,
 *     correction_detail: string|null,
 *     outcome_notes: string|null,
 *     refusal_reason: string|null
 *   },
 *   new_status: string,
 *   status_note: ?string,
 *   error: ?string
 * }
 */
function parseUpdateFormFromPost(array $post): array
{
    $pidRaw = trim((string) ($post['pid'] ?? ''));
    $requesterName = trim((string) ($post['requester_name'] ?? ''));
    $requesterContact = trim((string) ($post['requester_contact'] ?? ''));
    $relationship = trim((string) ($post['relationship'] ?? 'self'));
    $identityVerified = !empty($post['identity_verified']) ? 1 : 0;
    $scopeNotes = trim((string) ($post['scope_notes'] ?? ''));
    $correctionDetail = trim((string) ($post['correction_detail'] ?? ''));
    $outcomeNotes = trim((string) ($post['outcome_notes'] ?? ''));
    $refusalReason = trim((string) ($post['refusal_reason'] ?? ''));
    $newStatus = strtolower(trim((string) ($post['new_status'] ?? '')));
    $statusNote = trim((string) ($post['status_note'] ?? ''));

    $pid = null;
    if ($pidRaw !== '') {
        if (!ctype_digit($pidRaw) || (int) $pidRaw < 1) {
            return [
                'values' => [],
                'new_status' => '',
                'status_note' => null,
                'error' => xl('Patient ID must be a positive integer or empty.'),
            ];
        }
        $pid = (int) $pidRaw;
    }

    $values = [
        'pid' => $pid,
        'requester_name' => $requesterName,
        'requester_contact' => $requesterContact,
        'relationship' => $relationship !== '' ? $relationship : 'self',
        'identity_verified' => $identityVerified,
        'scope_notes' => $scopeNotes !== '' ? $scopeNotes : null,
        'correction_detail' => $correctionDetail !== '' ? $correctionDetail : null,
        'outcome_notes' => $outcomeNotes !== '' ? $outcomeNotes : null,
        'refusal_reason' => $refusalReason !== '' ? $refusalReason : null,
    ];

    if (strlen($requesterName) > 255 || strlen($requesterContact) > 255) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'status_note' => null,
            'error' => xl('Requester fields must be 255 characters or fewer.'),
        ];
    }
    if (strlen($relationship) > 64) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'status_note' => null,
            'error' => xl('Relationship must be 64 characters or fewer.'),
        ];
    }
    if ($newStatus !== '' && !in_array($newStatus, RequestRepository::STATUSES, true)) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'status_note' => null,
            'error' => xl('Invalid status.'),
        ];
    }

    return [
        'values' => $values,
        'new_status' => $newStatus,
        'status_note' => $statusNote !== '' ? $statusNote : null,
        'error' => null,
    ];
}

/**
 * @return array{
 *   pid: int|null,
 *   type: string,
 *   received_at: string,
 *   requester_name: string,
 *   requester_contact: string,
 *   relationship: string,
 *   scope_notes: string|null,
 *   correction_detail: string|null
 * }
 */
function defaultCreateForm(): array
{
    return [
        'pid' => null,
        'type' => RequestRepository::TYPE_ACCESS,
        'received_at' => date('Y-m-d\TH:i'),
        'requester_name' => '',
        'requester_contact' => '',
        'relationship' => 'self',
        'scope_notes' => null,
        'correction_detail' => null,
    ];
}

function isValidDateTimeInput(string $raw): bool
{
    $raw = trim($raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
        $parts = explode('-', $raw);
        return checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]);
    }
    // HTML datetime-local: YYYY-MM-DDTHH:MM or with seconds
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $raw) === 1) {
        $normalized = str_replace('T', ' ', $raw);
        if (strlen($normalized) === 16) {
            $normalized .= ':00';
        }
        try {
            new DateTimeImmutable($normalized);
            return true;
        } catch (Throwable) {
            return false;
        }
    }
    return false;
}

// Re-display create form values when POST create failed validation
$createForm = defaultCreateForm();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'create') {
    $createForm = [
        'pid' => isset($_POST['pid']) && trim((string) $_POST['pid']) !== ''
            ? (int) $_POST['pid']
            : null,
        'type' => strtolower(trim((string) ($_POST['type'] ?? RequestRepository::TYPE_ACCESS))),
        'received_at' => (string) ($_POST['received_at'] ?? date('Y-m-d\TH:i')),
        'requester_name' => trim((string) ($_POST['requester_name'] ?? '')),
        'requester_contact' => trim((string) ($_POST['requester_contact'] ?? '')),
        'relationship' => trim((string) ($_POST['relationship'] ?? 'self')),
        'scope_notes' => trim((string) ($_POST['scope_notes'] ?? '')) ?: null,
        'correction_detail' => trim((string) ($_POST['correction_detail'] ?? '')) ?: null,
    ];
}

$allowedNext = [];
if ($editRow !== null) {
    $allowedNext = RequestRepository::allowedTransitions((string) ($editRow['status'] ?? ''));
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
        <div class="col-lg-11 col-xl-10">
            <h3><?php echo xlt('SG PDPA requests'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Access and correction request desk. Track identity verification, status, and due dates.'); ?>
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

            <?php if ($editRow !== null) { ?>
                <p>
                    <a href="pdpa_requests.php" onclick="top.restoreSession()">
                        &larr; <?php echo xlt('Back to list'); ?>
                    </a>
                </p>

                <form method="post" action="pdpa_requests.php?id=<?php echo attr((string) $editId); ?>"
                      class="card card-body mb-4">
                    <h5 class="mb-3">
                        <?php echo xlt('Request'); ?> #<?php echo text((string) $editId); ?>
                        <?php
                        $rowStatus = (string) ($editRow['status'] ?? '');
                        $rowDue = (string) ($editRow['due_at'] ?? '');
                        if (RequestRepository::isOverdue($rowStatus, $rowDue)) {
                            ?>
                            <span class="badge badge-danger"><?php echo xlt('Overdue'); ?></span>
                            <?php
                        }
                        ?>
                    </h5>
                    <input type="hidden" name="csrf_token_form"
                           value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                    <input type="hidden" name="action" value="update" />
                    <input type="hidden" name="id" value="<?php echo attr((string) $editId); ?>" />

                    <div class="row">
                        <div class="col-md-3 form-group mb-3">
                            <label><?php echo xlt('Type'); ?></label>
                            <input type="text" class="form-control" readonly
                                   value="<?php echo attr((string) ($editRow['type'] ?? '')); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label><?php echo xlt('Status'); ?></label>
                            <input type="text" class="form-control" readonly
                                   value="<?php echo attr($rowStatus); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label><?php echo xlt('Received'); ?></label>
                            <input type="text" class="form-control" readonly
                                   value="<?php echo attr((string) ($editRow['received_at'] ?? '')); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label><?php echo xlt('Due'); ?></label>
                            <input type="text" class="form-control" readonly
                                   value="<?php echo attr($rowDue); ?>" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-3 form-group mb-3">
                            <label for="pid"><?php echo xlt('Patient ID'); ?></label>
                            <input type="number" class="form-control" id="pid" name="pid" min="1"
                                   value="<?php echo attr(
                                       $editRow['pid'] !== null && $editRow['pid'] !== ''
                                           ? (string) $editRow['pid']
                                           : ''
                                   ); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="requester_name"><?php echo xlt('Requester name'); ?></label>
                            <input type="text" class="form-control" id="requester_name" name="requester_name"
                                   maxlength="255"
                                   value="<?php echo attr((string) ($editRow['requester_name'] ?? '')); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="requester_contact"><?php echo xlt('Requester contact'); ?></label>
                            <input type="text" class="form-control" id="requester_contact" name="requester_contact"
                                   maxlength="255"
                                   value="<?php echo attr((string) ($editRow['requester_contact'] ?? '')); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="relationship"><?php echo xlt('Relationship'); ?></label>
                            <select class="form-control" id="relationship" name="relationship">
                                <?php
                                $rels = ['self', 'parent', 'guardian', 'other'];
                                $curRel = (string) ($editRow['relationship'] ?? 'self');
                                foreach ($rels as $rel) {
                                    $sel = $curRel === $rel ? ' selected' : '';
                                    echo '<option value="' . attr($rel) . '"' . $sel . '>'
                                        . text(xl($rel)) . '</option>';
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group mb-3 form-check">
                        <input type="checkbox" class="form-check-input" id="identity_verified"
                               name="identity_verified" value="1"
                            <?php echo ((int) ($editRow['identity_verified'] ?? 0) === 1) ? ' checked' : ''; ?> />
                        <label class="form-check-label" for="identity_verified">
                            <?php echo xlt('Identity verified'); ?>
                        </label>
                        <?php if (!empty($editRow['verified_at'])) { ?>
                            <small class="form-text text-muted d-block">
                                <?php echo xlt('Verified at'); ?>:
                                <?php echo text((string) $editRow['verified_at']); ?>
                                (<?php echo xlt('user'); ?>
                                <?php echo text((string) ($editRow['verified_by'] ?? '')); ?>)
                            </small>
                        <?php } ?>
                    </div>

                    <div class="form-group mb-3">
                        <label for="scope_notes"><?php echo xlt('Scope notes'); ?></label>
                        <textarea class="form-control" id="scope_notes" name="scope_notes" rows="2"
                        ><?php echo text((string) ($editRow['scope_notes'] ?? '')); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="correction_detail"><?php echo xlt('Correction detail'); ?></label>
                        <textarea class="form-control" id="correction_detail" name="correction_detail" rows="2"
                        ><?php echo text((string) ($editRow['correction_detail'] ?? '')); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="outcome_notes"><?php echo xlt('Outcome notes'); ?></label>
                        <textarea class="form-control" id="outcome_notes" name="outcome_notes" rows="2"
                        ><?php echo text((string) ($editRow['outcome_notes'] ?? '')); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="refusal_reason"><?php echo xlt('Refusal reason'); ?></label>
                        <textarea class="form-control" id="refusal_reason" name="refusal_reason" rows="2"
                        ><?php echo text((string) ($editRow['refusal_reason'] ?? '')); ?></textarea>
                    </div>

                    <?php if ($allowedNext !== []) { ?>
                        <div class="row">
                            <div class="col-md-4 form-group mb-3">
                                <label for="new_status"><?php echo xlt('Change status to'); ?></label>
                                <select class="form-control" id="new_status" name="new_status">
                                    <option value=""><?php echo xlt('— keep current —'); ?></option>
                                    <?php foreach ($allowedNext as $next) { ?>
                                        <option value="<?php echo attr($next); ?>">
                                            <?php echo text($next); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-8 form-group mb-3">
                                <label for="status_note"><?php echo xlt('Status change note'); ?></label>
                                <input type="text" class="form-control" id="status_note" name="status_note"
                                       maxlength="500" value="" />
                            </div>
                        </div>
                    <?php } else { ?>
                        <p class="text-muted">
                            <?php echo xlt('This request is closed (terminal status). Notes and identity can still be updated.'); ?>
                        </p>
                        <input type="hidden" name="new_status" value="" />
                    <?php } ?>

                    <button type="submit" class="btn btn-primary">
                        <?php echo xlt('Save changes'); ?>
                    </button>
                </form>

                <?php
                $exportPid = $editRow['pid'] !== null && $editRow['pid'] !== ''
                    ? (int) $editRow['pid']
                    : 0;
                $exportVerified = (int) ($editRow['identity_verified'] ?? 0) === 1;
                $linkedExportId = $editRow['export_id'] !== null && $editRow['export_id'] !== ''
                    ? (int) $editRow['export_id']
                    : 0;
                if ($exportPid > 0) {
                    ?>
                    <div class="card card-body mb-4">
                        <h5 class="mb-2"><?php echo xlt('Data export'); ?></h5>
                        <?php if ($linkedExportId > 0) { ?>
                            <p class="mb-2">
                                <?php echo xlt('Linked export ID'); ?>:
                                <strong><?php echo text((string) $linkedExportId); ?></strong>
                                —
                                <a href="pdpa_export.php?action=download&amp;export_id=<?php echo attr_url(
                                    (string) $linkedExportId
                                ); ?>"
                                   onclick="top.restoreSession()">
                                    <?php echo xlt('Download'); ?>
                                </a>
                            </p>
                        <?php } ?>
                        <?php if ($exportVerified) { ?>
                            <a class="btn btn-outline-primary btn-sm"
                               href="pdpa_export.php?pid=<?php echo attr_url((string) $exportPid); ?>&amp;request_id=<?php
                                    echo attr_url((string) $editId);
                               ?>"
                               onclick="top.restoreSession()">
                                <?php echo xlt('Generate / manage export package'); ?>
                            </a>
                        <?php } else { ?>
                            <p class="text-muted mb-0">
                                <?php echo xlt('Verify identity before generating an export package for this request.'); ?>
                            </p>
                        <?php } ?>
                    </div>
                    <?php
                }
                ?>

                <h5><?php echo xlt('Status history'); ?></h5>
                <?php if ($statusLog === []) { ?>
                    <p class="text-muted"><?php echo xlt('No status history.'); ?></p>
                <?php } else { ?>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm table-striped table-bordered">
                            <thead>
                            <tr>
                                <th><?php echo xlt('When'); ?></th>
                                <th><?php echo xlt('From'); ?></th>
                                <th><?php echo xlt('To'); ?></th>
                                <th><?php echo xlt('By'); ?></th>
                                <th><?php echo xlt('Note'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($statusLog as $log) { ?>
                                <tr>
                                    <td><?php echo text((string) ($log['changed_at'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($log['from_status'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($log['to_status'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($log['changed_by'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($log['note'] ?? '')); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>

            <?php } else { ?>

                <form method="get" action="pdpa_requests.php" class="card card-body mb-4">
                    <h5 class="mb-3"><?php echo xlt('Filters'); ?></h5>
                    <div class="form-row align-items-end">
                        <div class="form-group col-md-3 mb-2">
                            <label for="filter_status"><?php echo xlt('Status'); ?></label>
                            <select class="form-control" id="filter_status" name="status">
                                <option value=""><?php echo xlt('All'); ?></option>
                                <?php foreach (RequestRepository::STATUSES as $st) {
                                    $sel = $filterStatus === $st ? ' selected' : '';
                                    echo '<option value="' . attr($st) . '"' . $sel . '>'
                                        . text($st) . '</option>';
                                } ?>
                            </select>
                        </div>
                        <div class="form-group col-md-3 mb-2">
                            <label for="filter_type"><?php echo xlt('Type'); ?></label>
                            <select class="form-control" id="filter_type" name="type">
                                <option value=""><?php echo xlt('All'); ?></option>
                                <?php foreach (RequestRepository::TYPES as $tp) {
                                    $sel = $filterType === $tp ? ' selected' : '';
                                    echo '<option value="' . attr($tp) . '"' . $sel . '>'
                                        . text($tp) . '</option>';
                                } ?>
                            </select>
                        </div>
                        <div class="form-group col-md-3 mb-2 form-check">
                            <input type="checkbox" class="form-check-input" id="filter_overdue"
                                   name="overdue" value="1"
                                <?php echo $filterOverdue ? ' checked' : ''; ?> />
                            <label class="form-check-label" for="filter_overdue">
                                <?php echo xlt('Overdue only'); ?>
                            </label>
                        </div>
                        <div class="form-group col-md-3 mb-2">
                            <button type="submit" class="btn btn-secondary">
                                <?php echo xlt('Apply filters'); ?>
                            </button>
                            <a class="btn btn-link" href="pdpa_requests.php"
                               onclick="top.restoreSession()"><?php echo xlt('Clear'); ?></a>
                        </div>
                    </div>
                </form>

                <h5><?php echo xlt('Requests'); ?></h5>
                <?php if ($listRows === []) { ?>
                    <p class="text-muted"><?php echo xlt('No requests match the current filters.'); ?></p>
                <?php } else { ?>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm table-striped table-bordered">
                            <thead>
                            <tr>
                                <th><?php echo xlt('ID'); ?></th>
                                <th><?php echo xlt('Type'); ?></th>
                                <th><?php echo xlt('Status'); ?></th>
                                <th><?php echo xlt('Patient'); ?></th>
                                <th><?php echo xlt('Requester'); ?></th>
                                <th><?php echo xlt('Received'); ?></th>
                                <th><?php echo xlt('Due'); ?></th>
                                <th><?php echo xlt('Verified'); ?></th>
                                <th><?php echo xlt(''); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($listRows as $row) {
                                $st = (string) ($row['status'] ?? '');
                                $due = (string) ($row['due_at'] ?? '');
                                $overdue = RequestRepository::isOverdue($st, $due);
                                ?>
                                <tr<?php echo $overdue ? ' class="table-danger"' : ''; ?>>
                                    <td><?php echo text((string) ($row['id'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['type'] ?? '')); ?></td>
                                    <td>
                                        <?php echo text($st); ?>
                                        <?php if ($overdue) { ?>
                                            <span class="badge badge-danger"><?php echo xlt('Overdue'); ?></span>
                                        <?php } ?>
                                    </td>
                                    <td><?php echo text(
                                        $row['pid'] !== null && $row['pid'] !== ''
                                            ? (string) $row['pid']
                                            : '—'
                                    ); ?></td>
                                    <td><?php echo text((string) ($row['requester_name'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['received_at'] ?? '')); ?></td>
                                    <td><?php echo text($due); ?></td>
                                    <td><?php echo text(
                                        ((int) ($row['identity_verified'] ?? 0) === 1)
                                            ? xl('Yes')
                                            : xl('No')
                                    ); ?></td>
                                    <td>
                                        <a href="pdpa_requests.php?id=<?php echo attr(
                                            (string) ($row['id'] ?? '')
                                        ); ?>"
                                           onclick="top.restoreSession()">
                                            <?php echo xlt('Open'); ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>

                <form method="post" action="pdpa_requests.php" class="card card-body mb-4">
                    <h5 class="mb-3"><?php echo xlt('New request'); ?></h5>
                    <input type="hidden" name="csrf_token_form"
                           value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                    <input type="hidden" name="action" value="create" />

                    <div class="row">
                        <div class="col-md-3 form-group mb-3">
                            <label for="type"><?php echo xlt('Type'); ?></label>
                            <select class="form-control" id="type" name="type" required>
                                <?php foreach (RequestRepository::TYPES as $tp) {
                                    $sel = ($createForm['type'] ?? '') === $tp ? ' selected' : '';
                                    echo '<option value="' . attr($tp) . '"' . $sel . '>'
                                        . text($tp) . '</option>';
                                } ?>
                            </select>
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="create_pid"><?php echo xlt('Patient ID'); ?></label>
                            <input type="number" class="form-control" id="create_pid" name="pid" min="1"
                                   value="<?php echo attr(
                                       $createForm['pid'] !== null ? (string) $createForm['pid'] : ''
                                   ); ?>" />
                            <small class="form-text text-muted">
                                <?php echo xlt('Optional until the patient is matched.'); ?>
                            </small>
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="received_at"><?php echo xlt('Received at'); ?></label>
                            <input type="datetime-local" class="form-control" id="received_at" name="received_at"
                                   value="<?php echo attr(
                                       (string) ($createForm['received_at'] ?? date('Y-m-d\TH:i'))
                                   ); ?>" />
                        </div>
                        <div class="col-md-3 form-group mb-3">
                            <label for="create_relationship"><?php echo xlt('Relationship'); ?></label>
                            <select class="form-control" id="create_relationship" name="relationship">
                                <?php
                                $rels = ['self', 'parent', 'guardian', 'other'];
                                $curRel = (string) ($createForm['relationship'] ?? 'self');
                                foreach ($rels as $rel) {
                                    $sel = $curRel === $rel ? ' selected' : '';
                                    echo '<option value="' . attr($rel) . '"' . $sel . '>'
                                        . text(xl($rel)) . '</option>';
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 form-group mb-3">
                            <label for="create_requester_name"><?php echo xlt('Requester name'); ?></label>
                            <input type="text" class="form-control" id="create_requester_name"
                                   name="requester_name" maxlength="255"
                                   value="<?php echo attr((string) ($createForm['requester_name'] ?? '')); ?>" />
                        </div>
                        <div class="col-md-6 form-group mb-3">
                            <label for="create_requester_contact"><?php echo xlt('Requester contact'); ?></label>
                            <input type="text" class="form-control" id="create_requester_contact"
                                   name="requester_contact" maxlength="255"
                                   value="<?php echo attr((string) ($createForm['requester_contact'] ?? '')); ?>" />
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label for="create_scope_notes"><?php echo xlt('Scope notes'); ?></label>
                        <textarea class="form-control" id="create_scope_notes" name="scope_notes" rows="2"
                        ><?php echo text((string) ($createForm['scope_notes'] ?? '')); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="create_correction_detail"><?php echo xlt('Correction detail'); ?></label>
                        <textarea class="form-control" id="create_correction_detail" name="correction_detail"
                                  rows="2"
                        ><?php echo text((string) ($createForm['correction_detail'] ?? '')); ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <?php echo xlt('Create request'); ?>
                    </button>
                </form>
            <?php } ?>
        </div>
    </div>
</body>
</html>
