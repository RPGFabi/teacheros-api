<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Access\AccessPolicy;
use TeacherOS\Shared\Access\ResourceRef;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\StandardRoles;

/**
 * Die Policy des Inventars (Ticket #86, ADR 0002 B6, Source of Truth 17.17 Nr. 3): ob ein Konto einen Inventarbereich sieht
 * (`view`), aus ihm entnehmen darf (`withdraw`) oder seinen Inhalt pflegt (`manage_content`). Eine einzige Stelle fuer alle
 * Bereiche und alle Stufen; die Entnahme (Stufe 2) und die Buecher (Stufe 3) fragen hier, statt die Regeln zu wiederholen.
 *
 * - Verantwortliche des Bereichs sehen, entnehmen und pflegen immer.
 * - `teachers`: Konten mit der Standardrolle Lehrkraft (ADR 0007), zum Zeitpunkt der Anfrage ausgewertet; `selected`: die
 *   ausgewaehlten Konten des Bereichs; `managers`: sonst niemand.
 * - Entnehmen darf, wer die Entnahme-Einstellung erfuellt und den Bereich auch sieht.
 * - Das Recht `inventory.view` und ein Wildcard-Recht spielen hier keine Rolle: die Route prueft das Recht, diese Policy das
 *   Objekt. Ein Konto mit `inventory.manage` pflegt den Inhalt nur dort, wo es selbst verantwortlich ist.
 *
 * Zuordnungen haben hier keinen Tag (anders als im Unterrichtszugang), `$day` ist deshalb ohne Wirkung.
 */
final class InventoryAccessPolicy implements AccessPolicy
{
    public const VIEW = 'view';
    public const WITHDRAW = 'withdraw';
    public const MANAGE_CONTENT = 'manage_content';
    public const AREA_RESOURCE = 'inventory_area';

    public function __construct(
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
    ) {
    }

    public function allows(string $accountId, string $action, ResourceRef $resource, string $day): bool
    {
        return $resource->type === self::AREA_RESOURCE && ($this->actionsByArea($accountId)[$resource->id][$action] ?? false);
    }

    public function allowedIds(string $accountId, string $action, string $resourceType, string $day): array
    {
        if ($resourceType !== self::AREA_RESOURCE) {
            return [];
        }
        $ids = [];
        foreach ($this->actionsByArea($accountId) as $areaId => $actions) {
            if ($actions[$action] ?? false) {
                $ids[] = $areaId;
            }
        }
        return $ids;
    }

    /**
     * Was das Konto in jedem Bereich darf, in einem Durchgang (fuer Listen mit den Rechten je Bereich).
     *
     * @return array<string,array{view:bool,withdraw:bool,manage_content:bool}> nach Bereich
     */
    public function actionsByArea(string $accountId): array
    {
        $managed = array_flip($this->areas->areaIdsOfAccount('managers', $accountId));
        $selected = array_flip($this->areas->areaIdsOfAccount('selected', $accountId));
        $teacher = $this->accounts->isAssignableWithRole($accountId, StandardRoles::LEHRKRAFT);
        $actions = [];
        foreach ($this->areas->all() as $area) {
            $manager = isset($managed[$area->id]);
            $matches = static fn (string $scope): bool => match ($scope) {
                Area::TEACHERS => $teacher,
                Area::SELECTED => isset($selected[$area->id]),
                default => false,
            };
            $view = $manager || $matches($area->visibility);
            $actions[$area->id] = [
                self::VIEW => $view,
                self::WITHDRAW => $manager || ($view && $matches($area->withdrawal)),
                self::MANAGE_CONTENT => $manager,
            ];
        }
        return $actions;
    }
}
