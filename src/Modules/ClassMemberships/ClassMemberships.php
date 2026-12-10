<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Modules\Classes\Classes;
use TeacherOS\Modules\Classes\SchoolClass;
use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Modules\Students\StudentActivity;
use TeacherOS\Modules\Students\StudentRepository;
use TeacherOS\Shared\Assignments\Assignment;
use TeacherOS\Shared\Assignments\AssignmentKind;
use TeacherOS\Shared\Assignments\AssignmentRepository;
use TeacherOS\Shared\Assignments\AssignmentRules;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Uuid;

/**
 * Klassenmitgliedschaften anlegen, beenden, loeschen und die Klasse wechseln (Ticket #73, GLOSSARY.md: Klassenmitgliedschaft,
 * Klassenwechsel, Gueltigkeitszeitraum). Die Historienregeln sind die der Lehrkraft-Zuordnung ({@see AssignmentRules}): der
 * Zeitraum liegt im Schuljahr der Klasse, ohne Angabe ab Schuljahresbeginn und offen; rueckwirkend anlegen ist erlaubt; beenden
 * nie rueckwirkend; loeschen nur, was noch nie gegolten hat. Dazu kommt: An keinem Tag gehoert eine Schueler/in mehr als einer
 * Klasse an ({@see AssignmentRules::overlapsAny()} ueber alle Klassen des Schuljahres), und der Klassenwechsel ist eine Handlung
 * ({@see AssignmentRules::handover()}). Einer archivierten Klasse wird niemand neu zugeordnet; laufende Mitgliedschaften bleiben.
 * Neue Mitgliedschaften (auch die neue beim Klassenwechsel) gibt es nur an Tagen, an denen die Schueler/in aktiv ist, und nach
 * einem geplanten Austritt nicht ueber dessen Stichtag hinaus ({@see StudentActivity}, Ticket #75); beim Austritt selbst enden die
 * Mitgliedschaften ueber {@see ClassMembershipsLeaveHandler}.
 *
 * Sperren (wegen `innodb_snapshot_isolation` vor dem ersten nicht sperrenden Lesen): erst die Schueler/in (immer; so laufen
 * gleichzeitige Anfragen fuer dieselbe Schueler/in, ihr Austritt und das Anlegen einer Fachgruppenmitgliedschaft, das dieselbe
 * Sperre nimmt, nacheinander), dann die Mitgliedschaft (Beenden, Loeschen, Wechsel), dann die eine Klasse, der jemand neu angehoeren
 * soll, und gemeinsam ihr Schuljahr (ein gleichzeitiges Aendern des Schuljahres sieht die neue Mitgliedschaft). Der Austritt sperrt
 * in derselben Reihenfolge (Schueler/in, dann ihre Mitgliedschaften). Das Audit haelt nur Kennungen und Tage fest, nie Namen.
 */
final class ClassMemberships
{
    private readonly AssignmentKind $kind;
    private readonly AssignmentRepository $assignments;

