<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;

/**
 * Schaeden an Einzelstuecken (Ticket #87, GLOSSARY.md: Maengelmeldung; Source of Truth 17.17 Nr. 5, 7): melden darf, wer den
 * Bereich sieht (auch ueber die Suche oder einen QR-Code), als repariert markieren nur die Verantwortlichen
 * ({@see InventoryAccessPolicy::MANAGE_CONTENT}). Jeder Schaden ist ein eigener Eintrag und bleibt nach der Reparatur
 * dokumentiert. Wer den Bereich nicht sehen darf, bekommt 404 wie bei einer unbekannten Kennung, auch in Liste, Suche und Anzahl.
 *
 * Schaeden, die bei einer Rueckgabe oder von Verantwortlichen an einem ausgeliehenen Exemplar gemeldet wurden und an der Ausleihe haengen (`loan_id`, Ticket #89), nennen in ihrem Text
 * womoeglich die Schueler/in. Sie stehen deshalb nur in den Listen von Konten, die die Ausleihen des Bereichs sehen duerfen
 * ({@see InventoryAccessPolicy::LOANS}, die Verantwortlichen), und nur dort mit `loan_id` und `student`; fuer alle anderen fehlen sie
 * in Liste, Zaehlung und Suche, und ihre Kennung ist unbekannt (404). Die Klassenleitung sieht sie ueber die Ausleihe ({@see Loans}).
 *
 * Entstehen tut der Eintrag in {@see DamageJournal::record()}, das auch die Buchausleihe (Ticket #89) in ihrer eigenen
 * Transaktion aufruft. Melden sperrt das Einzelstueck `FOR UPDATE` vor dem Eintrag (so ueberholen sich Loeschen und Melden nicht),
 * Reparieren den Schaden; die Rechtepruefung liegt davor, denn Einzelstuecke und Schaeden wechseln den Bereich nie.
 */
