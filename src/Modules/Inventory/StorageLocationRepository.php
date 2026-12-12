<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_storage_locations`. */
final class StorageLocationRepository
{
    /** @return list<StorageLocation> unsortiert */
    public function ofArea(string $areaId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `area_id`, `name` FROM `inventory_storage_locations` WHERE `area_id` = :id');
        $stmt->execute(['id' => $areaId]);
        return array_map(self::location(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die Namen der Lagerorte mit diesen Kennungen.
     *
     * @param list<string> $ids
     * @return array<string,string> Name nach Kennung
     */
    public function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare('SELECT `id`, `name` FROM `inventory_storage_locations` WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute(array_values($ids));
        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function find(string $id, LockMode $lock = LockMode::None): ?StorageLocation
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `area_id`, `name` FROM `inventory_storage_locations` WHERE `id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::location($row);
    }

    /** @throws \PDOException bei doppeltem Namen im Bereich (Fehler 1062) */
    public function insert(string $id, string $areaId, string $name): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_storage_locations` (`id`, `area_id`, `name`, `name_key`) VALUES (:id, :area, :name, :key)')
            ->execute(['id' => $id, 'area' => $areaId, 'name' => $name, 'key' => InventoryText::key($name)]);
    }

    /** @throws \PDOException bei doppeltem Namen im Bereich (Fehler 1062) */
    public function rename(string $id, string $name): void
    {
        DB::getInstance()->prepare('UPDATE `inventory_storage_locations` SET `name` = :name, `name_key` = :key WHERE `id` = :id')->execute(['id' => $id, 'name' => $name, 'key' => InventoryText::key($name)]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `inventory_storage_locations` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /** Liegt am Lagerort ein Einzelstueck oder Bestand? Gelesen wird der aktuelle Stand; zuvor den Lagerort sperren. */
    public function inUse(string $id): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_items` WHERE `location_id` = :a) OR EXISTS(SELECT 1 FROM `inventory_stocks` WHERE `location_id` = :b)');
        $stmt->execute(['a' => $id, 'b' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /** @param array<string,mixed> $r */
    private static function location(array $r): StorageLocation
    {
        return new StorageLocation($r['id'], $r['area_id'], $r['name']);
    }
}