    public function __construct(
        ?AssignmentRepository $assignments = null,
        private readonly ClassMembershipRepository $repository = new ClassMembershipRepository(),
        private readonly StudentRepository $students = new StudentRepository(),
        private readonly SchoolYears $schoolYears = new SchoolYears(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly AssignmentRules $rules = new AssignmentRules(new SystemClock()),
        private readonly StudentActivity $activity = new StudentActivity(),
        private readonly Classes $classes = new Classes(),
        private readonly ClassMembershipChangeGuards $changeGuards = new ClassMembershipChangeGuards(),
    ) {
        $this->kind = ClassMembershipKind::get();
        $this->assignments = $assignments ?? new AssignmentRepository($this->kind);
    }

    /** Der heutige Tag der Schule (Standard fuer die Mitgliederliste). */
    public function today(): string
    {
        return $this->rules->today();
    }

    /**
     * Die Mitglieder einer Klasse am Tag $day, nach Nachname.
     *
     * @return list<ClassMembershipView>
     * @throws CodedException `class_not_found` (404)
     */
    public function membersOn(string $classId, string $day): array
    {
        $this->assignments->parent($classId) ?? throw $this->kind->parentNotFound();
        return $this->present($this->repository->membersOn($classId, $day));
    }

    /**
     * Die Mitgliedschaften der Klasse, die erst nach dem Tag $day beginnen (die Liste zum Datum zeigt sie noch nicht), nach Beginn.
     *
     * @return list<ClassMembershipView>
     * @throws CodedException `class_not_found` (404)
     */
    public function upcomingIn(string $classId, string $day): array
    {
        $this->assignments->parent($classId) ?? throw $this->kind->parentNotFound();
        return $this->present($this->repository->upcomingIn($classId, $day));
    }

    /**
     * Die Klassen, in die die Schueler/in der Mitgliedschaft $id wechseln kann: die nicht archivierten Klassen desselben
     * Schuljahres ohne die bisherige. Gehoert zum Klassenwechsel und braucht deshalb nur dessen Recht, nicht `classes.view`.
     *
     * @return list<SchoolClass>
     * @throws CodedException `class_membership_not_found` (404)
     */
    public function changeTargets(string $id): array
    {
        $row = $this->assignments->find($id) ?? throw $this->kind->notFound();
        $class = $this->assignments->parent($row['parent_id']) ?? throw new \LogicException('Die Klasse der Mitgliedschaft fehlt.');
        return array_values(array_filter($this->classes->selectable($class['school_year_id']), static fn (SchoolClass $c): bool => $c->id !== $row['parent_id']));
    }

    /**
     * Alle Klassenmitgliedschaften einer Schueler/in, die neueste zuerst.
     *
     * @return list<ClassMembershipView>
     * @throws CodedException `student_not_found` (404)
     */
    public function ofStudent(string $studentId): array
    {
        $this->students->find($studentId, $this->rules->today()) ?? throw self::studentNotFound();
        return $this->present($this->repository->ofStudent($studentId));
    }

    /**
     * Nimmt eine Schueler/in in eine Klasse auf. Ohne `$startsOn` ab dem ersten Tag des Schuljahres, ohne `$endsOn` offen.
     *
     * @throws CodedException `student_not_found` (404), `class_not_found` (404), `class_archived` (409), `invalid_request` (400),
     *     `invalid_validity`/`validity_outside_school_year` (422), `student_inactive` (409), `membership_after_leave` (422),
     *     `class_membership_overlap` (409)
     */
    public function create(Actor $actor, string $classId, string $studentId, mixed $startsOn, mixed $endsOn): ClassMembershipView
    {
        $id = Uuid::v4();
        $this->inTransaction(function () use ($actor, $classId, $studentId, $startsOn, $endsOn, $id): void {
            $this->students->lock($studentId) ?? throw self::studentNotFound();
            $year = $this->lockSelectableClass($classId);
            $validity = $this->rules->validity($year, $startsOn, $endsOn);
            $this->activity->assertActiveThroughout($studentId, $validity->validFrom, $validity->untilExclusive($year));
            $this->assertFree($year, $studentId, $validity);
            $this->assignments->insert($id, $classId, $studentId, $validity);
            $this->audit->record($actor, $this->kind->auditCreated, $this->kind->objectType, $id, self::context($classId, $studentId, $validity));
        });
        return $this->view($id);
    }

    /**
     * Beendet eine Mitgliedschaft; ohne `$endsOn` heute. Nie rueckwirkend ({@see AssignmentRules::ended()}).
     *
     * @throws CodedException `class_membership_not_found` (404), `assignment_ended` (409), `assignment_applied` (409), `invalid_validity` (422), `invalid_request` (400)
     *     oder der Einwand eines {@see ClassMembershipChangeGuard} (409)
     */
    public function end(Actor $actor, string $id, mixed $endsOn): ClassMembershipView
    {
        $studentId = $this->studentOf($id);
        $this->inTransaction(function () use ($actor, $id, $endsOn, $studentId): void {
            $this->students->lock($studentId) ?? throw $this->kind->notFound();
            $row = $this->lockedMembership($id);
            $validity = $this->rules->ended($this->yearOfClass($row['parent_id']), self::assignment($row), $endsOn);
            $this->assignments->updateUntil($id, (string) $validity->validUntil);
            $this->changeGuards->assertAllowed($row['member_id'], (string) $validity->validUntil);
            $this->audit->record($actor, $this->kind->auditEnded, $this->kind->objectType, $id, self::context($row['parent_id'], $row['member_id'], $validity));
        });
        return $this->view($id);
    }

    /**
     * Loescht eine Mitgliedschaft, die noch nie gegolten hat (Beginn in der Zukunft).
     *
     * @throws CodedException `class_membership_not_found` (404), `assignment_applied` (409) oder der Einwand eines {@see ClassMembershipChangeGuard} (409)
     */
    public function delete(Actor $actor, string $id): void
    {
        $studentId = $this->studentOf($id);
        $this->inTransaction(function () use ($actor, $id, $studentId): void {
            $this->students->lock($studentId) ?? throw $this->kind->notFound();
            $row = $this->lockedMembership($id);
            $assignment = self::assignment($row);
            $this->rules->assertDeletable($assignment);
            $this->assignments->delete($id);
            $this->changeGuards->assertAllowed($row['member_id'], $assignment->validity->validFrom);
            $this->audit->record($actor, $this->kind->auditDeleted, $this->kind->objectType, $id, self::context($row['parent_id'], $row['member_id'], $assignment->validity));
        });
    }

    /**
     * Klassenwechsel als eine Handlung: Die Mitgliedschaft $id endet am Vortag des Stichtags, ab dem Stichtag gehoert die
     * Schueler/in der Klasse $classId an, mit dem bisherigen Ende (offen bleibt offen). Die Zielklasse liegt im selben Schuljahr und
     * ist nicht archiviert; der Stichtag liegt fruehestens heute ({@see AssignmentRules::handover()}).
     *
     * @return array{0:ClassMembershipView,1:ClassMembershipView} die beendete und die neue Mitgliedschaft
     * @throws CodedException `class_membership_not_found` (404), `class_not_found` (404), `class_archived` (409), `invalid_request` (400),
     *     `class_change_same_class` (422), `class_change_other_school_year` (422), `change_date_in_past` (422), `invalid_validity` (422),
     *     `student_inactive` (409), `membership_after_leave` (422), `class_membership_overlap` (409) oder der Einwand eines
     *     {@see ClassMembershipChangeGuard} (409)
     */
    public function change(Actor $actor, string $id, string $classId, mixed $changesOn): array
    {
        $newId = Uuid::v4();
        $studentId = $this->studentOf($id);
        $this->inTransaction(function () use ($actor, $id, $classId, $changesOn, $newId, $studentId): void {
            $this->students->lock($studentId) ?? throw $this->kind->notFound();
            $row = $this->lockedMembership($id);
            if ($row['parent_id'] === $classId) {
                throw new CodedException('class_change_same_class', 422, 'Die Schüler/in gehört dieser Klasse schon an. Bitte eine andere Klasse wählen.');
            }
            $year = $this->lockSelectableClass($classId);
            $from = $this->assignments->parent($row['parent_id']) ?? throw new \LogicException('Die Klasse der Mitgliedschaft fehlt.');
            if ($from['school_year_id'] !== $year->id) {
                throw new CodedException('class_change_other_school_year', 422, 'Die neue Klasse gehört zu einem anderen Schuljahr. Ein Klassenwechsel ist nur innerhalb des Schuljahres möglich.');
            }
            [$shortened, $next] = $this->rules->handover($year, self::assignment($row), $changesOn);
            $this->activity->assertActiveThroughout($studentId, $next->validFrom, $next->untilExclusive($year));
            $this->assertFree($year, $studentId, $next, exceptId: $id);
            $this->assignments->updateUntil($id, (string) $shortened->validUntil);
            $this->assignments->insert($newId, $classId, $studentId, $next);
            $this->changeGuards->assertAllowed($studentId, $next->validFrom);
            $this->audit->record($actor, AuditLog::CLASS_MEMBERSHIP_CHANGED, $this->kind->objectType, $newId, [
                'student_id' => $studentId,
                'from_membership_id' => $id,
                'from_class_id' => $row['parent_id'],
                'to_class_id' => $classId,
                'changes_on' => $next->validFrom,
            ]);
        });
        return [$this->view($id), $this->view($newId)];
    }

    /**
     * Sperrt die Klasse, der jemand neu angehoeren soll, und gemeinsam ihr Schuljahr; erst danach wird nicht sperrend gelesen.
     *
     * @throws CodedException `class_not_found` (404), `class_archived` (409)
     */
    private function lockSelectableClass(string $classId): SchoolYear
    {
        $class = $this->assignments->parent($classId, lock: true) ?? throw $this->kind->parentNotFound();
        if ($class['archived']) {
            throw $this->kind->parentArchived();
        }
        $this->assignments->lockSchoolYear($class['school_year_id'], exclusive: false);
        return $this->schoolYears->get($class['school_year_id']);
    }

    /**
     * An keinem Tag mehr als eine Klasse: keine andere Mitgliedschaft der Schueler/in im Schuljahr darf sich mit $validity
     * ueberschneiden. Die Schueler/in ist gesperrt.
     *
     * @throws CodedException `class_membership_overlap` (409)
     */
    private function assertFree(SchoolYear $year, string $studentId, Validity $validity, ?string $exceptId = null): void
    {
        $others = array_map(
            self::assignment(...),
            array_filter($this->repository->ofStudentInSchoolYear($studentId, $year->id), static fn (array $row): bool => $row['id'] !== $exceptId),
        );
        if ($this->rules->overlapsAny($year, $validity, $others)) {
            throw new CodedException('class_membership_overlap', 409, 'Die Schüler/in gehört an mindestens einem dieser Tage schon einer Klasse an. An keinem Tag ist mehr als eine Klasse möglich; für einen Wechsel bitte „Klasse wechseln“ verwenden.');
        }
    }

    /** @param array{id:string,member_id:string,valid_from:string,valid_until:?string} $row */
    private static function assignment(array $row): Assignment
    {
        return new Assignment($row['id'], $row['member_id'], new Validity($row['valid_from'], $row['valid_until']));
    }

    /** @return array<string,scalar|null> Kennungen von Klasse und Schueler/in, erster und letzter Tag */
    private static function context(string $classId, string $studentId, Validity $validity): array
    {
        return ['class_id' => $classId, 'student_id' => $studentId, ...$validity->toArray()];
    }

    /**
     * Die Schueler/in einer Mitgliedschaft; sie aendert sich nie und wird deshalb vor der Transaktion gelesen, damit die Sperren in
     * der Reihenfolge Schueler/in, Mitgliedschaft genommen werden (wie beim Austritt).
     *
     * @throws CodedException `class_membership_not_found` (404)
     */
    private function studentOf(string $id): string
    {
        return ($this->assignments->find($id) ?? throw $this->kind->notFound())['member_id'];
    }

    /**
     * @return array{id:string,parent_id:string,member_id:string,valid_from:string,valid_until:?string}
     * @throws CodedException `class_membership_not_found` (404)
     */
    private function lockedMembership(string $id): array
    {
        return $this->assignments->find($id, lock: true) ?? throw $this->kind->notFound();
    }

    private function yearOfClass(string $classId): SchoolYear
    {
        $class = $this->assignments->parent($classId) ?? throw new \LogicException('Die Klasse der Mitgliedschaft fehlt.');
        return $this->schoolYears->get($class['school_year_id']);
    }

    private function view(string $id): ClassMembershipView
    {
        $row = $this->repository->find($id) ?? throw $this->kind->notFound();
        return $this->present([$row])[0];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<ClassMembershipView>
     */
    private function present(array $rows): array
    {
        $years = [];
        foreach ($this->schoolYears->list() as $year) {
            $years[$year->id] = $year;
        }
        return array_map(function (array $row) use ($years): ClassMembershipView {
            $year = $years[$row['school_year_id']] ?? throw new \LogicException('Das Schuljahr der Klasse fehlt.');
            $validity = new Validity($row['valid_from'], $row['valid_until']);
            return new ClassMembershipView(
                $row['id'],
                ['id' => $row['class_id'], 'grade_level' => (int) $row['grade_level'], 'name' => $row['class_name'], 'archived' => $row['archived_at'] !== null],
                ['id' => $row['student_id'], 'first_name' => $row['first_name'], 'last_name' => $row['last_name']],
                $validity,
                $this->rules->status($year, $validity),
                $year,
            );
        }, $rows);
    }

    private static function studentNotFound(): CodedException
    {
        return new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
    }

    /** Fuehrt die Aenderung samt Audit in einer Transaktion aus; eine zwischen Pruefung und Schreiben verschwundene Klasse ist `class_not_found`. */
    private function inTransaction(\Closure $change): void
    {
        try {
            Transactions::run($change);
        } catch (\PDOException $e) {
            throw MysqlError::of($e) === MysqlError::NO_REFERENCED_ROW ? $this->kind->parentNotFound() : $e;
        }
    }
}
