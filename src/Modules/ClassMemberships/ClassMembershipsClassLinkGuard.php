<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Modules\Classes\ClassLinkGuard;
use TeacherOS\Shared\Assignments\AssignmentRepository;

/**
 * Verknuepfung der Klassenmitgliedschaft an der Klasse (Tickets #57, #73; GLOSSARY.md: Archivierung): Eine Klasse, der je jemand
 * angehoerte (auch beendet oder kuenftig), gilt als verknuepft, wird also nicht geloescht, sondern archiviert. Der Fremdschluessel
 * `class_memberships.class_id` sichert dasselbe auf der Datenbank ab; diese Pruefung liefert vorher `class_linked`.
 */
final class ClassMembershipsClassLinkGuard implements ClassLinkGuard
{
    private readonly AssignmentRepository $repository;

    public function __construct(?AssignmentRepository $repository = null)
    {
        $this->repository = $repository ?? new AssignmentRepository(ClassMembershipKind::get());
    }

    public function label(): string
    {
        return 'Klassenmitgliedschaft';
    }

    public function isLinked(string $id): bool
    {
        return $this->repository->parentHasAssignments($id);
    }
}
