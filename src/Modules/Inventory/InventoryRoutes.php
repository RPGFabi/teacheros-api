<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;

/**
 * Routen des Inventars (Ticket #86): Anmeldung, Modulpruefung (`inventory`), dann das Recht, in dieser Reihenfolge
 * ({@see \TeacherOS\Shared\Modules\ModuleGate::route()}); danach, wo es um Inhalt geht, die Policy des Bereichs. Modul und Pfad sind
 * nur fuer Tests austauschbar (tests/Support/module-probe-routes.php). Nur GET/POST, weil der CORS-Standard nur diese zulaesst.
 */
final class InventoryRoutes
{
    public static function register(ApiRouter $router, InventoryServices $services, string $moduleId = ModuleCatalog::INVENTORY, string $path = '/api/inventory'): void
    {
        foreach (self::sections($services) as $section) {
            $section->register($router, $moduleId, $path);
        }
    }

    /**
     * Die Abschnitte der Routen. Spaetere Stufen haengen ihren Abschnitt an der vorgesehenen Stelle ein, je eine eigene Zeile
     * (zwischen den Platzhaltern, damit parallele Aenderungen sich nicht beruehren).
     *
     * @return list<InventoryRouteSection>
     */
    public static function sections(InventoryServices $services): array
    {
        return [
            new AreasController($services->areas, $services->loanAccess),
            new StorageLocationsController($services->locations),
            new ItemsController($services->items),
            new StocksController($services->stocks),
            new NumbersController($services->lookup),
            // --- Stufe 2 (Ticket #87): Entnahme, Mindestbestand, Schaeden. Hier einhaengen.
            new WithdrawalsController($services->withdrawals),
            new DamagesController($services->damages),

            // --- Stufe 3 (Ticket #88): Buchtitel, Exemplare, Etiketten. Hier einhaengen.
            ...BookRoutes::sections($services),

            // --- Stufe 4 (Ticket #89): Ausgabe und Rueckgabe per Scan. Hier einhaengen.
            ...LoanRoutes::sections($services),

        ];
    }
}
