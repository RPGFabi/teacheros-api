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
 * Einzelstuecke (Ticket #86, GLOSSARY.md: Einzelstueck, Austragen; Source of Truth 17.17 Nr. 4, 7): anlegen mit einer Nummer aus der
 * gemeinsamen Reihe ({@see NumberAllocator}), bearbeiten, austragen mit Datum und Grund, zurueckholen und, solange nie benutzt,
 * endgueltig loeschen. Lesen darf, wer den Bereich sieht; pflegen, wer ihn verantwortet ({@see InventoryAccessPolicy}). Ein
 * ausgetragenes Einzelstueck bleibt in Suche und Detail auffindbar, ist aber bis zum Zurueckholen schreibgeschuetzt. Wer den
 * Bereich nicht sehen darf, bekommt 404, auch in der Suche und bei der Anzahl.
 *
 * Sperren (wie bei den Bereichen): schreibende Ablaeufe sperren zuerst gesperrt lesend (Bereich gemeinsam, bzw. das Einzelstueck
 * `FOR UPDATE`, dann Lagerort, dann die Nummernreihe) und lesen erst danach ungesperrt; die Rechtepruefung liegt davor.
 * Einzelstuecke wechseln den Bereich nie, so bleibt die Pruefung vor der Transaktion gueltig.
 */
final class Items implements NumberResolver
{
    public const KIND = 'item';

    public function __construct(
        private readonly ItemRepository $repository = new ItemRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly StorageLocations $locations = new StorageLocations(),
        private readonly StorageLocationRepository $locationRepository = new StorageLocationRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly NumberAllocator $numbers = new NumberAllocator(),
        private readonly ItemLinkGuards $linkGuards = new ItemLinkGuards(),
        private readonly ItemDiscardGuards $discardGuards = new ItemDiscardGuards(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function resolve(string $accountId, string $ownerId): ?array
    {
        $item = $this->repository->find($ownerId);
        return $item !== null && $this->access->can($accountId, InventoryAccessPolicy::VIEW, $item->areaId) ? $this->present([$item], true)[0] : null;
    }

    /**
     * Eine Seite der Einzelstuecke aus den Bereichen, die das Konto sieht (oder aus einem davon), nach Name, dann Nummer.
     *
     * @param string|null $status `present` (Vorgabe), `discarded` oder null fuer alle
     * @return array{items:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `area_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function list(string $accountId, Page $page, ?string $areaId, ?string $status): array
    {
        $allowed = $this->access->allowedAreaIds($accountId);
        if ($areaId !== null) {
            if (!in_array($areaId, $allowed, true)) {
                throw self::areaNotFound();
            }
            $allowed = [$areaId];
        }
        return [
            'items' => $this->present($this->repository->page($allowed, $page->terms, $status, $page->perPage, $page->offset())),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $this->repository->count($allowed, $page->terms, $status),
        ];
    }

    /**
     * Das Einzelstueck mit seiner Historie (Anlegen, Austragen, Zurueckholen).
     *
     * @return array<string,mixed>
     * @throws CodedException `item_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function get(string $accountId, string $id): array
    {
        $item = $this->visible($accountId, $id);
        return $this->present([$item], true)[0];
    }

    /**
     * Legt ein Einzelstueck an und vergibt seine Nummer.
     *
     * @return array<string,mixed>
     * @throws CodedException `area_not_found` (404), `forbidden` (403), `invalid_request` (400), `books_area_items_are_copies` (409), `storage_location_not_found` (404), `number_series_exhausted` (409)
     */
    public function create(string $accountId, mixed $areaId, ItemInput $input): array
    {
        $areaId = is_string($areaId) ? $areaId : throw new CodedException('invalid_request', 400, 'Bitte den Inventarbereich angeben (area_id).');
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $areaId, self::areaNotFound());
        $id = Uuid::v4();
        Transactions::run(function () use ($accountId, $areaId, $id, $input): void {
            $area = $this->areas->find($areaId, LockMode::Share) ?? throw self::areaNotFound();
            if ($area->kind === Area::KIND_BOOKS) {
                throw new CodedException('books_area_items_are_copies', 409, 'In der Bücherverwaltung entstehen Einzelstücke als Exemplare eines Buchtitels. Bitte legen Sie den Buchtitel und seine Exemplare an.');
            }
            if ($input->locationId !== null) {
                $this->locations->lockForArea($input->locationId, $areaId);
            }
            $number = $this->numbers->allocateOne(self::KIND, $id);
            $this->repository->insert($id, $areaId, $number, $input);
            $this->repository->addEvent($id, 'created', $this->clock->today(), null, $accountId);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_CREATED, 'inventory_item', $id, ['area_id' => $areaId, 'number' => $number, 'name' => $input->name]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * @return array<string,mixed>
     * @throws CodedException `item_not_found` (404), `forbidden` (403), `item_discarded` (409), `copy_name_fixed` (409), `storage_location_not_found` (404)
     */
    public function update(string $accountId, string $id, ItemInput $input): array
    {
        $managed = $this->managed($accountId, $id);
        // Die Art des Bereichs aendert sich nie: vor der Transaktion gelesen stoert sie die Sperrreihenfolge nicht.
        $inBooks = $this->areas->find($managed->areaId)?->kind === Area::KIND_BOOKS;
        Transactions::run(function () use ($accountId, $id, $input, $inBooks): void {
            $item = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            self::assertPresent($item);
            // Ein Exemplar heisst wie sein Buchtitel (Ticket #88).
            if ($inBooks && $input->name !== $item->name) {
                throw new CodedException('copy_name_fixed', 409, 'Der Name eines Exemplars ist der Titel des Buchtitels. Bitte ändern Sie ihn dort.');
            }
            if ($input->locationId !== null) {
                $this->locations->lockForArea($input->locationId, $item->areaId);
            }
            $this->repository->update($id, $input);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_UPDATED, 'inventory_item', $id, ['area_id' => $item->areaId, 'number' => $item->number]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * Traegt das Einzelstueck aus (GLOSSARY.md: Austragen), mit Datum (nicht in der Zukunft, Vorgabe heute) und Grund.
     *
     * @return array<string,mixed>
     * @throws CodedException `item_not_found` (404), `forbidden` (403), `invalid_request` (400), `item_already_discarded` (409), `item_on_loan` (409, ein ausgeliehenes Exemplar, Ticket #89)
     */
    public function discard(string $accountId, string $id, mixed $day, mixed $reason): array
    {
        $this->managed($accountId, $id);
        $day = InventoryText::day($day, $this->clock->today());
        $reason = InventoryText::required($reason, ItemInput::MAX_REASON_LENGTH, 'einen Grund');
        Transactions::run(function () use ($accountId, $id, $day, $reason): void {
            $item = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($item->isDiscarded()) {
                throw new CodedException('item_already_discarded', 409, 'Das Einzelstück ist bereits ausgetragen.');
            }
            $this->discardGuards->assertDiscardable($id);
            $this->repository->setDiscarded($id, $day, $reason);
            $this->repository->addEvent($id, 'discarded', $day, $reason, $accountId);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_DISCARDED, 'inventory_item', $id, ['area_id' => $item->areaId, 'number' => $item->number, 'day' => $day, 'reason' => $reason]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * Holt ein ausgetragenes Einzelstueck zurueck (es ist wieder aufgetaucht).
     *
     * @return array<string,mixed>
     * @throws CodedException `item_not_found` (404), `forbidden` (403), `item_not_discarded` (409)
     */
    public function restore(string $accountId, string $id): array
    {
        $this->managed($accountId, $id);
        Transactions::run(function () use ($accountId, $id): void {
            $item = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if (!$item->isDiscarded()) {
                throw new CodedException('item_not_discarded', 409, 'Das Einzelstück ist nicht ausgetragen.');
            }
            $this->repository->setDiscarded($id, null, null);
            $this->repository->addEvent($id, 'restored', $this->clock->today(), null, $accountId);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_RESTORED, 'inventory_item', $id, ['area_id' => $item->areaId, 'number' => $item->number]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * Loescht ein Einzelstueck endgueltig, solange es nie benutzt wurde (nie ausgetragen, nichts daran gemeldet oder ausgeliehen).
     * Seine Nummer bleibt reserviert.
     *
     * @throws CodedException `item_not_found` (404), `forbidden` (403), `item_linked` (409)
     */
    public function delete(string $accountId, string $id): void
    {
        $this->managed($accountId, $id);
        Transactions::run(function () use ($accountId, $id): void {
            $item = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            $this->linkGuards->assertDeletable($id);
            $this->repository->delete($id);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_DELETED, 'inventory_item', $id, ['area_id' => $item->areaId, 'number' => $item->number]);
        });
    }

    /** Das Einzelstueck, wenn das Konto seinen Bereich sieht; sonst 404 wie bei einer unbekannten Kennung. */
    private function visible(string $accountId, string $id): Item
    {
        $item = $this->repository->find($id);
        if ($item === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $item->areaId)) {
            throw self::notFound();
        }
        return $item;
    }

    private function managed(string $accountId, string $id): Item
    {
        $item = $this->repository->find($id) ?? throw self::notFound();
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $item->areaId, self::notFound());
        return $item;
    }

    private static function assertPresent(Item $item): void
    {
        if ($item->isDiscarded()) {
            throw new CodedException('item_discarded', 409, 'Das Einzelstück ist ausgetragen und kann nicht geändert werden. Bitte zuerst zurückholen.');
        }
    }

    /**
     * Die Antwortform: Bereich und Lagerort als Verweis, Status, Austragen; mit $withHistory auch die Historie.
     *
     * @param list<Item> $items
     * @return list<array<string,mixed>>
     */
    private function present(array $items, bool $withHistory = false): array
    {
        $areas = [];
        foreach ($this->areas->all() as $area) {
            $areas[$area->id] = $area->ref();
        }
        $locations = $this->locationRepository->names(array_values(array_unique(array_filter(array_map(static fn (Item $i): ?string => $i->locationId, $items)))));
        return array_map(fn (Item $i): array => [
            'id' => $i->id,
            'number' => $i->number,
            'name' => $i->name,
            'description' => $i->description,
            'area' => $areas[$i->areaId] ?? null,
            'location' => $i->locationId === null ? null : ['id' => $i->locationId, 'name' => $locations[$i->locationId] ?? ''],
            'status' => $i->isDiscarded() ? 'discarded' : 'present',
            'discarded_on' => $i->discardedOn,
            'discard_reason' => $i->discardReason,
            ...($withHistory ? ['history' => $this->repository->events($i->id)] : []),
        ], $items);
    }

    private static function notFound(): CodedException
    {
        return new CodedException('item_not_found', 404, 'Das Einzelstück gibt es nicht.');
    }

    private static function areaNotFound(): CodedException
    {
        return new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
    }
}
