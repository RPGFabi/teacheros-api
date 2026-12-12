<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security\Administration;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\MfaRequirement;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RoleAssignmentAction;
use TeacherOS\Shared\Security\RoleAssignmentRules;
use TeacherOS\Shared\Security\RoleOverview;
use TeacherOS\Shared\Security\SchuladminAccount;
use TeacherOS\Shared\Security\StandardRoles;

/**
 * Zuweisung von Rollen an Konten (Tickets #34, #98): die Rolle des Schuladmin-Kontos (nur CLI), einzeln vergeben und entziehen,
 * alles entziehen. Regeln: {@see RoleAssignmentRules}, {@see SchuladminAccount}.
 * Nur ueber {@see \TeacherOS\Shared\Security\AccessAdministration} aufrufen.
 *
 * @internal
 */
final class RoleAssignments
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly AdministrationTransaction $transaction,
    ) {
    }

    public function grantSchuladmin(string $publicUserId, Actor $actor): void
    {
        $this->transaction->run(function () use ($publicUserId, $actor): void {
            SchuladminAccount::lockMutex();
            $holders = (new SchuladminAccount())->ids();
            if (in_array($publicUserId, $holders, true)) {
                return;
            }
            if ($holders !== []) {
                throw new CodedException('admin_exists', 409, 'Es gibt schon ein Schuladmin-Konto.');
            }
            $service = PermissionCatalog::service();
            $service->assignRole($publicUserId, $service->ensureSystemRole(StandardRoles::SCHULADMIN, 'Schuladmin'));
            MfaRequirement::recomputeFor([$publicUserId]);
            $this->audit->record($actor, AuditLog::ROLE_ASSIGNED, 'account', $publicUserId, ['role' => StandardRoles::SCHULADMIN, 'name' => 'Schuladmin']);
        });
    }

    public function revokeAll(string $publicUserId, Actor $actor): void
    {
        $this->transaction->run(function () use ($publicUserId, $actor): void {
            SchuladminAccount::lockMutex();
            $service = PermissionCatalog::service();
            $access = $service->getUserAccess($publicUserId);
            if ($access['role_ids'] === [] && $access['overrides'] === []) {
                return;
            }
            $roles = (new RoleOverview())->byId();
            $service->setUserAccess($publicUserId, [], []);
            MfaRequirement::recomputeFor([$publicUserId]);
            foreach ($access['role_ids'] as $roleId) {
                $this->audit->record($actor, AuditLog::ROLE_REVOKED, 'account', $publicUserId, $roles[$roleId]->auditContext());
            }
            foreach ($access['overrides'] as $permission => $mode) {
                $this->audit->record($actor, AuditLog::PERMISSION_OVERRIDE_CLEARED, 'account', $publicUserId, ['permission' => $permission, 'mode' => $mode]);
            }
        });
    }

    public function change(Actor $actor, string $targetId, string $roleId, RoleAssignmentAction $action): void
    {
        $this->transaction->run(function () use ($actor, $targetId, $roleId, $action): void {
            // Die Reihenfolge Rolle, dann Zielkonto gilt fuer Vergeben und Entziehen, damit sich zwei Verwalter nicht gegenseitig verklemmen.
            AdministrationTransaction::lockRole($roleId);
            // Sperre auf dem Zielkonto: gleichzeitige Aenderungen desselben Kontos laufen nacheinander.
            (new AccountRepository())->lock($targetId);
            $roles = (new RoleOverview())->byId();
            $role = $roles[$roleId];

            AdministrationTransaction::refuse((new RoleAssignmentRules($actor->accountId, $roles))->refusal($targetId, $role, $action));

            $service = PermissionCatalog::service();
            $access = $service->getUserAccess($targetId);
            $held = in_array($roleId, $access['role_ids'], true);
            if ($held === $action->grantsRole()) {
                return;
            }
            match ($action) {
                RoleAssignmentAction::Assign => $service->assignRole($targetId, $roleId),
                RoleAssignmentAction::Revoke => $service->setUserAccess($targetId, array_values(array_diff($access['role_ids'], [$roleId])), $access['overrides']),
            };
            MfaRequirement::recomputeFor([$targetId]);
            $this->audit->record($actor, $action->auditAction(), 'account', $targetId, $role->auditContext());
        });
    }
}
