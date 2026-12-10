<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Shared\Assignments\Validity;

/**
 * Eine Fachgruppenmitgliedschaft, wie sie die Antworten der API zeigen (GLOSSARY.md: Fachgruppenmitgliedschaft): Kennung,
 * Fachgruppe (mit Fach und Schuljahr), Schueler/in (Kennung und Name), Gueltigkeitszeitraum und der abgeleitete Status
 * (`upcoming`, `running`, `ended`; nie gespeichert).
 */
final class TeachingGroupMembershipView
{
    /**
     * @param array{id:string,name:string,archived:bool,subject:array{id:string,code:string,name:string}} $teachingGroup
     * @param array{id:string,first_name:string,last_name:string} $student
     */
    public function __construct(
        public readonly string $id,
        public readonly array $teachingGroup,
        public readonly array $student,
        public readonly Validity $validity,
        public readonly string $status,
        public readonly SchoolYear $year,
    ) {
    }

    /** @return array<string,mixed> `{id, teaching_group_id, teaching_group: {id, name, archived, subject: {id, code, name}, school_year: {id, name}}, student: {id, first_name, last_name}, starts_on, ends_on, last_day, status}` */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'teaching_group_id' => $this->teachingGroup['id'],
            'teaching_group' => [...$this->teachingGroup, 'school_year' => $this->year->ref()->toArray()],
            'student' => $this->student,
            ...$this->validity->toArray(),
            'last_day' => $this->validity->lastDay($this->year),
            'status' => $this->status,
        ];
    }
}
