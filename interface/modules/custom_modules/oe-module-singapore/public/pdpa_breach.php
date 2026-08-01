<?php

/**
 * SG PDPA data breach incident workbook.
 *
 * List, create, and update sg_pdpa_breach rows via BreachRepository.
 * Checklist defaults from BreachChecklist. Admin ACL only. No email / auto-notify.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use InvalidArgumentException;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Singapore\Pdpa\Breach\BreachChecklist;
use OpenEMR\Singapore\Pdpa\Breach\BreachRepository;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA breaches');

if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for admin/super: SG PDPA breaches',
        $pageTitle
    );
}

$repo = new BreachRepository();
$success = '';
$error = '';
$userId = (int) ($session->get('authUserID') ?? 0);
$checklistLabels = BreachChecklist::items();

$editId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$filterStatus = trim((string) ($_GET['status'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $parsed = parseBreachFormFromPost($_POST, $checklistLabels);
        if ($parsed['error'] !== null) {
            $error = $parsed['error'];
        } else {
            try {
                $newId = $repo->create(array_merge($parsed['values'], [
                    'created_by' => $userId,
                ]));
                header(
                    'Location: pdpa_breach.php?id=' . rawurlencode((string) $newId)
                    . '&created=1'
                );
                exit;
            } catch (InvalidArgumentException $e) {
                error_log('SG pdpa_breach create validation failed: ' . $e->getMessage());
                $error = xl('Could not create breach. Check required fields, dates, and values.');
            } catch (Throwable $e) {
                error_log('SG pdpa_breach create failed: ' . $e->getMessage());
                $error = xl(
                    'Could not create breach. Ensure sql/sg/013_pdpa_breach.sql has been applied.'
                );
            }
        }
    } elseif ($action === 'update') {
        $editId = (int) ($_POST['id'] ?? 0);
        $parsed = parseBreachFormFromPost($_POST, $checklistLabels);
        if ($editId < 1) {
            $error = xl('Missing breach id.');
        } elseif ($parsed['error'] !== null) {
            $error = $parsed['error'];
        } else {
            try {
                $existing = $repo->find($editId);
                if ($existing === null) {
                    $error = xl('Breach not found.');
                } else {
                    $repo->updateDetails($editId, $parsed['values']);

                    $newStatus = $parsed['new_status'];
                    $currentStatus = strtolower((string) ($existing['status'] ?? ''));
                    if ($newStatus !== '' && $newStatus !== $currentStatus) {
                        $repo->transitionStatus($editId, $newStatus);
                    }

                    $success = xl('Breach updated.');
                }
            } catch (InvalidArgumentException $e) {
                error_log('SG pdpa_breach update validation failed: ' . $e->getMessage());
                $error = xl('Could not update breach. Check status transition and field values.');
            } catch (Throwable $e) {
                error_log('SG pdpa_breach update failed: ' . $e->getMessage());
                $error = xl(
                    'Could not update breach. Ensure sql/sg/013_pdpa_breach.sql has been applied.'
                );
            }
        }
    }
}

if (!empty($_GET['created']) && $success === '') {
    $success = xl('Breach created.');
}

$editRow = null;
if ($editId > 0) {
    try {
        $editRow = $repo->find($editId);
        if ($editRow === null) {
            if ($error === '') {
                $error = xl('Breach not found.');
            }
            $editId = 0;
        }
    } catch (Throwable $e) {
        error_log('SG pdpa_breach load failed: ' . $e->getMessage());
        if ($error === '') {
            $error = xl(
                'Could not load breach. Ensure sql/sg/013_pdpa_breach.sql has been applied.'
            );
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
    $listRows = $repo->listFilters($filters);
} catch (InvalidArgumentException $e) {
    error_log('SG pdpa_breach list filter failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl('Invalid filter values.');
    }
} catch (Throwable $e) {
    error_log('SG pdpa_breach list failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl(
            'Could not list breaches. Ensure sql/sg/013_pdpa_breach.sql has been applied.'
        );
    }
}

/**
 * @param array<string, mixed> $post
 * @param array<string, string> $checklistLabels
 * @return array{
 *   values: array{
 *     title: string,
 *     discovered_at: string,
 *     occurred_at: ?string,
 *     description: string,
 *     systems_affected: ?string,
 *     data_categories: list<string>,
 *     approx_individuals: int,
 *     cause: string,
 *     checklist: array<string, array{status: string, note: string}>,
 *     notifiable_pdpc: string,
 *     notifiable_individuals: string,
 *     notify_pdpc_by: ?string,
 *     notify_individuals_by: ?string,
 *     actions_taken: ?string,
 *     lessons: ?string
 *   },
 *   new_status: string,
 *   error: ?string
 * }
 */
