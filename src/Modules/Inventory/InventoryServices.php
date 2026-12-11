<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Die gemeinsamen Dienste des Inventars (Tickets #86 bis #89): genau eine Instanz je Anwendung, damit Bereichszugang, Nummernvergabe,
 * Buchungsjournal, Schadensjournal und Ausleihsicht ueberall dieselben sind. Jede Stufe hat ihre geteilten Dienste hier eingetragen
 * (Kommentarzeilen je Stufe); die Dienste, die nur ein Abschnitt braucht, bauen die Routen der Stufe aus diesen ({@see BookRoutes},
 * {@see LoanRoutes}), die uebrigen Abschnitte {@see InventoryRoutes::sections()}.
 */
final class InventoryServices
{
    public readonly AreaAccess $access;
    public readonly NumberAllocator $numbers;
    public readonly StockJournal $journal;
    public readonly ItemLinkGuards $itemLinkGuards;
    public readonly ItemDiscardGuards $itemDiscardGuards;
    public readonly NumberResolvers $numberResolvers;
    public readonly Areas $areas;
    public readonly StorageLocations $locations;
    public readonly Items $items;
    public readonly Stocks $stocks;
    public readonly NumberLookup $lookup;
    // --- Stufe 2 (Ticket #87)
    public readonly Withdrawals $withdrawals;
    public readonly DamageJournal $damageJournal;
    public readonly Damages $damages;
    // --- Stufe 4 (Ticket #89)
    public readonly LoanAccess $loanAccess;

    public function __construct(ExtensionPoints $points, public readonly Clock $clock = new SystemClock())
    {
        $this->access = new AreaAccess(clock: $clock);
        $this->numbers = new NumberAllocator();
        $this->journal = new StockJournal();
        $this->itemLinkGuards = $points->get(ItemLinkGuards::class);
        $this->itemDiscardGuards = $points->get(ItemDiscardGuards::class);
        $this->numberResolvers = $points->get(NumberResolvers::class);
        $this->areas = new Areas(access: $this->access);
        $this->locations = new StorageLocations(access: $this->access);
        $this->items = new Items(access: $this->access, locations: $this->locations, numbers: $this->numbers, linkGuards: $this->itemLinkGuards, discardGuards: $this->itemDiscardGuards, clock: $clock);
        $this->stocks = new Stocks(access: $this->access, locations: $this->locations, journal: $this->journal, clock: $clock);
        $this->lookup = new NumberLookup($this->numberResolvers);
        // --- Stufe 2 (Ticket #87)
        $this->withdrawals = new Withdrawals(access: $this->access, journal: $this->journal, stocks: $this->stocks, clock: $clock);
        $this->damageJournal = new DamageJournal();
        $this->damages = new Damages(access: $this->access, journal: $this->damageJournal, clock: $clock);
        // --- Stufe 4 (Ticket #89)
        $this->loanAccess = new LoanAccess(access: $this->access, clock: $clock);
    }
}
