<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Uuid;

/**
 * Exemplare (Ticket #88, GLOSSARY.md: Exemplar; Source of Truth 17.17 Nr. 6, 8). Ein Exemplar ist ein Einzelstueck der
 * Buecherverwaltung ({@see Items}) mit einer Zeile in `inventory_copies`, die es einem Buchtitel zuordnet: Nummer, Austragen,
 * Zurueckholen, Historie und Loeschen laufen ueber die Einzelstuecke, nichts davon ist hier noch einmal gebaut. Neu kommt
 * hinzu:
 *
 * - viele Exemplare auf einmal ({@see self::create()}): eine Handlung in einer Transaktion mit fortlaufenden Nummern aus der
 *   gemeinsamen Reihe, hoechstens {@see self::MAX_AT_ONCE}; die Kennung der Anfrage macht eine Wiederholung (Doppelklick) zu
 *   einer Antwort mit denselben Exemplaren statt zu neuen,
 * - ein vorhandener Strichcode als Nummer ({@see self::adopt()}), nie eine ISBN ({@see CopyBarcode}),
 * - Listen und Nummernsuche ({@see NumberResolver}, Art `copy`) fuer alle, die die Buecherverwaltung sehen.
 *
 * Sperren: Bereich gemeinsam, dann der Buchtitel `FOR UPDATE` (so laufen Erzeugen, Uebernehmen und Umbenennen eines Titels
 * nacheinander), dann die Anfragekennung, dann die Nummernreihe; ungesperrt gelesen wird erst danach. Die Rechtepruefung liegt vor
 * der Transaktion, weil der Bereich eines Buchtitels fest ist.
 */
final class Copies implements NumberResolver
{
    public const KIND = 'copy';
    public const MAX_AT_ONCE = 200;

    public function __construct(
        private readonly CopyRepository $repository = new CopyRepository(),
        private readonly ItemRepository $items = new ItemRepository(),
        private readonly BookTitleRepository $titleRepository = new BookTitleRepository(),
        private readonly BookTitles $titles = new BookTitles(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly StorageLocationRepository $locations = new StorageLocationRepository(),
        private readonly BookAreas $bookAreas = new BookAreas(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly NumberAllocator $numbers = new NumberAllocator(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
        private readonly CopyLoans $loans = new CopyLoans(),
    ) {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function resolve(string $accountId, string $ownerId): ?array
    {
        $row = $this->repository->find($ownerId);
        return $row !== null && $this->access->can($accountId, InventoryAccessPolicy::VIEW, $row['area_id']) ? $this->present([$row], true, $accountId)[0] : null;
    }

    /**
     * Eine Seite der Exemplare der Buecherverwaltung nach Titel, dann Nummer; leer, wenn das Konto sie nicht sieht.
     *
     * @param string|null $status `present`, `discarded` oder null fuer alle
     * @return array{copies:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `book_title_not_found` (404), auch ohne Sicht auf die Buecherverwaltung
     */
    public function list(string $accountId, Page $page, ?string $titleId, ?string $status): array
    {
        if ($titleId !== null) {
            $this->titles->visible($accountId, $titleId);
        }
        $areaId = $this->bookAreas->visibleId($accountId);
        return [
            'copies' => $areaId === null ? [] : $this->present($this->repository->page($areaId, $titleId, $page->terms, $status, $page->perPage, $page->offset()), false, $accountId),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $areaId === null ? 0 : $this->repository->count($areaId, $titleId, $page->terms, $status),
        ];
    }

    /**
     * Das Exemplar mit seiner Historie (Anlegen, Austragen, Zurueckholen).
     *
     * @return array<string,mixed>
     * @throws CodedException `copy_not_found` (404), auch ohne Sicht auf die Buecherverwaltung
     */
    public function get(string $accountId, string $itemId): array
    {
        $row = $this->repository->find($itemId);
        if ($row === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $row['area_id'])) {
            throw new CodedException('copy_not_found', 404, 'Das Exemplar gibt es nicht.');
        }
        return $this->present([$row], true, $accountId)[0];
    }

    /**
     * Erzeugt Exemplare auf einmal, mit fortlaufenden Nummern aus der gemeinsamen Reihe (belegte Nummern werden uebersprungen).
     * Wiederholt sich die Anfrage mit derselben Kennung, entsteht nichts Neues: die Antwort nennt dieselben Exemplare mit `replayed`.
     *
     * @return array{copies:list<array<string,mixed>>,replayed:bool}
     * @throws CodedException `book_title_not_found` (404), `forbidden` (403), `invalid_request` (400), `request_id_reused` (409), `number_series_exhausted` (409)
     */
    public function create(string $accountId, string $titleId, mixed $quantity, mixed $requestId): array
    {
        $title = $this->titles->managed($accountId, $titleId);
        if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_AT_ONCE) {
            throw new CodedException('invalid_request', 400, 'Bitte die Anzahl als ganze Zahl von 1 bis ' . self::MAX_AT_ONCE . ' angeben (quantity).');
        }
        if (!is_string($requestId) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $requestId) !== 1) {
            throw new CodedException('invalid_request', 400, 'Bitte eine Kennung der Anfrage angeben (request_id).');
        }
        $requestId = strtolower($requestId);
        $replayed = false;
        Transactions::run(function () use ($accountId, $title, $quantity, $requestId, &$replayed): void {
            $replayed = false;
            $this->areas->find($title->areaId, LockMode::Share) ?? throw BookAreas::notFound();
            $locked = $this->titleRepository->find($title->id, LockMode::Update) ?? throw BookTitles::notFound();
            $earlier = $this->repository->findBatch($requestId, LockMode::Update);
            if ($earlier !== null) {
                if ($earlier['title_id'] !== $title->id || $earlier['account_id'] !== $accountId) {
                    throw new CodedException('request_id_reused', 409, 'Diese Anfrage gehörte zu einem anderen Vorgang. Bitte das Formular neu öffnen.');
                }
                $replayed = true;
                return;
            }
            $ids = array_map(static fn (): string => Uuid::v4(), range(1, $quantity));
            $numbers = $this->numbers->allocate(self::KIND, $ids);
            $input = ItemInput::fromInput($locked->title, null, null);
            $today = $this->clock->today();
            foreach ($ids as $index => $id) {
                $this->items->insert($id, $locked->areaId, $numbers[$index], $input);
                $this->items->addEvent($id, 'created', $today, null, $accountId);
                $this->repository->insert($id, $locked->id, 'generated', $requestId);
            }
            $this->repository->insertBatch($requestId, $locked->id, $accountId, $quantity);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_COPIES_CREATED, 'inventory_book_title', $locked->id, [
                'area_id' => $locked->areaId,
                'quantity' => $quantity,
                'first_number' => $numbers[0],
                'last_number' => $numbers[$quantity - 1],
                'request_id' => $requestId,
            ]);
        });
        return ['copies' => $this->present($this->repository->byBatch($requestId)), 'replayed' => $replayed];
    }

