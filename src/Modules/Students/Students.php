<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Modules\Persons\PersonName;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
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
 *
 * Austritt, Ruecknahme und Rueckkehr (Ticket #75, GLOSSARY.md: Austritt; Regeln in {@see StudentLeaveRules}): Ob eine Schueler/in
 * `active` oder `left` ist, folgt allein aus dem Datum ihrer Austritte. Beim Austritt beenden die Mitgliedschafts-Module ihre
 * Mitgliedschaften ueber {@see StudentLeaveHandlers}, in derselben Transaktion. Sperren: zuerst die Schueler/in (Person, dann
 * Schuelerschaft), dann ihre Austritte, dann was die Handler sperren; die Mitgliedschafts-Module sperren beim Anlegen und beim
 * Klassenwechsel ebenfalls zuerst die Schueler/in, so laufen beide nacheinander.
 */
final class Students
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 200;

    private readonly StudentLeaveRules $rules;

    public function __construct(
        private readonly StudentRepository $repository = new StudentRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly StudentLinkGuards $linkGuards = new StudentLinkGuards(),
        private readonly StudentLeaveHandlers $leaveHandlers = new StudentLeaveHandlers(),
        private readonly StudentLeaveRepository $leaves = new StudentLeaveRepository(),
        Clock $clock = new SystemClock(),
        private readonly StudentLeaveWarnings $leaveWarnings = new StudentLeaveWarnings(),
    ) {
        $this->rules = new StudentLeaveRules($clock);
    }


    /**
     * Eine Seite der Schueler/innen, nach Nachname, dann Vorname. Die Suche zerlegt $search an Leerraum; jeder Begriff muss in Vor-
     * oder Nachname vorkommen (Teilstring, ohne Gross-/Kleinschreibung), die Reihenfolge der Begriffe ist egal. $status filtert nach
     * dem Status heute (`active`, `left`; null fuer alle).
     *
     * @return array{students:list<Student>,page:int,per_page:int,total:int}
     */
    public function list(string $search = '', int $page = 1, int $perPage = self::DEFAULT_PER_PAGE, ?string $status = StudentLeaveRules::STATUS_ACTIVE): array
    {
        $terms = array_values(array_filter(preg_split('/[\p{Z}\p{Cc}]+/u', Text::clean($search)) ?: [], static fn (string $t): bool => $t !== ''));
        $today = $this->rules->today();
        return [
            'students' => $this->repository->page($terms, $status, $today, $perPage, ($page - 1) * $perPage),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $this->repository->count($terms, $status, $today),
        ];
    }

    /** @throws CodedException `student_not_found` (404) */
    public function get(string $id): Student
    {
        return $this->repository->find($id, $this->rules->today()) ?? self::notFound();
    }

    /**
     * Die Austritte der Schueler/in als Historie, der aelteste zuerst.
     *
     * @return list<StudentLeave>
     */
    public function leavesOf(Student $student): array
    {
        return $this->leaves->ofStudent($student->id);
    }

    /**
     * Hinweise vor dem Austritt (Ticket #89), die Module ueber {@see StudentLeaveWarnings} melden, z. B. die Zahl noch ausgeliehener
     * Buecher. Sie blockieren den Austritt nie; ohne Anmeldung ist die Liste leer.
     *
     * @return list<array{code:string,message:string,count:int}>
     * @throws CodedException `student_not_found` (404)
     */
    public function leaveWarnings(string $id): array
    {
        $this->get($id);
        return $this->leaveWarnings->warningsFor($id);
    }

    /**
     * Austritt zum Stichtag $lastDay (letzter Tag an der Schule, fruehestens heute, auch in der Zukunft), in einer Transaktion:
     * Die Mitgliedschafts-Module beenden laufende Mitgliedschaften am Stichtag und loeschen spaeter beginnende. Ab dem Folgetag ist
     * die Schueler/in `left`. Audit `student.left` nur mit Kennung und Stichtag.
     *
     * @throws CodedException `student_not_found` (404), `invalid_request` (400), `leave_date_in_past` (422), `student_leave_planned` (409),
     *     `student_already_left` (409), `leave_before_return` (422)
     */
    public function leave(Actor $actor, string $id, mixed $lastDay): Student
    {
        Transactions::run(function () use ($actor, $id, $lastDay): void {
            $this->repository->lock($id) ?? self::notFound();
            $day = $this->rules->leave($this->leaves->ofStudent($id, lock: true), $lastDay);
            $leaveId = Uuid::v4();
            $this->leaves->insert($leaveId, $id, $day);
            $this->leaveHandlers->onLeave($actor, $id, $day, $this->rules->today());
            $this->audit->record($actor, AuditLog::STUDENT_LEFT, 'student', $id, ['leave_id' => $leaveId, 'last_day' => $day]);
        });
        return $this->get($id);
    }

    /**
     * Nimmt einen geplanten Austritt zurueck (bis einschliesslich zum Stichtag). Beendete Mitgliedschaften bleiben beendet.
     *
     * @throws CodedException `student_not_found` (404), `student_no_planned_leave` (409), `student_already_left` (409)
     */
    public function withdrawLeave(Actor $actor, string $id): Student
    {
        Transactions::run(function () use ($actor, $id): void {
            $this->repository->lock($id) ?? self::notFound();
            $leave = $this->rules->withdrawable($this->leaves->ofStudent($id, lock: true));
            $this->leaves->delete($leave->id);
            $this->audit->record($actor, AuditLog::STUDENT_LEAVE_WITHDRAWN, 'student', $id, ['leave_id' => $leave->id, 'last_day' => $leave->lastDay]);
        });
        return $this->get($id);
    }

    /**
     * Rueckkehr einer ausgetretenen Schueler/in ab dem Tag $returnsOn (fruehestens heute). Alte Mitgliedschaften leben nicht wieder
     * auf; neue beginnen fruehestens an diesem Tag ({@see StudentActivity}).
     *
     * @throws CodedException `student_not_found` (404), `invalid_request` (400), `student_not_left` (409), `student_leave_planned` (409),
     *     `return_date_in_past` (422)
     */
    public function return(Actor $actor, string $id, mixed $returnsOn): Student
    {
        Transactions::run(function () use ($actor, $id, $returnsOn): void {
            $this->repository->lock($id) ?? self::notFound();
            [$leave, $day] = $this->rules->returned($this->leaves->ofStudent($id, lock: true), $returnsOn);
            $this->leaves->setReturn($leave->id, $day);
            $this->audit->record($actor, AuditLog::STUDENT_RETURNED, 'student', $id, ['leave_id' => $leave->id, 'returns_on' => $day]);
        });
        return $this->get($id);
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
        return $this->repository->duplicatesOf($student->id, PersonName::fromInput($student->firstName, $student->lastName), $student->birthDate);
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
        Transactions::run(function () use ($id, $firstName, $lastName, $actor): void {
            $this->repository->lock($id) ?? self::notFound();
            $this->repository->rename($id, PersonName::fromInput($firstName, $lastName));
            $this->audit->record($actor, AuditLog::STUDENT_RENAMED, 'student', $id);
        });
        return $this->get($id);
    }

    /**
     * Traegt ein fehlendes Geburtsdatum nach (Schuelerimport, Ticket #21: Die Verwaltung hat die Zeile dieser Schueler/in
     * zugeordnet). Ein vorhandenes Geburtsdatum wird nie ueberschrieben.
     *
     * @throws CodedException `student_not_found` (404), `student_birth_date_known` (409)
     */
    public function addBirthDate(Actor $actor, string $id, string $birthDate): void
    {
        Transactions::run(function () use ($actor, $id, $birthDate): void {
            $student = $this->repository->lock($id) ?? self::notFound();
            if ($student->birthDate !== null) {
                throw new CodedException('student_birth_date_known', 409, 'Das Geburtsdatum der Schüler/in ist schon bekannt und wird nicht überschrieben.');
            }
            $this->repository->setBirthDate($id, $birthDate);
            $this->audit->record($actor, AuditLog::STUDENT_BIRTH_DATE_ADDED, 'student', $id);
        });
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
            $this->leaves->deleteOfStudent($id);
            $this->repository->delete($id);
            $this->audit->record($actor, AuditLog::STUDENT_DELETED, 'student', $id);
        });
    }

    private static function notFound(): never
    {
        throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
    }
}
