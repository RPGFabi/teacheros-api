<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;
use TeacherOS\Shared\Modules\ModuleCatalog;

/**
 * Anmeldung des Moduls `inventory` (Ticket #86, Source of Truth 17.17): Bereiche, Lagerorte, Einzelstuecke, Bestaende und die
 * Nummernreihe. Das Modul haengt nur von `core` ab und ist ohne Modulfreigabe nicht erreichbar ({@see ModuleCatalog::INVENTORY}).
 * Die eigenen Erweiterungspunkte ({@see ItemLinkGuards}, {@see NumberResolvers}) gehoeren diesem Modul; spaetere Stufen melden sich dort an.
 */
final class InventoryModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        $services = $this->services($points);
        // Die eigenen Anmeldungen genau einmal je Anwendung: Einzelstuecke sind per Nummer aufloesbar, und wer je ausgetragen wurde, wird nicht geloescht.
        $services->numberResolvers->register($services->items);
        $services->itemLinkGuards->register(new ItemHistoryGuard());
        $services->itemLinkGuards->register(new ItemDamageGuard());
        InventoryRoutes::register($router, $services);
    }

    /** Die Dienste dieser Anwendung; auch fuer die Probe-Routen der Tests, dort mit fester Uhr. */
    public function services(ExtensionPoints $points, Clock $clock = new SystemClock()): InventoryServices
    {
        return new InventoryServices($points, $clock);
    }
}
