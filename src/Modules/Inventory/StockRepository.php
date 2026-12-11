<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_stocks` und das Buchungsjournal `inventory_stock_entries`. Regeln liegen nicht hier. */
final class StockRepository
{
    private const COLUMNS = '`id`, `area_id`, `name`, `unit`, `quantity`, `minimum`, `description`, `location_id`';

    public function find(string $id, LockMode $lock = LockMode::None): ?Stock
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_stocks` WHERE `id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::stock($row);
    }

    /**
     * Eine Seite der Bestaende in den erlaubten Bereichen, nach Name. Jeder Suchbegriff muss in Name oder Beschreibung vorkommen.
     *
     * @param list<string> $areaIds nur diese Bereiche (leer: nichts)
     * @param list<string> $terms
     * @return list<Stock>
     */
    public function page(array $areaIds, array $terms, bool $belowMinimumOnly, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($areaIds, $terms, $belowMinimumOnly);
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . " FROM `inventory_stocks` WHERE {$where} ORDER BY `name`, `id` LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(self::stock(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<string> $areaIds @param list<string> $terms */
    public function count(array $areaIds, array $terms, bool $belowMinimumOnly): int
    {
        [$where, $params] = self::filter($areaIds, $terms, $belowMinimumOnly);
        $stmt = DB::getInstance()->prepare("SELECT COUNT(*) FROM `inventory_stocks` WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function insert(string $id, string $areaId, StockInput $input): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_stocks` (`id`, `area_id`, `name`, `unit`, `minimum`, `description`, `location_id`) VALUES (:id, :area, :name, :unit, :minimum, :description, :location)')
            ->execute(['id' => $id, 'area' => $areaId, 'name' => $input->name, 'unit' => $input->unit, 'minimum' => $input->minimum?->toDecimal(), 'description' => $input->description, 'location' => $input->locationId]);
    }

    public function update(string $id, StockInput $input): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_stocks` SET `name` = :name, `unit` = :unit, `minimum` = :minimum, `description` = :description, `location_id` = :location WHERE `id` = :id')
            ->execute(['id' => $id, 'name' => $input->name, 'unit' => $input->unit, 'minimum' => $input->minimum?->toDecimal(), 'description' => $input->description, 'location' => $input->locationId]);
    }

    public function setQuantity(string $id, Quantity $quantity): void
    {
        DB::getInstance()->prepare('UPDATE `inventory_stocks` SET `quantity` = :quantity WHERE `id` = :id')->execute(['id' => $id, 'quantity' => $quantity->toDecimal()]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `inventory_stocks` WHERE `id` = :id')->execute(['id' => $id]);
    }

    public function insertEntry(string $stockId, string $kind, Quantity $change, Quantity $resulting, string $day, ?string $reason, string $accountId): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_stock_entries` (`stock_id`, `kind`, `quantity`, `resulting_quantity`, `day`, `reason`, `account_id`) VALUES (:stock, :kind, :quantity, :resulting, :day, :reason, :account)')
            ->execute(['stock' => $stockId, 'kind' => $kind, 'quantity' => $change->toDecimal(), 'resulting' => $resulting->toDecimal(), 'day' => $day, 'reason' => $reason, 'account' => $accountId]);
    }

    /** Gibt es Buchungen zum Bestand? Gelesen wird der aktuelle Stand; zuvor den Bestand sperren. */
    public function hasEntries(string $stockId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_stock_entries` WHERE `stock_id` = :id)');
        $stmt->execute(['id' => $stockId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Das Buchungsjournal, die neueste Buchung zuerst.
     *
     * @return list<StockEntry>
     */
    public function entries(string $stockId, int $limit, int $offset): array
    {
        $stmt = DB::getInstance()->prepare("SELECT `id`, `kind`, `quantity`, `resulting_quantity`, `day`, `reason`, `account_id`, `created_at` FROM `inventory_stock_entries` WHERE `stock_id` = :id ORDER BY `id` DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute(['id' => $stockId]);
        return array_map(static fn (array $r): StockEntry => new StockEntry(
            (int) $r['id'],
            $r['kind'],
            Quantity::fromDecimal($r['quantity']),
            Quantity::fromDecimal($r['resulting_quantity']),
            $r['day'],
            $r['reason'],
            $r['account_id'],
            $r['created_at'],
        ), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function countEntries(string $stockId): int
    {
        $stmt = DB::getInstance()->prepare('SELECT COUNT(*) FROM `inventory_stock_entries` WHERE `stock_id` = :id');
        $stmt->execute(['id' => $stockId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param list<string> $areaIds
     * @param list<string> $terms
     * @return array{0:string,1:list<mixed>}
     */
    private static function filter(array $areaIds, array $terms, bool $belowMinimumOnly): array
    {
        if ($areaIds === []) {
            return ['0 = 1', []];
        }
        $where = ['`area_id` IN (' . implode(',', array_fill(0, count($areaIds), '?')) . ')'];
        $params = $areaIds;
        if ($belowMinimumOnly) {
            $where[] = '`minimum` IS NOT NULL AND `quantity` < `minimum`';
        }
        foreach ($terms as $term) {
            $where[] = '(`name` LIKE ? OR `description` LIKE ?)';
            array_push($params, Page::like($term), Page::like($term));
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $r */
    private static function stock(array $r): Stock
    {
        return new Stock($r['id'], $r['area_id'], $r['name'], $r['unit'], Quantity::fromDecimal($r['quantity']), $r['minimum'] === null ? null : Quantity::fromDecimal($r['minimum']), $r['description'], $r['location_id']);
    }
}
