<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Assignments;

/**
 * Der Verweis auf die Lehrkraft in den Ausgaben bestehender Zuordnungen (Datensparsamkeit): nur Kennung des Kontos und
 * Anmeldename, weder E-Mail noch Kontostatus; wer Zuordnungen nur lesen darf, bekommt beides nicht. Ein Konto, das es nicht mehr
 * gibt, erscheint mit leerem Anmeldenamen. Dazu der Name der Person des Kontos (Ticket #99), null ohne Person.
 */
final class TeacherRef
{
    public function __construct(
        public readonly string $id,
        public readonly string $loginName,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
    ) {
    }

    /** @return array{id:string,login_name:string,first_name:?string,last_name:?string} die JSON-Form der API */
    public function toArray(): array
    {
        return ['id' => $this->id, 'login_name' => $this->loginName, 'first_name' => $this->firstName, 'last_name' => $this->lastName];
    }
}
