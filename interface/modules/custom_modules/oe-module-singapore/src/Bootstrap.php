<?php

/**
 * Singapore GP Clinic module event bootstrap.
 *
 * Registers patient-save, demographics PDPA link, and Admin → Singapore clinic submenu listeners.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\SingaporeModule;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Events\Patient\BeforePatientCreatedEvent;
use OpenEMR\Events\Patient\BeforePatientUpdatedEvent;
use OpenEMR\Events\PatientDemographics\RenderEvent as PatientDemographicsRenderEvent;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Bootstrap
{
    private readonly PatientIdentityListener $patientIdentityListener;

    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
        $this->patientIdentityListener = new PatientIdentityListener();
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(
            BeforePatientCreatedEvent::EVENT_HANDLE,
            $this->onBeforePatientSave(...)
        );
        $this->eventDispatcher->addListener(
            BeforePatientUpdatedEvent::EVENT_HANDLE,
            $this->onBeforePatientSave(...)
        );
        $this->eventDispatcher->addListener(MenuEvent::MENU_UPDATE, $this->addMenu(...));
        $this->eventDispatcher->addListener(
            PatientDemographicsRenderEvent::EVENT_SECTION_LIST_RENDER_BEFORE,
            $this->renderPdpaPatientLink(...)
        );
    }

    public function onBeforePatientSave(BeforePatientCreatedEvent|BeforePatientUpdatedEvent $event): void
    {
        $raw = $event->getPatientData();
        if (!is_array($raw)) {
            return;
        }
        /** @var array<string, mixed> $raw */
        $data = $this->patientIdentityListener->normalizeAndValidate($raw);
        $event->setPatientData($data);
    }

    /**
     * Patient summary → PDPA consent panel link.
     */
    public function renderPdpaPatientLink(PatientDemographicsRenderEvent $event): void
    {
        $pid = (int) $event->getPid();
        if ($pid < 1) {
            return;
        }
        if (!AclMain::aclCheckCore('patients', 'demo')) {
            return;
        }

        $webroot = (string) ($GLOBALS['webroot'] ?? '');
        $url = $webroot
            . '/interface/modules/custom_modules/oe-module-singapore/public/pdpa_patient.php?pid='
            . rawurlencode((string) $pid);
        ?>
        <section class="card mb-2">
            <div class="card-body py-2 d-flex align-items-center justify-content-between flex-wrap">
                <span class="font-weight-bold"><?php echo xlt('PDPA'); ?></span>
                <a class="btn btn-sm btn-outline-primary" href="<?php echo attr($url); ?>"
                   onclick="top.restoreSession()">
                    <?php echo xlt('Consent panel'); ?>
                </a>
            </div>
        </section>
        <?php
    }

    public function addMenu(MenuEvent $event): void
    {
        $menu = $event->getMenu();
        $modulePublic = '/interface/modules/custom_modules/oe-module-singapore/public';

        // Nested Admin → Singapore clinic (children; same pattern as oe-module-weno).
        $parent = new \stdClass();
        $parent->requirement = 0;
        $parent->target = 'adm0';
        $parent->menu_id = 'sgclinic0';
        $parent->label = xlt('Singapore clinic');
        $parent->icon = 'fa-caret-right';
        $parent->children = [];
        $parent->acl_req = ['admin', 'super'];
        $parent->global_req = [];

        $clinicSettings = new \stdClass();
        $clinicSettings->requirement = 0;
        $clinicSettings->target = 'adm0';
        $clinicSettings->menu_id = 'sgclinic_settings0';
        $clinicSettings->label = xlt('Clinic settings');
        $clinicSettings->url = $modulePublic . '/admin_settings.php';
        $clinicSettings->children = [];
        $clinicSettings->acl_req = ['admin', 'super'];
        $clinicSettings->global_req = [];

        $pdpaPolicy = new \stdClass();
        $pdpaPolicy->requirement = 0;
        $pdpaPolicy->target = 'adm0';
        $pdpaPolicy->menu_id = 'sgpdpa_policy0';
        $pdpaPolicy->label = xlt('PDPA policy');
        $pdpaPolicy->url = $modulePublic . '/pdpa_policy.php';
        $pdpaPolicy->children = [];
        $pdpaPolicy->acl_req = ['admin', 'super'];
        $pdpaPolicy->global_req = [];

        $pdpaSettings = new \stdClass();
        $pdpaSettings->requirement = 0;
        $pdpaSettings->target = 'adm0';
        $pdpaSettings->menu_id = 'sgpdpa_settings0';
        $pdpaSettings->label = xlt('PDPA settings');
        $pdpaSettings->url = $modulePublic . '/pdpa_settings.php';
        $pdpaSettings->children = [];
        $pdpaSettings->acl_req = ['admin', 'super'];
        $pdpaSettings->global_req = [];

        $pdpaRequests = new \stdClass();
        $pdpaRequests->requirement = 0;
        $pdpaRequests->target = 'adm0';
        $pdpaRequests->menu_id = 'sgpdpa_requests0';
        $pdpaRequests->label = xlt('PDPA requests');
        $pdpaRequests->url = $modulePublic . '/pdpa_requests.php';
        $pdpaRequests->children = [];
        // patients/med OR admin/super (page enforces the same)
        $pdpaRequests->acl_req = [
            ['patients', 'med'],
            ['admin', 'super'],
        ];
        $pdpaRequests->global_req = [];

        $pdpaExport = new \stdClass();
        $pdpaExport->requirement = 0;
        $pdpaExport->target = 'adm0';
        $pdpaExport->menu_id = 'sgpdpa_export0';
        $pdpaExport->label = xlt('PDPA export');
        $pdpaExport->url = $modulePublic . '/pdpa_export.php';
        $pdpaExport->children = [];
        $pdpaExport->acl_req = [
            ['patients', 'med'],
            ['admin', 'super'],
        ];
        $pdpaExport->global_req = [];

        $pdpaRetention = new \stdClass();
        $pdpaRetention->requirement = 0;
        $pdpaRetention->target = 'adm0';
        $pdpaRetention->menu_id = 'sgpdpa_retention0';
        $pdpaRetention->label = xlt('PDPA retention');
        $pdpaRetention->url = $modulePublic . '/pdpa_retention.php';
        $pdpaRetention->children = [];
        $pdpaRetention->acl_req = ['admin', 'super'];
        $pdpaRetention->global_req = [];

        $pdpaBreach = new \stdClass();
        $pdpaBreach->requirement = 0;
        $pdpaBreach->target = 'adm0';
        $pdpaBreach->menu_id = 'sgpdpa_breach0';
        $pdpaBreach->label = xlt('PDPA breaches');
        $pdpaBreach->url = $modulePublic . '/pdpa_breach.php';
        $pdpaBreach->children = [];
        $pdpaBreach->acl_req = ['admin', 'super'];
        $pdpaBreach->global_req = [];

        $parent->children[] = $clinicSettings;
        $parent->children[] = $pdpaPolicy;
        $parent->children[] = $pdpaSettings;
        $parent->children[] = $pdpaRequests;
        $parent->children[] = $pdpaExport;
        $parent->children[] = $pdpaRetention;
        $parent->children[] = $pdpaBreach;

        foreach ($menu as $item) {
            if (($item->menu_id ?? '') === 'admimg' || ($item->label ?? '') === 'Admin') {
                $item->children[] = $parent;
                break;
            }
        }

        $event->setMenu($menu);
    }
}