    /**
     * Uebernimmt ein vorhandenes Buch mit dem Strichcode, der schon darauf klebt, als Exemplar des Buchtitels. Derselbe Strichcode
     * noch einmal fuer denselben Buchtitel (doppelter Scan) ist kein Fehler: es kommt das vorhandene Exemplar mit `already_adopted`.
     *
     * @return array{copy:array<string,mixed>,already_adopted:bool}
     * @throws CodedException `book_title_not_found` (404), `forbidden` (403), `invalid_request` (400), `isbn_not_copy_number` (400), `number_taken` (409)
     */
    public function adopt(string $accountId, string $titleId, mixed $barcode): array
    {
        $title = $this->titles->managed($accountId, $titleId);
        $barcode = CopyBarcode::clean($barcode);
        $itemId = Uuid::v4();
        $already = false;
        $existing = null;
        Transactions::run(function () use ($accountId, $title, $barcode, $itemId, &$already, &$existing): void {
            $already = false;
            $this->areas->find($title->areaId, LockMode::Share) ?? throw BookAreas::notFound();
            $this->titleRepository->find($title->id, LockMode::Update) ?? throw BookTitles::notFound();
            $reserved = $this->repository->reservation($barcode);
            if ($reserved !== null) {
                $row = $reserved['kind'] === self::KIND && $reserved['owner_id'] !== null ? $this->repository->find($reserved['owner_id']) : null;
                if ($row === null || $row['title_id'] !== $title->id) {
                    throw new NumberTaken();
                }
                $existing = $row['id'];
                $already = true;
                return;
            }
            $number = $this->numbers->reserve($barcode, self::KIND, $itemId);
            $this->items->insert($itemId, $title->areaId, $number, ItemInput::fromInput($title->title, null, null));
            $this->items->addEvent($itemId, 'created', $this->clock->today(), null, $accountId);
            $this->repository->insert($itemId, $title->id, 'scanned', null);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_COPY_ADOPTED, 'inventory_item', $itemId, ['area_id' => $title->areaId, 'title_id' => $title->id, 'number' => $number, 'origin' => 'scanned']);
        });
        $row = $this->repository->find($already ? $existing : $itemId);
        return ['copy' => $this->present([$row], true, $accountId)[0], 'already_adopted' => $already];
    }

    /**
     * Die Antwortform: Einzelstueck-Felder (Kennung, Nummer, Name, Beschreibung, Lagerort, Status, Austragen) plus Buchtitel, Bereich
     * und Herkunft; mit $withHistory auch die Historie. Mit `$accountId` kommt, nur wenn das Konto Ausleihen sehen darf (Ticket #89,
     * {@see CopyLoans}), `loan` (die offene Ausleihe oder null) und mit der Historie `loans` dazu; sonst fehlen beide Schluessel.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function present(array $rows, bool $withHistory = false, ?string $accountId = null): array
    {
        $current = $accountId === null ? null : $this->loans->current($accountId, array_map(static fn (array $r): string => $r['id'], $rows));
        $areas = [];
        foreach ($this->areas->all() as $area) {
            $areas[$area->id] = $area->ref();
        }
        $names = $this->locations->names(array_values(array_unique(array_filter(array_map(static fn (array $r): ?string => $r['location_id'], $rows)))));
        return array_map(fn (array $r): array => [
            'id' => $r['id'],
            'number' => $r['number'],
            'title' => ['id' => $r['title_id'], 'title' => $r['title'], 'isbn' => $r['isbn']],
            'description' => $r['description'],
            'area' => $areas[$r['area_id']] ?? null,
            'location' => $r['location_id'] === null ? null : ['id' => $r['location_id'], 'name' => $names[$r['location_id']] ?? ''],
            'status' => $r['discarded_on'] === null ? 'present' : 'discarded',
            'discarded_on' => $r['discarded_on'],
            'discard_reason' => $r['discard_reason'],
            'origin' => $r['origin'],
            ...($withHistory ? ['history' => $this->items->events($r['id'])] : []),
            ...($current === null ? [] : ['loan' => $current[$r['id']] ?? null]),
            ...($current === null || !$withHistory ? [] : ['loans' => $this->loans->history($accountId, $r['id']) ?? []]),
        ], $rows);
    }
}
