<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt Zeilen in `persons`, der gemeinsamen Tabelle aller Menschen an der Schule (ADR 0008, ADR 0009). */
final class PersonRepository
{
    /** Hoechstens so viele Treffer liefert die Personensuche. */
    public const SEARCH_LIMIT = 20;

    public function insert(string $id, PersonName $name, ?string $birthDate): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `persons` (`id`, `first_name`, `last_name`, `birth_date`, `name_key`) VALUES (:id, :first, :last, :birth, :key)')
            ->execute(['id' => $id, 'first' => $name->firstName, 'last' => $name->lastName, 'birth' => $birthDate, 'key' => $name->key()]);
    }

    /** Gibt es die Person? Innerhalb einer Transaktion bleibt ihre Zeile bis zum Ende gesperrt (`FOR UPDATE`). */
    public function lock(string $id): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT `id` FROM `persons` WHERE `id` = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetchColumn() !== false;
    }

    public function exists(string $id): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `persons` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Die Kennungen der Personen mit diesem Namen (ohne Gross-/Kleinschreibung, jedes Geburtsdatum), nach Anlage: der Dublettenhinweis
     * beim Anlegen einer Person zu einem Konto.
     *
     * @return list<string>
     */
    public function idsWithName(PersonName $name): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `id` FROM `persons` WHERE `name_key` = :key ORDER BY `created_at`, `id`');
        $stmt->execute(['key' => $name->key()]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Personen, deren Vor- oder Nachname jeden Suchbegriff enthaelt (Teilstring, ohne Gross-/Kleinschreibung), nach Nachname, Vorname.
     *
     * @param list<string> $terms
     * @return list<string> ihre Kennungen
     */
    public function search(array $terms, int $limit = self::SEARCH_LIMIT): array
    {
        $conditions = [];
        $params = [];
        foreach ($terms as $term) {
            $conditions[] = '(`first_name` LIKE ? OR `last_name` LIKE ?)';
            $like = '%' . strtr($term, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            array_push($params, $like, $like);
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT `id` FROM `persons`' . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY `last_name`, `first_name`, `id` LIMIT ' . max(1, $limit)
        );
        $stmt->execute($params);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Die Personen zu diesen Kennungen in der Reihenfolge der Kennungen (unbekannte fehlen): Name, Geburtsdatum, ob sie Schueler/in
     * ist, ihre Klasse am Tag $today (die zuletzt begonnene laufende Klassenmitgliedschaft, offen bis zum Ende des Schuljahres der
     * Klasse) und ob sie ein Konto hat. Was davon ein Betrachter sehen darf, entscheidet {@see PersonDirectory}.
     *
     * @param list<string> $ids
     * @return list<array{id:string,first_name:string,last_name:string,birth_date:?string,is_student:bool,class_name:?string,has_account:bool}>
     */
    public function details(array $ids, string $today): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT p.`id`, p.`first_name`, p.`last_name`, p.`birth_date`,
                EXISTS (SELECT 1 FROM `students` s WHERE s.`person_id` = p.`id`) AS is_student,
                EXISTS (SELECT 1 FROM `accounts` a WHERE a.`person_id` = p.`id`) AS has_account,
                (SELECT c.`name` FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`
                  WHERE m.`student_id` = p.`id` AND m.`valid_from` <= ? AND (m.`valid_until` > ? OR (m.`valid_until` IS NULL AND y.`ends_on` >= ?))
                  ORDER BY m.`valid_from` DESC LIMIT 1) AS class_name
             FROM `persons` p WHERE p.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$today, $today, $today, ...array_values($ids)]);
        $byId = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $byId[$r['id']] = [
                'id' => $r['id'],
                'first_name' => $r['first_name'],
                'last_name' => $r['last_name'],
                'birth_date' => $r['birth_date'],
                'is_student' => (bool) $r['is_student'],
                'class_name' => $r['class_name'],
                'has_account' => (bool) $r['has_account'],
            ];
        }
        return array_values(array_filter(array_map(static fn (string $id) => $byId[$id] ?? null, $ids)));
    }

    /**
     * Die Kinder dieser Personen (Ticket #100): alle Schueler/innen, denen eine Person je zugeordnet war, nach Nachname, Vorname.
     *
     * @param list<string> $ids
     * @return array<string,list<array{id:string,first_name:string,last_name:string}>> je Person, Personen ohne Kinder fehlen
     */
    public function childrenOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT DISTINCT g.`guardian_id`, p.`id`, p.`first_name`, p.`last_name` FROM `student_guardians` g JOIN `persons` p ON p.`id` = g.`student_id`
             WHERE g.`guardian_id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY p.`last_name`, p.`first_name`, p.`id`'
        );
        $stmt->execute(array_values($ids));
        $children = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $children[$r['guardian_id']][] = ['id' => $r['id'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name']];
        }
        return $children;
    }
}
