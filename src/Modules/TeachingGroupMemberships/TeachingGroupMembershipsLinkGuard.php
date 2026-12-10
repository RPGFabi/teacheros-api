<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\TeachingGroups\TeachingGroupLinkGuard;
use TeacherOS\Shared\Assignments\AssignmentRepository;

/**
 * Verknuepfung der Fachgruppenmitgliedschaft an der Fachgruppe (Ticket #74; GLOSSARY.md: Archivierung): Eine Fachgruppe, der je
 * jemand angehoerte (auch beendet oder kuenftig), gilt als verknuepft, wird also nicht geloescht, sondern archiviert. Der
 * Fremdschluessel `teaching_group_memberships.teaching_group_id` sichert dasselbe auf der Datenbank ab; diese Pruefung liefert
 * vorher `teaching_group_linked`.
 */
final class TeachingGroupMembershipsLinkGuard implements TeachingGroupLinkGuard
{
    private readonly AssignmentRepository $repository;

    public function __construct(?AssignmentRepository $repository = null)
    {
        $this->repository = $repository ?? new AssignmentRepository(TeachingGroupMembershipKind::get());
    }

    public function label(): string
    {
        return 'Fachgruppenmitgliedschaft';
    }

    public function isLinked(string $id): bool
    {
        return $this->repository->parentHasAssignments($id);
    }
}
