<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Permissions\PermissionStore;

/**
 * Lesesicht auf die Rollen der Schulinstanz ({@see Role}): Paket (Rolle, Rechte, Anzahl Konten) plus
 * Merkmale der Anwendung (Schutzstufe, MFA). Wildcard-Rollen erscheinen als "alle Rechte";
 * `*` verlaesst die API nie.
 */
final class RoleOverview
{
    public function __construct(private readonly RoleSettingsRepository $settings = new RoleSettingsRepository())
    {
    }

    /**
     * Standardrollen in fester Reihenfolge, danach eigene Rollen nach Name.
     *
     * @return list<Role>
     */
    public function list(): array
    {
        $settings = $this->settings->all();
        $roles = [];
        foreach (PermissionCatalog::service()->listRoles() as $role) {
            $own = $settings[$role['id']] ?? throw new \LogicException("Die Rolle {$role['id']} hat keine Merkmale in role_settings.");
            $all = in_array(PermissionStore::WILDCARD_PERMISSION, $role['permissions'], true);
            $roles[] = new Role(
                id: $role['id'],
                key: $role['role_key'],
                name: $role['name'],
                description: $role['description'],
                permissions: $all ? PermissionCatalog::all() : array_values($role['permissions']),
                allPermissions: $all,
                requiresMfa: $own['requires_mfa'],
                protection: $own['protection'],
                accountCount: $role['user_count'],
            );
        }
        usort($roles, static fn (Role $a, Role $b) => [StandardRoles::position($a->key), $a->name] <=> [StandardRoles::position($b->key), $b->name]);
        return $roles;
    }

    /** @return array<string,Role> die Rollen von {@see self::list()} nach Rollen-ID, in derselben Reihenfolge */
    public function byId(): array
    {
        $byId = [];
        foreach ($this->list() as $role) {
            $byId[$role->id] = $role;
        }
        return $byId;
    }

    public function find(string $roleId): ?Role
    {
        return $this->byId()[$roleId] ?? null;
    }
}