function parseBreachFormFromPost(array $post, array $checklistLabels): array
{
    $title = trim((string) ($post['title'] ?? ''));
    $discoveredAt = trim((string) ($post['discovered_at'] ?? ''));
    $occurredAt = trim((string) ($post['occurred_at'] ?? ''));
    $description = trim((string) ($post['description'] ?? ''));
    $systemsAffected = trim((string) ($post['systems_affected'] ?? ''));
    $approxRaw = trim((string) ($post['approx_individuals'] ?? '0'));
    $cause = strtolower(trim((string) ($post['cause'] ?? BreachRepository::CAUSE_UNKNOWN)));
    $notifiablePdpc = strtolower(
        trim((string) ($post['notifiable_pdpc'] ?? BreachRepository::NOTIFIABLE_UNKNOWN))
    );
    $notifiableIndividuals = strtolower(
        trim((string) ($post['notifiable_individuals'] ?? BreachRepository::NOTIFIABLE_UNKNOWN))
    );
    $notifyPdpcBy = trim((string) ($post['notify_pdpc_by'] ?? ''));
    $notifyIndividualsBy = trim((string) ($post['notify_individuals_by'] ?? ''));
    $actionsTaken = trim((string) ($post['actions_taken'] ?? ''));
    $lessons = trim((string) ($post['lessons'] ?? ''));
    $newStatus = strtolower(trim((string) ($post['new_status'] ?? '')));

    $catsRaw = $post['data_categories'] ?? [];
    if (!is_array($catsRaw)) {
        $catsRaw = [];
    }
    $dataCategories = [];
    foreach ($catsRaw as $cat) {
        $c = strtolower(trim((string) $cat));
        if (in_array($c, BreachRepository::DATA_CATEGORIES, true) && !in_array($c, $dataCategories, true)) {
            $dataCategories[] = $c;
        }
    }

    $checklist = BreachRepository::defaultChecklist();
    $clPost = $post['checklist'] ?? [];
    if (!is_array($clPost)) {
        $clPost = [];
    }
    foreach (array_keys($checklistLabels) as $key) {
        $item = is_array($clPost[$key] ?? null) ? $clPost[$key] : [];
        $status = strtolower(trim((string) ($item['status'] ?? 'na')));
        if (!in_array($status, BreachRepository::CHECKLIST_ITEM_STATUSES, true)) {
            $status = 'na';
        }
        $note = trim((string) ($item['note'] ?? ''));
        $checklist[$key] = ['status' => $status, 'note' => $note];
    }

    $approxIndividuals = 0;
    if ($approxRaw !== '') {
        if (!preg_match('/^\d+$/', $approxRaw)) {
            return emptyBreachParseError(
                xl('Approximate individuals must be a non-negative integer.'),
                $newStatus
            );
        }
        $approxIndividuals = (int) $approxRaw;
    }

    $discoveredSql = normalizeDateTimeInput($discoveredAt);
    $occurredSql = $occurredAt !== '' ? normalizeDateTimeInput($occurredAt) : null;
    $notifyPdpcSql = $notifyPdpcBy !== '' ? normalizeDateTimeInput($notifyPdpcBy) : null;
    $notifyIndSql = $notifyIndividualsBy !== '' ? normalizeDateTimeInput($notifyIndividualsBy) : null;

    $values = [
        'title' => $title,
        'discovered_at' => $discoveredSql ?? '',
        'occurred_at' => $occurredSql,
        'description' => $description,
        'systems_affected' => $systemsAffected !== '' ? $systemsAffected : null,
        'data_categories' => $dataCategories,
        'approx_individuals' => $approxIndividuals,
        'cause' => $cause,
        'checklist' => $checklist,
        'notifiable_pdpc' => $notifiablePdpc,
        'notifiable_individuals' => $notifiableIndividuals,
        'notify_pdpc_by' => $notifyPdpcSql,
        'notify_individuals_by' => $notifyIndSql,
        'actions_taken' => $actionsTaken !== '' ? $actionsTaken : null,
        'lessons' => $lessons !== '' ? $lessons : null,
    ];

    if ($title === '' || strlen($title) > 255) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Title is required (max 255 characters).'),
        ];
    }
    if ($description === '') {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Description is required.'),
        ];
    }
    if ($discoveredAt === '' || $discoveredSql === null) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Discovered date/time is required and must be valid.'),
        ];
    }
    if ($occurredAt !== '' && $occurredSql === null) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Occurred date/time is invalid.'),
        ];
    }
    if ($notifyPdpcBy !== '' && $notifyPdpcSql === null) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Notify PDPC by date is invalid.'),
        ];
    }
    if ($notifyIndividualsBy !== '' && $notifyIndSql === null) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Notify individuals by date is invalid.'),
        ];
    }
    if (!in_array($cause, BreachRepository::CAUSES, true)) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Cause must be accidental, malicious, or unknown.'),
        ];
    }
    if (!in_array($notifiablePdpc, BreachRepository::NOTIFIABLE_VALUES, true)) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Notifiable to PDPC must be yes, no, or unknown.'),
        ];
    }
    if (!in_array($notifiableIndividuals, BreachRepository::NOTIFIABLE_VALUES, true)) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Notifiable to individuals must be yes, no, or unknown.'),
        ];
    }
    if ($newStatus !== '' && !in_array($newStatus, BreachRepository::STATUSES, true)) {
        return [
            'values' => $values,
            'new_status' => $newStatus,
            'error' => xl('Invalid status.'),
        ];
    }

    return ['values' => $values, 'new_status' => $newStatus, 'error' => null];
}

