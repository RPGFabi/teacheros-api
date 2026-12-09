<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Modules\Students\StudentLeaveHandler;
use TeacherOS\Shared\Assignments\AssignmentRepository;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;

/**
 * Klassenmitgliedschaften beim Austritt (Ticket #75, GLOSSARY.md: Austritt): Laufende und kommende Mitgliedschaften, die ueber
 * den Stichtag hinaus gelten, enden am Stichtag; solche, die erst nach dem Stichtag beginnen, haben nie gegolten und werden
 * geloescht. Eine offene Mitgliedschaft, deren Schuljahr schon vor dem Stichtag endet, bekommt ihr Schuljahresende als festes
 * Ende, damit sie bei einem spaeter verlaengerten Schuljahr nicht ueber den Stichtag hinauswaechst. Beendete Mitgliedschaften
 * bleiben unberuehrt. Je Mitgliedschaft ein Audit-Eintrag `class_membership.ended` bzw. `class_membership.deleted` mit
 * `cause` = `student.left`.
 */
final class ClassMembershipsLeaveHandler implements StudentLeaveHandler
{
    private readonly AssignmentRepository $assignments;

    public function __construct(
        private readonly ClassMembershipRepository $repository = new ClassMembershipRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
        $this->assignments = new AssignmentRepository(ClassMembershipKind::get());
    }

    public function onLeave(Actor $actor, string $studentId, string $lastDay, string $today): void
    {
        foreach ($this->repository->lockOfStudentForLeave($studentId) as $row) {
            $validity = new Validity($row['valid_from'], $row['valid_until']);
            $context = ['class_id' => $row['class_id'], 'student_id' => $studentId, 'cause' => AuditLog::STUDENT_LEFT];
            if ($validity->validFrom > $lastDay) {
                $this->assignments->delete($row['id']);
                $this->audit->record($actor, AuditLog::CLASS_MEMBERSHIP_DELETED, 'class_membership', $row['id'], $context + $validity->toArray());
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
            $this->audit->record($actor, AuditLog::CLASS_MEMBERSHIP_ENDED, 'class_membership', $row['id'], $context + $ended->toArray());
        }
    }
}
