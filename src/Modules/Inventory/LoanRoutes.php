<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Modules\Teaching\TeachingRepository;

/**
 * Die Routen der Buchausleihe (Ticket #89, Stufe 4) als Abschnitt fuer {@see InventoryRoutes::sections()}. Baut den Dienst aus den
 * gemeinsamen Diensten ({@see InventoryServices}); Uhr und Policy sind dieselben wie bei allen Stufen.
 */
final class LoanRoutes
{
    /** @return list<InventoryRouteSection> */
    public static function sections(InventoryServices $services): array
    {
        return [new LoansController(self::loans($services))];
    }

    public static function loans(InventoryServices $services): Loans
    {
        return new Loans(
            teaching: new TeachingRepository(),
            access: $services->access,
            loanAccess: $services->loanAccess,
            presenter: new LoanPresenter(access: $services->loanAccess),
            clock: $services->clock,
        );
    }
}
