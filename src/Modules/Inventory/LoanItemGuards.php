<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Buchausleihe haelt ihre Exemplare (Ticket #89, Source of Truth 17.17 Nr. 7 und 9): ein Exemplar mit offener Ausleihe wird nicht
 * ausgetragen (zuerst zurueckgeben oder als verloren melden), eines mit Ausleihhistorie nicht endgueltig geloescht (die Historie
 * bleibt, solange das Exemplar besteht). Beide Fehler erreichen nur Konten, die das Exemplar pflegen duerfen, also die
 * Verantwortlichen, die die Ausleihen ohnehin sehen; der Text verraet deshalb nicht mehr, als sie wissen duerfen.
 */
final class LoanItemGuards implements ItemLinkGuard, ItemDiscardGuard
{
    public function __construct(private readonly LoanRepository $loans = new LoanRepository())
    {
    }

    public function label(): string
    {
        return 'Ausleihen';
    }

    public function isLinked(string $itemId): bool
    {
        return $this->loans->existsForItem($itemId);
    }

    public function assertDiscardable(string $itemId): void
    {
        if ($this->loans->findOpenOfItem($itemId) !== null) {
            throw new CodedException('item_on_loan', 409, 'Das Exemplar ist ausgeliehen und kann nicht ausgetragen werden. Bitte zuerst zurücknehmen oder als verloren melden.');
        }
    }
}
