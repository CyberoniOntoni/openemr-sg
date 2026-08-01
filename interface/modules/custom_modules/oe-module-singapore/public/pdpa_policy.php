<?php

/**
 * SG PDPA privacy notice / policy version admin page.
 *
 * Create and list policy versions in sg_pdpa_policy via PolicyRepository.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Singapore\Pdpa\Policy\PolicyRepository;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA policy');

if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for admin/super: SG PDPA policy',
        $pageTitle
    );
}

$repo = new PolicyRepository();
$success = '';
$error = '';
$form = defaultPolicyForm();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $parsed = parsePolicyFormFromPost($_POST);
    $form = $parsed['values'];
    if ($parsed['error'] !== null) {
        $error = $parsed['error'];
    } else {
        try {
            $userId = (int) ($session->get('authUserID') ?? 0);
            $repo->save($parsed['values'], $userId);
            $success = xl('Policy version saved.');
            $form = defaultPolicyForm();
        } catch (InvalidArgumentException $e) {
            error_log('SG pdpa_policy validation failed: ' . $e->getMessage());
            $error = xl('Could not save policy. Check version, effective date, and field lengths.');
        } catch (Throwable $e) {
            error_log('SG pdpa_policy save failed: ' . $e->getMessage());
            $error = xl('Could not save policy. Ensure sql/sg/010_pdpa_policy_consent.sql has been applied.');
        }
    }
}

$policies = loadPolicyList();
$active = $repo->getActive();

/**
 * @return array{
 *   version: string,
 *   title: string,
 *   summary_text: string,
 *   full_url: string,
 *   effective_from: string,
 *   is_active: int
 * }
 */
function defaultPolicyForm(): array
{
    return [
        'version' => '',
        'title' => '',
        'summary_text' => '',
        'full_url' => '',
        'effective_from' => date('Y-m-d'),
        'is_active' => 0,
    ];
}

/**
 * @param array<string, mixed> $post
 * @return array{
 *   values: array{
 *     version: string,
 *     title: string,
 *     summary_text: string,
 *     full_url: string,
 *     effective_from: string,
 *     is_active: int
 *   },
 *   error: ?string
 * }
 */
function parsePolicyFormFromPost(array $post): array
{
    $version = trim((string) ($post['version'] ?? ''));
    $title = trim((string) ($post['title'] ?? ''));
    $summaryText = (string) ($post['summary_text'] ?? '');
    $fullUrl = trim((string) ($post['full_url'] ?? ''));
    $effectiveFrom = trim((string) ($post['effective_from'] ?? ''));
    $isActive = !empty($post['is_active']) ? 1 : 0;

    $values = [
        'version' => $version,
        'title' => $title,
        'summary_text' => $summaryText,
        'full_url' => $fullUrl,
        'effective_from' => $effectiveFrom,
        'is_active' => $isActive,
    ];

    if ($version === '' || strlen($version) > 64) {
        return ['values' => $values, 'error' => xl('Version is required (max 64 characters).')];
    }
    if (strlen($title) > 255) {
        return ['values' => $values, 'error' => xl('Title must be 255 characters or fewer.')];
    }
    if (strlen($fullUrl) > 512) {
        return ['values' => $values, 'error' => xl('Full URL must be 512 characters or fewer.')];
    }
    if ($effectiveFrom === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) {
        return ['values' => $values, 'error' => xl('Effective from must be a valid date (YYYY-MM-DD).')];
    }
    $parts = explode('-', $effectiveFrom);
    if (
        count($parts) !== 3
        || !checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])
    ) {
        return ['values' => $values, 'error' => xl('Effective from must be a valid date (YYYY-MM-DD).')];
    }

    return ['values' => $values, 'error' => null];
}

/**
 * @return list<array<string, mixed>>
 */
function loadPolicyList(): array
{
    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `version`, `title`, `summary_text`, `full_url`, `document_id`,'
            . ' `effective_from`, `is_active`, `created_by`, `created_at`'
            . ' FROM `sg_pdpa_policy`'
            . ' ORDER BY `id` DESC',
            []
        );
    } catch (Throwable) {
        return [];
    }

    if (!is_array($rows)) {
        return [];
    }

    /** @var list<array<string, mixed>> $rows */
    return $rows;
}

