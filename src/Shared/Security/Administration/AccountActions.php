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

    public function endLocalSessions(string $accountId): void
    {
        (new AccountRepository())->revokeSessions($accountId);
    }

    public function perform(Actor $actor, AccountAction $action, string $targetId, AuthServiceClient $authService, ?string $onlyOperation = null): void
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
                self::auditActionOf($action),
                [],
                precondition: static fn (Account $target) => $action->refusal($actor->accountId, $target),
            ),
            AccountAction::ResyncLogin => $this->resync($actor, $targetId, $authService, $onlyOperation),
        };
    }

    private function deactivate(Actor $actor, string $targetId, AuthServiceClient $authService): void
    {
        $this->transaction->run(function () use ($actor, $targetId): void {
            $target = (new AccountRepository())->lock($targetId);

            AdministrationTransaction::refuse(AccountAction::Deactivate->refusal($actor->accountId, $target));

            (new AccountRepository())->deactivate($targetId, InactiveReason::AdminLocked);
            (new AccountRepository())->addOpenCall($targetId, DisableLoginCall::OPERATION);
            $this->audit->record($actor, self::auditActionOf(AccountAction::Deactivate), 'account', $targetId, ['reason' => InactiveReason::AdminLocked->value]);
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
            $this->audit->record($actor, self::auditActionOf(AccountAction::Reactivate), 'account', $targetId, []);
        });
        (new \TeacherOS\Shared\Outbox\OutboxRepository())->clearIfResolved();
    }

    /** Aktion des Audit-Eintrags; fuer Aktionen ohne Audit-Eintrag (den Abgleich) ein Fehler statt eines leeren Eintrags. */
    private static function auditActionOf(AccountAction $action): string
    {
        return $action->auditAction() ?? throw new \LogicException("Die Aktion {$action->value} schreibt keinen Audit-Eintrag.");
    }

    /**
     * Wie bisher prueft das Recht schon die Route; hier zur Sicherheit noch einmal. Die Regeln des Abgleichs kennen nur das Recht,
     * aber {@see AccountAction::refusal()} verlangt ein Konto: ein fehlendes Konto (404 kommt vom Abgleich selbst) wird deshalb nicht
     * vorab mit 403 abgelehnt, sondern bleibt 404; der Abgleich sperrt das Konto selbst.
     */
    private function resync(Actor $actor, string $targetId, AuthServiceClient $authService, ?string $onlyOperation = null): void
    {
        $target = (new AccountRepository())->findByPublicUserId($targetId);
        if ($target !== null) {
            AdministrationTransaction::refuse(AccountAction::ResyncLogin->refusal($actor->accountId, $target));
        }
        (new OpenCalls($authService))->resync($targetId, $onlyOperation);
    }
}
