<?php

/**
 * Singapore cash receipt issue form.
 *
 * Phase 1 UX: after Fee Sheet charges, open this page with pid/encounter
 * (and optional amount) to issue a GST receipt with sequential number.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once __DIR__ . '/../../../../globals.php';

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Singapore\Billing\ReceiptService;
use Throwable;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pageTitle = xl('SG Cash Receipt');

if (!AclMain::aclCheckCore('acct', 'bill', '', 'write') && !AclMain::aclCheckCore('acct', 'eob', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for acct/bill or acct/eob: SG Cash Receipt',
        $pageTitle
    );
}

$pid = (int) ($_GET['pid'] ?? $_POST['pid'] ?? $session->get('pid') ?? 0);
$encounter = (int) ($_GET['encounter'] ?? $_POST['encounter'] ?? $session->get('encounter') ?? 0);
$amount = (string) ($_POST['amount'] ?? $_GET['amount'] ?? '');
$paymentMethod = (string) ($_POST['payment_method'] ?? 'cash');
$error = '';

$paymentMethods = loadSgPaymentMethods();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        CsrfUtils::csrfNotVerified();
    }

    try {
        $service = new ReceiptService();
        $result = $service->issue([
            'pid' => (int) ($_POST['pid'] ?? 0),
            'encounter' => (int) ($_POST['encounter'] ?? 0),
            'payment_id' => (int) ($_POST['payment_id'] ?? 0),
            'payment_method' => (string) ($_POST['payment_method'] ?? 'cash'),
            'line_total' => (float) ($_POST['amount'] ?? 0),
            'created_by' => (int) ($session->get('authUserID') ?? 0),
        ]);

        // Task 13 implements receipt_print.php; redirect target is ready.
        header(
            'Location: receipt_print.php?id=' . rawurlencode((string) $result['id'])
            . '&receipt_no=' . rawurlencode($result['receipt_no'])
        );
        exit;
    } catch (Throwable $e) {
        // Generic message to the user; details stay in the server log.
        error_log('SG cash_pay issue failed: ' . $e->getMessage());
        $error = xl('Could not issue receipt. Check patient, encounter, and amount.');
        $pid = (int) ($_POST['pid'] ?? 0);
        $encounter = (int) ($_POST['encounter'] ?? 0);
        $amount = (string) ($_POST['amount'] ?? '');
        $paymentMethod = (string) ($_POST['payment_method'] ?? 'cash');
    }
}

/**
 * Load payment method options from list_options (sg_payment_method), with fallbacks.
 *
 * @return list<array{option_id: string, title: string}>
 */
function loadSgPaymentMethods(): array
{
    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT `option_id`, `title` FROM `list_options`'
            . " WHERE `list_id` = 'sg_payment_method' AND `activity` = 1"
            . ' ORDER BY `seq`, `title`'
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (string) ($row['option_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'option_id' => $id,
                'title' => (string) ($row['title'] ?? $id),
            ];
        }
        if ($out !== []) {
            return $out;
        }
    } catch (Throwable) {
        // list may not exist yet if SQL seeds were not applied
    }

    return [
        ['option_id' => 'cash', 'title' => 'Cash'],
        ['option_id' => 'paynow', 'title' => 'PayNow'],
        ['option_id' => 'nets', 'title' => 'NETS'],
        ['option_id' => 'card', 'title' => 'Card'],
        ['option_id' => 'cheque', 'title' => 'Cheque'],
        ['option_id' => 'other', 'title' => 'Other'],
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
        <div class="col-md-6 col-lg-5">
            <h3><?php echo xlt('SG Cash Receipt'); ?></h3>
            <p class="text-muted">
                <?php echo xlt('Issue a GST receipt for a cash clinic payment. Prefer Fee Sheet first to post charges, then enter the amount here.'); ?>
            </p>

            <?php if ($error !== '') { ?>
                <div class="alert alert-danger" role="alert"><?php echo text($error); ?></div>
            <?php } ?>

            <form method="post" action="cash_pay.php" class="card card-body">
                <input type="hidden" name="csrf_token_form"
                       value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
                <input type="hidden" name="payment_id" value="0" />

                <div class="form-group mb-3">
                    <label for="pid"><?php echo xlt('Patient ID (pid)'); ?></label>
                    <input type="number" min="1" class="form-control" id="pid" name="pid" required
                           value="<?php echo attr((string) $pid); ?>" />
                </div>

                <div class="form-group mb-3">
                    <label for="encounter"><?php echo xlt('Encounter'); ?></label>
                    <input type="number" min="0" class="form-control" id="encounter" name="encounter"
                           value="<?php echo attr((string) $encounter); ?>" />
                </div>

                <div class="form-group mb-3">
                    <label for="amount"><?php echo xlt('Amount (SGD)'); ?></label>
                    <input type="number" min="0.01" step="0.01" class="form-control" id="amount" name="amount"
                           required value="<?php echo attr($amount); ?>" />
                    <small class="form-text text-muted">
                        <?php echo xlt('GST mode from clinic settings: inclusive amounts are gross; exclusive are net.'); ?>
                    </small>
                </div>

                <div class="form-group mb-3">
                    <label for="payment_method"><?php echo xlt('Payment method'); ?></label>
                    <select class="form-control" id="payment_method" name="payment_method" required>
                        <?php foreach ($paymentMethods as $method) { ?>
                            <option value="<?php echo attr($method['option_id']); ?>"
                                <?php echo $paymentMethod === $method['option_id'] ? 'selected' : ''; ?>>
                                <?php echo text($method['title']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary">
                    <?php echo xlt('Issue receipt'); ?>
                </button>
            </form>
        </div>
    </div>
</body>
</html>
