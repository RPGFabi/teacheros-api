<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

/**
 * Eine Schueler/in, wie sie die Ausgaben von {@see Students} und die Antworten der API zeigen (GLOSSARY.md: Schueler/in): die
 * Kennung der Person, Vor- und Nachname, das optionale Geburtsdatum und der Status heute (`active` oder `left`, Ticket #75, allein
 * aus dem Datum der Austritte). Die Kennung der Schueler/in ist die ihrer Person.
 */
final class Student
{
    public function __construct(
        public readonly string $id,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly ?string $birthDate,
        public readonly string $status = StudentLeaveRules::STATUS_ACTIVE,
    ) {
    }

    /** @return array{id:string,first_name:string,last_name:string,birth_date:?string,status:string} die JSON-Form der API */
    public function toArray(): array
    {
        return ['id' => $this->id, 'first_name' => $this->firstName, 'last_name' => $this->lastName, 'birth_date' => $this->birthDate, 'status' => $this->status];
    }
}
