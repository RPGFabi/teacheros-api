<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Modules\Students\StudentLinkGuard;

/**
 * Verknuepfung der Klassenmitgliedschaft an der Schueler/in (Tickets #72, #73; GLOSSARY.md: Schueler/in): Wer je einer Klasse
 * angehoerte (auch beendet oder kuenftig), wird nicht endgueltig geloescht. Der Fremdschluessel `class_memberships.student_id`
 * sichert dasselbe auf der Datenbank ab; diese Pruefung liefert vorher `student_linked`.
 */
final class ClassMembershipsStudentLinkGuard implements StudentLinkGuard
{
    public function __construct(private readonly ClassMembershipRepository $repository = new ClassMembershipRepository())
    {
    }

    public function label(): string
    {
        return 'Klassenmitgliedschaft';
    }

    public function isLinked(string $id): bool
    {
        return $this->repository->studentHasMemberships($id);
    }
}
