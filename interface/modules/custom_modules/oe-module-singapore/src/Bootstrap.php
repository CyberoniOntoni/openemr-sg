<?php

/**
 * Singapore GP Clinic module event bootstrap.
 *
 * Registers patient-save and Admin → Singapore clinic menu listeners.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\SingaporeModule;

use OpenEMR\Events\Patient\BeforePatientCreatedEvent;
use OpenEMR\Events\Patient\BeforePatientUpdatedEvent;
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
            [$this, 'onBeforePatientSave']
        );
        $this->eventDispatcher->addListener(
            BeforePatientUpdatedEvent::EVENT_HANDLE,
            [$this, 'onBeforePatientSave']
        );
        $this->eventDispatcher->addListener(MenuEvent::MENU_UPDATE, [$this, 'addMenu']);
    }

    public function onBeforePatientSave(BeforePatientCreatedEvent|BeforePatientUpdatedEvent $event): void
    {
        $data = $this->patientIdentityListener->normalizeAndValidate($event->getPatientData());
        $event->setPatientData($data);
    }

    public function addMenu(MenuEvent $event): void
    {
        $menu = $event->getMenu();

        $menuItem = new \stdClass();
        $menuItem->requirement = 0;
        $menuItem->target = 'adm0';
        $menuItem->menu_id = 'sgclinic0';
        $menuItem->label = xlt('Singapore clinic');
        $menuItem->url = '/interface/modules/custom_modules/oe-module-singapore/public/admin_settings.php';
        $menuItem->children = [];
        $menuItem->acl_req = ['admin', 'super'];
        $menuItem->global_req = [];

        foreach ($menu as $item) {
            if (($item->menu_id ?? '') === 'admimg' || ($item->label ?? '') === 'Admin') {
                $item->children[] = $menuItem;
                break;
            }
        }

        $event->setMenu($menu);
    }
}
