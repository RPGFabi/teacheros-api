<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln, wann ein Akteur eine Rolle bearbeiten, loeschen, ihr MFA-Merkmal aendern oder ihr ein Recht hinzufuegen darf
 * (ADR 0002 B4 und Nachtrag #11, Ticket #33): Schutzstufen (409), P2 (403) und das Recht `roles.manage` (403 `forbidden`).
 * Eine Quelle fuer die Ausfuehrung ({@see AccessAdministration}) und die Lesesicht ({@see RoleManagementView}:
 * gesperrte Aktion mit Begruendung), nach dem Muster von {@see RoleAssignmentRules}.
 *
 * Eine Instanz gilt fuer einen Akteur; Rechte und Rollen des Akteurs liest sie einmal frisch aus der Datenbank.
 */
final class RoleManagementRules
{
    private readonly ActorPermissions $actor;
    /** @var list<string> */
    private readonly array $heldRoleIds;

    /** @param string|null $actorId Konto des Akteurs; null = Betreiber (CLI), von P2 ausgenommen wie ein Wildcard-Konto */
    public function __construct(?string $actorId)
    {
        $this->actor = new ActorPermissions($actorId);
        $this->heldRoleIds = $actorId === null ? [] : PermissionCatalog::service()->getUserAccess($actorId)['role_ids'];
    }

    /** Warum der Akteur gar keine Rollen anlegen darf (Voraussetzung jeder Aktion), sonst null. */
    public function managementRefusal(): ?CodedException
    {
        return $this->actor->can(PermissionCatalog::ROLES_MANAGE)
            ? null
            : new CodedException('forbidden', 403, 'Dafür brauchen Sie das Recht „Rollen verwalten“.');
    }

    /**
     * Warum der Akteur diese Aktion an der Rolle nicht ausfuehren darf, sonst null.
     */
    public function refusal(Role $role, RoleManagementAction $action): ?CodedException
    {
        if (($refusal = $this->managementRefusal()) !== null) {
            return $refusal;
        }
        return match ($action) {
            RoleManagementAction::Edit => $this->editRefusal($role->protection),
            RoleManagementAction::Delete => $this->deleteRefusal($role),
            RoleManagementAction::SetMfa => $this->editRefusal($role->protection) ?? $this->mfaRefusal($role->protection),
        };
    }

    /**
     * Warum der Akteur dieses Recht der Rolle nicht hinzufuegen darf, sonst null. Ohne Wildcard (P2) nur ein selbst
     * besessenes Recht, und nie zu einer Rolle, die der Akteur selbst innehat. `$role` null = fuer eine neue Rolle.
     */
    public function addPermissionRefusal(?Role $role, string $permission): ?CodedException
    {
        if (($refusal = $this->managementRefusal()) !== null) {
            return $refusal;
        }
        if ($role !== null && ($refusal = $this->editRefusal($role->protection)) !== null) {
            return $refusal;
        }
        if (!$this->actor->isBoundByP2()) {
            return null;
        }
        if ($role !== null && in_array($role->id, $this->heldRoleIds, true)) {
            return new CodedException('self_escalation', 403, 'Eine Rolle, die Sie selbst innehaben, können Sie nicht erweitern.');
        }
        return $this->actor->can($permission)
            ? null
            : new CodedException('permission_not_held', 403, 'Sie können nur Rechte vergeben, die Sie selbst besitzen.');
    }

    private function editRefusal(RoleProtection $protection): ?CodedException
    {
        return !$protection->allowsEditing()
            ? new CodedException('role_protected', 409, 'Diese Rolle ist geschützt und lässt sich nicht bearbeiten.')
            : null;
    }

    private function mfaRefusal(RoleProtection $protection): ?CodedException
    {
        return $protection->isCustom()
            ? null
            : new CodedException('role_protected', 409, 'Das MFA-Merkmal einer Standardrolle ist fest.');
    }

    private function deleteRefusal(Role $role): ?CodedException
    {
        if (!$role->protection->isCustom()) {
            return new CodedException('role_protected', 409, 'Standardrollen lassen sich nicht löschen.');
        }
        return $role->accountCount > 0 ? new CodedException('role_in_use', 409, 'Die Rolle ist noch Konten zugewiesen.') : null;
    }
}
