<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_copies` und `inventory_copy_batches` (das Einzelstueck selbst liegt in {@see ItemRepository}). Regeln liegen nicht hier. */
final class CopyRepository
{
    private const SELECT = 'SELECT i.`id`, i.`area_id`, i.`number`, i.`name`, i.`description`, i.`location_id`, i.`discarded_on`, i.`discard_reason`,
            c.`title_id`, c.`origin`, t.`title`, t.`isbn`
        FROM `inventory_copies` c
        JOIN `inventory_items` i ON i.`id` = c.`item_id`
        JOIN `inventory_book_titles` t ON t.`id` = c.`title_id`';

    public function insert(string $itemId, string $titleId, string $origin, ?string $batchId): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_copies` (`item_id`, `title_id`, `origin`, `batch_id`) VALUES (:item, :title, :origin, :batch)')
            ->execute(['item' => $itemId, 'title' => $titleId, 'origin' => $origin, 'batch' => $batchId]);
    }

    /** @return array<string,mixed>|null die Zeile des Exemplars mit Buchtitel (Einzelstueck-Kennung) */
    public function find(string $itemId): ?array
    {
        $stmt = DB::getInstance()->prepare(self::SELECT . ' WHERE i.`id` = :id');
        $stmt->execute(['id' => $itemId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> die Exemplare eines Erzeugens, in der Reihenfolge der Nummern */
    public function byBatch(string $batchId): array
    {
        $stmt = DB::getInstance()->prepare(self::SELECT . ' WHERE c.`batch_id` = :batch ORDER BY i.`number`, i.`id`');
        $stmt->execute(['batch' => $batchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Eine Seite der Exemplare eines Bereichs, nach Titel, dann Nummer.
     *
     * @param list<string> $terms jeder Begriff muss in Titel, Nummer oder Beschreibung vorkommen
     * @param string|null $status `present`, `discarded` oder null fuer alle
     * @return list<array<string,mixed>>
     */
    public function page(string $areaId, ?string $titleId, array $terms, ?string $status, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($areaId, $titleId, $terms, $status);
        $stmt = DB::getInstance()->prepare(self::SELECT . " WHERE {$where} ORDER BY t.`title`, i.`number`, i.`id` LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<string> $terms */
    public function count(string $areaId, ?string $titleId, array $terms, ?string $status): int
    {
        [$where, $params] = self::filter($areaId, $titleId, $terms, $status);
        $stmt = DB::getInstance()->prepare("SELECT COUNT(*) FROM `inventory_copies` c JOIN `inventory_items` i ON i.`id` = c.`item_id` JOIN `inventory_book_titles` t ON t.`id` = c.`title_id` WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Die Nummern aus der Liste, die schon vergeben sind (gleich welcher Traeger).
     *
     * @param list<string> $numbers
     * @return array<string,true>
     */
    public function takenNumbers(array $numbers): array
    {
        $taken = [];
        foreach (array_chunk(array_values(array_unique($numbers)), 500) as $chunk) {
            $stmt = DB::getInstance()->prepare('SELECT `number` FROM `inventory_numbers` WHERE `number` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $number) {
                $taken[(string) $number] = true;
            }
        }
        return $taken;
    }

    /** @return array{kind:string,owner_id:?string}|null die Reservierung der Nummer */
    public function reservation(string $number): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT `kind`, `owner_id` FROM `inventory_numbers` WHERE `number` = :number');
        $stmt->execute(['number' => $number]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array{title_id:string,account_id:string,quantity:int}|null */
    public function findBatch(string $requestId, LockMode $lock = LockMode::None): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT `title_id`, `account_id`, `quantity` FROM `inventory_copy_batches` WHERE `request_id` = :id' . $lock->sql());
        $stmt->execute(['id' => $requestId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['title_id' => $row['title_id'], 'account_id' => $row['account_id'], 'quantity' => (int) $row['quantity']];
    }

    public function insertBatch(string $requestId, string $titleId, string $accountId, int $quantity): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_copy_batches` (`request_id`, `title_id`, `account_id`, `quantity`) VALUES (:id, :title, :account, :quantity)')
            ->execute(['id' => $requestId, 'title' => $titleId, 'account' => $accountId, 'quantity' => $quantity]);
    }

    /**
     * @param list<string> $terms
     * @return array{0:string,1:list<mixed>}
     */
    private static function filter(string $areaId, ?string $titleId, array $terms, ?string $status): array
    {
        $where = ['i.`area_id` = ?'];
        $params = [$areaId];
        if ($titleId !== null) {
            $where[] = 'c.`title_id` = ?';
            $params[] = $titleId;
        }
        if ($status !== null) {
            $where[] = $status === 'discarded' ? 'i.`discarded_on` IS NOT NULL' : 'i.`discarded_on` IS NULL';
        }
        foreach ($terms as $term) {
            $where[] = '(t.`title` LIKE ? OR i.`number` LIKE ? OR i.`description` LIKE ?)';
            array_push($params, Page::like($term), Page::like($term), Page::like($term));
        }
        return [implode(' AND ', $where), $params];
    }
}
