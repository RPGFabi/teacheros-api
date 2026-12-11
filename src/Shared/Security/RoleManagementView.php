<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Lesesicht der Rollenseite (Ticket #32, Review #11): die Zeilen von {@see RoleOverview::list()} ergaenzt um das,
 * was der Betrachter damit tun darf. Je Rolle `actions` (bearbeiten, loeschen, MFA aendern) und `permission_actions`
 * (ein noch fehlendes Recht hinzufuegen), dazu `create` fuer eine neue Rolle. Jede Aktion nennt `allowed`, bei einem
 * Nein `code` und `reason` aus {@see RoleManagementRules}, derselben Quelle, die die Schreibwege pruefen.
 */
final class RoleManagementView
{
    public function __construct(private readonly RoleOverview $roles = new RoleOverview())
    {
    }

    /**
     * @param string|null $viewerId Betrachter; null = Betreiber
     * @return list<array<string,mixed>>
     */
    public function list(?string $viewerId): array
    {
        $rules = new RoleManagementRules($viewerId);
        return array_map(fn (Role $role) => $this->withActions($role, $rules), $this->roles->list());
    }

    /**
     * @param string|null $viewerId Betrachter; null = Betreiber
     * @return array<string,mixed>|null
     */
    public function find(string $roleId, ?string $viewerId): ?array
    {
        $role = $this->roles->find($roleId);
        return $role === null ? null : $this->withActions($role, new RoleManagementRules($viewerId));
    }

    /**
     * Anlegen einer neuen Rolle: darf der Betrachter das, und welche Rechte darf er ihr geben?
     *
     * @return array<string,mixed>
     */
    public function creation(?string $viewerId): array
    {
        $rules = new RoleManagementRules($viewerId);
        return ActionOutcome::of($rules->managementRefusal()) + [
            'permission_actions' => array_map(
                fn (array $entry) => ['permission' => $entry['key']] + ActionOutcome::of($rules->addPermissionRefusal(null, $entry['key'])),
                PermissionCatalog::entries(),
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function withActions(Role $role, RoleManagementRules $rules): array
    {
        $actions = [];
        foreach (RoleManagementAction::cases() as $action) {
            $actions[] = ['action' => $action->value] + ActionOutcome::of($rules->refusal($role, $action));
        }
        $permissionActions = [];
        foreach (PermissionCatalog::entries() as $entry) {
            if (!$role->has($entry['key'])) {
                $permissionActions[] = ['permission' => $entry['key']] + ActionOutcome::of($rules->addPermissionRefusal($role, $entry['key']));
            }
        }
        return $role->toArray() + ['actions' => $actions, 'permission_actions' => $permissionActions];
    }
}
