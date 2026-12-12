<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Permissions\UserPermissionService;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln, wann ein Akteur einem Konto eine Rolle vergeben oder entziehen darf (ADR 0002 B4 und Nachtrag #11):
 * die Sonderregel zu Schuladmin und Admin ({@see AdminProtection}), P2 (symmetrisch, alles 403) und P6 samt "Schuladmin und Admin
 * ohne Einzelrechte" (409). Eine Quelle fuer die Ausfuehrung
 * ({@see AccessAdministration}) und die Lesesicht ({@see AccountAccessView}: gesperrte Aktion mit Begruendung).
 *
 * Eine Instanz gilt fuer einen Akteur und einen Stand der Rollenliste; Rechte liest sie frisch aus der Datenbank.
 */
final class RoleAssignmentRules
{
    private readonly ActorPermissions $actor;
    private readonly UserPermissionService $service;
    private readonly AdminProtection $protection;

    /**
     * @param string|null $actorId Konto des Akteurs; null = Betreiber (CLI), von P2 ausgenommen wie ein Wildcard-Konto
     * @param array<string,Role> $rolesById {@see RoleOverview::byId()}
     */
    public function __construct(?string $actorId, private readonly array $rolesById)
    {
        $this->service = PermissionCatalog::service();
        $this->actor = new ActorPermissions($actorId);
        $this->protection = new AdminProtection($this->actor);
    }

    /**
     * Warum der Akteur diese Rolle dem Konto nicht vergeben bzw. nicht entziehen darf, sonst null.
     * Vergeben einer schon vorhandenen Rolle ist kein Verstoss (es geschieht nichts).
     */
    public function refusal(string $targetId, Role $role, RoleAssignmentAction $action): ?CodedException
    {
        if (($refusal = $this->protection->roleRefusal($role)) !== null) {
            return $refusal;
        }
        $assign = $action->grantsRole();
        if ($this->actor->isBoundByP2()) {
            if ($assign && $this->actor->isSelf($targetId)) {
                return new CodedException('self_escalation', 403, 'Sie können sich selbst keine Rolle geben.');
            }
            if (!$this->actorHoldsAll($role)) {
                return new CodedException('permission_not_held', 403, 'Sie besitzen nicht alle Rechte dieser Rolle und dürfen sie deshalb weder vergeben noch entziehen.');
            }
        }
        return $assign ? $this->exclusivityRefusal($targetId, $role) : null;
    }

    private function actorHoldsAll(Role $role): bool
    {
        if ($role->allPermissions) {
            return false;
        }
        return $this->actor->canAll($role->permissions);
    }

    private function exclusivityRefusal(string $targetId, Role $role): ?CodedException
    {
        $access = $this->service->getUserAccess($targetId);
        if (in_array($role->id, $access['role_ids'], true)) {
            return null;
        }
        $student = new CodedException('student_role_exclusive', 409, 'Ein Konto mit der Rolle Schüler/in hat keine weitere Rolle und keine Einzelrechte.');

        if ($role->isStudent()) {
            return $access['role_ids'] !== [] || $access['overrides'] !== [] ? $student : null;
        }
        foreach ($access['role_ids'] as $heldId) {
            if (($this->rolesById[$heldId] ?? null)?->isStudent()) {
                return $student;
            }
        }
        if ($role->isWildcard() && $access['overrides'] !== []) {
            return new CodedException('admin_overrides_forbidden', 409, 'Konten mit Einzelrechten können nicht Admin werden. Setzen Sie die Einzelrechte zuerst zurück.');
        }
        return null;
    }
}
