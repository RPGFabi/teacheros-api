<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use Hoelzle\Core\Database\DB;

/**
 * Liest die Fachgruppenmitgliedschaften so, wie nur diese Mitgliedschaft sie braucht: mit Fachgruppe (samt Fach) und Schueler/in
 * fuer die Anzeige, je Fachgruppe zu einem Tag, je Schueler/in als Historie, je Schueler/in in einer Fachgruppe fuer die Regel
 * "keine Ueberschneidung", dazu die Klassenmitgliedschaften fuer "am ersten Tag in einer Klasse der Fachgruppe" und die Pruefung
 * gegen das Entfernen einer Klasse. Schreiben und Sperren von Fachgruppe und Schuljahr uebernimmt der gemeinsame Speicher der
 * Zuordnungen (`AssignmentRepository` mit {@see TeachingGroupMembershipKind}).
 */
final class TeachingGroupMembershipRepository
{
    private const COLUMNS = 'm.`id`, m.`teaching_group_id`, m.`student_id`, m.`valid_from`, m.`valid_until`,
        g.`name` AS `group_name`, g.`archived_at`, g.`school_year_id`, s.`id` AS `subject_id`, s.`code` AS `subject_code`, s.`name` AS `subject_name`,
        p.`first_name`, p.`last_name`';

