<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use Hoelzle\Core\Database\DB;

/**
 * Nur lesende Abfragen des Unterrichtszugangs (Ticket #20). Gilt eine Zuordnung oder Mitgliedschaft an einem Tag: begonnen
 * (`valid_from` <= Tag) und nicht beendet; `valid_until` ist exklusiv, ein offenes Ende reicht bis zum Ende des Schuljahres des
 * Elternobjekts (Klasse bzw. Fachgruppe).
 */
final class TeachingRepository
{
    /** Bedingung "gilt am Tag" fuer Zeile `$row` mit Schuljahr `$year`; braucht vier Parameter (den Tag). */
    private static function validOn(string $row, string $year): string
    {
        return "$row.`valid_from` <= ? AND ($row.`valid_until` > ? OR ($row.`valid_until` IS NULL AND $year.`ends_on` >= ? AND $year.`starts_on` <= ?))";
    }

    /** @return list<string> */
    private static function days(string $day): array
    {
        return [$day, $day, $day, $day];
    }

    /** @return list<string> die Klassen, die das Konto am Tag leitet */
    public function ledClassIds(string $accountId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT DISTINCT l.`class_id` FROM `class_leaders` l JOIN `classes` c ON c.`id` = l.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`'
            . ' WHERE l.`account_id` = ? AND ' . self::validOn('l', 'y')
        );
        $stmt->execute([$accountId, ...self::days($day)]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return list<string> die Fachgruppen, denen das Konto am Tag zugeordnet ist */
    public function assignedTeachingGroupIds(string $accountId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT DISTINCT a.`teaching_group_id` FROM `teacher_assignments` a JOIN `teaching_groups` g ON g.`id` = a.`teaching_group_id` JOIN `school_years` y ON y.`id` = g.`school_year_id`'
            . ' WHERE a.`account_id` = ? AND ' . self::validOn('a', 'y')
        );
        $stmt->execute([$accountId, ...self::days($day)]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return list<array{id:string,grade_level:int|string,name:string,archived_at:?string,school_year_id:string,valid_from:string,valid_until:?string}>
     */
    public function classLeaderships(string $accountId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT c.`id`, c.`grade_level`, c.`name`, c.`archived_at`, c.`school_year_id`, l.`valid_from`, l.`valid_until`'
            . ' FROM `class_leaders` l JOIN `classes` c ON c.`id` = l.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`'
            . ' WHERE l.`account_id` = ? AND ' . self::validOn('l', 'y') . ' ORDER BY c.`grade_level`, c.`name`, c.`id`'
        );
        $stmt->execute([$accountId, ...self::days($day)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @return list<array{id:string,name:string,archived_at:?string,school_year_id:string,subject_id:string,subject_code:string,subject_name:string,valid_from:string,valid_until:?string}>
     */
    public function teachingGroupAssignments(string $accountId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT g.`id`, g.`name`, g.`archived_at`, g.`school_year_id`, s.`id` AS `subject_id`, s.`code` AS `subject_code`, s.`name` AS `subject_name`, a.`valid_from`, a.`valid_until`'
            . ' FROM `teacher_assignments` a JOIN `teaching_groups` g ON g.`id` = a.`teaching_group_id` JOIN `school_years` y ON y.`id` = g.`school_year_id`'
            . ' JOIN `subjects` s ON s.`id` = g.`subject_id`'
            . ' WHERE a.`account_id` = ? AND ' . self::validOn('a', 'y') . ' ORDER BY g.`name`, g.`id`'
        );
        $stmt->execute([$accountId, ...self::days($day)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string> $teachingGroupIds
     * @return array<string, list<array{id:string,name:string}>> je Fachgruppe ihre Klassen (Bezeichnung)
     */
    public function classesOfTeachingGroups(array $teachingGroupIds): array
    {
        if ($teachingGroupIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT gc.`teaching_group_id`, c.`id`, c.`name` FROM `teaching_group_classes` gc JOIN `classes` c ON c.`id` = gc.`class_id`'
            . ' WHERE gc.`teaching_group_id` IN (' . implode(',', array_fill(0, count($teachingGroupIds), '?')) . ') ORDER BY c.`grade_level`, c.`name`, c.`id`'
        );
        $stmt->execute($teachingGroupIds);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[$row['teaching_group_id']][] = ['id' => $row['id'], 'name' => $row['name']];
        }
        return $out;
    }

    /** @return ?array{id:string,name:string} */
    public function classRef(string $classId): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `name` FROM `classes` WHERE `id` = ?');
        $stmt->execute([$classId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return ?array{id:string,name:string} */
    public function teachingGroupRef(string $teachingGroupId): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT `id`, `name` FROM `teaching_groups` WHERE `id` = ?');
        $stmt->execute([$teachingGroupId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array{id:string,first_name:string,last_name:string}> die Mitglieder der Klasse am Tag, nach Name */
    public function classMembersOn(string $classId, string $day): array
    {
        return $this->membersOn('class_memberships', 'class_id', 'classes', $classId, $day);
    }

    /** @return list<array{id:string,first_name:string,last_name:string}> die Mitglieder der Fachgruppe am Tag, nach Name */
    public function teachingGroupMembersOn(string $teachingGroupId, string $day): array
    {
        return $this->membersOn('teaching_group_memberships', 'teaching_group_id', 'teaching_groups', $teachingGroupId, $day);
    }

    /**
     * @param list<string> $studentIds
     * @return array<string, array{id:string,name:string}> je Schueler/in die Klasse am Tag
     */
    public function classesOfStudentsOn(array $studentIds, string $day): array
    {
        if ($studentIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT m.`student_id`, c.`id`, c.`name` FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`'
            . ' WHERE m.`student_id` IN (' . implode(',', array_fill(0, count($studentIds), '?')) . ') AND ' . self::validOn('m', 'y')
            . ' ORDER BY m.`valid_from`, m.`id`'
        );
        $stmt->execute([...$studentIds, ...self::days($day)]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[$row['student_id']] ??= ['id' => $row['id'], 'name' => $row['name']];
        }
        return $out;
    }

    /** @return list<array{id:string,first_name:string,last_name:string}> */
    private function membersOn(string $table, string $column, string $parentTable, string $parentId, string $day): array
    {
        $stmt = DB::getInstance()->prepare(
            "SELECT DISTINCT p.`id`, p.`first_name`, p.`last_name` FROM `$table` m JOIN `$parentTable` o ON o.`id` = m.`$column`"
            . ' JOIN `school_years` y ON y.`id` = o.`school_year_id` JOIN `persons` p ON p.`id` = m.`student_id`'
            . " WHERE m.`$column` = ? AND " . self::validOn('m', 'y') . ' ORDER BY p.`last_name`, p.`first_name`, p.`id`'
        );
        $stmt->execute([$parentId, ...self::days($day)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
