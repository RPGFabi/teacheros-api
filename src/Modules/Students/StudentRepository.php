<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt die Tabellen `persons` und `students`. Regeln (Eingabe, Dublettenhinweis, Verknuepfungen) liegen nicht hier. */
final class StudentRepository
{
    private const COLUMNS = 'p.`id`, p.`first_name`, p.`last_name`, p.`birth_date`';

    /**
     * Eine Seite der Schueler/innen nach Nachname, dann Vorname; jeder Suchbegriff muss in Vor- oder Nachname vorkommen
     * (Teilstring, ohne Ruecksicht auf Gross-/Kleinschreibung). $status (`active`, `left` oder null fuer alle) gilt am Tag $today.
     *
     * @param list<string> $terms
     * @return list<Student>
     */
    public function page(array $terms, ?string $status, string $today, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($terms, $status, $today);
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . ', ' . StudentLeaveRepository::leftOnSql() . ' AS `left_today` FROM `students` s JOIN `persons` p ON p.`id` = s.`person_id`' . $where
            . ' ORDER BY p.`last_name`, p.`first_name`, p.`id` LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([$today, $today, ...$params]);
        return array_map(self::row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<string> $terms */
    public function count(array $terms, ?string $status, string $today): int
    {
        [$where, $params] = self::filter($terms, $status, $today);
        $stmt = DB::getInstance()->prepare('SELECT COUNT(*) FROM `students` s JOIN `persons` p ON p.`id` = s.`person_id`' . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** Die Schueler/in mit ihrem Status am Tag $today. */
    public function find(string $id, string $today): ?Student
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . ', ' . StudentLeaveRepository::leftOnSql() . ' AS `left_today` FROM `students` s JOIN `persons` p ON p.`id` = s.`person_id` WHERE s.`person_id` = ?'
        );
        $stmt->execute([$today, $today, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::row($row);
    }

    /**
     * Wie {@see self::find()}, aber fuer die Dauer der laufenden Transaktion gesperrt: zuerst die Person, dann die Schuelerschaft,
     * beides sperrend gelesen (nicht sperrendes Lesen legt vorher den Snapshot an, siehe `Classes::lockSelectable`). Ohne Status:
     * wer ihn braucht, liest danach die Austritte.
     */
    public function lock(string $id): ?Student
    {
        $pdo = DB::getInstance();
        $person = $pdo->prepare('SELECT `id`, `first_name`, `last_name`, `birth_date` FROM `persons` WHERE `id` = :id FOR UPDATE');
        $person->execute(['id' => $id]);
        $row = $person->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $studentship = $pdo->prepare('SELECT 1 FROM `students` WHERE `person_id` = :id FOR UPDATE');
        $studentship->execute(['id' => $id]);
        return $studentship->fetchColumn() === false ? null : self::row($row);
    }

    /**
     * Die Kennungen anderer Schueler/innen mit demselben Namen (ohne Gross-/Kleinschreibung) und demselben Geburtsdatum, nach Anlage.
     *
     * @return list<string>
     */
    public function duplicatesOf(string $id, StudentName $name, string $birthDate): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT p.`id` FROM `persons` p JOIN `students` s ON s.`person_id` = p.`id`
             WHERE p.`name_key` = :key AND p.`birth_date` = :birth AND p.`id` <> :id ORDER BY p.`created_at`, p.`id`'
        );
        $stmt->execute(['key' => $name->key(), 'birth' => $birthDate, 'id' => $id]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Sperrt alle Schueler/innen mit einem dieser Namen (ohne Gross-/Kleinschreibung, jedes Geburtsdatum) fuer die laufende
     * Transaktion, wie {@see self::lock()} zuerst die Personen, dann die Schuelerschaften. Die Indexluecken sind mit gesperrt: Bis
     * zum Ende der Transaktion kommt auch keine gleichnamige Person hinzu (Schuelerimport, Ticket #21).
     *
     * @param list<StudentName> $names
     * @return list<string> ihre Kennungen
     */
    public function lockByNames(array $names): array
    {
        $keys = array_values(array_unique(array_map(static fn (StudentName $n): string => $n->key(), $names)));
        if ($keys === []) {
            return [];
        }
        $pdo = DB::getInstance();
        $persons = $pdo->prepare('SELECT `id` FROM `persons` WHERE `name_key` IN (' . self::placeholders($keys) . ') ORDER BY `id` FOR UPDATE');
        $persons->execute($keys);
        $ids = $persons->fetchAll(\PDO::FETCH_COLUMN);
        if ($ids === []) {
            return [];
        }
        $students = $pdo->prepare('SELECT `person_id` FROM `students` WHERE `person_id` IN (' . self::placeholders($ids) . ') ORDER BY `person_id` FOR UPDATE');
        $students->execute($ids);
        return array_map('strval', $students->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Die Schueler/innen zu diesen Kennungen mit ihrem Status am Tag $today, nach Anlage.
     *
     * @param list<string> $ids
     * @return list<Student>
     */
    public function findMany(array $ids, string $today): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . ', ' . StudentLeaveRepository::leftOnSql() . ' AS `left_today` FROM `students` s JOIN `persons` p ON p.`id` = s.`person_id`
             WHERE s.`person_id` IN (' . self::placeholders($ids) . ') ORDER BY p.`created_at`, p.`id`'
        );
        $stmt->execute([$today, $today, ...$ids]);
        return array_map(self::row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Legt Person und Schuelerschaft an; der Aufrufer sorgt fuer die Transaktion. */
    public function insert(string $id, StudentInput $input): void
    {
        $pdo = DB::getInstance();
        $pdo->prepare('INSERT INTO `persons` (`id`, `first_name`, `last_name`, `birth_date`, `name_key`) VALUES (:id, :first, :last, :birth, :key)')
            ->execute(['id' => $id, 'first' => $input->name->firstName, 'last' => $input->name->lastName, 'birth' => $input->birthDate, 'key' => $input->name->key()]);
        $pdo->prepare('INSERT INTO `students` (`person_id`) VALUES (:id)')->execute(['id' => $id]);
    }

    public function rename(string $id, StudentName $name): void
    {
        DB::getInstance()
            ->prepare('UPDATE `persons` SET `first_name` = :first, `last_name` = :last, `name_key` = :key WHERE `id` = :id')
            ->execute(['id' => $id, 'first' => $name->firstName, 'last' => $name->lastName, 'key' => $name->key()]);
    }

    public function setBirthDate(string $id, string $birthDate): void
    {
        DB::getInstance()->prepare('UPDATE `persons` SET `birth_date` = :birth WHERE `id` = :id')->execute(['id' => $id, 'birth' => $birthDate]);
    }

    /** Loescht Schuelerschaft und Person; der Aufrufer sorgt fuer die Transaktion. */
    public function delete(string $id): void
    {
        $pdo = DB::getInstance();
        $pdo->prepare('DELETE FROM `students` WHERE `person_id` = :id')->execute(['id' => $id]);
        $pdo->prepare('DELETE FROM `persons` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /**
     * @param list<string> $terms
     * @return array{0:string,1:list<string>} WHERE-Klausel (leer ohne Bedingung) und ihre Parameter (positionell)
     */
    private static function filter(array $terms, ?string $status, string $today): array
    {
        $conditions = [];
        $params = [];
        foreach ($terms as $term) {
            $conditions[] = '(p.`first_name` LIKE ? OR p.`last_name` LIKE ?)';
            $like = '%' . strtr($term, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            array_push($params, $like, $like);
        }
        if ($status !== null) {
            $conditions[] = ($status === StudentLeaveRules::STATUS_LEFT ? '' : 'NOT ') . StudentLeaveRepository::leftOnSql();
            array_push($params, $today, $today);
        }
        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $params];
    }

    /** @param list<string> $values */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /** @param array<string,mixed> $r */
    private static function row(array $r): Student
    {
        $status = (int) ($r['left_today'] ?? 0) === 1 ? StudentLeaveRules::STATUS_LEFT : StudentLeaveRules::STATUS_ACTIVE;
        return new Student($r['id'], $r['first_name'], $r['last_name'], $r['birth_date'], $status);
    }
}
