<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use Hoelzle\Core\Database\DB;

/**
 * Liest die Klassenmitgliedschaften so, wie nur die Mitgliedschaft sie braucht: mit Klasse und Schueler/in fuer die Anzeige, je
 * Klasse zu einem Tag, je Schueler/in als Historie und je Schueler/in in einem Schuljahr fuer die Regel "eine Klasse je Tag".
 * Schreiben, Sperren von Klasse und Schuljahr und die Pruefungen fuer Schuljahr und Verknuepfung uebernimmt der gemeinsame
 * Speicher der Zuordnungen (`AssignmentRepository` mit {@see ClassMembershipKind}).
 */
final class ClassMembershipRepository
{
    private const COLUMNS = 'm.`id`, m.`class_id`, m.`student_id`, m.`valid_from`, m.`valid_until`,
        c.`grade_level`, c.`name` AS `class_name`, c.`archived_at`, c.`school_year_id`, p.`first_name`, p.`last_name`';

    private const FROM = ' FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `persons` p ON p.`id` = m.`student_id`';

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`id` = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Die Mitglieder einer Klasse am Tag $day, nach Nachname und Vorname. Ein offenes Ende gilt bis zum Schuljahresende.
     *
     * @return list<array<string,mixed>>
     */
    public function membersOn(string $classId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . self::FROM . ' JOIN `school_years` y ON y.`id` = c.`school_year_id`
             WHERE m.`class_id` = :class AND m.`valid_from` <= :day AND (m.`valid_until` > :day2 OR (m.`valid_until` IS NULL AND y.`ends_on` >= :day3))
             ORDER BY p.`last_name`, p.`first_name`, m.`id`'
        );
        $stmt->execute(['class' => $classId, 'day' => $day, 'day2' => $day, 'day3' => $day]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Die Mitgliedschaften einer Klasse, die erst nach dem Tag $day beginnen, nach Beginn, dann Nachname und Vorname.
     *
     * @return list<array<string,mixed>>
     */
    public function upcomingIn(string $classId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`class_id` = :class AND m.`valid_from` > :day
             ORDER BY m.`valid_from`, p.`last_name`, p.`first_name`, m.`id`'
        );
        $stmt->execute(['class' => $classId, 'day' => $day]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Alle Mitgliedschaften einer Schueler/in, die neueste zuerst.
     *
     * @return list<array<string,mixed>>
     */
    public function ofStudent(string $studentId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`student_id` = :student ORDER BY m.`valid_from` DESC, m.`id`');
        $stmt->execute(['student' => $studentId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Die Mitgliedschaften einer Schueler/in in Klassen eines Schuljahres (Schuljahre ueberschneiden sich nie, andere Schuljahre
     * koennen also keinen gemeinsamen Tag haben). Erst lesen, wenn die Schueler/in gesperrt ist.
     *
     * @return list<array{id:string,member_id:string,valid_from:string,valid_until:?string}>
     */
    public function ofStudentInSchoolYear(string $studentId, string $schoolYearId): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT m.`id`, m.`student_id` AS `member_id`, m.`valid_from`, m.`valid_until` FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id`
             WHERE m.`student_id` = :student AND c.`school_year_id` = :year ORDER BY m.`valid_from`, m.`id`'
        );
        $stmt->execute(['student' => $studentId, 'year' => $schoolYearId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Fuer den Austritt (Ticket #75): alle Mitgliedschaften der Schueler/in (exklusiv), danach das Schuljahresende ihrer Klassen
     * (gemeinsam), beides sperrend gelesen: Ein nicht sperrendes Lesen legte den Snapshot an, bevor die weiteren Austritts-Handler
     * (Fachgruppen) ihre Zeilen sperren. Die Schueler/in ist schon gesperrt.
     *
     * @return list<array{id:string,class_id:string,valid_from:string,valid_until:?string,year_ends_on:string}>
     */
    public function lockOfStudentForLeave(string $studentId): array
    {
        $pdo = DB::getInstance();
        $stmt = $pdo->prepare('SELECT `id`, `class_id`, `valid_from`, `valid_until` FROM `class_memberships` WHERE `student_id` = :student ORDER BY `valid_from`, `id` FOR UPDATE');
        $stmt->execute(['student' => $studentId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $classIds = array_values(array_unique(array_column($rows, 'class_id')));
        $ends = $pdo->prepare(
            'SELECT c.`id`, y.`ends_on` FROM `classes` c JOIN `school_years` y ON y.`id` = c.`school_year_id` WHERE c.`id` IN (' . implode(', ', array_fill(0, count($classIds), '?')) . ') LOCK IN SHARE MODE'
        );
        $ends->execute($classIds);
        $endsOn = $ends->fetchAll(\PDO::FETCH_KEY_PAIR);
        return array_map(static fn (array $row): array => $row + ['year_ends_on' => (string) $endsOn[$row['class_id']]], $rows);
    }

    /** Hatte die Schueler/in je eine Klassenmitgliedschaft (auch eine beendete oder kuenftige)? */
    public function studentHasMemberships(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `class_memberships` WHERE `student_id` = :student LIMIT 1');
        $stmt->execute(['student' => $studentId]);
        return $stmt->fetchColumn() !== false;
    }
}
