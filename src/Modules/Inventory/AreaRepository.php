<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_areas` und die Konto-Listen der Bereiche. Regeln liegen nicht hier. */
final class AreaRepository
{
    /** @return list<Area> unsortiert */
    public function all(): array
    {
        return array_map(self::area(...), DB::getInstance()->query('SELECT `id`, `name`, `kind`, `visibility`, `withdrawal` FROM `inventory_areas`')->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die Verweise auf alle Bereiche nach Kennung (fuer die Antworten von Einzelstuecken, Bestaenden, Schaeden, Buchtiteln und Exemplaren).
     *
     * @return array<string,array{id:string,name:string,kind:string}>
     */
    public function refs(): array
    {
        $refs = [];
        foreach ($this->all() as $area) {
            $refs[$area->id] = $area->ref();
        }
        return $refs;
    }

    public function find(string $id, LockMode $lock = LockMode::None): ?Area
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `name`, `kind`, `visibility`, `withdrawal` FROM `inventory_areas` WHERE `id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::area($row);
    }

    /** @throws \PDOException bei doppeltem Namen oder zweiter Buecherverwaltung (Fehler 1062) */
    public function insert(string $id, string $name, string $kind, string $visibility, string $withdrawal): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_areas` (`id`, `name`, `name_key`, `kind`, `books_slot`, `visibility`, `withdrawal`) VALUES (:id, :name, :key, :kind, :slot, :visibility, :withdrawal)')
            ->execute(['id' => $id, 'name' => $name, 'key' => InventoryText::key($name), 'kind' => $kind, 'slot' => $kind === Area::KIND_BOOKS ? 1 : null, 'visibility' => $visibility, 'withdrawal' => $withdrawal]);
    }

    /** @throws \PDOException bei doppeltem Namen (Fehler 1062) */
    public function update(string $id, string $name, string $visibility, string $withdrawal): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_areas` SET `name` = :name, `name_key` = :key, `visibility` = :visibility, `withdrawal` = :withdrawal WHERE `id` = :id')
            ->execute(['id' => $id, 'name' => $name, 'key' => InventoryText::key($name), 'visibility' => $visibility, 'withdrawal' => $withdrawal]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `inventory_areas` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /** Haengt am Bereich etwas (Lagerort, Einzelstueck, Bestand, Buchtitel)? Gelesen wird der aktuelle Stand; zuvor den Bereich sperren. */
    public function hasContent(string $id): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT EXISTS(SELECT 1 FROM `inventory_storage_locations` WHERE `area_id` = :a1)
                 OR EXISTS(SELECT 1 FROM `inventory_items` WHERE `area_id` = :a2)
                 OR EXISTS(SELECT 1 FROM `inventory_stocks` WHERE `area_id` = :a3)
                 OR EXISTS(SELECT 1 FROM `inventory_book_titles` WHERE `area_id` = :a4)'
        );
        $stmt->execute(['a1' => $id, 'a2' => $id, 'a3' => $id, 'a4' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Die Konten einer Liste (`managers` oder `selected`), je Bereich nach Kennung sortiert.
     *
     * @param list<string> $areaIds leer = alle Bereiche
     * @return array<string,list<string>> Konto-Kennungen nach Bereich
     */
    public function accountsOf(string $list, array $areaIds = [], LockMode $lock = LockMode::None): array
    {
        $table = self::table($list);
        $sql = "SELECT `area_id`, `account_id` FROM `{$table}`";
        if ($areaIds !== []) {
            $sql .= ' WHERE `area_id` IN (' . implode(',', array_fill(0, count($areaIds), '?')) . ')';
        }
        $stmt = DB::getInstance()->prepare($sql . ' ORDER BY `account_id`' . $lock->sql());
        $stmt->execute($areaIds);
        $accounts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$area, $account]) {
            $accounts[$area][] = $account;
        }
        return $accounts;
    }

    /** Ersetzt die Konten einer Liste durch genau diese. @param list<string> $accountIds */
    public function replaceAccounts(string $list, string $areaId, array $accountIds): void
    {
        $table = self::table($list);
        $pdo = DB::getInstance();
        $pdo->prepare("DELETE FROM `{$table}` WHERE `area_id` = :id")->execute(['id' => $areaId]);
        $insert = $pdo->prepare("INSERT INTO `{$table}` (`area_id`, `account_id`) VALUES (:area, :account)");
        foreach ($accountIds as $accountId) {
            $insert->execute(['area' => $areaId, 'account' => $accountId]);
        }
    }

    /** Die Bereiche, fuer die das Konto in der Liste steht. @return list<string> */
    public function areaIdsOfAccount(string $list, string $accountId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `area_id` FROM `' . self::table($list) . '` WHERE `account_id` = :id');
        $stmt->execute(['id' => $accountId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private static function table(string $list): string
    {
        return match ($list) {
            'managers' => 'inventory_area_managers',
            'selected' => 'inventory_area_selected',
        };
    }

    /** @param array<string,mixed> $r */
    private static function area(array $r): Area
    {
        return new Area($r['id'], $r['name'], $r['kind'], $r['visibility'], $r['withdrawal']);
    }
}
