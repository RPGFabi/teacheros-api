<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Shared\Assignments\Validity;

/**
 * Eine Klassenmitgliedschaft, wie sie die Antworten der API zeigen (GLOSSARY.md: Klassenmitgliedschaft): Kennung, Klasse (mit
 * Schuljahr), Schueler/in (Kennung und Name), Gueltigkeitszeitraum und der abgeleitete Status (`upcoming`, `running`, `ended`;
 * nie gespeichert).
 */
final class ClassMembershipView
{
    /**
     * @param array{id:string,grade_level:int,name:string,archived:bool} $class
     * @param array{id:string,first_name:string,last_name:string} $student
     */
    public function __construct(
        public readonly string $id,
        public readonly array $class,
        public readonly array $student,
        public readonly Validity $validity,
        public readonly string $status,
        public readonly SchoolYear $year,
    ) {
    }

    /** @return array<string,mixed> `{id, class_id, class: {id, grade_level, name, archived, school_year: {id, name}}, student: {id, first_name, last_name}, starts_on, ends_on, last_day, status}` */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'class_id' => $this->class['id'],
            'class' => [...$this->class, 'school_year' => $this->year->ref()->toArray()],
            'student' => $this->student,
            ...$this->validity->toArray(),
            'last_day' => $this->validity->lastDay($this->year),
            'status' => $this->status,
        ];
    }
}
