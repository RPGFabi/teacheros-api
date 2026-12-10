<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\Students\StudentLeaveHandler;
use TeacherOS\Shared\Assignments\AssignmentRepository;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;

/**
 * Fachgruppenmitgliedschaften beim Austritt (Tickets #74, #75; GLOSSARY.md: Austritt), wie die Klassenmitgliedschaften
 * (`ClassMembershipsLeaveHandler`): Laufende und kommende Mitgliedschaften, die ueber den Stichtag hinaus gelten, enden am Stichtag;
 * solche, die erst nach dem Stichtag beginnen, haben nie gegolten und werden geloescht. Eine offene Mitgliedschaft, deren Schuljahr
 * schon vor dem Stichtag endet, bekommt ihr Schuljahresende als festes Ende. Beendete Mitgliedschaften bleiben unberuehrt. Je
 * Mitgliedschaft ein Audit-Eintrag `teaching_group_membership.ended` bzw. `.deleted` mit `cause` = `student.left`.
 */
final class TeachingGroupMembershipsLeaveHandler implements StudentLeaveHandler
{
    private readonly AssignmentRepository $assignments;

    public function __construct(
        private readonly TeachingGroupMembershipRepository $repository = new TeachingGroupMembershipRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
        $this->assignments = new AssignmentRepository(TeachingGroupMembershipKind::get());
    }

    public function onLeave(Actor $actor, string $studentId, string $lastDay, string $today): void
    {
        foreach ($this->repository->lockOfStudentForLeave($studentId) as $row) {
            $validity = new Validity($row['valid_from'], $row['valid_until']);
            $context = ['teaching_group_id' => $row['teaching_group_id'], 'student_id' => $studentId, 'cause' => AuditLog::STUDENT_LEFT];
            if ($validity->validFrom > $lastDay) {
                $this->assignments->delete($row['id']);
                $this->audit->record($actor, AuditLog::TEACHING_GROUP_MEMBERSHIP_DELETED, 'teaching_group_membership', $row['id'], $context + $validity->toArray());
                continue;
            }
            $currentLast = $validity->validUntil === null ? $row['year_ends_on'] : Validity::previousDay($validity->validUntil);
            if ($currentLast < $today) {
                continue;
            }
            $newLast = min($currentLast, $lastDay);
            if ($newLast === $currentLast && $validity->validUntil !== null) {
                continue;
            }
            $ended = new Validity($validity->validFrom, Validity::nextDay($newLast));
            $this->assignments->updateUntil($row['id'], (string) $ended->validUntil);
            $this->audit->record($actor, AuditLog::TEACHING_GROUP_MEMBERSHIP_ENDED, 'teaching_group_membership', $row['id'], $context + $ended->toArray());
        }
    }
}
