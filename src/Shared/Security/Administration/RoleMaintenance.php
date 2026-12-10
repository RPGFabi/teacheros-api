<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security\Administration;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\MfaRequirement;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RoleChanges;
use TeacherOS\Shared\Security\RoleManagementAction;
use TeacherOS\Shared\Security\RoleManagementRules;
use TeacherOS\Shared\Security\RoleOverview;
use TeacherOS\Shared\Security\RoleProtection;
use TeacherOS\Shared\Security\RoleSettingsRepository;

/**
 * Rollenpflege (Ticket #33): Rollen anlegen, bearbeiten, loeschen. Regeln: {@see RoleManagementRules}.
 * Nur ueber {@see \TeacherOS\Shared\Security\AccessAdministration} aufrufen.
 *
 * @internal
 */
final class RoleMaintenance
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly RoleSettingsRepository $settings,
        private readonly AdministrationTransaction $transaction,
    ) {
    }

    /**
     * @param list<string> $permissions bereits gegen den Katalog geprueft
     * @return string Rollen-ID
     */
    public function create(Actor $actor, string $name, ?string $description, array $permissions, bool $requiresMfa): string
    {
        return $this->transaction->run(function () use ($actor, $name, $description, $permissions, $requiresMfa): string {
            $rules = new RoleManagementRules($actor->accountId);
            foreach ($permissions as $permission) {
                AdministrationTransaction::refuse($rules->addPermissionRefusal(null, $permission));
            }
            $role = PermissionCatalog::service()->createRole('r_' . bin2hex(random_bytes(8)), $name, $description, $permissions);
            $this->settings->registerIfMissing($role['id'], RoleProtection::Custom, $requiresMfa);
            $this->audit->record($actor, AuditLog::ROLE_CREATED, 'role', $role['id'], ['role' => $role['role_key'], 'name' => $role['name']]);
            return $role['id'];
        });
    }

    public function update(Actor $actor, string $roleId, RoleChanges $changes): void
    {
        $this->transaction->run(function () use ($actor, $roleId, $changes): void {
            AdministrationTransaction::lockRole($roleId);
            $role = (new RoleOverview())->find($roleId) ?? throw new \LogicException("Die gesperrte Rolle $roleId fehlt in der Rollenliste.");
            $rules = new RoleManagementRules($actor->accountId);

            AdministrationTransaction::refuse($rules->refusal($role, RoleManagementAction::Edit));
            $mfaChanges = $changes->requiresMfa !== null && $changes->requiresMfa !== $role->requiresMfa;
            if ($mfaChanges) {
                AdministrationTransaction::refuse($rules->refusal($role, RoleManagementAction::SetMfa));
            }

            $added = $changes->permissions === null ? [] : array_values(array_diff($changes->permissions, $role->permissions));
            $removed = $changes->permissions === null ? [] : array_values(array_diff($role->permissions, $changes->permissions));
            foreach ($added as $permission) {
                AdministrationTransaction::refuse($rules->addPermissionRefusal($role, $permission));
            }

            $name = $changes->name ?? $role->name;
            $description = $changes->changesDescription ? $changes->description : $role->description;
            $descriptionChanged = $changes->changesDescription && trim((string) $description) !== (string) $role->description;
            $renamed = trim($name) !== $role->name;
            if (!$renamed && !$descriptionChanged && $added === [] && $removed === [] && !$mfaChanges) {
                return;
            }

            $updated = PermissionCatalog::service()->updateRole($roleId, $name, $description, $changes->permissions);
            if ($mfaChanges) {
                $this->settings->setRequiresMfa($roleId, (bool) $changes->requiresMfa);
                MfaRequirement::recomputeFor($this->accountsWithRole($roleId));
            }

            $context = ['role' => $updated['role_key'], 'name' => $updated['name']];
            if ($renamed) {
                $context['old_name'] = $role->name;
            }
            if ($descriptionChanged) {
                $context['description_changed'] = true;
            }
            if ($added !== []) {
                $context['added'] = implode(',', $added);
            }
            if ($removed !== []) {
                $context['removed'] = implode(',', $removed);
            }
            if ($mfaChanges) {
                $context['requires_mfa'] = (bool) $changes->requiresMfa;
            }
            $this->audit->record($actor, AuditLog::ROLE_UPDATED, 'role', $roleId, $context);
        });
    }

    public function delete(Actor $actor, string $roleId): void
    {
        $this->transaction->run(function () use ($actor, $roleId): void {
            // Die Sperre auf der Rollenzeile haelt auch gleichzeitige Zuweisungen (Fremdschluessel) bis zum Ende auf.
            AdministrationTransaction::lockRole($roleId);
            $role = (new RoleOverview())->find($roleId) ?? throw new \LogicException("Die gesperrte Rolle $roleId fehlt in der Rollenliste.");
            AdministrationTransaction::refuse((new RoleManagementRules($actor->accountId))->refusal($role, RoleManagementAction::Delete));
            PermissionCatalog::service()->deleteRole($roleId);
            $this->audit->record($actor, AuditLog::ROLE_DELETED, 'role', $roleId, $role->auditContext());
        });
    }

    /** @return list<string> */
    private function accountsWithRole(string $roleId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `user_uuid` FROM `permission_user_roles` WHERE `role_id` = :id');
        $stmt->execute(['id' => $roleId]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
