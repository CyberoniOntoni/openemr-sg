<?php

/**
 * SG PDPA retention review queue.
 *
 * Lists patients past configurable retention thresholds for human review.
 * Decisions: hold / keep / ready_to_archive. Never deletes clinical data.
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
use OpenEMR\Singapore\Pdpa\Retention\RetentionQueue;
use OpenEMR\Singapore\Pdpa\Settings\PdpaSettings;
use InvalidArgumentException;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG PDPA retention queue');

if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for admin/super: SG PDPA retention queue',
        $pageTitle
    );
}

$userId = (int) ($session->get('authUserID') ?? 0);
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $action = strtolower(trim((string) ($_POST['action'] ?? '')));
    $pid = (int) ($_POST['pid'] ?? 0);
    $notes = trim((string) ($_POST['notes'] ?? ''));

    if ($pid < 1) {
        $error = xl('Patient ID is required.');
    } elseif (!in_array($action, RetentionQueue::ACTIONS, true)) {
        $error = xl('Invalid retention decision action.');
    } else {
        try {
            RetentionQueue::recordDecision(
                $pid,
                $action,
                $notes !== '' ? $notes : null,
                $userId
            );
            $success = xl('Retention decision recorded. No clinical data was deleted.');
        } catch (InvalidArgumentException $e) {
            error_log('SG pdpa_retention decision validation failed: ' . $e->getMessage());
            $error = xl('Could not record decision. Check patient and action.');
        } catch (Throwable $e) {
            error_log('SG pdpa_retention decision failed: ' . $e->getMessage());
            $error = xl(
                'Could not record decision. Ensure sql/sg/012_pdpa_export_retention.sql has been applied.'
            );
        }
    }
}

$candidates = [];
try {
    $candidates = RetentionQueue::candidates(new DateTimeImmutable('today'));
} catch (Throwable $e) {
    error_log('SG pdpa_retention candidates failed: ' . $e->getMessage());
    if ($error === '') {
        $error = xl(
            'Could not load retention candidates. Ensure PDPA SQL (including 012) and clinic settings are applied.'
        );
    }
}

$adultYears = PdpaSettings::getRetentionAdultYears();
$untilAge = PdpaSettings::getRetentionPaediatricUntilAge();
$anchorMode = PdpaSettings::getRetentionAnchor();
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
            <h3><?php echo xlt('SG PDPA retention queue'); ?></h3>
            <p class="text-muted">
                <?php echo xlt(
                    'Human review of patients past clinic retention thresholds. Record hold, keep, or ready-to-archive decisions only.'
                ); ?>
            </p>

            <div class="alert alert-danger" role="alert">
                <strong><?php echo xlt('No automatic deletion.'); ?></strong>
                <?php echo xlt(
                    'This queue never deletes or archives clinical records automatically. Offline destroy/archive is a human operational process outside this screen.'
                ); ?>
            </div>

            <div class="alert alert-warning" role="status">
                <?php echo xlt('This tool supports your PDPA processes; it is not a legal compliance certificate.'); ?>
            </div>

            <p class="small text-muted mb-3">
                <?php echo xlt('Policy'); ?>:
                <?php echo text((string) $adultYears); ?>
                <?php echo xlt('adult years after'); ?>
                <code><?php echo text($anchorMode); ?></code>;
                <?php echo xlt('paediatric until age'); ?>
                <?php echo text((string) $untilAge); ?>.
                <a href="pdpa_settings.php" onclick="top.restoreSession()">
                    <?php echo xlt('PDPA settings'); ?>
                </a>
            </p>

            <?php if ($success !== '') { ?>
                <div class="alert alert-success" role="status"><?php echo text($success); ?></div>
            <?php } ?>
            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <h5>
                <?php echo xlt('Candidates'); ?>
                <span class="badge badge-secondary"><?php echo text((string) count($candidates)); ?></span>
            </h5>

            <?php if ($candidates === []) { ?>
                <p class="text-muted">
                    <?php echo xlt(
                        'No patients currently meet retention thresholds, or all eligible patients have a hold/keep decision.'
                    ); ?>
                </p>
            <?php } else { ?>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-striped table-bordered">
                        <thead>
                        <tr>
                            <th><?php echo xlt('PID'); ?></th>
                            <th><?php echo xlt('Name'); ?></th>
                            <th><?php echo xlt('NRIC'); ?></th>
                            <th><?php echo xlt('Last encounter'); ?></th>
                            <th><?php echo xlt('Anchor date'); ?></th>
                            <th><?php echo xlt('Reason'); ?></th>
                            <th><?php echo xlt('Prior action'); ?></th>
                            <th><?php echo xlt('Decision'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($candidates as $c) {
                            $pid = (int) ($c['pid'] ?? 0);
                            $reason = (string) ($c['reason'] ?? '');
                            $prior = $c['latest_action'] ?? null;
                            ?>
                            <tr>
                                <td><?php echo text((string) $pid); ?></td>
                                <td><?php echo text((string) ($c['name'] ?? '')); ?></td>
                                <td><?php echo text((string) ($c['nric'] ?? '')); ?></td>
                                <td><?php echo text(
                                    $c['last_encounter'] !== null && $c['last_encounter'] !== ''
                                        ? (string) $c['last_encounter']
                                        : '—'
                                ); ?></td>
                                <td><?php echo text((string) ($c['anchor_date'] ?? '')); ?></td>
                                <td>
                                    <?php if ($reason === 'paediatric') { ?>
                                        <span class="badge badge-info"><?php echo xlt('paediatric'); ?></span>
                                    <?php } else { ?>
                                        <span class="badge badge-secondary"><?php echo xlt('adult'); ?></span>
                                    <?php } ?>
                                </td>
                                <td><?php echo text(
                                    $prior !== null && $prior !== '' ? (string) $prior : '—'
                                ); ?></td>
                                <td class="align-middle">
                                    <form method="post" action="pdpa_retention.php"
                                          class="form-inline flex-wrap align-items-end">
                                        <input type="hidden" name="csrf_token_form"
                                               value="<?php echo attr(
                                                   CsrfUtils::collectCsrfToken(session: $session)
                                               ); ?>" />
                                        <input type="hidden" name="pid"
                                               value="<?php echo attr((string) $pid); ?>" />
                                        <label class="sr-only"
                                               for="action_<?php echo attr((string) $pid); ?>">
                                            <?php echo xlt('Action'); ?>
                                        </label>
                                        <select class="form-control form-control-sm mr-1 mb-1"
                                                id="action_<?php echo attr((string) $pid); ?>"
                                                name="action" required>
                                            <option value="<?php echo attr(RetentionQueue::ACTION_HOLD); ?>">
                                                <?php echo xlt('Hold'); ?>
                                            </option>
                                            <option value="<?php echo attr(RetentionQueue::ACTION_KEEP); ?>">
                                                <?php echo xlt('Keep'); ?>
                                            </option>
                                            <option value="<?php echo attr(
                                                RetentionQueue::ACTION_READY_TO_ARCHIVE
                                            ); ?>">
                                                <?php echo xlt('Ready to archive'); ?>
                                            </option>
                                        </select>
                                        <label class="sr-only"
                                               for="notes_<?php echo attr((string) $pid); ?>">
                                            <?php echo xlt('Notes'); ?>
                                        </label>
                                        <input type="text"
                                               class="form-control form-control-sm mr-1 mb-1"
                                               id="notes_<?php echo attr((string) $pid); ?>"
                                               name="notes"
                                               maxlength="2000"
                                               placeholder="<?php echo xla('Notes'); ?>"
                                               style="min-width: 10rem;" />
                                        <button type="submit" class="btn btn-sm btn-primary mb-1">
                                            <?php echo xlt('Save'); ?>
                                        </button>
                                    </form>
                                </td>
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
