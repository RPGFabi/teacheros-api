<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security\Administration;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\OverrideMode;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\PermissionOverrideAction;
use TeacherOS\Shared\Security\PermissionOverrideRules;
use TeacherOS\Shared\Security\RoleOverview;

/**
 * Einzelrechte (Ticket #36): gewaehren, entziehen, zuruecksetzen. Regeln: {@see PermissionOverrideRules}.
 * Nur ueber {@see \TeacherOS\Shared\Security\AccessAdministration} aufrufen.
 *
 * @internal
 */
final class PermissionOverrides
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly AdministrationTransaction $transaction,
    ) {
    }

    public function change(Actor $actor, string $targetId, string $permission, PermissionOverrideAction $action): void
    {
        $this->transaction->run(function () use ($actor, $targetId, $permission, $action): void {
            (new AccountRepository())->lock($targetId);
            AdministrationTransaction::refuse((new PermissionOverrideRules($actor->accountId, (new RoleOverview())->byId()))->refusal($targetId, $permission, $action));
            $service = PermissionCatalog::service();
            $access = $service->getUserAccess($targetId);
            $current = isset($access['overrides'][$permission]) ? OverrideMode::from($access['overrides'][$permission]) : null;
            $overrides = $access['overrides'];
            $mode = $action->resultingMode();
            if ($mode === null) {
                // Zuruecksetzen: im Audit steht der Modus, der zurueckgesetzt wurde.
                $mode = $current;
                unset($overrides[$permission]);
            } elseif ($current === $mode) {
                return;
            } else {
                $overrides[$permission] = $mode->value;
            }
            if ($mode === null) {
                return;
            }
            $service->setUserAccess($targetId, $access['role_ids'], $overrides);
            $this->audit->record($actor, $action->auditAction(), 'account', $targetId, ['permission' => $permission, 'mode' => $mode->value]);
        });
    }
}