/**
 * @return array{
 *   values: array{
 *     title: string,
 *     discovered_at: string,
 *     occurred_at: ?string,
 *     description: string,
 *     systems_affected: ?string,
 *     data_categories: list<string>,
 *     approx_individuals: int,
 *     cause: string,
 *     checklist: array<string, array{status: string, note: string}>,
 *     notifiable_pdpc: string,
 *     notifiable_individuals: string,
 *     notify_pdpc_by: ?string,
 *     notify_individuals_by: ?string,
 *     actions_taken: ?string,
 *     lessons: ?string
 *   },
 *   new_status: string,
 *   error: string
 * }
 */
function emptyBreachParseError(string $error, string $newStatus): array
{
    return [
        'values' => [
            'title' => '',
            'discovered_at' => '',
            'occurred_at' => null,
            'description' => '',
            'systems_affected' => null,
            'data_categories' => [],
            'approx_individuals' => 0,
            'cause' => BreachRepository::CAUSE_UNKNOWN,
            'checklist' => BreachRepository::defaultChecklist(),
            'notifiable_pdpc' => BreachRepository::NOTIFIABLE_UNKNOWN,
            'notifiable_individuals' => BreachRepository::NOTIFIABLE_UNKNOWN,
            'notify_pdpc_by' => null,
            'notify_individuals_by' => null,
            'actions_taken' => null,
            'lessons' => null,
        ],
        'new_status' => $newStatus,
        'error' => $error,
    ];
}

function normalizeDateTimeInput(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $normalized = str_replace('T', ' ', $raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $normalized) === 1) {
        $parts = explode('-', $normalized);
        if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
            return null;
        }
        return $normalized . ' 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
        $normalized .= ':00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $normalized) !== 1) {
        return null;
    }
    try {
        new DateTimeImmutable($normalized);
        return $normalized;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Convert SQL datetime to HTML datetime-local value (YYYY-MM-DDTHH:MM).
 */
function toDatetimeLocalValue(?string $sqlDt): string
{
    if ($sqlDt === null || trim($sqlDt) === '') {
        return '';
    }
    $s = str_replace(' ', 'T', trim($sqlDt));
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $s) === 1) {
        return substr($s, 0, 16);
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1) {
        return $s . 'T00:00';
    }
    return '';
}

// Form defaults for create (or re-display after failed create)
$createForm = [
    'title' => '',
    'discovered_at' => date('Y-m-d\TH:i'),
    'occurred_at' => '',
    'description' => '',
    'systems_affected' => '',
    'data_categories' => [],
    'approx_individuals' => 0,
    'cause' => BreachRepository::CAUSE_UNKNOWN,
    'checklist' => BreachRepository::defaultChecklist(),
    'notifiable_pdpc' => BreachRepository::NOTIFIABLE_UNKNOWN,
    'notifiable_individuals' => BreachRepository::NOTIFIABLE_UNKNOWN,
    'notify_pdpc_by' => '',
    'notify_individuals_by' => '',
    'actions_taken' => '',
    'lessons' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'create') {
    $createForm['title'] = trim((string) ($_POST['title'] ?? ''));
    $createForm['discovered_at'] = (string) ($_POST['discovered_at'] ?? date('Y-m-d\TH:i'));
    $createForm['occurred_at'] = (string) ($_POST['occurred_at'] ?? '');
    $createForm['description'] = trim((string) ($_POST['description'] ?? ''));
    $createForm['systems_affected'] = trim((string) ($_POST['systems_affected'] ?? ''));
    $cats = $_POST['data_categories'] ?? [];
    $createForm['data_categories'] = is_array($cats)
        ? array_values(array_filter(array_map(strval(...), $cats)))
        : [];
    $createForm['approx_individuals'] = (int) ($_POST['approx_individuals'] ?? 0);
    $createForm['cause'] = strtolower(trim((string) ($_POST['cause'] ?? BreachRepository::CAUSE_UNKNOWN)));
    $createForm['notifiable_pdpc'] = strtolower(
        trim((string) ($_POST['notifiable_pdpc'] ?? BreachRepository::NOTIFIABLE_UNKNOWN))
    );
    $createForm['notifiable_individuals'] = strtolower(
        trim((string) ($_POST['notifiable_individuals'] ?? BreachRepository::NOTIFIABLE_UNKNOWN))
    );
    $createForm['notify_pdpc_by'] = (string) ($_POST['notify_pdpc_by'] ?? '');
    $createForm['notify_individuals_by'] = (string) ($_POST['notify_individuals_by'] ?? '');
    $createForm['actions_taken'] = trim((string) ($_POST['actions_taken'] ?? ''));
    $createForm['lessons'] = trim((string) ($_POST['lessons'] ?? ''));
    $createForm['checklist'] = BreachRepository::decodeChecklist($_POST['checklist'] ?? null);
}

