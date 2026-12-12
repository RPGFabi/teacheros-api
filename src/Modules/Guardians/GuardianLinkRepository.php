<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt die Tabelle `student_guardians` (Ticket #100). Regeln liegen in {@see GuardianRules} und {@see Guardians}. */
final class GuardianLinkRepository
{
    private const COLUMNS = '`id`, `student_id`, `guardian_id`, `relationship`, `can_view`, `can_contact`, `valid_from`, `valid_until`, `created_on`';

    /**
     * Die Zuordnungen eines Kindes nach Beginn. Mit $lock innerhalb einer Transaktion sperrend gelesen; das Kind ist dann schon gesperrt.
     *
     * @return list<GuardianLink>
     */
    public function ofStudent(string $studentId, bool $lock = false): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `student_guardians` WHERE `student_id` = :student ORDER BY `valid_from`, `created_at`, `id`' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['student' => $studentId]);
        return array_map(self::row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function find(string $id): ?GuardianLink
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `student_guardians` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::row($row);
    }

    public function insert(GuardianLink $link): void
    {
        DB::getInstance()->prepare(
            'INSERT INTO `student_guardians` (' . self::COLUMNS . ') VALUES (:id, :student, :guardian, :relationship, :view, :contact, :from, :until, :created)'
        )->execute([
            'id' => $link->id,
            'student' => $link->studentId,
            'guardian' => $link->guardianId,
            'relationship' => $link->relationship->value,
            'view' => (int) $link->canView,
            'contact' => (int) $link->canContact,
            'from' => $link->validFrom,
            'until' => $link->validUntil,
            'created' => $link->createdOn,
        ]);
    }

    public function update(string $id, GuardianRelationship $relationship, bool $canView, bool $canContact): void
    {
        DB::getInstance()
            ->prepare('UPDATE `student_guardians` SET `relationship` = :relationship, `can_view` = :view, `can_contact` = :contact WHERE `id` = :id')
            ->execute(['id' => $id, 'relationship' => $relationship->value, 'view' => (int) $canView, 'contact' => (int) $canContact]);
    }

    public function setUntil(string $id, ?string $validUntil): void
    {
        DB::getInstance()->prepare('UPDATE `student_guardians` SET `valid_until` = :until WHERE `id` = :id')->execute(['id' => $id, 'until' => $validUntil]);
    }

    public function delete(string $id): void
    {
        DB::getInstance()->prepare('DELETE FROM `student_guardians` WHERE `id` = :id')->execute(['id' => $id]);
    }

    /** Hat die Person je eine gespeicherte Zuordnung, als Kind oder als erziehungsberechtigte Person? */
    public function hasAnyFor(string $personId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `student_guardians` WHERE `student_id` = :a OR `guardian_id` = :b LIMIT 1');
        $stmt->execute(['a' => $personId, 'b' => $personId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Ist die Person mindestens einem Kind zugeordnet (in irgendeinem Zeitraum)? Dann ist sie Erziehungsberechtigte/r. */
    public function isGuardian(string $personId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `student_guardians` WHERE `guardian_id` = :id LIMIT 1');
        $stmt->execute(['id' => $personId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Die serverseitige Pruefung der Einsicht (Ticket #100): Gibt es am Tag $today eine Zuordnung der Person $guardianId zum Kind
     * $studentId mit Einsicht, deren Zeitraum den Tag umfasst, und ist das Kind an diesem Tag nicht ausgetreten (ausgetreten ab dem
     * Folgetag des Stichtags bis vor die Rueckkehr, wie {@see \TeacherOS\Modules\Students\StudentLeaveRepository::leftOnSql()})?
     * Liest bei jedem Aufruf die Datenbank, wirkt also sofort, ohne neue Anmeldung.
     */
    public function grantsView(string $guardianId, string $studentId, string $today): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `student_guardians` g
             WHERE g.`guardian_id` = ? AND g.`student_id` = ? AND g.`can_view` = 1
               AND g.`valid_from` <= ? AND (g.`valid_until` IS NULL OR g.`valid_until` > ?)
               AND NOT EXISTS (SELECT 1 FROM `student_leaves` l WHERE l.`student_id` = g.`student_id` AND l.`last_day` < ? AND (l.`returns_on` IS NULL OR l.`returns_on` > ?))
             LIMIT 1'
        );
        $stmt->execute([$guardianId, $studentId, $today, $today, $today, $today]);
        return $stmt->fetchColumn() !== false;
    }

    /** Darf die Schule die Person am Tag $today wegen des Kindes kontaktieren (Kontakt an, Zeitraum umfasst den Tag)? */
    public function grantsContact(string $guardianId, string $studentId, string $today): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `student_guardians` WHERE `guardian_id` = ? AND `student_id` = ? AND `can_contact` = 1
               AND `valid_from` <= ? AND (`valid_until` IS NULL OR `valid_until` > ?) LIMIT 1'
        );
        $stmt->execute([$guardianId, $studentId, $today, $today]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $r */
    private static function row(array $r): GuardianLink
    {
        return new GuardianLink(
            $r['id'],
            $r['student_id'],
            $r['guardian_id'],
            GuardianRelationship::from($r['relationship']),
            (int) $r['can_view'] === 1,
            (int) $r['can_contact'] === 1,
            $r['valid_from'],
            $r['valid_until'],
            $r['created_on'],
        );
    }
}
