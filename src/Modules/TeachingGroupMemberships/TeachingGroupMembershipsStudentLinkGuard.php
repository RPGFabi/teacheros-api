<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\Students\StudentLinkGuard;

/**
 * Verknuepfung der Fachgruppenmitgliedschaft an der Schueler/in (Ticket #74; GLOSSARY.md: Schueler/in): Wer je einer Fachgruppe
 * angehoerte (auch beendet oder kuenftig), wird nicht endgueltig geloescht. Der Fremdschluessel
 * `teaching_group_memberships.student_id` sichert dasselbe auf der Datenbank ab; diese Pruefung liefert vorher `student_linked`.
 */
final class TeachingGroupMembershipsStudentLinkGuard implements StudentLinkGuard
{
    public function __construct(private readonly TeachingGroupMembershipRepository $repository = new TeachingGroupMembershipRepository())
    {
    }

    public function label(): string
    {
        return 'Fachgruppenmitgliedschaft';
    }

    public function isLinked(string $id): bool
    {
        return $this->repository->studentHasMemberships($id);
    }
}
