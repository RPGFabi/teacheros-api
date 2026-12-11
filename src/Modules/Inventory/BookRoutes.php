<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Die Routen der Buecherverwaltung (Ticket #88, Stufe 3) als Abschnitte fuer {@see InventoryRoutes::sections()}. Baut die Dienste
 * dieser Stufe aus den gemeinsamen Diensten ({@see InventoryServices}) und meldet die Exemplare bei der Nummernsuche an
 * ({@see NumberResolvers}, genau einmal, auch wenn die Abschnitte fuer Testrouten ein zweites Mal gebaut werden). Ein Exemplar ist
 * ein Einzelstueck: Austragen, Zurueckholen und Loeschen laufen weiter ueber `/items` ({@see Items}).
 */
final class BookRoutes
{
    /** @return list<InventoryRouteSection> */
    public static function sections(InventoryServices $services): array
    {
        $titles = new BookTitles(access: $services->access);
        $copies = new Copies(titles: $titles, access: $services->access, numbers: $services->numbers, clock: $services->clock, loans: new CopyLoans($services->loanAccess, presenter: new LoanPresenter(access: $services->loanAccess)));
        if ($services->numberResolvers->forKind(Copies::KIND) === null) {
            $services->numberResolvers->register($copies);
        }
        return [
            new BookTitlesController($titles),
            new CopiesController($copies),
            new CopyImportController(new CopyImports(numbers: $services->numbers, bookAreas: new BookAreas($services->access), clock: $services->clock)),
        ];
    }
}
