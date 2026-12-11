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
use TeacherOS\Shared\Uuid;

/**
 * Bestaende (Ticket #86, GLOSSARY.md: Bestand; Source of Truth 17.17 Nr. 4, 5, 7): anlegen, bearbeiten, Zugang buchen, nach dem
 * Zaehlen korrigieren, eine Menge austragen und, solange nie bebucht, endgueltig loeschen. Die Menge aendert nur das
 * Buchungsjournal ({@see StockJournal}). Lesen darf, wer den Bereich sieht; pflegen und buchen, wer ihn verantwortet. Wer den Bereich
 * nicht sehen darf, bekommt 404, auch in der Suche und bei der Anzahl.
 *
 * Sperren wie bei {@see Items}: der Bestand wird zuerst `FOR UPDATE` gelesen, dann der Lagerort, dann ungesperrt weitergelesen.
 * Bestaende wechseln den Bereich nie, die Rechtepruefung vor der Transaktion bleibt deshalb gueltig.
 */
final class Stocks
{
    public function __construct(
        private readonly StockRepository $repository = new StockRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly StorageLocations $locations = new StorageLocations(),
        private readonly StorageLocationRepository $locationRepository = new StorageLocationRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly StockJournal $journal = new StockJournal(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Eine Seite der Bestaende aus den Bereichen, die das Konto sieht (oder aus einem davon), nach Name.
     *
     * @return array{stocks:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `area_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function list(string $accountId, Page $page, ?string $areaId, bool $belowMinimumOnly = false): array
    {
        $allowed = $this->access->allowedAreaIds($accountId);
        if ($areaId !== null) {
            if (!in_array($areaId, $allowed, true)) {
                throw new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
            }
            $allowed = [$areaId];
        }
        return [
            'stocks' => $this->present($this->repository->page($allowed, $page->terms, $belowMinimumOnly, $page->perPage, $page->offset())),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $this->repository->count($allowed, $page->terms, $belowMinimumOnly),
        ];
    }

    /**
     * @return array<string,mixed>
     * @throws CodedException `stock_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function get(string $accountId, string $id): array
    {
        return $this->present([$this->visible($accountId, $id)])[0];
    }

    /**
     * Das Buchungsjournal eines Bestands, die neueste Buchung zuerst. Das buchende Konto (`account`) nennen nur die Verantwortlichen des
     * Bereichs und Konten mit `inventory.manage` ({@see InventoryAccessPolicy::BOOKERS}); fuer alle anderen ist es `null`.
     *
     * @return array{entries:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `stock_not_found` (404)
     */
    public function entries(string $accountId, string $id, Page $page): array
    {
        $stock = $this->visible($accountId, $id);
        $entries = $this->repository->entries($id, $page->perPage, $page->offset());
        // Wer gebucht hat, steht nur fuer die Verantwortlichen und die Verwaltung im Journal; alle anderen sehen die Buchungen ohne Konto.
        $names = $this->access->can($accountId, InventoryAccessPolicy::BOOKERS, $stock->areaId)
            ? $this->accounts->loginNames(array_values(array_unique(array_map(static fn (StockEntry $e): string => $e->accountId, $entries))))
            : null;
        return [
            'entries' => array_map(static fn (StockEntry $e): array => $e->toArray($names), $entries),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $this->repository->countEntries($id),
        ];
    }

    /**
     * Legt einen Bestand mit der Menge 0 an; die erste Menge kommt als Zugang.
     *
     * @return array<string,mixed>
     * @throws CodedException `area_not_found` (404), `forbidden` (403), `invalid_request` (400), `storage_location_not_found` (404)
     */
    public function create(string $accountId, mixed $areaId, StockInput $input): array
    {
        $areaId = is_string($areaId) ? $areaId : throw new CodedException('invalid_request', 400, 'Bitte den Inventarbereich angeben (area_id).');
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $areaId, new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.'));
        $id = Uuid::v4();
        Transactions::run(function () use ($accountId, $areaId, $id, $input): void {
            $this->areas->find($areaId, LockMode::Share) ?? throw new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
            if ($input->locationId !== null) {
                $this->locations->lockForArea($input->locationId, $areaId);
            }
            $this->repository->insert($id, $areaId, $input);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_STOCK_CREATED, 'inventory_stock', $id, ['area_id' => $areaId, 'name' => $input->name, 'unit' => $input->unit]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * Aendert Bezeichnung, Mindestbestand, Beschreibung und Lagerort. Die Einheit laesst sich nur aendern, solange noch nie gebucht
     * wurde: sonst wuerde das Journal eine andere Einheit meinen als die gebuchte.
     *
     * @return array<string,mixed>
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `unit_locked` (409), `storage_location_not_found` (404)
     */
    public function update(string $accountId, string $id, StockInput $input): array
    {
        $this->managed($accountId, $id);
        Transactions::run(function () use ($accountId, $id, $input): void {
            $stock = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($input->locationId !== null) {
                $this->locations->lockForArea($input->locationId, $stock->areaId);
            }
            if ($input->unit !== $stock->unit && $this->repository->hasEntries($id)) {
                throw new CodedException('unit_locked', 409, 'Die Einheit lässt sich nach der ersten Buchung nicht mehr ändern.');
            }
            $this->repository->update($id, $input);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_STOCK_UPDATED, 'inventory_stock', $id, ['area_id' => $stock->areaId, 'name' => $input->name]);
        });
        return $this->get($accountId, $id);
    }

    /**
     * Bucht einen Zugang (Menge groesser als 0).
     *
     * @return array<string,mixed>
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `invalid_request` (400)
     */
    public function receive(string $accountId, string $id, mixed $quantity, mixed $reason): array
    {
        $this->managed($accountId, $id);
        $quantity = Quantity::fromInput($quantity, 'die Menge (quantity)', allowZero: false);
        $reason = InventoryText::optional($reason, ItemInput::MAX_REASON_LENGTH, 'den Grund');
        return $this->book($accountId, $id, static fn (Stock $s): array => [StockJournal::RECEIPT, $quantity, $reason]);
    }

    /**
     * Korrigiert die Menge nach dem Zaehlen auf die gezaehlte Menge; gebucht wird der Unterschied (auch 0, als bestaetigte Zaehlung).
     *
     * @return array<string,mixed>
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `invalid_request` (400)
     */
    public function correct(string $accountId, string $id, mixed $counted, mixed $reason): array
    {
        $this->managed($accountId, $id);
        $counted = Quantity::fromInput($counted, 'die gezählte Menge (quantity)');
        $reason = InventoryText::optional($reason, ItemInput::MAX_REASON_LENGTH, 'den Grund');
        return $this->book($accountId, $id, static fn (Stock $s): array => [StockJournal::CORRECTION, $counted->minus($s->quantity), $reason]);
    }

    /**
     * Traegt eine Menge aus (GLOSSARY.md: Austragen), mit Datum (nicht in der Zukunft, Vorgabe heute) und Grund.
     *
     * @return array<string,mixed>
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `invalid_request` (400), `stock_insufficient` (409, mit der aktuellen Menge)
     */
    public function discard(string $accountId, string $id, mixed $quantity, mixed $day, mixed $reason): array
    {
        $this->managed($accountId, $id);
        $quantity = Quantity::fromInput($quantity, 'die Menge (quantity)', allowZero: false);
        $day = InventoryText::day($day, $this->clock->today());
        $reason = InventoryText::required($reason, ItemInput::MAX_REASON_LENGTH, 'einen Grund');
        return $this->book($accountId, $id, static fn (Stock $s): array => [StockJournal::DISCARD, Quantity::zero()->minus($quantity), $reason], $day);
    }

    /**
     * Loescht einen Bestand endgueltig, solange nie gebucht wurde.
     *
     * @throws CodedException `stock_not_found` (404), `forbidden` (403), `stock_linked` (409)
     */
    public function delete(string $accountId, string $id): void
    {
        $this->managed($accountId, $id);
        Transactions::run(function () use ($accountId, $id): void {
            $stock = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($this->repository->hasEntries($id)) {
                throw new CodedException('stock_linked', 409, 'Der Bestand wurde schon bebucht und kann nicht gelöscht werden. Bitte stattdessen die Menge austragen.');
            }
            $this->repository->delete($id);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_STOCK_DELETED, 'inventory_stock', $id, ['area_id' => $stock->areaId, 'name' => $stock->name]);
        });
    }

    /**
     * Bucht ueber das Journal unter der Sperre des Bestands.
     *
     * @param \Closure(Stock):array{0:string,1:Quantity,2:?string} $entry Art, Aenderung (aus dem gesperrt gelesenen Bestand) und Grund
     * @return array<string,mixed>
     */
    private function book(string $accountId, string $id, \Closure $entry, ?string $day = null): array
    {
        Transactions::run(function () use ($accountId, $id, $entry, $day): void {
            $stock = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            [$kind, $change, $reason] = $entry($stock);
            $this->journal->post($stock, $kind, $change, $accountId, $day ?? $this->clock->today(), $reason);
        });
        return $this->get($accountId, $id);
    }

    private function visible(string $accountId, string $id): Stock
    {
        $stock = $this->repository->find($id);
        if ($stock === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $stock->areaId)) {
            throw self::notFound();
        }
        return $stock;
    }

    private function managed(string $accountId, string $id): Stock
    {
        $stock = $this->repository->find($id) ?? throw self::notFound();
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $stock->areaId, self::notFound());
        return $stock;
    }

    /**
     * @param list<Stock> $stocks
     * @return list<array<string,mixed>>
     */
    private function present(array $stocks): array
    {
        $areas = [];
        foreach ($this->areas->all() as $area) {
            $areas[$area->id] = $area->ref();
        }
        $locations = $this->locationRepository->names(array_values(array_unique(array_filter(array_map(static fn (Stock $s): ?string => $s->locationId, $stocks)))));
        return array_map(static fn (Stock $s): array => [
            'id' => $s->id,
            'name' => $s->name,
            'unit' => $s->unit,
            'quantity' => $s->quantity->toString(),
            'minimum' => $s->minimum?->toString(),
            'below_minimum' => $s->isBelowMinimum(),
            'description' => $s->description,
            'area' => $areas[$s->areaId] ?? null,
            'location' => $s->locationId === null ? null : ['id' => $s->locationId, 'name' => $locations[$s->locationId] ?? ''],
        ], $stocks);
    }

    private static function notFound(): CodedException
    {
        return new CodedException('stock_not_found', 404, 'Den Bestand gibt es nicht.');
    }
}
