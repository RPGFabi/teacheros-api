<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use TeacherOS\Modules\Inventory\Areas;
use TeacherOS\Modules\Inventory\BookTitles;
use TeacherOS\Modules\Inventory\BookTitleInput;
use TeacherOS\Modules\Inventory\Copies;
use TeacherOS\Modules\Inventory\Damages;
use TeacherOS\Modules\Inventory\Items;
use TeacherOS\Modules\Inventory\ItemInput;
use TeacherOS\Modules\Inventory\Loans;
use TeacherOS\Modules\Inventory\Stocks;
use TeacherOS\Modules\Inventory\StockInput;
use TeacherOS\Modules\Inventory\StorageLocations;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Uuid;

/** Beispieldaten fuer die bereits implementierten Inventarablaeufe, ueber deren normale Services. */
final class TestDataInventory
{
    /** @param list<string> $teachers @param list<string> $students @return array<string,int> */
    public function create(array $teachers, array $students): array
    {
        $manager = $teachers[2];
        (new AccessAdministration())->grantPermission(Actor::cli(), $manager, PermissionCatalog::INVENTORY_MANAGE);
        $areas = new Areas();
        // Der feste Beispieldatensatz bleibt auch an einem anderen Tag reproduzierbar.
        $clock = new FixedClock('2026-10-01');
        $items = new Items(clock: $clock);
        $stocks = new Stocks(clock: $clock);
        $damages = new Damages(clock: $clock);
        $locations = new StorageLocations();
        foreach (['Naturwissenschaften', 'Technik', 'Sport', 'Verwaltung'] as $index => $name) {
            $area = $areas->create($manager, "$name (fiktiv)", 'general', 'teachers', 'teachers');
            $areas->setResponsibles($manager, $area->id, [$manager, $teachers[$index + 3]]);
            $location = $locations->create($manager, $area->id, 'Musterschrank 1');
            $item = $items->create($manager, $area->id, ItemInput::fromInput("$name Mustergeraet", 'Synthetisches Testinventar', $location->id));
            $items->create($manager, $area->id, ItemInput::fromInput("$name Ersatzgeraet", null, $location->id));
            $damage = $damages->report($manager, $item['id'], 'Fiktiver Gehaeuseschaden', $clock->today());
            if ($index % 2 === 0) {
                $damages->repair($manager, $damage['id'], $clock->today());
            }
            $stock = $stocks->create($manager, $area->id, StockInput::fromInput("$name Verbrauchsmaterial", 'Stueck', '10', null, $location->id));
            $stocks->receive($manager, $stock['id'], $index % 2 === 0 ? '40' : '2', 'Fiktiver Anfangsbestand');
            $stocks->create($manager, $area->id, StockInput::fromInput("$name leerer Bestand", 'Stueck', '5', null, $location->id));
        }
        $booksArea = $areas->create($manager, 'Schulbuecher (fiktiv)', 'books', 'teachers', 'managers');
        $areas->setResponsibles($manager, $booksArea->id, [$manager, $teachers[3]]);
        $titles = new BookTitles();
        $copies = new Copies(clock: $clock);
        $loans = new Loans(clock: $clock);
        $loanCount = 0;
        foreach (['Mathematik', 'Deutsch', 'Englisch'] as $titleIndex => $subject) {
            $title = $titles->create($manager, BookTitleInput::fromInput("$subject 5 - Fiktives Schulbuch", null));
            $batch = $copies->create($manager, $title['id'], 40, Uuid::v4());
            foreach (array_slice($batch['copies'], 0, 25) as $index => $copy) {
                $answer = $loans->issue($manager, $students[$index], $copy['number']);
                if ($index < 5) {
                    $loans->takeBack($manager, $copy['number'], $index === 0 ? 'Fiktiver Einbandschaden' : null);
                } elseif ($index === 5) {
                    $loans->lose($manager, $answer['loan']['id']);
                }
                $loanCount++;
            }
        }
        return ['inventory_areas' => 5, 'inventory_items' => 8, 'inventory_stocks' => 8, 'book_titles' => 3,
            'book_copies' => 120, 'book_loans' => $loanCount];
    }
}
