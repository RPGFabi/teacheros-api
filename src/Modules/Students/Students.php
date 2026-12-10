<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;
use TeacherOS\Shared\Uuid;

/**
 * Schueler/innen anlegen, ansehen, umbenennen und loeschen (Ticket #72, GLOSSARY.md: Person, Schueler/in; ADR 0008). Eine
 * Schueler/in ist eine Person mit dauerhafter Kennung und eigener Schuelerschaft; die Kennung aendert sich nie, ein neuer Name
 * ueberschreibt den alten (ohne Namenshistorie). Mitgliedschaften kommen mit den Folge-Tickets. Geloescht wird nur, solange
 * nirgends etwas an ihr haengt; die Mitgliedschaften melden sich ueber {@see StudentLinkGuards} an. Ein gleicher Name (ohne
 * Gross-/Kleinschreibung) bei gleichem Geburtsdatum ergibt nur einen Hinweis ({@see self::possibleDuplicates()}), keine Ablehnung.
 * Das Audit haelt nur Kennungen fest, nie Namen oder Geburtsdatum.
 */
final class Students
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 200;

    public function __construct(
        private readonly StudentRepository $repository = new StudentRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly StudentLinkGuards $linkGuards = new StudentLinkGuards(),
    ) {
    }

    /**
     * Eine Seite der Schueler/innen, nach Nachname, dann Vorname. Die Suche zerlegt $search an Leerraum; jeder Begriff muss in Vor-
     * oder Nachname vorkommen (Teilstring, ohne Gross-/Kleinschreibung), die Reihenfolge der Begriffe ist egal.
     *
     * @return array{students:list<Student>,page:int,per_page:int,total:int}
     */
    public function list(string $search = '', int $page = 1, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $terms = array_values(array_filter(preg_split('/[\p{Z}\p{Cc}]+/u', Text::clean($search)) ?: [], static fn (string $t): bool => $t !== ''));
        return [
            'students' => $this->repository->page($terms, $perPage, ($page - 1) * $perPage),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $this->repository->count($terms),
        ];
    }

    /** @throws CodedException `student_not_found` (404) */
    public function get(string $id): Student
    {
        return $this->repository->find($id) ?? self::notFound();
    }

    /**
     * Die Kennungen anderer Schueler/innen mit gleichem Namen und gleichem Geburtsdatum; leer, wenn kein Geburtsdatum bekannt ist
     * (ohne Datum gibt es nichts zu vergleichen). Nur ein Hinweis fuer die Verwaltung.
     *
     * @return list<string>
     */
    public function possibleDuplicates(Student $student): array
    {
        if ($student->birthDate === null) {
            return [];
        }
        return $this->repository->duplicatesOf($student->id, StudentName::fromInput($student->firstName, $student->lastName), $student->birthDate);
    }

    /** Legt Person und Schuelerschaft an; beides und der Audit-Eintrag `student.created` laufen in einer Transaktion. */
    public function create(Actor $actor, StudentInput $input): Student
    {
        $id = Uuid::v4();
        Transactions::run(function () use ($id, $input, $actor): void {
            $this->repository->insert($id, $input);
            $this->audit->record($actor, AuditLog::STUDENT_CREATED, 'student', $id);
        });
        return new Student($id, $input->name->firstName, $input->name->lastName, $input->birthDate);
    }

    /**
     * Ueberschreibt Vor- und Nachname; Kennung und Geburtsdatum bleiben. Die Eingabe kommt roh und wird erst geprueft, wenn die
     * Schueler/in gesperrt ist: unbekannt (404) geht der Eingabepruefung (400) vor.
     *
     * @throws CodedException `student_not_found` (404), `invalid_request` (400)
     */
    public function rename(Actor $actor, string $id, mixed $firstName, mixed $lastName): Student
    {
        $renamed = null;
        Transactions::run(function () use ($id, $firstName, $lastName, $actor, &$renamed): void {
            $student = $this->repository->lock($id) ?? self::notFound();
            $name = StudentName::fromInput($firstName, $lastName);
            $this->repository->rename($id, $name);
            $this->audit->record($actor, AuditLog::STUDENT_RENAMED, 'student', $id);
            $renamed = new Student($id, $name->firstName, $name->lastName, $student->birthDate);
        });
        return $renamed;
    }

    /**
     * Loescht Schueler/in und Person endgueltig, solange nirgends etwas an ihr haengt.
     *
     * @throws CodedException `student_not_found` (404), `student_linked` (409)
     */
    public function delete(Actor $actor, string $id): void
    {
        Transactions::run(function () use ($id, $actor): void {
            $this->repository->lock($id) ?? self::notFound();
            $this->linkGuards->assertDeletable($id);
            $this->repository->delete($id);
            $this->audit->record($actor, AuditLog::STUDENT_DELETED, 'student', $id);
        });
    }

    private static function notFound(): never
    {
        throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
    }
}
