<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Eine Rolle der Schulinstanz, wie sie {@see RoleOverview} liest: Paket (Rolle, Rechte, Anzahl Konten) plus Merkmale der
 * Anwendung (Schutzstufe, MFA). Wildcard-Rollen tragen den aufgeloesten Katalog und `allPermissions`; `*` verlaesst die API nie.
 */
final class Role
{
    /** @param list<string> $permissions bei `allPermissions` der ganze Katalog */
    public function __construct(
        public readonly string $id,
        public readonly string $key,
        public readonly string $name,
        public readonly ?string $description,
        public readonly array $permissions,
        public readonly bool $allPermissions,
        public readonly bool $requiresMfa,
        public readonly RoleProtection $protection,
        public readonly int $accountCount,
    ) {
    }

    public function isSchuladmin(): bool
    {
        return $this->key === StandardRoles::SCHULADMIN;
    }

    public function isAdmin(): bool
    {
        return $this->key === StandardRoles::ADMIN;
    }

    /** Die Rolle Schueler/in schliesst jede weitere Rolle und jedes Einzelrecht aus (P6). */
    public function isStudent(): bool
    {
        return $this->key === StandardRoles::SCHUELER;
    }

    public function isWildcard(): bool
    {
        return $this->protection === RoleProtection::Wildcard;
    }

    public function has(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /**
     * Die Rolle als JSON der Rollenseite (`GET /api/roles`).
     *
     * @return array{id:string,key:string,name:string,description:?string,permissions:list<string>,all_permissions:bool,requires_mfa:bool,protection:string,account_count:int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'permissions' => $this->permissions,
            'all_permissions' => $this->allPermissions,
            'requires_mfa' => $this->requiresMfa,
            'protection' => $this->protection->value,
            'account_count' => $this->accountCount,
        ];
    }

    /**
     * Die Rolle in `roles` der Lesesicht eines Kontos ({@see AccountAccessView}).
     *
     * @return array{id:string,key:string,name:string,protection:string,requires_mfa:bool}
     */
    public function summary(): array
    {
        return ['id' => $this->id, 'key' => $this->key, 'name' => $this->name, 'protection' => $this->protection->value, 'requires_mfa' => $this->requiresMfa];
    }

    /** @return array{role:string,name:string} Kontext eines Audit-Eintrags zur Rolle */
    public function auditContext(): array
    {
        return ['role' => $this->key, 'name' => $this->name];
    }
}
