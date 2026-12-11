<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_items` und ihre Ereignisse. Regeln liegen nicht hier. */
final class ItemRepository
{
    private const COLUMNS = '`id`, `area_id`, `number`, `name`, `description`, `location_id`, `discarded_on`, `discard_reason`';

    public function find(string $id, LockMode $lock = LockMode::None): ?Item
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_items` WHERE `id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::item($row);
    }

    /**
     * Eine Seite der Einzelstuecke in den erlaubten Bereichen, nach Name, dann Nummer. Jeder Suchbegriff muss in Name, Nummer oder
     * Beschreibung vorkommen. `$status` ist `present`, `discarded` oder null (alle).
     *
     * @param list<string> $areaIds nur diese Bereiche (leer: nichts)
     * @param list<string> $terms
     * @return list<Item>
     */
    public function page(array $areaIds, array $terms, ?string $status, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($areaIds, $terms, $status);
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . " FROM `inventory_items` WHERE {$where} ORDER BY `name`, `number` LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(self::item(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<string> $areaIds @param list<string> $terms */
    public function count(array $areaIds, array $terms, ?string $status): int
    {
        [$where, $params] = self::filter($areaIds, $terms, $status);
        $stmt = DB::getInstance()->prepare("SELECT COUNT(*) FROM `inventory_items` WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function insert(string $id, string $areaId, string $number, ItemInput $input): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_items` (`id`, `area_id`, `number`, `name`, `description`, `location_id`) VALUES (:id, :area, :number, :name, :description, :location)')
            ->execute(['id' => $id, 'area' => $areaId, 'number' => $number, 'name' => $input->name, 'description' => $input->description, 'location' => $input->locationId]);
    }

    public function update(string $id, ItemInput $input): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_items` SET `name` = :name, `description` = :description, `location_id` = :location WHERE `id` = :id')
            ->execute(['id' => $id, 'name' => $input->name, 'description' => $input->description, 'location' => $input->locationId]);
    }

    public function setDiscarded(string $id, ?string $day, ?string $reason): void
    {
        DB::getInstance()->prepare('UPDATE `inventory_items` SET `discarded_on` = :day, `discard_reason` = :reason WHERE `id` = :id')->execute(['id' => $id, 'day' => $day, 'reason' => $reason]);
    }

    public function delete(string $id): void
    {
        $pdo = DB::getInstance();
        $pdo->prepare('DELETE FROM `inventory_item_events` WHERE `item_id` = :id')->execute(['id' => $id]);
        $pdo->prepare('DELETE FROM `inventory_items` WHERE `id` = :id')->execute(['id' => $id]);
    }

    public function addEvent(string $itemId, string $kind, string $day, ?string $reason, string $accountId): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_item_events` (`item_id`, `kind`, `day`, `reason`, `account_id`) VALUES (:item, :kind, :day, :reason, :account)')
            ->execute(['item' => $itemId, 'kind' => $kind, 'day' => $day, 'reason' => $reason, 'account' => $accountId]);
    }

    /** @return list<array{kind:string,day:string,reason:?string,recorded_at:string}> die Historie, die aelteste zuerst; ohne Konten */
    public function events(string $itemId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `kind`, `day`, `reason`, `created_at` AS recorded_at FROM `inventory_item_events` WHERE `item_id` = :id ORDER BY `id`');
        $stmt->execute(['id' => $itemId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string> $areaIds
     * @param list<string> $terms
     * @return array{0:string,1:list<mixed>}
     */
    private static function filter(array $areaIds, array $terms, ?string $status): array
    {
        if ($areaIds === []) {
            return ['0 = 1', []];
        }
        $where = ['`area_id` IN (' . implode(',', array_fill(0, count($areaIds), '?')) . ')'];
        $params = $areaIds;
        if ($status !== null) {
            $where[] = $status === 'discarded' ? '`discarded_on` IS NOT NULL' : '`discarded_on` IS NULL';
        }
        foreach ($terms as $term) {
            $where[] = '(`name` LIKE ? OR `number` LIKE ? OR `description` LIKE ?)';
            array_push($params, Page::like($term), Page::like($term), Page::like($term));
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $r */
    private static function item(array $r): Item
    {
        return new Item($r['id'], $r['area_id'], $r['number'], $r['name'], $r['description'], $r['location_id'], $r['discarded_on'], $r['discard_reason']);
    }
}