$editChecklist = BreachRepository::defaultChecklist();
$editCategories = [];
$allowedNext = [];
if ($editRow !== null) {
    $editChecklist = BreachRepository::decodeChecklist($editRow['checklist_json'] ?? null);
    $editCategories = BreachRepository::decodeDataCategories($editRow['data_categories'] ?? null);
    $allowedNext = BreachRepository::allowedTransitions((string) ($editRow['status'] ?? ''));
    // After failed update, re-apply POST
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && (string) ($_POST['action'] ?? '') === 'update'
        && $error !== ''
    ) {
        $editChecklist = BreachRepository::decodeChecklist($_POST['checklist'] ?? null);
        $cats = $_POST['data_categories'] ?? [];
        $editCategories = is_array($cats)
            ? BreachRepository::decodeDataCategories($cats)
            : [];
    }
}

/**
 * Render checklist fieldset for create or edit.
 *
 * @param array<string, string> $labels
 * @param array<string, array{status: string, note: string}> $values
 */
function renderChecklistFields(array $labels, array $values): void
{
    echo '<div class="card card-body mb-3 bg-light">';
    echo '<h6 class="mb-3">' . xlt('Incident checklist') . '</h6>';
    foreach ($labels as $key => $label) {
        $status = $values[$key]['status'] ?? 'na';
        $note = $values[$key]['note'] ?? '';
        $statusName = 'checklist[' . $key . '][status]';
        $noteName = 'checklist[' . $key . '][note]';
        $idBase = 'cl_' . $key;
        echo '<div class="row mb-2 align-items-end">';
        echo '<div class="col-md-5"><label class="mb-1" for="' . attr($idBase . '_status') . '">'
            . text(xl($label)) . '</label></div>';
        echo '<div class="col-md-2">';
        echo '<select class="form-control form-control-sm" id="' . attr($idBase . '_status')
            . '" name="' . attr($statusName) . '">';
        foreach (BreachRepository::CHECKLIST_ITEM_STATUSES as $opt) {
            $sel = $status === $opt ? ' selected' : '';
            echo '<option value="' . attr($opt) . '"' . $sel . '>' . text($opt) . '</option>';
        }
        echo '</select></div>';
        echo '<div class="col-md-5">';
        echo '<input type="text" class="form-control form-control-sm" id="'
            . attr($idBase . '_note') . '" name="' . attr($noteName) . '" maxlength="500"'
            . ' value="' . attr($note) . '" placeholder="' . attr(xl('Note')) . '" />';
        echo '</div></div>';
    }
    echo '</div>';
}

/**
 * @param list<string> $selected
 */
function renderDataCategoryChecks(array $selected): void
{
    foreach (BreachRepository::DATA_CATEGORIES as $cat) {
        $id = 'cat_' . $cat;
        $checked = in_array($cat, $selected, true) ? ' checked' : '';
        echo '<div class="form-check form-check-inline">';
        echo '<input class="form-check-input" type="checkbox" id="' . attr($id)
            . '" name="data_categories[]" value="' . attr($cat) . '"' . $checked . ' />';
        echo '<label class="form-check-label" for="' . attr($id) . '">' . text(xl($cat)) . '</label>';
        echo '</div>';
    }
}

/**
 * @param list<string> $options
 */
