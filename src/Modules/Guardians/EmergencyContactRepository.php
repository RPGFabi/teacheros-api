<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use Hoelzle\Core\Database\DB;

/**
 * Liest und schreibt `student_emergency_contacts` (Ticket #100): weitere Notfallkontakte eines Kindes mit genau drei Feldern (Name,
 * Beziehung, Nummer). Keine Person, kein Konto; sie gelten nur fuer dieses Kind.
 */
final class EmergencyContactRepository
{
    /** @return list<array{id:string,student_id:string,name:string,relationship:string,phone:string}> nach Anlage */
    public function ofStudent(string $studentId): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT `id`, `student_id`, `name`, `relationship`, `phone` FROM `student_emergency_contacts` WHERE `student_id` = :s ORDER BY `created_at`, `id`'
        );
        $stmt->execute(['s' => $studentId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array{id:string,student_id:string,name:string,relationship:string,phone:string}|null */
    public function find(string $id): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `student_id`, `name`, `relationship`, `phone` FROM `student_emergency_contacts` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Sperrt den Eintrag fuer die laufende Transaktion; null, wenn es ihn nicht (mehr) gibt. */
    public function lock(string $id): ?string
    {
        $stmt = DB::getInstance()->prepare('SELECT `student_id` FROM `student_emergency_contacts` WHERE `id` = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $student = $stmt->fetchColumn();
        return $student === false ? null : (string) $student;
    }

    public function insert(string $id, string $studentId, string $name, string $relationship, string $phone): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `student_emergency_contacts` (`id`, `student_id`, `name`, `relationship`, `phone`) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $studentId, $name, $relationship, $phone]);
    }

    public function update(string $id, string $name, string $relationship, string $phone): void
    {
        DB::getInstance()
            ->prepare('UPDATE `student_emergency_contacts` SET `name` = ?, `relationship` = ?, `phone` = ? WHERE `id` = ?')
            ->execute([$name, $relationship, $phone, $id]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `student_emergency_contacts` WHERE `id` = :id')->execute(['id' => $id]);
    }

    public function existsFor(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `student_emergency_contacts` WHERE `student_id` = :s LIMIT 1');
        $stmt->execute(['s' => $studentId]);
        return $stmt->fetchColumn() !== false;
    }
}
