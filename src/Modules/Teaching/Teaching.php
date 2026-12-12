<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Shared\Access\AccessPolicy;
use TeacherOS\Shared\Access\ResourceRef;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\ActionOutcome;
use TeacherOS\Shared\Security\PasswordResetCall;
use TeacherOS\Shared\Security\PasswordResetRules;
use TeacherOS\Shared\Security\PermissionCatalog;

/**
 * Der Unterrichtszugang (Ticket #20, GLOSSARY.md: Unterrichtszugang): was eine Lehrkraft ueber ihre heute gueltigen Zuordnungen
 * sieht, nur lesend. Massgeblich ist allein der heutige Tag der Schule; eine kuenftige Zuordnung gibt nichts frei, eine beendete
 * nichts mehr, und Mitglieder gibt es nur am heutigen Tag (keine Historie, Source of Truth 17.6). Die Rechte (auch `*`) spielen
 * hier keine Rolle: wer nicht zugeordnet ist, bekommt `404`, als gaebe es das Objekt nicht.
 */
final class Teaching
{
    public function __construct(
        private readonly Clock $clock = new SystemClock(),
        private readonly TeachingRepository $repository = new TeachingRepository(),
        private readonly ?AccessPolicy $policy = null,
        private readonly SchoolYears $schoolYears = new SchoolYears(),
    ) {
    }

    public function today(): string
    {
        return $this->clock->today();
    }

    /** @return array{on:string,class_leaderships:list<array<string,mixed>>,teaching_groups:list<array<string,mixed>>} */
    public function overview(string $accountId): array
    {
        $day = $this->today();
        $years = [];
        $year = function (string $id) use (&$years): array {
            return $years[$id] ??= $this->schoolYears->get($id)->ref()->toArray();
        };

        $leaderships = array_map(static fn (array $r): array => [
            'class' => ['id' => $r['id'], 'grade_level' => (int) $r['grade_level'], 'name' => $r['name'], 'archived' => $r['archived_at'] !== null, 'school_year' => $year($r['school_year_id'])],
            ...(new Validity($r['valid_from'], $r['valid_until']))->toArray(),
        ], $this->repository->classLeaderships($accountId, $day));

        $groups = $this->repository->teachingGroupAssignments($accountId, $day);
        $classes = $this->repository->classesOfTeachingGroups(array_column($groups, 'id'));
        $assignments = array_map(static fn (array $r): array => [
            'teaching_group' => [
                'id' => $r['id'],
                'name' => $r['name'],
                'archived' => $r['archived_at'] !== null,
                'subject' => ['id' => $r['subject_id'], 'code' => $r['subject_code'], 'name' => $r['subject_name']],
                'school_year' => $year($r['school_year_id']),
                'classes' => $classes[$r['id']] ?? [],
            ],
            ...(new Validity($r['valid_from'], $r['valid_until']))->toArray(),
        ], $groups);

        return ['on' => $day, 'class_leaderships' => $leaderships, 'teaching_groups' => $assignments];
    }

    /**
     * Die heutigen Mitglieder einer Klasse, die das Konto heute leitet.
     *
     * @return array{on:string,class:array{id:string,name:string},students:list<array<string,mixed>>}
     * @throws CodedException `class_not_found` (404), auch ohne gueltige Klassenleitung
     */
    public function classStudents(string $accountId, string $classId): array
    {
        $day = $this->today();
        $class = $this->allowed($accountId, TeachingAccessPolicy::CLASS_RESOURCE, $classId, $day) ? $this->repository->classRef($classId) : null;
        if ($class === null) {
            throw new CodedException('class_not_found', 404, 'Die Klasse gibt es nicht.');
        }
        $students = array_map(static fn (array $s): array => $s + ['class' => $class], $this->repository->classMembersOn($classId, $day));
        return ['on' => $day, 'class' => $class, 'students' => $this->withResetAccounts($accountId, $students)];
    }

    /**
     * Fuer die Klassenleitung mit einem Reset-Recht (Ticket #30) traegt jede Schueler/in ihr Konto: Kennung, Anmeldename, ob eine
     * E-Mail hinterlegt ist, "Reset unvollstaendig" und ob der Betrachter das Passwort zuruecksetzen darf (sonst Code und Grund aus
     * {@see PasswordResetRules}). Ohne Konto `null`. Ohne Reset-Recht bleibt die Liste unveraendert (kein Feld `account`).
     *
     * @param list<array<string,mixed>> $students
     * @return list<array<string,mixed>>
     */
    private function withResetAccounts(string $viewerId, array $students): array
    {
        if (!PermissionCatalog::service()->canAny($viewerId, PermissionCatalog::PASSWORD_RESET_RIGHTS)) {
            return $students;
        }
        $accounts = new AccountRepository();
        $rules = new PasswordResetRules($viewerId, $this->clock);
        return array_map(static function (array $s) use ($accounts, $rules): array {
            $id = $accounts->findByPerson((string) $s['id']);
            $account = $id === null ? null : $accounts->findByPublicUserId($id);
            return $s + ['account' => $account === null ? null : [
                'id' => $account->publicUserId,
                'login_name' => $account->loginName,
                'status' => $account->status->value,
                'has_email' => $account->email !== null,
                'password_reset_pending' => $account->openCall(PasswordResetCall::OPERATION) !== null,
                'password_reset_action' => ActionOutcome::of($rules->refusal($account)),
            ]];
        }, $students);
    }

    /**
     * Die heutigen Mitglieder einer Fachgruppe, der das Konto heute zugeordnet ist, je mit ihrer heutigen Klasse.
     *
     * @return array{on:string,teaching_group:array{id:string,name:string},students:list<array<string,mixed>>}
     * @throws CodedException `teaching_group_not_found` (404), auch ohne gueltige Zuordnung
     */
    public function teachingGroupStudents(string $accountId, string $teachingGroupId): array
    {
        $day = $this->today();
        $group = $this->allowed($accountId, TeachingAccessPolicy::TEACHING_GROUP_RESOURCE, $teachingGroupId, $day) ? $this->repository->teachingGroupRef($teachingGroupId) : null;
        if ($group === null) {
            throw new CodedException('teaching_group_not_found', 404, 'Die Fachgruppe gibt es nicht.');
        }
        $members = $this->repository->teachingGroupMembersOn($teachingGroupId, $day);
        $classes = $this->repository->classesOfStudentsOn(array_column($members, 'id'), $day);
        $students = array_map(static fn (array $s): array => $s + ['class' => $classes[$s['id']] ?? null], $members);
        return ['on' => $day, 'teaching_group' => $group, 'students' => $students];
    }

    private function allowed(string $accountId, string $type, string $id, string $day): bool
    {
        $policy = $this->policy ?? new TeachingAccessPolicy($this->repository);
        return $policy->allows($accountId, TeachingAccessPolicy::VIEW, new ResourceRef($type, $id), $day);
    }
}