function renderSelectOptions(array $options, string $current): void
{
    foreach ($options as $opt) {
        $sel = $current === $opt ? ' selected' : '';
        echo '<option value="' . attr($opt) . '"' . $sel . '>' . text($opt) . '</option>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($pageTitle); ?></title>
    <script>
        function sgBreachToggleGuidance() {
            var pdpc = document.getElementById('notifiable_pdpc');
            var box = document.getElementById('pdpc_guidance');
            var ind = document.getElementById('notifiable_individuals');
            var indBox = document.getElementById('individuals_guidance');
            if (pdpc && box) {
                box.style.display = (pdpc.value === 'yes') ? 'block' : 'none';
            }
            if (ind && indBox) {
                indBox.style.display = (ind.value === 'yes') ? 'block' : 'none';
            }
        }
        document.addEventListener('DOMContentLoaded', function () {
            sgBreachToggleGuidance();
            var pdpc = document.getElementById('notifiable_pdpc');
            var ind = document.getElementById('notifiable_individuals');
            if (pdpc) {
                pdpc.addEventListener('change', sgBreachToggleGuidance);
            }
            if (ind) {
                ind.addEventListener('change', sgBreachToggleGuidance);
            }
        });
    </script>
</head>
<body class="container-fluid mt-3">
    <div class="row">
        <div class="col-lg-11 col-xl-10">
            <h3><?php echo xlt('SG PDPA breaches'); ?></h3>
            <p class="text-muted">
                <?php echo xlt(
                    'Data breach incident workbook: record incidents, complete the checklist, and track notifiability. No automatic notification or email.'
                ); ?>
            </p>

            <div class="alert alert-warning" role="status">
                <?php echo xlt(
                    'This tool supports your PDPA processes; it is not a legal compliance certificate.'
                ); ?>
            </div>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status"><?php echo text($success); ?></div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <?php if ($editRow !== null) {
                $rowStatus = (string) ($editRow['status'] ?? '');
                $formNotifiablePdpc = strtolower((string) ($editRow['notifiable_pdpc'] ?? 'unknown'));
                $formNotifiableInd = strtolower((string) ($editRow['notifiable_individuals'] ?? 'unknown'));
                $formTitle = (string) ($editRow['title'] ?? '');
                $formDiscovered = toDatetimeLocalValue(
                    isset($editRow['discovered_at']) ? (string) $editRow['discovered_at'] : null
                );
                $formOccurred = toDatetimeLocalValue(
                    isset($editRow['occurred_at']) ? (string) $editRow['occurred_at'] : null
                );
                $formDescription = (string) ($editRow['description'] ?? '');
                $formSystems = (string) ($editRow['systems_affected'] ?? '');
                $formApprox = (int) ($editRow['approx_individuals'] ?? 0);
                $formCause = (string) ($editRow['cause'] ?? BreachRepository::CAUSE_UNKNOWN);
                $formNotifyPdpcBy = toDatetimeLocalValue(
                    isset($editRow['notify_pdpc_by']) ? (string) $editRow['notify_pdpc_by'] : null
                );
                $formNotifyIndBy = toDatetimeLocalValue(
                    isset($editRow['notify_individuals_by'])
                        ? (string) $editRow['notify_individuals_by']
                        : null
                );
                $formActions = (string) ($editRow['actions_taken'] ?? '');
                $formLessons = (string) ($editRow['lessons'] ?? '');

                if (
                    $_SERVER['REQUEST_METHOD'] === 'POST'
                    && (string) ($_POST['action'] ?? '') === 'update'
                    && $error !== ''
                ) {
                    $formTitle = trim((string) ($_POST['title'] ?? $formTitle));
                    $formDiscovered = (string) ($_POST['discovered_at'] ?? $formDiscovered);
                    $formOccurred = (string) ($_POST['occurred_at'] ?? $formOccurred);
                    $formDescription = trim((string) ($_POST['description'] ?? $formDescription));
                    $formSystems = trim((string) ($_POST['systems_affected'] ?? $formSystems));
                    $formApprox = (int) ($_POST['approx_individuals'] ?? $formApprox);
                    $formCause = strtolower(trim((string) ($_POST['cause'] ?? $formCause)));
                    $formNotifiablePdpc = strtolower(
                        trim((string) ($_POST['notifiable_pdpc'] ?? $formNotifiablePdpc))
                    );
                    $formNotifiableInd = strtolower(
                        trim((string) ($_POST['notifiable_individuals'] ?? $formNotifiableInd))
                    );
                    $formNotifyPdpcBy = (string) ($_POST['notify_pdpc_by'] ?? $formNotifyPdpcBy);
                    $formNotifyIndBy = (string) ($_POST['notify_individuals_by'] ?? $formNotifyIndBy);
                    $formActions = trim((string) ($_POST['actions_taken'] ?? $formActions));
                    $formLessons = trim((string) ($_POST['lessons'] ?? $formLessons));
                }
                ?>
                <p>
                    <a href="pdpa_breach.php" onclick="top.restoreSession()">
                        &larr; <?php echo xlt('Back to list'); ?>
                    </a>
                </p>

                <form method="post" action="pdpa_breach.php?id=<?php echo attr((string) $editId); ?>"
                      class="card card-body mb-4">
                    <h5 class="mb-3">
                        <?php echo xlt('Breach'); ?> #<?php echo text((string) $editId); ?>
                        <span class="badge badge-secondary"><?php echo text($rowStatus); ?></span>
                    </h5>
                    <input type="hidden" name="csrf_token_form"
                           value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                    <input type="hidden" name="action" value="update" />
                    <input type="hidden" name="id" value="<?php echo attr((string) $editId); ?>" />

                    <div class="row">
                        <div class="col-md-8 form-group mb-3">
                            <label for="title"><?php echo xlt('Title'); ?></label>
                            <input type="text" class="form-control" id="title" name="title" maxlength="255"
                                   required value="<?php echo attr($formTitle); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label><?php echo xlt('Status'); ?></label>
                            <input type="text" class="form-control" readonly
                                   value="<?php echo attr($rowStatus); ?>" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 form-group mb-3">
                            <label for="discovered_at"><?php echo xlt('Discovered at'); ?></label>
                            <input type="datetime-local" class="form-control" id="discovered_at"
                                   name="discovered_at" required
                                   value="<?php echo attr($formDiscovered); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="occurred_at"><?php echo xlt('Occurred at'); ?></label>
                            <input type="datetime-local" class="form-control" id="occurred_at"
                                   name="occurred_at"
                                   value="<?php echo attr($formOccurred); ?>" />
                            <small class="form-text text-muted">
                                <?php echo xlt('Optional; may be approximate.'); ?>
                            </small>
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="cause"><?php echo xlt('Cause'); ?></label>
                            <select class="form-control" id="cause" name="cause">
                                <?php renderSelectOptions(BreachRepository::CAUSES, $formCause); ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label for="description"><?php echo xlt('Description'); ?></label>
                        <textarea class="form-control" id="description" name="description" rows="3"
                                  required><?php echo text($formDescription); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="systems_affected"><?php echo xlt('Systems affected'); ?></label>
                        <textarea class="form-control" id="systems_affected" name="systems_affected"
                                  rows="2"><?php echo text($formSystems); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label><?php echo xlt('Data categories'); ?></label>
                        <div>
                            <?php renderDataCategoryChecks($editCategories); ?>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 form-group mb-3">
                            <label for="approx_individuals"><?php echo xlt('Approx. individuals'); ?></label>
                            <input type="number" class="form-control" id="approx_individuals"
                                   name="approx_individuals" min="0"
                                   value="<?php echo attr((string) $formApprox); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="notifiable_pdpc"><?php echo xlt('Notifiable to PDPC'); ?></label>
                            <select class="form-control" id="notifiable_pdpc" name="notifiable_pdpc">
                                <?php
                                renderSelectOptions(
                                    BreachRepository::NOTIFIABLE_VALUES,
                                    $formNotifiablePdpc
                                );
                                ?>
                            </select>
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="notifiable_individuals">
                                <?php echo xlt('Notifiable to individuals'); ?>
                            </label>
                            <select class="form-control" id="notifiable_individuals"
                                    name="notifiable_individuals">
                                <?php
                                renderSelectOptions(
                                    BreachRepository::NOTIFIABLE_VALUES,
                                    $formNotifiableInd
                                );
                                ?>
                            </select>
                        </div>
                    </div>

                    <div id="pdpc_guidance" class="alert alert-info" role="status" style="display:none;">
                        <?php echo xlt(
                            'Consider statutory timelines for PDPC notification. Record a target date below for tracking only — this system does not send notifications or email.'
                        ); ?>
                    </div>
                    <div id="individuals_guidance" class="alert alert-info" role="status" style="display:none;">
                        <?php echo xlt(
                            'Consider statutory timelines for individual notification. Record a target date below for tracking only — this system does not send notifications or email.'
                        ); ?>
                    </div>

                    <div class="row">
                        <div class="col-md-6 form-group mb-3">
                            <label for="notify_pdpc_by"><?php echo xlt('Notify PDPC by'); ?></label>
                            <input type="datetime-local" class="form-control" id="notify_pdpc_by"
                                   name="notify_pdpc_by"
                                   value="<?php echo attr($formNotifyPdpcBy); ?>" />
                        </div>
                        <div class="col-md-6 form-group mb-3">
                            <label for="notify_individuals_by">
                                <?php echo xlt('Notify individuals by'); ?>
                            </label>
                            <input type="datetime-local" class="form-control" id="notify_individuals_by"
                                   name="notify_individuals_by"
                                   value="<?php echo attr($formNotifyIndBy); ?>" />
                        </div>
                    </div>

                    <?php renderChecklistFields($checklistLabels, $editChecklist); ?>

                    <div class="form-group mb-3">
                        <label for="actions_taken"><?php echo xlt('Actions taken'); ?></label>
                        <textarea class="form-control" id="actions_taken" name="actions_taken"
                                  rows="3"><?php echo text($formActions); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="lessons"><?php echo xlt('Lessons'); ?></label>
                        <textarea class="form-control" id="lessons" name="lessons"
                                  rows="2"><?php echo text($formLessons); ?></textarea>
                    </div>

                    <?php if ($allowedNext !== []) { ?>
                        <div class="form-group mb-3">
                            <label for="new_status"><?php echo xlt('Change status to'); ?></label>
                            <select class="form-control" id="new_status" name="new_status" style="max-width:16rem;">
                                <option value=""><?php echo xlt('— keep current —'); ?></option>
                                <?php foreach ($allowedNext as $next) { ?>
                                    <option value="<?php echo attr($next); ?>">
                                        <?php echo text($next); ?>
                                    </option>
                                <?php } ?>
                            </select>
                            <small class="form-text text-muted">
                                <?php echo xlt('Workflow: open → assessing → contained → closed.'); ?>
                            </small>
                        </div>
                    <?php } else { ?>
                        <p class="text-muted">
                            <?php echo xlt('This incident is closed. Fields can still be updated.'); ?>
                        </p>
                        <input type="hidden" name="new_status" value="" />
                    <?php } ?>

                    <p class="text-muted small">
                        <?php echo xlt('Updated at'); ?>:
                        <?php echo text((string) ($editRow['updated_at'] ?? '')); ?>
                        · <?php echo xlt('Created by user'); ?>:
                        <?php echo text((string) ($editRow['created_by'] ?? '')); ?>
                    </p>

                    <button type="submit" class="btn btn-primary">
                        <?php echo xlt('Save changes'); ?>
                    </button>
                </form>
            <?php } else { ?>
                <form method="post" action="pdpa_breach.php" class="card card-body mb-4">
                    <h5 class="mb-3"><?php echo xlt('New breach incident'); ?></h5>
                    <input type="hidden" name="csrf_token_form"
                           value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                    <input type="hidden" name="action" value="create" />

                    <div class="form-group mb-3">
                        <label for="title"><?php echo xlt('Title'); ?></label>
                        <input type="text" class="form-control" id="title" name="title" maxlength="255"
                               required value="<?php echo attr($createForm['title']); ?>" />
                    </div>

                    <div class="row">
                        <div class="col-md-4 form-group mb-3">
                            <label for="discovered_at"><?php echo xlt('Discovered at'); ?></label>
                            <input type="datetime-local" class="form-control" id="discovered_at"
                                   name="discovered_at" required
                                   value="<?php echo attr($createForm['discovered_at']); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="occurred_at"><?php echo xlt('Occurred at'); ?></label>
                            <input type="datetime-local" class="form-control" id="occurred_at"
                                   name="occurred_at"
                                   value="<?php echo attr($createForm['occurred_at']); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="cause"><?php echo xlt('Cause'); ?></label>
                            <select class="form-control" id="cause" name="cause">
                                <?php
                                renderSelectOptions(BreachRepository::CAUSES, $createForm['cause']);
                                ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label for="description"><?php echo xlt('Description'); ?></label>
                        <textarea class="form-control" id="description" name="description" rows="3"
                                  required><?php echo text($createForm['description']); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="systems_affected"><?php echo xlt('Systems affected'); ?></label>
                        <textarea class="form-control" id="systems_affected" name="systems_affected"
                                  rows="2"><?php echo text($createForm['systems_affected']); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label><?php echo xlt('Data categories'); ?></label>
                        <div>
                            <?php
                            /** @var list<string> $cats */
                            $cats = $createForm['data_categories'];
                            renderDataCategoryChecks(
                                BreachRepository::decodeDataCategories($cats)
                            );
                            ?>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 form-group mb-3">
                            <label for="approx_individuals"><?php echo xlt('Approx. individuals'); ?></label>
                            <input type="number" class="form-control" id="approx_individuals"
                                   name="approx_individuals" min="0"
                                   value="<?php echo attr((string) $createForm['approx_individuals']); ?>" />
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="notifiable_pdpc"><?php echo xlt('Notifiable to PDPC'); ?></label>
                            <select class="form-control" id="notifiable_pdpc" name="notifiable_pdpc">
                                <?php
                                renderSelectOptions(
                                    BreachRepository::NOTIFIABLE_VALUES,
                                    $createForm['notifiable_pdpc']
                                );
                                ?>
                            </select>
                        </div>
                        <div class="col-md-4 form-group mb-3">
                            <label for="notifiable_individuals">
                                <?php echo xlt('Notifiable to individuals'); ?>
                            </label>
                            <select class="form-control" id="notifiable_individuals"
                                    name="notifiable_individuals">
                                <?php
                                renderSelectOptions(
                                    BreachRepository::NOTIFIABLE_VALUES,
                                    $createForm['notifiable_individuals']
                                );
                                ?>
                            </select>
                        </div>
                    </div>

                    <div id="pdpc_guidance" class="alert alert-info" role="status" style="display:none;">
                        <?php echo xlt(
                            'Consider statutory timelines for PDPC notification. Record a target date below for tracking only — this system does not send notifications or email.'
                        ); ?>
                    </div>
                    <div id="individuals_guidance" class="alert alert-info" role="status" style="display:none;">
                        <?php echo xlt(
                            'Consider statutory timelines for individual notification. Record a target date below for tracking only — this system does not send notifications or email.'
                        ); ?>
                    </div>

                    <div class="row">
                        <div class="col-md-6 form-group mb-3">
                            <label for="notify_pdpc_by"><?php echo xlt('Notify PDPC by'); ?></label>
                            <input type="datetime-local" class="form-control" id="notify_pdpc_by"
                                   name="notify_pdpc_by"
                                   value="<?php echo attr($createForm['notify_pdpc_by']); ?>" />
                        </div>
                        <div class="col-md-6 form-group mb-3">
                            <label for="notify_individuals_by">
                                <?php echo xlt('Notify individuals by'); ?>
                            </label>
                            <input type="datetime-local" class="form-control" id="notify_individuals_by"
                                   name="notify_individuals_by"
                                   value="<?php echo attr($createForm['notify_individuals_by']); ?>" />
                        </div>
                    </div>

                    <?php renderChecklistFields($checklistLabels, $createForm['checklist']); ?>

                    <div class="form-group mb-3">
                        <label for="actions_taken"><?php echo xlt('Actions taken'); ?></label>
                        <textarea class="form-control" id="actions_taken" name="actions_taken"
                                  rows="2"><?php echo text($createForm['actions_taken']); ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label for="lessons"><?php echo xlt('Lessons'); ?></label>
                        <textarea class="form-control" id="lessons" name="lessons"
                                  rows="2"><?php echo text($createForm['lessons']); ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <?php echo xlt('Create breach'); ?>
                    </button>
                </form>

                <h5 class="mb-3"><?php echo xlt('Breach register'); ?></h5>

                <form method="get" action="pdpa_breach.php" class="form-inline mb-3">
                    <label class="mr-2" for="filter_status"><?php echo xlt('Status'); ?></label>
                    <select class="form-control form-control-sm mr-2" id="filter_status" name="status">
                        <option value=""><?php echo xlt('All'); ?></option>
                        <?php renderSelectOptions(BreachRepository::STATUSES, $filterStatus); ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-secondary">
                        <?php echo xlt('Filter'); ?>
                    </button>
                </form>

                <div class="table-responsive mb-4">
                    <table class="table table-sm table-striped table-bordered">
                        <thead>
                        <tr>
                            <th><?php echo xlt('ID'); ?></th>
                            <th><?php echo xlt('Title'); ?></th>
                            <th><?php echo xlt('Status'); ?></th>
                            <th><?php echo xlt('Discovered'); ?></th>
                            <th><?php echo xlt('PDPC'); ?></th>
                            <th><?php echo xlt('Individuals'); ?></th>
                            <th><?php echo xlt('Approx.'); ?></th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if ($listRows === []) { ?>
                            <tr>
                                <td colspan="8" class="text-muted">
                                    <?php echo xlt('No breach incidents recorded.'); ?>
                                </td>
                            </tr>
                        <?php } else {
                            foreach ($listRows as $row) {
                                $id = (int) ($row['id'] ?? 0);
                                ?>
                                <tr>
                                    <td><?php echo text((string) $id); ?></td>
                                    <td><?php echo text((string) ($row['title'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['status'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['discovered_at'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['notifiable_pdpc'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['notifiable_individuals'] ?? '')); ?></td>
                                    <td><?php echo text((string) ($row['approx_individuals'] ?? '0')); ?></td>
                                    <td>
                                        <a href="pdpa_breach.php?id=<?php echo attr((string) $id); ?>"
                                           onclick="top.restoreSession()">
                                            <?php echo xlt('Open'); ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php }
                        } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </div>
</body>
</html>
