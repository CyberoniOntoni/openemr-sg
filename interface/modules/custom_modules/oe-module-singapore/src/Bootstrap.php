<?php

/**
 * Singapore GP Clinic module event bootstrap.
 *
 * Registers patient-save and menu listeners. Business logic is filled in later tasks.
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
    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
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
        // filled in Task 9
    }

    public function addMenu(MenuEvent $event): void
    {
        // Admin → Singapore settings link (Task 14)
    }
}
