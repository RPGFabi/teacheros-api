<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Access\AccessPolicy;
use TeacherOS\Shared\Access\ResourceRef;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Der Zugang zu Inventarbereichen fuer die Dienste aller Stufen (Ticket #86): die Policy ({@see InventoryAccessPolicy}) mit der
 * Regel "kein Zugriff heisst 404". Wer einen Bereich nicht sehen darf, bekommt dieselbe Antwort wie bei einer unbekannten Kennung,
 * auch bei Objekten darin; wer ihn sieht, aber die Aktion nicht ausfuehren darf, bekommt 403. Listen filtern mit
 * {@see self::allowedAreaIds()}, bevor gezaehlt oder gesucht wird.
 */
final class AreaAccess
{
    public function __construct(
        private readonly AccessPolicy $policy = new InventoryAccessPolicy(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    public function can(string $accountId, string $action, string $areaId): bool
    {
        return $this->policy->allows($accountId, $action, new ResourceRef(InventoryAccessPolicy::AREA_RESOURCE, $areaId), $this->clock->today());
    }

    /**
     * Prueft die Aktion im Bereich: ohne Sicht auf den Bereich wirft `$notFound` (404, mit dem Code des angefragten Objekts), mit Sicht
     * aber ohne die Aktion `forbidden` (403).
     *
     * @throws CodedException
     */
    public function authorize(string $accountId, string $action, string $areaId, CodedException $notFound): void
    {
        if (!$this->can($accountId, InventoryAccessPolicy::VIEW, $areaId)) {
            throw $notFound;
        }
        if ($action !== InventoryAccessPolicy::VIEW && !$this->can($accountId, $action, $areaId)) {
            throw new CodedException('forbidden', 403, match ($action) {
                InventoryAccessPolicy::MANAGE_CONTENT => 'Das dürfen nur die Verantwortlichen des Inventarbereichs.',
                default => 'Das dürfen Sie in diesem Inventarbereich nicht.',
            });
        }
    }

    /** @return list<string> die Bereiche, in denen das Konto die Aktion ausfuehren darf */
    public function allowedAreaIds(string $accountId, string $action = InventoryAccessPolicy::VIEW): array
    {
        return $this->policy->allowedIds($accountId, $action, InventoryAccessPolicy::AREA_RESOURCE, $this->clock->today());
    }

    /** @return array<string,array{view:bool,withdraw:bool,manage_content:bool}> */
    public function actionsByArea(string $accountId): array
    {
        $policy = $this->policy;
        if ($policy instanceof InventoryAccessPolicy) {
            return $policy->actionsByArea($accountId);
        }
        $byArea = [];
        foreach ([InventoryAccessPolicy::VIEW, InventoryAccessPolicy::WITHDRAW, InventoryAccessPolicy::MANAGE_CONTENT] as $action) {
            foreach ($this->allowedAreaIds($accountId, $action) as $id) {
                $byArea[$id] ??= [InventoryAccessPolicy::VIEW => false, InventoryAccessPolicy::WITHDRAW => false, InventoryAccessPolicy::MANAGE_CONTENT => false];
                $byArea[$id][$action] = true;
            }
        }
        return $byArea;
    }
}
