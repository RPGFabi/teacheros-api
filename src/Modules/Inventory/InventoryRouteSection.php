<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Bootstrap\ApiRouter;

/**
 * Ein Abschnitt der Routen des Inventars (Ticket #86): Bereiche, Lagerorte, Einzelstuecke, Bestaende, Nummern. Spaetere Stufen
 * (Entnahme, Schaeden, Buecher) haengen einen eigenen Abschnitt in {@see InventoryRoutes::sections()} ein, statt Routen in
 * fremden Dateien zu ergaenzen. `$moduleId` und `$path` sind nur fuer Tests austauschbar (tests/Support/module-probe-routes.php).
 */
interface InventoryRouteSection
{
    public function register(ApiRouter $router, string $moduleId, string $path): void;
}