    private const FROM = ' FROM `teaching_group_memberships` m JOIN `teaching_groups` g ON g.`id` = m.`teaching_group_id`
        JOIN `subjects` s ON s.`id` = g.`subject_id` JOIN `persons` p ON p.`id` = m.`student_id`';

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`id` = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Die Mitglieder einer Fachgruppe am Tag $day, nach Nachname und Vorname. Ein offenes Ende gilt bis zum Schuljahresende.
     *
     * @return list<array<string,mixed>>
     */
    public function membersOn(string $teachingGroupId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . self::FROM . ' JOIN `school_years` y ON y.`id` = g.`school_year_id`
             WHERE m.`teaching_group_id` = :group AND m.`valid_from` <= :day AND (m.`valid_until` > :day2 OR (m.`valid_until` IS NULL AND y.`ends_on` >= :day3))
             ORDER BY p.`last_name`, p.`first_name`, m.`id`'
        );
        $stmt->execute(['group' => $teachingGroupId, 'day' => $day, 'day2' => $day, 'day3' => $day]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Die Mitgliedschaften einer Fachgruppe, die erst nach dem Tag $day beginnen, nach Beginn, Nachname und Vorname.
     *
     * @return list<array<string,mixed>>
     */
    public function upcomingIn(string $teachingGroupId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`teaching_group_id` = :group AND m.`valid_from` > :day
             ORDER BY m.`valid_from`, p.`last_name`, p.`first_name`, m.`id`'
        );
        $stmt->execute(['group' => $teachingGroupId, 'day' => $day]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Alle Fachgruppenmitgliedschaften einer Schueler/in, die neueste zuerst.
     *
     * @return list<array<string,mixed>>
     */
    public function ofStudent(string $studentId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . self::FROM . ' WHERE m.`student_id` = :student ORDER BY m.`valid_from` DESC, s.`code`, g.`name`, m.`id`');
        $stmt->execute(['student' => $studentId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Die Mitgliedschaften einer Schueler/in in einer Fachgruppe. Erst lesen, wenn die Schueler/in gesperrt ist.
     *
     * @return list<array{id:string,member_id:string,valid_from:string,valid_until:?string}>
     */
    public function ofStudentInGroup(string $studentId, string $teachingGroupId): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT `id`, `student_id` AS `member_id`, `valid_from`, `valid_until` FROM `teaching_group_memberships`
             WHERE `student_id` = :student AND `teaching_group_id` = :group ORDER BY `valid_from`, `id`'
        );
        $stmt->execute(['student' => $studentId, 'group' => $teachingGroupId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Die Klasse, der die Schueler/in am Tag $day angehoert, sofern sie zu den Klassen $classIds gehoert; sonst null. Ein offenes
     * Ende der Klassenmitgliedschaft reicht bis zum Schuljahresende, und $day liegt im Schuljahr. Erst lesen, wenn die Schueler/in
     * gesperrt ist (Klassenmitgliedschaften aendern sich nur unter dieser Sperre).
     *
     * @param list<string> $classIds
     */
    public function classOnDay(string $studentId, string $day, array $classIds): ?string
    {
        if ($classIds === []) {
            return null;
        }
        $in = implode(', ', array_fill(0, count($classIds), '?'));
        $stmt = DB::getInstance()->prepare(
            "SELECT `class_id` FROM `class_memberships` WHERE `student_id` = ? AND `valid_from` <= ? AND (`valid_until` IS NULL OR `valid_until` > ?)
             AND `class_id` IN ({$in}) LIMIT 1"
        );
        $stmt->execute([$studentId, $day, $day, ...$classIds]);
        $classId = $stmt->fetchColumn();
        return $classId === false ? null : (string) $classId;
    }

    /**
     * Wie {@see self::lockStudentsOfClassOn()}, aber nicht sperrend: die Kandidaten des Sammelhinzufuegens, vor der Transaktion gelesen.
     *
     * @return list<string>
     */
    public function studentsOfClassOn(string $classId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT DISTINCT `student_id` FROM `class_memberships` WHERE `class_id` = :class AND `valid_from` <= :day AND (`valid_until` IS NULL OR `valid_until` > :day2)'
        );
        $stmt->execute(['class' => $classId, 'day' => $day, 'day2' => $day]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Fuer den Austritt (Ticket #75): alle Fachgruppenmitgliedschaften der Schueler/in (exklusiv), danach das Schuljahresende ihrer
     * Fachgruppen (gemeinsam), beides sperrend gelesen wie bei den Klassenmitgliedschaften. Die Schueler/in ist schon gesperrt.
     *
     * @return list<array{id:string,teaching_group_id:string,valid_from:string,valid_until:?string,year_ends_on:string}>
     */
    public function lockOfStudentForLeave(string $studentId): array
    {
        $pdo = DB::getInstance();
        $stmt = $pdo->prepare('SELECT `id`, `teaching_group_id`, `valid_from`, `valid_until` FROM `teaching_group_memberships` WHERE `student_id` = :student ORDER BY `valid_from`, `id` FOR UPDATE');
        $stmt->execute(['student' => $studentId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $groupIds = array_values(array_unique(array_column($rows, 'teaching_group_id')));
        $ends = $pdo->prepare(
            'SELECT g.`id`, y.`ends_on` FROM `teaching_groups` g JOIN `school_years` y ON y.`id` = g.`school_year_id` WHERE g.`id` IN (' . implode(', ', array_fill(0, count($groupIds), '?')) . ') LOCK IN SHARE MODE'
        );
        $ends->execute($groupIds);
        $endsOn = $ends->fetchAll(\PDO::FETCH_KEY_PAIR);
        return array_map(static fn (array $row): array => $row + ['year_ends_on' => (string) $endsOn[$row['teaching_group_id']]], $rows);
    }

    /**
     * Die Schueler/innen (Kennungen, sortiert), die am Tag $day der Klasse $classId angehoeren ($day liegt im Schuljahr der Klasse,
     * ein offenes Ende reicht also bis dorthin). Sperrende Lesung (gemeinsam): sie legt keinen Snapshot an, und ein gleichzeitiges
     * Beenden, Loeschen oder Wechseln dieser Mitgliedschaften wird abgewartet.
     *
     * @return list<string>
     */
    public function lockStudentsOfClassOn(string $classId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT `student_id` FROM `class_memberships` WHERE `class_id` = :class AND `valid_from` <= :day AND (`valid_until` IS NULL OR `valid_until` > :day2)
             ORDER BY `student_id` LOCK IN SHARE MODE'
        );
        $stmt->execute(['class' => $classId, 'day' => $day, 'day2' => $day]);
        return array_values(array_unique(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN))));
    }

    /**
     * Kommt mindestens ein aktuelles oder kuenftiges Mitglied der Fachgruppe (letzter Tag heute oder spaeter) aus der Klasse
     * $classId, gemessen an seiner Klassenmitgliedschaft am ersten Tag der Fachgruppenmitgliedschaft?
     */
    public function anyCurrentMemberFromClass(string $teachingGroupId, string $classId, string $today): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `teaching_group_memberships` m
             JOIN `teaching_groups` g ON g.`id` = m.`teaching_group_id` JOIN `school_years` y ON y.`id` = g.`school_year_id`
             JOIN `class_memberships` c ON c.`student_id` = m.`student_id` AND c.`class_id` = :class
                AND c.`valid_from` <= m.`valid_from` AND (c.`valid_until` IS NULL OR c.`valid_until` > m.`valid_from`)
             WHERE m.`teaching_group_id` = :group AND (m.`valid_until` > :today OR (m.`valid_until` IS NULL AND y.`ends_on` >= :today2))
             LIMIT 1'
        );
        $stmt->execute(['class' => $classId, 'group' => $teachingGroupId, 'today' => $today, 'today2' => $today]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Der frueheste erste Tag einer Fachgruppenmitgliedschaft der Schueler/in ab $fromDay, an dem sie keiner Klasse der Fachgruppe
     * (mehr) angehoert, oder null. Liest die Klassenmitgliedschaften im Stand der laufenden Transaktion.
     */
    public function firstStartWithoutClass(string $studentId, string $fromDay): ?string
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT MIN(m.`valid_from`) FROM `teaching_group_memberships` m
             WHERE m.`student_id` = :student AND m.`valid_from` >= :from AND NOT EXISTS (
                SELECT 1 FROM `class_memberships` c
                JOIN `teaching_group_classes` tc ON tc.`class_id` = c.`class_id` AND tc.`teaching_group_id` = m.`teaching_group_id`
                WHERE c.`student_id` = m.`student_id` AND c.`valid_from` <= m.`valid_from` AND (c.`valid_until` IS NULL OR c.`valid_until` > m.`valid_from`))'
        );
        $stmt->execute(['student' => $studentId, 'from' => $fromDay]);
        $day = $stmt->fetchColumn();
        return $day === false || $day === null ? null : (string) $day;
    }

    /** Hatte die Schueler/in je eine Fachgruppenmitgliedschaft (auch eine beendete oder kuenftige)? */
    public function studentHasMemberships(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `teaching_group_memberships` WHERE `student_id` = :student LIMIT 1');
        $stmt->execute(['student' => $studentId]);
        return $stmt->fetchColumn() !== false;
    }
}
