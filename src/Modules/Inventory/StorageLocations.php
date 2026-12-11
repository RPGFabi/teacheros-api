<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Uuid;

/**
 * Lagerorte (Ticket #86, GLOSSARY.md: Lagerort): eine Liste je Inventarbereich ("Schrank 1" in Chemie ist nicht der in Physik),
 * von den Verantwortlichen des Bereichs gepflegt, von allen gelesen, die den Bereich sehen. Der Name ist im Bereich ohne
 * Gross-/Kleinschreibung eindeutig. Geloescht wird nur ein Lagerort, an dem nichts liegt. Wer den Bereich nicht sehen darf,
 * bekommt 404, auch zu einem Lagerort darin.
 */
final class StorageLocations
{
    public const MAX_NAME_LENGTH = 60;

    public function __construct(
        private readonly StorageLocationRepository $repository = new StorageLocationRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /**
     * Die Lagerorte eines Bereichs, natuerlich nach Name sortiert.
     *
     * @return list<StorageLocation>
     * @throws CodedException `area_not_found` (404), auch ohne Sicht auf den Bereich
     */
    public function list(string $accountId, string $areaId): array
    {
        $this->access->authorize($accountId, InventoryAccessPolicy::VIEW, $areaId, self::areaNotFound());
        $locations = $this->repository->ofArea($areaId);
        usort($locations, static fn (StorageLocation $a, StorageLocation $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $locations;
    }

    /**
     * @throws CodedException `area_not_found` (404), `forbidden` (403, nicht verantwortlich), `invalid_request` (400), `storage_location_name_taken` (409)
     */
    public function create(string $accountId, mixed $areaId, mixed $name): StorageLocation
    {
        $areaId = is_string($areaId) ? $areaId : '';
        $name = InventoryText::required($name, self::MAX_NAME_LENGTH, 'einen Namen');
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $areaId, self::areaNotFound());
        $id = Uuid::v4();
        try {
            Transactions::run(function () use ($accountId, $areaId, $id, $name): void {
                $this->areas->find($areaId, LockMode::Share) ?? throw self::areaNotFound();
                $this->repository->insert($id, $areaId, $name);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_LOCATION_CREATED, 'inventory_location', $id, ['area_id' => $areaId, 'name' => $name]);
            });
        } catch (\PDOException $e) {
            throw self::taken($e);
        }
        return new StorageLocation($id, $areaId, $name);
    }

    /** @throws CodedException `storage_location_not_found` (404), `forbidden` (403), `invalid_request` (400), `storage_location_name_taken` (409) */
    public function rename(string $accountId, string $id, mixed $name): StorageLocation
    {
        $location = $this->authorized($accountId, $id);
        $name = InventoryText::required($name, self::MAX_NAME_LENGTH, 'einen Namen');
        try {
            Transactions::run(function () use ($accountId, $id, $name, $location): void {
                $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
                $this->repository->rename($id, $name);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_LOCATION_UPDATED, 'inventory_location', $id, ['area_id' => $location->areaId, 'old_name' => $location->name, 'name' => $name]);
            });
        } catch (\PDOException $e) {
            throw self::taken($e);
        }
        return new StorageLocation($id, $location->areaId, $name);
    }

    /** @throws CodedException `storage_location_not_found` (404), `forbidden` (403), `storage_location_linked` (409) */
    public function delete(string $accountId, string $id): void
    {
        $this->authorized($accountId, $id);
        Transactions::run(function () use ($accountId, $id): void {
            $location = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($this->repository->inUse($id)) {
                throw new CodedException('storage_location_linked', 409, 'Am Lagerort liegen Einzelstücke oder Bestände und er kann nicht gelöscht werden.');
            }
            $this->repository->delete($id);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_LOCATION_DELETED, 'inventory_location', $id, ['area_id' => $location->areaId, 'name' => $location->name]);
        });
    }

    /**
     * Der Lagerort fuer ein Einzelstueck oder einen Bestand desselben Bereichs, fuer die laufende Transaktion gesperrt (gemeinsam).
     * Ein Lagerort eines anderen Bereichs gilt als unbekannt.
     *
     * @throws CodedException `storage_location_not_found` (404)
     */
    public function lockForArea(string $id, string $areaId): StorageLocation
    {
        $location = $this->repository->find($id, LockMode::Share);
        if ($location === null || $location->areaId !== $areaId) {
            throw self::notFound();
        }
        return $location;
    }

    /** Der Lagerort, wenn das Konto seinen Bereich pflegt (404 ohne Sicht, 403 ohne Verantwortung). */
    private function authorized(string $accountId, string $id): StorageLocation
    {
        $location = $this->repository->find($id) ?? throw self::notFound();
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $location->areaId, self::notFound());
        return $location;
    }

    private static function taken(\PDOException $e): \Throwable
    {
        return MysqlError::of($e) === MysqlError::DUPLICATE_ENTRY
            ? new CodedException('storage_location_name_taken', 409, 'Es gibt in diesem Bereich bereits einen Lagerort mit diesem Namen.')
            : $e;
    }

    private static function notFound(): CodedException
    {
        return new CodedException('storage_location_not_found', 404, 'Den Lagerort gibt es nicht.');
    }

    private static function areaNotFound(): CodedException
    {
        return new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
    }
}
