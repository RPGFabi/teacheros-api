<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Das Buchungsjournal der Bestaende (Ticket #86, Source of Truth 17.17 Nr. 5): die einzige Stelle, die die Menge eines Bestands aendert.
 * Jede Aenderung ist eine Buchung mit Art, Menge, Tag, Konto und Zeitpunkt; Buchungen werden nie geaendert oder geloescht. Die
 * Menge wird nie negativ: eine zu grosse Abbuchung ist ein Konflikt, dessen Antwort die aktuelle Menge nennt.
 *
 * Stufe 2 (Entnahme, Ticket #87) bucht ueber {@see self::post()} mit {@see self::WITHDRAWAL}; die Pruefung "darf entnehmen" liegt dort
 * bei {@see InventoryAccessPolicy::WITHDRAW}. Aufrufer rufen {@see self::post()} innerhalb ihrer Transaktion auf, mit dem Bestand,
 * den sie zuvor gesperrt gelesen haben (`FOR UPDATE`): das Journal liest die Menge nicht erneut.
 */
final class StockJournal
{
    public const RECEIPT = 'receipt';
    public const WITHDRAWAL = 'withdrawal';
    public const CORRECTION = 'correction';
    public const DISCARD = 'discard';

    public function __construct(private readonly StockRepository $repository = new StockRepository())
    {
    }

    /**
     * Bucht eine Aenderung der Menge und gibt die neue Menge zurueck.
     *
     * @param Stock $locked der gesperrt gelesene Bestand (Menge ist der Stand vor der Buchung)
     * @param Quantity $change Aenderung mit Vorzeichen: Zugang positiv, Entnahme und Austragen negativ, Korrektur beides
     * @throws CodedException `stock_insufficient` (409, mit `current_quantity`, `requested_quantity` und `unit`), `invalid_request` (400, zu gross)
     */
    public function post(Stock $locked, string $kind, Quantity $change, string $accountId, string $day, ?string $reason): Quantity
    {
        $resulting = $locked->quantity->plus($change);
        if ($resulting->isNegative()) {
            throw new CodedException('stock_insufficient', 409, 'Vom Bestand ist nicht so viel vorhanden.', [
                'current_quantity' => $locked->quantity->toString(),
                'requested_quantity' => $change->isNegative() ? Quantity::zero()->minus($change)->toString() : $change->toString(),
                'unit' => $locked->unit,
            ]);
        }
        if ($resulting->exceedsMaximum()) {
            throw new CodedException('invalid_request', 400, 'Die Menge wäre größer als 99999999999.999.');
        }
        $this->repository->setQuantity($locked->id, $resulting);
        $this->repository->insertEntry($locked->id, $kind, $change, $resulting, $day, $reason, $accountId);
        return $resulting;
    }
}
