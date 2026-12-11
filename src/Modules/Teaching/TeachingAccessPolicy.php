<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use TeacherOS\Shared\Access\AccessPolicy;
use TeacherOS\Shared\Access\ResourceRef;

/**
 * Die Policy des Unterrichtszugangs (Ticket #20, GLOSSARY.md: Unterrichtszugang): eine Lehrkraft sieht eine Klasse, solange sie
 * sie am Tag leitet (Klassenleitung), und eine Fachgruppe, solange sie ihr am Tag zugeordnet ist (Lehrkraft-Zuordnung). Eine
 * Fachgruppe gibt nicht ihre Klassen frei, eine Klassenleitung nicht die Fachgruppen der Klasse. Einzige Aktion: `view`.
 */
final class TeachingAccessPolicy implements AccessPolicy
{
    public const VIEW = 'view';
    public const CLASS_RESOURCE = 'class';
    public const TEACHING_GROUP_RESOURCE = 'teaching_group';

    public function __construct(private readonly TeachingRepository $repository = new TeachingRepository())
    {
    }

    public function allows(string $accountId, string $action, ResourceRef $resource, string $day): bool
    {
        return in_array($resource->id, $this->allowedIds($accountId, $action, $resource->type, $day), true);
    }

    public function allowedIds(string $accountId, string $action, string $resourceType, string $day): array
    {
        if ($action !== self::VIEW) {
            return [];
        }
        return match ($resourceType) {
            self::CLASS_RESOURCE => $this->repository->ledClassIds($accountId, $day),
            self::TEACHING_GROUP_RESOURCE => $this->repository->assignedTeachingGroupIds($accountId, $day),
            default => [],
        };
    }
}
