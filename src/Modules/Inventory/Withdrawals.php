<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Entnahme aus einem Bestand (Ticket #87, GLOSSARY.md: Entnahme; Source of Truth 17.17 Nr. 3, 5): wer im Bereich entnehmen darf
 * ({@see InventoryAccessPolicy::WITHDRAW}), bucht Menge, Tag und Konto ueber das Buchungsjournal ({@see StockJournal::post()}).
 * Die Entnahme ist eine Buchung wie jede andere; ein eigener Datensatz ist nicht noetig.
 *
 * Der Bestand wird zuerst `FOR UPDATE` gelesen (Sperrreihenfolge wie bei {@see Stocks}); gleichzeitige Entnahmen kommen so
 * nacheinander dran und jede sieht die Menge der vorigen, die Menge wird nie negativ. Wer den Bereich nicht sehen darf, bekommt
 * 404 wie bei einer unbekannten Kennung, bevor Eingaben geprueft werden. Der Bereich eines Bestands aendert sich nie, die
 * Rechtepruefung vor der Transaktion bleibt deshalb gueltig.
 */
final class Withdrawals
{
    public function __construct(
        private readonly StockRepository $repository = new StockRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly StockJournal $journal = new StockJournal(),
        private readonly Stocks $stocks = new Stocks(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Entnimmt eine Menge. Ohne Tag gilt heute (nach der Uhr der Schule), der Tag liegt nie in der Zukunft.
     *
     * @return array<string,mixed> der Bestand mit der neuen Menge
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `invalid_request` (400), `stock_insufficient` (409, mit der aktuellen Menge)
     */
    public function withdraw(string $accountId, string $stockId, mixed $quantity, mixed $day, mixed $reason): array
    {
        $found = $this->repository->find($stockId) ?? throw self::notFound();
        $this->access->authorize($accountId, InventoryAccessPolicy::WITHDRAW, $found->areaId, self::notFound());
        $quantity = Quantity::fromInput($quantity, 'die Menge (quantity)', allowZero: false);
        $day = InventoryText::day($day, $this->clock->today());
        $reason = InventoryText::optional($reason, ItemInput::MAX_REASON_LENGTH, 'den Grund');
        Transactions::run(function () use ($accountId, $stockId, $quantity, $day, $reason): void {
            $stock = $this->repository->find($stockId, LockMode::Update) ?? throw self::notFound();
            $this->journal->post($stock, StockJournal::WITHDRAWAL, Quantity::zero()->minus($quantity), $accountId, $day, $reason);
        });
        return $this->stocks->get($accountId, $stockId);
    }

    private static function notFound(): CodedException
    {
        return new CodedException('stock_not_found', 404, 'Den Bestand gibt es nicht.');
    }
}