$isActiveChecked = !empty($form['is_active']);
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
            <h3><?php echo xlt('SG PDPA policy'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Create privacy notice versions shown to patients when capturing consent.'); ?>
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

            <?php if ($active !== null) { ?>
                <div class="alert alert-info" role="status">
                    <?php echo xlt('Active policy'); ?>:
                    <strong><?php echo text((string) ($active['version'] ?? '')); ?></strong>
                    — <?php echo text((string) ($active['title'] ?? '')); ?>
                    (<?php echo xlt('effective'); ?>
                    <?php echo text((string) ($active['effective_from'] ?? '')); ?>)
                </div>
            <?php } else { ?>
                <div class="alert alert-secondary" role="status">
                    <?php echo xlt('No active policy. Create a version and mark it active when ready.'); ?>
                </div>
            <?php } ?>

            <form method="post" action="pdpa_policy.php" class="card card-body mb-4">
                <h5 class="mb-3"><?php echo xlt('New policy version'); ?></h5>
                <input type="hidden" name="csrf_token_form"
                       value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />

                <div class="form-group mb-3">
                    <label for="version"><?php echo xlt('Version'); ?></label>
                    <input type="text" class="form-control" id="version" name="version" maxlength="64"
                           required value="<?php echo attr($form['version']); ?>"
                           autocomplete="off" />
                    <small class="form-text text-muted">
                        <?php echo xlt('Unique label for this notice (e.g. 2026-01 or v1.0).'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="title"><?php echo xlt('Title'); ?></label>
                    <input type="text" class="form-control" id="title" name="title" maxlength="255"
                           value="<?php echo attr($form['title']); ?>"
                           autocomplete="off" />
                </div>

                <div class="form-group mb-3">
                    <label for="summary_text"><?php echo xlt('Summary text'); ?></label>
                    <textarea class="form-control" id="summary_text" name="summary_text" rows="5"
                    ><?php echo text($form['summary_text']); ?></textarea>
                    <small class="form-text text-muted">
                        <?php echo xlt('Short notice shown at consent capture. Full legal text may live at the URL below.'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="full_url"><?php echo xlt('Full policy URL'); ?></label>
                    <input type="text" class="form-control" id="full_url" name="full_url" maxlength="512"
                           value="<?php echo attr($form['full_url']); ?>"
                           autocomplete="off" placeholder="https://" />
                </div>

                <div class="form-group mb-3">
                    <label for="effective_from"><?php echo xlt('Effective from'); ?></label>
                    <input type="date" class="form-control" id="effective_from" name="effective_from"
                           required value="<?php echo attr($form['effective_from']); ?>" />
                </div>

                <div class="form-group mb-3 form-check">
                    <input type="checkbox" class="form-check-input" id="is_active" name="is_active"
                           value="1"<?php echo $isActiveChecked ? ' checked' : ''; ?> />
                    <label class="form-check-label" for="is_active">
                        <?php echo xlt('Set as active policy'); ?>
                    </label>
                    <small class="form-text text-muted d-block">
                        <?php echo xlt('Activating deactivates any other active policy version.'); ?>
                    </small>
                </div>

                <button type="submit" class="btn btn-primary">
                    <?php echo xlt('Save policy version'); ?>
                </button>
            </form>

            <h5><?php echo xlt('Existing policies'); ?></h5>
            <?php if ($policies === []) { ?>
                <p class="text-muted"><?php echo xlt('No policy versions yet.'); ?></p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped table-bordered">
                        <thead>
                        <tr>
                            <th><?php echo xlt('ID'); ?></th>
                            <th><?php echo xlt('Version'); ?></th>
                            <th><?php echo xlt('Title'); ?></th>
                            <th><?php echo xlt('Effective from'); ?></th>
                            <th><?php echo xlt('Active'); ?></th>
                            <th><?php echo xlt('Created'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($policies as $row) { ?>
                            <tr>
                                <td><?php echo text((string) ($row['id'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['version'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['title'] ?? '')); ?></td>
                                <td><?php echo text((string) ($row['effective_from'] ?? '')); ?></td>
                                <td>
                                    <?php
                                    $activeFlag = (int) ($row['is_active'] ?? 0) === 1;
                                    echo text($activeFlag ? xl('Yes') : xl('No'));
                                    ?>
                                </td>
                                <td><?php echo text((string) ($row['created_at'] ?? '')); ?></td>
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
