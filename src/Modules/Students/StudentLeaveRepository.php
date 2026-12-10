<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt die Tabelle `student_leaves` (Ticket #75). Regeln liegen in {@see StudentLeaveRules}. */
final class StudentLeaveRepository
{
    /**
     * Die Austritte einer Schueler/in nach Stichtag, der aelteste zuerst. Mit $lock innerhalb einer Transaktion sperrend gelesen
     * (aktuelle Lesung); die Schueler/in ist dann schon gesperrt.
     *
     * @return list<StudentLeave>
     */
    public function ofStudent(string $studentId, bool $lock = false): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT `id`, `last_day`, `returns_on` FROM `student_leaves` WHERE `student_id` = :student ORDER BY `last_day`, `id`' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['student' => $studentId]);
        return array_map(
            static fn (array $r): StudentLeave => new StudentLeave($r['id'], $r['last_day'], $r['returns_on']),
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    public function insert(string $id, string $studentId, string $lastDay): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `student_leaves` (`id`, `student_id`, `last_day`) VALUES (:id, :student, :last)')
            ->execute(['id' => $id, 'student' => $studentId, 'last' => $lastDay]);
    }

    public function setReturn(string $id, string $returnsOn): void
    {
        DB::getInstance()->prepare('UPDATE `student_leaves` SET `returns_on` = :returns WHERE `id` = :id')->execute(['id' => $id, 'returns' => $returnsOn]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `student_leaves` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /** Loescht alle Austritte einer Schueler/in (vor dem endgueltigen Loeschen); der Aufrufer sorgt fuer die Transaktion. */
    public function deleteOfStudent(string $studentId): void
    {
        DB::getInstance()->prepare('DELETE FROM `student_leaves` WHERE `student_id` = :student')->execute(['student' => $studentId]);
    }

    /**
     * SQL-Ausdruck fuer "am Tag ? ausgetreten" zur Schueler/in `s`; erwartet den Tag zweimal als Parameter (positionell).
     */
    public static function leftOnSql(): string
    {
        return 'EXISTS (SELECT 1 FROM `student_leaves` l WHERE l.`student_id` = s.`person_id` AND l.`last_day` < ? AND (l.`returns_on` IS NULL OR l.`returns_on` > ?))';
    }
}
