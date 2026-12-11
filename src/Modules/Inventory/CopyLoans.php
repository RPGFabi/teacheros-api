<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Die Ausleihen eines Exemplars, wie das Exemplar selbst sie zeigt (Detail, Liste, Nummernsuche; Ticket #89): nur fuer Konten mit
 * einer Sicht auf Ausleihen ({@see LoanAccess}), sonst nichts, auch kein Schluessel. Wer eine Sicht hat, sieht nur die Ausleihen, die
 * er sehen darf (Klassenleitung: die Schueler/innen ihrer Klasse heute).
 */
final class CopyLoans
{
    public function __construct(
        private readonly LoanAccess $access = new LoanAccess(),
        private readonly LoanRepository $repository = new LoanRepository(),
        private readonly LoanPresenter $presenter = new LoanPresenter(),
    ) {
    }

    /**
     * Die offene Ausleihe je Exemplar (null: keine, oder nicht fuer dieses Konto sichtbar); null, wenn das Konto gar keine Ausleihen
     * sehen darf.
     *
     * @param list<string> $itemIds
     * @return array<string,?array<string,mixed>>|null
     */
    public function current(string $accountId, array $itemIds): ?array
    {
        $scope = $this->access->scope($accountId);
        if ($scope->isEmpty()) {
            return null;
        }
        $open = $this->repository->openOfItems($itemIds);
        $visible = $this->access->visible($scope, array_values($open));
        $presented = [];
        foreach ($this->presenter->present($visible) as $loan) {
            $presented[$loan['copy']['id']] = $loan;
        }
        return array_replace(array_fill_keys($itemIds, null), $presented);
    }

    /**
     * Die sichtbare Ausleihhistorie eines Exemplars, die juengste zuerst; null, wenn das Konto keine Ausleihen sehen darf.
     *
     * @return list<array<string,mixed>>|null
     */
    public function history(string $accountId, string $itemId): ?array
    {
        $scope = $this->access->scope($accountId);
        if ($scope->isEmpty()) {
            return null;
        }
        return $this->presenter->present($this->access->visible($scope, $this->repository->ofItem($itemId)));
    }
}
