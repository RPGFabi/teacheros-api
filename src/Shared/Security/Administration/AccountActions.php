<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security\Administration;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\Security\Account;
use TeacherOS\Shared\Security\AccountAction;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\DisableLoginCall;
use TeacherOS\Shared\Security\InactiveReason;
use TeacherOS\Shared\Security\LastAdminGuard;
use TeacherOS\Shared\Security\OpenCalls;
use TeacherOS\Shared\Security\RevocationInitiator;
use TeacherOS\Shared\Security\SessionEndingCall;
use TeacherOS\Shared\Security\SessionRevocation;
use TeacherOS\Shared\Security\SessionTermination;

/**
 * Die Aktionen am Konto selbst ({@see AccountAction}): Sperren, Reaktivieren, Sitzungen beenden, TOTP zuruecksetzen und den
 * Abgleich wiederholen. Regeln liefert je Aktion {@see AccountAction::refusal()}.
 * Nur ueber {@see \TeacherOS\Shared\Security\AccessAdministration} aufrufen.
 *
 * @internal
 */
final class AccountActions
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly AdministrationTransaction $transaction,
    ) {
    }

    public function perform(Actor $actor, AccountAction $action, string $targetId, AuthServiceClient $authService): void
    {
        match ($action) {
            AccountAction::Deactivate => $this->deactivate($actor, $targetId, $authService),
            AccountAction::Reactivate => $this->reactivate($actor, $targetId, $authService),
            AccountAction::RevokeSessions => (new SessionRevocation($this->audit, new AccountRepository(), $authService))->revoke(
                $actor,
                $targetId,
                RevocationInitiator::Administration,
                precondition: static fn (Account $target) => $action->refusal($actor->accountId, $target),
            ),
            AccountAction::ResetTotp => (new SessionTermination($this->audit, new AccountRepository(), $authService))->terminate(
                $actor,
                $targetId,
                SessionEndingCall::RESET_TOTP,
                (string) $action->auditAction(),
                [],
                precondition: static fn (Account $target) => $action->refusal($actor->accountId, $target),
            ),
            AccountAction::ResyncLogin => $this->resync($actor, $targetId, $authService),
        };
    }

    private function deactivate(Actor $actor, string $targetId, AuthServiceClient $authService): void
    {
        $this->transaction->run(function () use ($actor, $targetId): void {
            LastAdminGuard::lockMutex();
            $target = (new AccountRepository())->lock($targetId);

            AdministrationTransaction::refuse(AccountAction::Deactivate->refusal($actor->accountId, $target, lockAdmins: true));

            (new AccountRepository())->deactivate($targetId, InactiveReason::AdminLocked);
            (new AccountRepository())->addOpenCall($targetId, DisableLoginCall::OPERATION);
            $this->audit->record($actor, (string) AccountAction::Deactivate->auditAction(), 'account', $targetId, ['reason' => InactiveReason::AdminLocked->value]);
        });
        (new OpenCalls($authService))->attempt($targetId);
    }

    private function reactivate(Actor $actor, string $targetId, AuthServiceClient $authService): void
    {
        $this->transaction->run(function () use ($actor, $targetId, $authService): void {
            $target = (new AccountRepository())->lock($targetId);

            AdministrationTransaction::refuse(AccountAction::Reactivate->refusal($actor->accountId, $target));

            $authService->enableLogin($targetId);

            (new AccountRepository())->reactivate($targetId);
            $this->audit->record($actor, (string) AccountAction::Reactivate->auditAction(), 'account', $targetId, []);
        });
    }

    /** Wie bisher prueft das Recht schon die Route; hier zur Sicherheit noch einmal, ohne Zielkonto (der Abgleich sperrt es selbst). */
    private function resync(Actor $actor, string $targetId, AuthServiceClient $authService): void
    {
        $target = (new AccountRepository())->findByPublicUserId($targetId);
        if ($target !== null) {
            AdministrationTransaction::refuse(AccountAction::ResyncLogin->refusal($actor->accountId, $target));
        }
        (new OpenCalls($authService))->resync($targetId);
    }
}
