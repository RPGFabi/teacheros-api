<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Uuid;

/**
 * Personen ohne Schuelerschaft anlegen (GLOSSARY.md: Person; ADR 0008, Ticket #22), z. B. Erziehungsberechtigte. Schueler/innen legt
 * {@see \TeacherOS\Modules\Students\Students} an. Es gibt bewusst keine HTTP-Route und keine Verbindung zum Kind: Zuordnung, Sorgerecht
 * und Befugnisse brauchen einen geprueften Vorgang und kommen mit P3 (Source of Truth, `student_guardians`).
 */
final class Persons
{
    public function __construct(
        private readonly PersonRepository $repository = new PersonRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /** @return string die dauerhafte Kennung der Person */
    public function create(Actor $actor, PersonName $name): string
    {
        $id = Uuid::v4();
        Transactions::run(function () use ($actor, $id, $name): void {
            $this->repository->insert($id, $name, null);
            $this->audit->record($actor, AuditLog::PERSON_CREATED, 'person', $id);
        });
        return $id;
    }
}