final class Damages
{
    public function __construct(
        private readonly DamageRepository $repository = new DamageRepository(),
        private readonly ItemRepository $items = new ItemRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly DamageJournal $journal = new DamageJournal(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly LoanRepository $loans = new LoanRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Eine Seite der Schaeden aus den Bereichen, die das Konto sieht (oder aus einem davon oder zu einem Einzelstueck).
     *
     * @param string|null $status `open`, `repaired` oder null fuer alle
     * @return array{damages:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `area_not_found` (404), `item_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function list(string $accountId, Page $page, ?string $areaId, ?string $itemId, ?string $status): array
    {
        $allowed = $this->access->allowedAreaIds($accountId);
        if ($areaId !== null) {
            if (!in_array($areaId, $allowed, true)) {
                throw new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
            }
            $allowed = [$areaId];
        }
        if ($itemId !== null) {
            $item = $this->items->find($itemId);
            if ($item === null || !in_array($item->areaId, $allowed, true)) {
                throw self::itemNotFound();
            }
        }
        $loanAreas = $this->access->allowedAreaIds($accountId, InventoryAccessPolicy::LOANS);
        return [
            'damages' => $this->present($this->repository->page($allowed, $page->terms, $status, $itemId, $page->perPage, $page->offset(), $loanAreas)),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $this->repository->count($allowed, $page->terms, $status, $itemId, $loanAreas),
        ];
    }

    /**
     * Meldet einen Schaden an einem Einzelstueck. Ist das Einzelstueck ein ausgeliehenes Exemplar und darf das Konto die Ausleihen des
     * Bereichs sehen ({@see InventoryAccessPolicy::LOANS}), haengt der Schaden an der offenen Ausleihe (Source of Truth 17.17 Nr. 9);
     * sonst wird er ohne Ausleihe gespeichert und die Antwort verraet nichts von ihr. Gesperrt wird das Einzelstueck, dann die Ausleihe.
     *
     * @return array<string,mixed>
     * @throws CodedException `item_not_found` (404), `invalid_request` (400), `item_discarded` (409)
     */
    public function report(string $accountId, mixed $itemId, mixed $description, mixed $day): array
    {
        $itemId = is_string($itemId) ? $itemId : throw new CodedException('invalid_request', 400, 'Bitte das Einzelstück angeben (item_id).');
        $found = $this->items->find($itemId);
        if ($found === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $found->areaId)) {
            throw self::itemNotFound();
        }
        $input = DamageInput::fromInput($description, $day, $this->clock->today());
        // Der Bereich eines Einzelstuecks aendert sich nie, die Pruefung darf deshalb vor der Transaktion laufen.
        $mayAttach = $this->access->can($accountId, InventoryAccessPolicy::LOANS, $found->areaId);
        $id = Transactions::run(function () use ($accountId, $itemId, $input, $mayAttach): string {
            $item = $this->items->find($itemId, LockMode::Update) ?? throw self::itemNotFound();
            if ($item->isDiscarded()) {
                throw new CodedException('item_discarded', 409, 'Das Einzelstück ist ausgetragen. Schäden lassen sich nur an vorhandenen Einzelstücken melden.');
            }
            $loanId = $mayAttach ? $this->loans->findOpenOfItem($item->id, LockMode::Update)?->id : null;
            return $this->journal->record($accountId, $item->areaId, Damage::SUBJECT_ITEM, $item->id, $input->description, $input->day, $loanId);
        });
        return $this->present([$this->repository->find($id) ?? throw self::notFound()])[0];
    }

    /**
     * Markiert einen Schaden als repariert (Tag nicht vor der Meldung, nicht in der Zukunft, Vorgabe heute). Er bleibt dokumentiert.
     *
     * @return array<string,mixed>
     * @throws CodedException `damage_not_found` (404), `forbidden` (403), `invalid_request` (400), `damage_already_repaired` (409)
     */
    public function repair(string $accountId, string $id, mixed $day): array
    {
        $found = $this->repository->find($id) ?? throw self::notFound();
        if ($found->loanId !== null && !$this->access->can($accountId, InventoryAccessPolicy::LOANS, $found->areaId)) {
            throw self::notFound();
        }
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $found->areaId, self::notFound());
        $day = InventoryText::day($day, $this->clock->today());
        Transactions::run(function () use ($accountId, $id, $day): void {
            $damage = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($damage->isRepaired()) {
                throw new CodedException('damage_already_repaired', 409, 'Der Schaden ist bereits als repariert markiert.');
            }
            if ($day < $damage->reportedOn) {
                throw new CodedException('invalid_request', 400, 'Das Datum darf nicht vor der Meldung des Schadens liegen.');
            }
            $this->repository->markRepaired($id, $day, $accountId);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_DAMAGE_REPAIRED, 'inventory_damage', $id, ['area_id' => $damage->areaId, 'subject_kind' => $damage->subjectKind, 'subject_id' => $damage->subjectId, 'day' => $day]);
        });
        return $this->present([$this->repository->find($id) ?? throw self::notFound()])[0];
    }

    /**
     * Die Antwortform: Status, Konten als Anmeldename, Bereich und Traeger als Verweis.
     *
     * @param list<Damage> $damages
     * @return list<array<string,mixed>>
     */
    private function present(array $damages): array
    {
        $areas = [];
        foreach ($this->areas->all() as $area) {
            $areas[$area->id] = $area->ref();
        }
        $accountIds = [];
        foreach ($damages as $d) {
            $accountIds[] = $d->reportedBy;
            if ($d->repairedBy !== null) {
                $accountIds[] = $d->repairedBy;
            }
        }
        $names = $this->accounts->loginNames(array_values(array_unique($accountIds)));
        $ref = static fn (string $id): array => ['id' => $id, 'login_name' => $names[$id] ?? ''];
        $students = $this->loans->students(array_values(array_unique(array_filter(array_map(static fn (Damage $d): ?string => $d->studentId, $damages)))));
        return array_map(static fn (Damage $d): array => [
            'id' => $d->id,
            'description' => $d->description,
            'status' => $d->isRepaired() ? 'repaired' : 'open',
            'reported_on' => $d->reportedOn,
            'reported_by' => $ref($d->reportedBy),
            'repaired_on' => $d->repairedOn,
            'repaired_by' => $d->repairedBy === null ? null : $ref($d->repairedBy),
            'area' => $areas[$d->areaId] ?? null,
            'subject' => ['id' => $d->subjectId, 'kind' => $d->subjectKind, 'number' => $d->subjectNumber, 'name' => $d->subjectName],
            'loan_id' => $d->loanId,
            'student' => $d->studentId === null ? null : ($students[$d->studentId] ?? null),
        ], $damages);
    }

    private static function notFound(): CodedException
    {
        return new CodedException('damage_not_found', 404, 'Den Schaden gibt es nicht.');
    }

    private static function itemNotFound(): CodedException
    {
        return new CodedException('item_not_found', 404, 'Das Einzelstück gibt es nicht.');
    }
}
