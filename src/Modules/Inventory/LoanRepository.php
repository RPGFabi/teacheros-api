<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_loans`. Regeln und Sichtbarkeit liegen nicht hier. */
final class LoanRepository
{
    private const COLUMNS = 'l.`id`, l.`item_id`, l.`student_id`, l.`area_id`, l.`issued_on`, l.`issued_by`, l.`ended_on`, l.`end_kind`, l.`ended_by`';

    public function find(string $id, LockMode $lock = LockMode::None): ?Loan
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::loan($row);
    }

    /** Die offene Ausleihe des Exemplars (hoechstens eine). */
    public function findOpenOfItem(string $itemId, LockMode $lock = LockMode::None): ?Loan
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`item_id` = :item AND l.`ended_on` IS NULL' . $lock->sql());
        $stmt->execute(['item' => $itemId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::loan($row);
    }

    public function insert(string $id, string $itemId, string $studentId, string $areaId, string $day, string $accountId): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_loans` (`id`, `item_id`, `student_id`, `area_id`, `issued_on`, `issued_by`) VALUES (:id, :item, :student, :area, :day, :account)')
            ->execute(['id' => $id, 'item' => $itemId, 'student' => $studentId, 'area' => $areaId, 'day' => $day, 'account' => $accountId]);
    }

    public function end(string $id, string $kind, string $day, string $accountId): void
    {
        DB::getInstance()
            ->prepare('UPDATE `inventory_loans` SET `ended_on` = :day, `end_kind` = :kind, `ended_by` = :account WHERE `id` = :id')
            ->execute(['id' => $id, 'day' => $day, 'kind' => $kind, 'account' => $accountId]);
    }

    /** Sperrt die Schuelerschaft gemeinsam (gegen gleichzeitiges Loeschen); false, wenn es die Schueler/in nicht gibt. */
    public function lockStudent(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `students` WHERE `person_id` = :id LOCK IN SHARE MODE');
        $stmt->execute(['id' => $studentId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Gab es je eine Ausleihe dieses Exemplars (auch eine beendete)? */
    public function existsForItem(string $itemId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_loans` WHERE `item_id` = :id)');
        $stmt->execute(['id' => $itemId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Gab es je eine Ausleihe dieser Schueler/in (auch eine beendete)? */
    public function existsForStudent(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_loans` WHERE `student_id` = :id)');
        $stmt->execute(['id' => $studentId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Die Zahl der offenen Ausleihen der Schueler/in. */
    public function openCountOfStudent(string $studentId): int
    {
        $stmt = DB::getInstance()->prepare('SELECT COUNT(*) FROM `inventory_loans` WHERE `student_id` = :id AND `ended_on` IS NULL');
        $stmt->execute(['id' => $studentId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Die Ausleihen eines Exemplars, die juengste zuerst.
     *
     * @return list<Loan>
     */
    public function ofItem(string $itemId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`item_id` = :id ORDER BY l.`issued_on` DESC, l.`created_at` DESC, l.`id` DESC');
        $stmt->execute(['id' => $itemId]);
        return array_map(self::loan(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die Ausleihen einer Schueler/in, die juengste zuerst.
     *
     * @return list<Loan>
     */
    public function ofStudent(string $studentId, bool $openOnly): array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`student_id` = :id' . ($openOnly ? ' AND l.`ended_on` IS NULL' : '') . ' ORDER BY l.`issued_on` DESC, l.`created_at` DESC, l.`id` DESC');
        $stmt->execute(['id' => $studentId]);
        return array_map(self::loan(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die offenen Ausleihen mehrerer Schueler/innen, je Schueler/in nach Ausleihtag.
     *
     * @param list<string> $studentIds
     * @return list<Loan>
     */
    public function openOfStudents(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`ended_on` IS NULL AND l.`student_id` IN (' . implode(',', array_fill(0, count($studentIds), '?')) . ') ORDER BY l.`issued_on`, l.`created_at`, l.`id`');
        $stmt->execute($studentIds);
        return array_map(self::loan(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die offenen Ausleihen der Exemplare.
     *
     * @param list<string> $itemIds
     * @return array<string,Loan> nach Exemplar
     */
    public function openOfItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `inventory_loans` l WHERE l.`ended_on` IS NULL AND l.`item_id` IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')');
        $stmt->execute($itemIds);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[$row['item_id']] = self::loan($row);
        }
        return $out;
    }

    /**
     * Eine Seite der Ausleihen der Buecherverwaltung (nur fuer die Verantwortlichen), die juengste zuerst.
     *
     * @param string|null $status `open`, `returned`, `lost` oder null fuer alle
     * @param string|null $classId nur Schueler/innen, die am Tag in dieser Klasse sind
     * @param bool $withoutClass nur Schueler/innen, die am Tag in keiner Klasse sind
     * @return list<Loan>
     */
    public function page(?string $status, ?string $classId, bool $withoutClass, string $day, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($status, $classId, $withoutClass, $day);
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . " FROM `inventory_loans` l WHERE {$where} ORDER BY l.`issued_on` DESC, l.`created_at` DESC, l.`id` DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(self::loan(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function count(?string $status, ?string $classId, bool $withoutClass, string $day): int
    {
        [$where, $params] = self::filter($status, $classId, $withoutClass, $day);
        $stmt = DB::getInstance()->prepare("SELECT COUNT(*) FROM `inventory_loans` l WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Die Zahl der offenen Ausleihen je Klasse am Tag (die Klasse der Schueler/in am Tag), und die Zahl ohne Klasse.
     *
     * @return array{by_class:array<string,int>,without_class:int}
     */
    public function openCountsByClass(string $day): array
    {
        $byClass = [];
        $stmt = DB::getInstance()->prepare(
            'SELECT m.`class_id`, COUNT(DISTINCT l.`id`) FROM `inventory_loans` l JOIN `class_memberships` m ON m.`student_id` = l.`student_id`'
            . ' JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`'
            . ' WHERE l.`ended_on` IS NULL AND ' . self::membershipValidOn() . ' GROUP BY m.`class_id`'
        );
        $stmt->execute([$day, $day, $day, $day]);
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$classId, $count]) {
            $byClass[(string) $classId] = (int) $count;
        }
        $without = DB::getInstance()->prepare('SELECT COUNT(*) FROM `inventory_loans` l WHERE l.`ended_on` IS NULL AND NOT ' . self::inAnyClass());
        $without->execute([$day, $day, $day, $day]);
        return ['by_class' => $byClass, 'without_class' => (int) $without->fetchColumn()];
    }

    /**
     * Die Namen der Schueler/innen.
     *
     * @param list<string> $studentIds
     * @return array<string,array{id:string,first_name:string,last_name:string}>
     */
    public function students(array $studentIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($studentIds)), 500) as $chunk) {
            $stmt = DB::getInstance()->prepare('SELECT `id`, `first_name`, `last_name` FROM `persons` WHERE `id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[$row['id']] = ['id' => $row['id'], 'first_name' => $row['first_name'], 'last_name' => $row['last_name']];
            }
        }
        return $out;
    }

    /**
     * Nummer, Name und Buchtitel der Exemplare.
     *
     * @param list<string> $itemIds
     * @return array<string,array{id:string,number:string,title_id:?string,title:string}>
     */
    public function copies(array $itemIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($itemIds)), 500) as $chunk) {
            $stmt = DB::getInstance()->prepare(
                'SELECT i.`id`, i.`number`, i.`name`, t.`id` AS title_id, t.`title` FROM `inventory_items` i'
                . ' LEFT JOIN `inventory_copies` c ON c.`item_id` = i.`id` LEFT JOIN `inventory_book_titles` t ON t.`id` = c.`title_id`'
                . ' WHERE i.`id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[$row['id']] = ['id' => $row['id'], 'number' => $row['number'], 'title_id' => $row['title_id'], 'title' => $row['title'] ?? $row['name']];
            }
        }
        return $out;
    }

    /**
     * Die Klassen, die am Tag gelten (ihr Schuljahr umfasst den Tag), nach Stufe und Name.
     *
     * @return list<array{id:string,name:string}>
     */
    public function classesOn(string $day): array
    {
        $stmt = DB::getInstance()->prepare('SELECT c.`id`, c.`name` FROM `classes` c JOIN `school_years` y ON y.`id` = c.`school_year_id` WHERE y.`starts_on` <= ? AND y.`ends_on` >= ? ORDER BY c.`grade_level`, c.`name`, c.`id`');
        $stmt->execute([$day, $day]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Bedingung "Mitgliedschaft `m` gilt am Tag" (vier Parameter: der Tag). */
    private static function membershipValidOn(): string
    {
        return 'm.`valid_from` <= ? AND (m.`valid_until` > ? OR (m.`valid_until` IS NULL AND y.`ends_on` >= ? AND y.`starts_on` <= ?))';
    }

    /** Bedingung "die Schueler/in der Ausleihe `l` ist am Tag in irgendeiner Klasse" (vier Parameter: der Tag). */
    private static function inAnyClass(): string
    {
        return 'EXISTS (SELECT 1 FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id` WHERE m.`student_id` = l.`student_id` AND ' . self::membershipValidOn() . ')';
    }

    /** @return array{0:string,1:list<mixed>} */
    private static function filter(?string $status, ?string $classId, bool $withoutClass, string $day): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status === 'open') {
            $where[] = 'l.`ended_on` IS NULL';
        } elseif ($status !== null) {
            $where[] = 'l.`end_kind` = ?';
            $params[] = $status;
        }
        if ($classId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id` WHERE m.`student_id` = l.`student_id` AND m.`class_id` = ? AND ' . self::membershipValidOn() . ')';
            array_push($params, $classId, $day, $day, $day, $day);
        }
        if ($withoutClass) {
            $where[] = 'NOT ' . self::inAnyClass();
            array_push($params, $day, $day, $day, $day);
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $r */
    private static function loan(array $r): Loan
    {
        return new Loan($r['id'], $r['item_id'], $r['student_id'], $r['area_id'], $r['issued_on'], $r['issued_by'], $r['ended_on'], $r['end_kind'], $r['ended_by']);
    }
}
