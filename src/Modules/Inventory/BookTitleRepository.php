<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_book_titles`. Regeln liegen nicht hier. */
final class BookTitleRepository
{
    private const COLUMNS = '`id`, `area_id`, `title`, `isbn`';

    public function find(string $id, LockMode $lock = LockMode::None): ?BookTitle
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_book_titles` WHERE `id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::title($row);
    }

    /**
     * Die Buchtitel eines Bereichs nach ihrem Namen (ohne Gross-/Kleinschreibung), mit Sperre.
     *
     * @param list<string> $names Namen wie in der Datei; verglichen wird der Schluessel
     * @return array<string,BookTitle> nach Schluessel des Namens
     */
    public function byNames(string $areaId, array $names, LockMode $lock = LockMode::None): array
    {
        $keys = array_values(array_unique(array_map(InventoryText::key(...), $names)));
        $found = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $stmt = DB::getInstance()->prepare(
                'SELECT ' . self::COLUMNS . ', `title_key` FROM `inventory_book_titles` WHERE `area_id` = ? AND `title_key` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')' . $lock->sql()
            );
            $stmt->execute([$areaId, ...$chunk]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[$row['title_key']] = self::title($row);
            }
        }
        return $found;
    }

    /**
     * Die Buchtitel, deren ISBN in der Liste steht.
     *
     * @param list<string> $isbns
     * @return array<string,BookTitle> nach ISBN
     */
    public function byIsbns(array $isbns): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($isbns)), 500) as $chunk) {
            $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_book_titles` WHERE `isbn` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[$row['isbn']] = self::title($row);
            }
        }
        return $found;
    }

    /**
     * Eine Seite der Buchtitel eines Bereichs nach Name. Jeder Suchbegriff muss in Titel oder ISBN vorkommen.
     *
     * @param list<string> $terms
     * @return list<BookTitle>
     */
    public function page(string $areaId, array $terms, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($areaId, $terms);
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . " FROM `inventory_book_titles` WHERE {$where} ORDER BY `title`, `id` LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(self::title(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<string> $terms */
    public function count(string $areaId, array $terms): int
    {
        [$where, $params] = self::filter($areaId, $terms);
        $stmt = DB::getInstance()->prepare("SELECT COUNT(*) FROM `inventory_book_titles` WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** @throws \PDOException bei doppeltem Titel oder doppelter ISBN (Fehler 1062) */
    public function insert(string $id, string $areaId, string $title, ?string $isbn): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_book_titles` (`id`, `area_id`, `title`, `title_key`, `isbn`) VALUES (:id, :area, :title, :key, :isbn)')
            ->execute(['id' => $id, 'area' => $areaId, 'title' => $title, 'key' => InventoryText::key($title), 'isbn' => $isbn]);
    }

    /** @throws \PDOException bei doppeltem Titel oder doppelter ISBN (Fehler 1062) */
    public function update(string $id, string $title, ?string $isbn): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_book_titles` SET `title` = :title, `title_key` = :key, `isbn` = :isbn WHERE `id` = :id')
            ->execute(['id' => $id, 'title' => $title, 'key' => InventoryText::key($title), 'isbn' => $isbn]);
    }

    /** Setzt den Namen aller Exemplare des Buchtitels (der Name eines Exemplars ist der Titel). */
    public function renameCopies(string $id, string $title): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_items` i JOIN `inventory_copies` c ON c.`item_id` = i.`id` SET i.`name` = :title WHERE c.`title_id` = :id')
            ->execute(['id' => $id, 'title' => $title]);
    }

    public function delete(string $id): void
    {
        $pdo = DB::getInstance();
        $pdo->prepare('DELETE FROM `inventory_copy_batches` WHERE `title_id` = :id')->execute(['id' => $id]);
        $pdo->prepare('DELETE FROM `inventory_book_titles` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /** Haengt ein Exemplar (auch ein ausgetragenes) am Buchtitel? Gelesen wird der aktuelle Stand; zuvor den Buchtitel sperren. */
    public function hasCopies(string $id): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_copies` WHERE `title_id` = :id)');
        $stmt->execute(['id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Die Zahl der Exemplare je Buchtitel: alle, vorhandene und ausgetragene.
     *
     * @param list<string> $titleIds
     * @return array<string,array{total:int,present:int,discarded:int}>
     */
    public function copyCounts(array $titleIds): array
    {
        $counts = array_fill_keys($titleIds, ['total' => 0, 'present' => 0, 'discarded' => 0]);
        if ($titleIds === []) {
            return $counts;
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT c.`title_id`, COUNT(*) AS total, SUM(i.`discarded_on` IS NULL) AS present
               FROM `inventory_copies` c JOIN `inventory_items` i ON i.`id` = c.`item_id`
              WHERE c.`title_id` IN (' . implode(',', array_fill(0, count($titleIds), '?')) . ') GROUP BY c.`title_id`'
        );
        $stmt->execute($titleIds);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[$row['title_id']] = ['total' => (int) $row['total'], 'present' => (int) $row['present'], 'discarded' => (int) $row['total'] - (int) $row['present']];
        }
        return $counts;
    }

    /**
     * @param list<string> $terms
     * @return array{0:string,1:list<mixed>}
     */
    private static function filter(string $areaId, array $terms): array
    {
        $where = ['`area_id` = ?'];
        $params = [$areaId];
        foreach ($terms as $term) {
            $where[] = '(`title` LIKE ? OR `isbn` LIKE ?)';
            array_push($params, Page::like($term), Page::like($term));
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $r */
    private static function title(array $r): BookTitle
    {
        return new BookTitle($r['id'], $r['area_id'], $r['title'], $r['isbn']);
    }
}
