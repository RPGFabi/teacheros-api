<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Modules\Students\StudentActivity;
use TeacherOS\Modules\Students\StudentRepository;
use TeacherOS\Modules\TeachingGroups\TeachingGroupRepository;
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
 * Fachgruppenmitgliedschaften anlegen, beenden, loeschen und aus einer Klasse sammeln (Ticket #74, GLOSSARY.md:
 * Fachgruppenmitgliedschaft, Gueltigkeitszeitraum). Die Historienregeln sind die der Klassenmitgliedschaft ({@see AssignmentRules}):
 * der Zeitraum liegt im Schuljahr der Fachgruppe, ohne Angabe ab Schuljahresbeginn und offen; rueckwirkend anlegen ist erlaubt;
 * beenden nie rueckwirkend; loeschen nur, was noch nie gegolten hat. Dazu kommt: Am ersten Tag gehoert die Schueler/in einer der
 * Klassen der Fachgruppe an (ein spaeterer Klassenwechsel beendet nichts), und dieselbe Fachgruppe nicht mit sich ueberschneidenden
 * Zeitraeumen ({@see AssignmentRules::overlapsAny()}); mehrere Fachgruppen zugleich, auch desselben Fachs, sind erlaubt. Einer
 * archivierten Fachgruppe wird niemand neu zugeordnet; laufende Mitgliedschaften bleiben.
 *
 * Neue Mitgliedschaften gibt es nur an Tagen, an denen die Schueler/in aktiv ist ({@see StudentActivity}, Ticket #75); beim
 * Austritt enden sie ueber {@see TeachingGroupMembershipsLeaveHandler}.
 *
 * Sperren (wegen `innodb_snapshot_isolation` vor dem ersten nicht sperrenden Lesen): Anlegen und Sammelhinzufuegen sperren die
 * Fachgruppe (exklusiv: Anlegen in derselben Fachgruppe und das Entfernen einer ihrer Klassen laufen nacheinander) und gemeinsam
 * ihr Schuljahr, dann die Schueler/innen (nach Kennung), beim Sammelhinzufuegen danach die Klassenmitgliedschaften der Klasse am
 * Stichtag (gemeinsam). Beenden und Loeschen sperren die Schueler/in, dann die Mitgliedschaft. Schueler/in vor Mitgliedschaften
 * ist die Reihenfolge des Austritts. Das Audit haelt nur Kennungen und Tage fest, nie Namen.
 */
final class TeachingGroupMemberships
{
    private readonly AssignmentKind $kind;
    private readonly AssignmentRepository $assignments;

    public function __construct(
        ?AssignmentRepository $assignments = null,
        private readonly TeachingGroupMembershipRepository $repository = new TeachingGroupMembershipRepository(),
        private readonly TeachingGroupRepository $groups = new TeachingGroupRepository(),
        private readonly StudentRepository $students = new StudentRepository(),
        private readonly SchoolYears $schoolYears = new SchoolYears(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly AssignmentRules $rules = new AssignmentRules(new SystemClock()),
        private readonly StudentActivity $activity = new StudentActivity(),
    ) {
        $this->kind = TeachingGroupMembershipKind::get();
        $this->assignments = $assignments ?? new AssignmentRepository($this->kind);
    }

    /** Der heutige Tag der Schule (Standard fuer Mitgliederliste und Stichtag des Sammelhinzufuegens). */
    public function today(): string
    {
        return $this->rules->today();
    }

    /**
     * Die Mitglieder einer Fachgruppe am Tag $day, nach Nachname.
     *
     * @return list<TeachingGroupMembershipView>
     * @throws CodedException `teaching_group_not_found` (404)
     */
    public function membersOn(string $teachingGroupId, string $day): array
    {
        $this->assignments->parent($teachingGroupId) ?? throw $this->kind->parentNotFound();
        return $this->present($this->repository->membersOn($teachingGroupId, $day));
    }

    /**
     * Die Mitgliedschaften einer Fachgruppe, die erst nach dem Tag $day beginnen (kommende), nach Beginn.
     *
     * @return list<TeachingGroupMembershipView>
     * @throws CodedException `teaching_group_not_found` (404)
     */
    public function upcomingIn(string $teachingGroupId, string $day): array
    {
        $this->assignments->parent($teachingGroupId) ?? throw $this->kind->parentNotFound();
        return $this->present($this->repository->upcomingIn($teachingGroupId, $day));
    }

    /**
     * Alle Fachgruppenmitgliedschaften einer Schueler/in, die neueste zuerst.
     *
     * @return list<TeachingGroupMembershipView>
     * @throws CodedException `student_not_found` (404)
     */
    public function ofStudent(string $studentId): array
    {
        $this->students->find($studentId, $this->rules->today()) ?? throw self::studentNotFound();
        return $this->present($this->repository->ofStudent($studentId));
    }

    /**
     * Nimmt eine Schueler/in in eine Fachgruppe auf. Ohne `$startsOn` ab dem ersten Tag des Schuljahres, ohne `$endsOn` offen.
     *
     * @throws CodedException `teaching_group_not_found` (404), `teaching_group_archived` (409), `student_not_found` (404),
     *     `invalid_request` (400), `invalid_validity`/`validity_outside_school_year` (422), `student_inactive` (409),
     *     `membership_after_leave` (422), `student_not_in_teaching_group_class` (409),
     *     `teaching_group_membership_overlap` (409)
     */
    public function create(Actor $actor, string $teachingGroupId, string $studentId, mixed $startsOn, mixed $endsOn): TeachingGroupMembershipView
    {
        $id = Uuid::v4();
        $this->inTransaction(function () use ($actor, $teachingGroupId, $studentId, $startsOn, $endsOn, $id): void {
            $yearId = $this->lockSelectableGroup($teachingGroupId);
            $this->students->lock($studentId) ?? throw self::studentNotFound();
            $year = $this->schoolYears->get($yearId);
            $validity = $this->rules->validity($year, $startsOn, $endsOn);
            $this->activity->assertActiveThroughout($studentId, $validity->validFrom, $validity->untilExclusive($year));
            if ($this->repository->classOnDay($studentId, $validity->validFrom, $this->groups->classIdsOf($teachingGroupId)) === null) {
                throw new CodedException('student_not_in_teaching_group_class', 409, 'Die Schüler/in gehört am ersten Tag (' . $validity->validFrom . ') keiner Klasse der Fachgruppe an. Bitte zuerst die Klassenmitgliedschaft anlegen oder einen anderen Beginn wählen.');
            }
            if ($this->overlaps($year, $teachingGroupId, $studentId, $validity)) {
                throw new CodedException('teaching_group_membership_overlap', 409, 'Die Schüler/in gehört der Fachgruppe an mindestens einem dieser Tage schon an. Zeiträume in derselben Fachgruppe dürfen sich nicht überschneiden.');
            }
            $this->assignments->insert($id, $teachingGroupId, $studentId, $validity);
            $this->audit->record($actor, $this->kind->auditCreated, $this->kind->objectType, $id, self::context($teachingGroupId, $studentId, $validity));
        });
        return $this->view($id);
    }

    /**
     * Sammelhinzufuegen: Alle Schueler/innen, die am Stichtag $on (ohne Angabe heute) der Klasse $classId angehoeren, werden ab dem
     * Stichtag mit offenem Ende Mitglied der Fachgruppe (bei geplantem Austritt bis zu dessen Stichtag), in einer Transaktion. Die Klasse gehoert zur Fachgruppe. Wer schon Mitglied
     * ist (ein Zeitraum in dieser Fachgruppe ab dem Stichtag), wird uebersprungen und im Ergebnis gemeldet. Ein Audit-Eintrag je neue
     * Mitgliedschaft.
     *
     * @throws CodedException `teaching_group_not_found` (404), `teaching_group_archived` (409), `invalid_request` (400),
     *     `validity_outside_school_year` (422), `class_not_in_teaching_group` (422)
     */
    public function addClass(Actor $actor, string $teachingGroupId, string $classId, mixed $on): TeachingGroupClassAddition
    {
        $added = [];
        $skipped = [];
        $day = $on === null ? $this->rules->today() : Validity::day($on, 'den Stichtag (on)');
        // Die Kandidaten vorab (ausserhalb der Transaktion) lesen, damit die Schueler/innen vor ihren Klassenmitgliedschaften
        // gesperrt werden koennen, in derselben Reihenfolge wie beim Austritt (Schueler/in, dann Mitgliedschaften).
        $candidates = $this->repository->studentsOfClassOn($classId, $day);
        $this->inTransaction(function () use ($actor, $teachingGroupId, $classId, $day, $candidates, &$added, &$skipped): void {
            // Wiederholbar (Transactions::run wiederholt nach einem Deadlock): die Listen bei jedem Durchlauf neu.
            $added = [];
            $skipped = [];
            $yearId = $this->lockSelectableGroup($teachingGroupId);
            if (!in_array($classId, $this->groups->classIdsOf($teachingGroupId, lock: true), true)) {
                throw new CodedException('class_not_in_teaching_group', 422, 'Die Klasse gehört nicht zur Fachgruppe.');
            }
            $this->lockStudents($candidates);
            $studentIds = $this->repository->lockStudentsOfClassOn($classId, $day);
            // Wer erst zwischen Vorablesen und Sperre in die Klasse kam, wird nachtraeglich gesperrt, dann ausnahmsweise nach den
            // Klassenmitgliedschaften (umgekehrt zum Austritt); ein Deadlock daraus wiederholt Transactions::run.
            $this->lockStudents(array_values(array_diff($studentIds, $candidates)));
            $year = $this->schoolYears->get($yearId);
            $validity = $this->rules->validity($year, $day, null);
            foreach ($studentIds as $studentId) {
                $own = $this->untilPlannedLeave($year, $studentId, $validity);
                if ($this->overlaps($year, $teachingGroupId, $studentId, $own)) {
                    $skipped[] = [$studentId, 'already_member'];
                    continue;
                }
                try {
                    $this->activity->assertActiveThroughout($studentId, $own->validFrom, $own->untilExclusive($year));
                } catch (CodedException $e) {
                    $skipped[] = [$studentId, $e->errorCode];
                    continue;
                }
                $id = Uuid::v4();
                $this->assignments->insert($id, $teachingGroupId, $studentId, $own);
                $this->audit->record($actor, $this->kind->auditCreated, $this->kind->objectType, $id, [...self::context($teachingGroupId, $studentId, $own), 'from_class_id' => $classId]);
                $added[] = $id;
            }
        });
        $byName = static fn (array $a, array $b): int => [$a['last_name'], $a['first_name'], $a['id']] <=> [$b['last_name'], $b['first_name'], $b['id']];
        $views = array_map($this->view(...), $added);
        usort($views, static fn (TeachingGroupMembershipView $a, TeachingGroupMembershipView $b): int => $byName($a->student, $b->student));
        $skippedStudents = array_map(fn (array $s): array => ['student' => $this->studentRef($s[0]), 'reason' => $s[1]], $skipped);
        usort($skippedStudents, static fn (array $a, array $b): int => $byName($a['student'], $b['student']));
        return new TeachingGroupClassAddition($day, $views, $skippedStudents);
    }

    /**
     * Beim Sammelhinzufuegen: Ist fuer die Schueler/in ein Austritt geplant, endet ihre neue Mitgliedschaft an dessen Stichtag statt
     * offen (Ticket #75: nicht ueber den Stichtag hinaus). Liegt der Stichtag vor dem Beginn, bleibt der Zeitraum, und die
     * Aktivitaetspruefung ueberspringt sie.
     */
    private function untilPlannedLeave(SchoolYear $year, string $studentId, Validity $validity): Validity
    {
        $lastDay = $this->activity->plannedLastDay($studentId);
        if ($lastDay === null || $lastDay < $validity->validFrom || Validity::nextDay($lastDay) >= $validity->untilExclusive($year)) {
            return $validity;
        }
        return new Validity($validity->validFrom, Validity::nextDay($lastDay));
    }

    /** @param list<string> $studentIds sperrt die Schueler/innen nach Kennung (gleiche Reihenfolge in jeder Anfrage) */
    private function lockStudents(array $studentIds): void
    {
        sort($studentIds);
        foreach ($studentIds as $studentId) {
            $this->students->lock($studentId);
        }
    }

    /**
     * Beendet eine Mitgliedschaft; ohne `$endsOn` heute. Nie rueckwirkend ({@see AssignmentRules::ended()}).
     *
     * @throws CodedException `teaching_group_membership_not_found` (404), `assignment_ended` (409), `assignment_applied` (409), `invalid_validity` (422), `invalid_request` (400)
     */
    public function end(Actor $actor, string $id, mixed $endsOn): TeachingGroupMembershipView
    {
        $studentId = $this->studentOf($id);
        $this->inTransaction(function () use ($actor, $id, $endsOn, $studentId): void {
            $this->students->lock($studentId);
            $row = $this->lockedMembership($id);
            $validity = $this->rules->ended($this->yearOfGroup($row['parent_id']), self::assignment($row), $endsOn);
            $this->assignments->updateUntil($id, (string) $validity->validUntil);
            $this->audit->record($actor, $this->kind->auditEnded, $this->kind->objectType, $id, self::context($row['parent_id'], $row['member_id'], $validity));
        });
        return $this->view($id);
    }

    /**
     * Loescht eine Mitgliedschaft, die noch nie gegolten hat (Beginn in der Zukunft).
     *
     * @throws CodedException `teaching_group_membership_not_found` (404), `assignment_applied` (409)
     */
    public function delete(Actor $actor, string $id): void
    {
        $studentId = $this->studentOf($id);
        $this->inTransaction(function () use ($actor, $id, $studentId): void {
            $this->students->lock($studentId);
            $row = $this->lockedMembership($id);
            $assignment = self::assignment($row);
            $this->rules->assertDeletable($assignment);
            $this->assignments->delete($id);
            $this->audit->record($actor, $this->kind->auditDeleted, $this->kind->objectType, $id, self::context($row['parent_id'], $row['member_id'], $assignment->validity));
        });
    }

    /**
     * Sperrt die Fachgruppe, der jemand neu angehoeren soll (exklusiv), und gemeinsam ihr Schuljahr. Liest nur sperrend; das
     * Schuljahr selbst liest der Aufrufer erst nach seinen weiteren Sperren.
     *
     * @return string die Kennung des Schuljahres
     * @throws CodedException `teaching_group_not_found` (404), `teaching_group_archived` (409)
     */
    private function lockSelectableGroup(string $teachingGroupId): string
    {
        $group = $this->assignments->parent($teachingGroupId, lock: true) ?? throw $this->kind->parentNotFound();
        if ($group['archived']) {
            throw $this->kind->parentArchived();
        }
        $this->assignments->lockSchoolYear($group['school_year_id'], exclusive: false);
        return $group['school_year_id'];
    }

    /** Ueberschneidet sich $validity mit einer Mitgliedschaft der (gesperrten) Schueler/in in derselben Fachgruppe? */
    private function overlaps(SchoolYear $year, string $teachingGroupId, string $studentId, Validity $validity): bool
    {
        return $this->rules->overlapsAny($year, $validity, array_map(self::assignment(...), $this->repository->ofStudentInGroup($studentId, $teachingGroupId)));
    }

    /** @param array{id:string,member_id:string,valid_from:string,valid_until:?string} $row */
    private static function assignment(array $row): Assignment
    {
        return new Assignment($row['id'], $row['member_id'], new Validity($row['valid_from'], $row['valid_until']));
    }

    /** @return array<string,scalar|null> Kennungen von Fachgruppe und Schueler/in, erster und letzter Tag */
    private static function context(string $teachingGroupId, string $studentId, Validity $validity): array
    {
        return ['teaching_group_id' => $teachingGroupId, 'student_id' => $studentId, ...$validity->toArray()];
    }

    /**
     * Die Schueler/in einer Mitgliedschaft (aendert sich nie), vor der Transaktion gelesen: Beenden und Loeschen sperren so erst die
     * Schueler/in, dann die Mitgliedschaft, wie der Austritt (Ticket #75).
     *
     * @throws CodedException `teaching_group_membership_not_found` (404)
     */
    private function studentOf(string $id): string
    {
        return ($this->assignments->find($id) ?? throw $this->kind->notFound())['member_id'];
    }

    /**
     * @return array{id:string,parent_id:string,member_id:string,valid_from:string,valid_until:?string}
     * @throws CodedException `teaching_group_membership_not_found` (404)
     */
    private function lockedMembership(string $id): array
    {
        return $this->assignments->find($id, lock: true) ?? throw $this->kind->notFound();
    }

    private function yearOfGroup(string $teachingGroupId): SchoolYear
    {
        $group = $this->assignments->parent($teachingGroupId) ?? throw new \LogicException('Die Fachgruppe der Mitgliedschaft fehlt.');
        return $this->schoolYears->get($group['school_year_id']);
    }

    /** @return array{id:string,first_name:string,last_name:string} */
    private function studentRef(string $studentId): array
    {
        $student = $this->students->find($studentId, $this->rules->today()) ?? throw new \LogicException('Die Schüler/in fehlt.');
        return ['id' => $student->id, 'first_name' => $student->firstName, 'last_name' => $student->lastName];
    }

    private function view(string $id): TeachingGroupMembershipView
    {
        $row = $this->repository->find($id) ?? throw $this->kind->notFound();
        return $this->present([$row])[0];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<TeachingGroupMembershipView>
     */
    private function present(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $years = [];
        foreach ($this->schoolYears->list() as $year) {
            $years[$year->id] = $year;
        }
        return array_map(function (array $row) use ($years): TeachingGroupMembershipView {
            $year = $years[$row['school_year_id']] ?? throw new \LogicException('Das Schuljahr der Fachgruppe fehlt.');
            $validity = new Validity($row['valid_from'], $row['valid_until']);
            return new TeachingGroupMembershipView(
                $row['id'],
                [
                    'id' => $row['teaching_group_id'],
                    'name' => $row['group_name'],
                    'archived' => $row['archived_at'] !== null,
                    'subject' => ['id' => $row['subject_id'], 'code' => $row['subject_code'], 'name' => $row['subject_name']],
                ],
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

    /** Fuehrt die Aenderung samt Audit in einer Transaktion aus; eine zwischen Pruefung und Schreiben verschwundene Fachgruppe ist `teaching_group_not_found`. */
    private function inTransaction(\Closure $change): void
    {
        try {
            Transactions::run($change);
        } catch (\PDOException $e) {
            throw MysqlError::of($e) === MysqlError::NO_REFERENCED_ROW ? $this->kind->parentNotFound() : $e;
        }
    }
}
