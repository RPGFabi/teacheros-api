<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\AuthService\AuthServiceUnavailableException;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\PasswordResetCall;
use TeacherOS\Shared\Security\PasswordResetRules;

/**
 * Verwalteter Passwort-Reset per Einmal-Code fuer aktive Konten ohne E-Mail (Ticket #30). Regeln: {@see PasswordResetRules}.
 *
 * Ablauf (fail-closed):
 * 1. In einer Transaktion mit gesperrter Kontozeile: Sitzungsgrenze auf jetzt, offener Aufruf `reset_password` ({@see PasswordResetCall})
 *    und der Audit-Eintrag `account.password_reset`. Ab hier lehnt die API jedes Token des Kontos ab, auch neu ausgestellte.
 * 2. Nach dem Commit der Aufruf an den Anmeldedienst (Passwortsperre, Widerruf, Code in seiner eigenen Transaktion).
 * 3. Nur bei bestaetigtem Erfolg: offener Aufruf entfernt, Sitzungsgrenze erneut auf jetzt (Tokens aus der Zwischenzeit bleiben ungueltig),
 *    Audit `account.password_reset_code_issued`, und der Code geht einmalig an den Aufrufer (Karte). Gespeichert wird er nirgends.
 *
 * Scheitert Schritt 2 (Ausfall, Zeitueberschreitung, verlorene Antwort oder Ablehnung), bleibt der Aufruf offen und der Zugriff gesperrt;
 * die Lesesichten zeigen "Reset unvollstaendig". Ein erneuter Aufruf derselben Methode setzt ihn fort und stellt einen neuen Code aus
 * (alle frueheren werden ungueltig); ebenso bei verlorener Karte. Automatisch nachgeholt wird nichts.
 */
final class PasswordResets
{
    public function __construct(
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly AuthServiceClient $authService = new AuthServiceClient(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * @throws CodedException die Ablehnung der Regeln ({@see PasswordResetRules}), `account_not_found` (404), oder
     *                        `password_reset_incomplete` (502: Anmeldedienst nicht erreichbar; 409: vom Dienst abgelehnt, `rejection_code` in den Details)
     */
    public function issue(Actor $actor, string $accountId): PasswordResetCard
    {
        $rules = new PasswordResetRules($actor->accountId, $this->clock);
        $this->inTransaction(function () use ($actor, $accountId, $rules): void {
            $account = $this->accounts->lock($accountId);
            if (($refusal = $rules->refusal($account)) !== null) {
                throw $refusal;
            }
            $continued = $account->openCall(PasswordResetCall::OPERATION) !== null;
            $this->accounts->revokeSessions($accountId);
            $this->accounts->addOpenCall($accountId, PasswordResetCall::OPERATION);
            $this->audit->record($actor, AuditLog::ACCOUNT_PASSWORD_RESET, 'account', $accountId, ['continued' => $continued]);
        });

        try {
            $answer = $this->authService->issuePasswordResetCode($accountId);
        } catch (AuthServiceUnavailableException) {
            throw new CodedException('password_reset_incomplete', 502, 'Der Passwort-Reset ist unvollständig: Der Anmeldedienst hat ihn nicht bestätigt. Der Zugang bleibt gesperrt, bis Sie den Reset fortsetzen.');
        } catch (CodedException $e) {
            $this->inTransaction(function () use ($accountId, $e): void {
                $this->accounts->lock($accountId);
                $this->accounts->rejectOpenCall($accountId, PasswordResetCall::OPERATION, $e->errorCode);
            });
            throw new CodedException('password_reset_incomplete', 409, 'Der Passwort-Reset ist unvollständig: Der Anmeldedienst hat ihn abgelehnt (' . $e->getMessage() . '). Der Zugang bleibt gesperrt.', ['rejection_code' => $e->errorCode]);
        }

        $loginName = '';
        $personId = null;
        $this->inTransaction(function () use ($actor, $accountId, $answer, &$loginName, &$personId): void {
            $account = $this->accounts->lock($accountId);
            $this->accounts->removeOpenCall($accountId, PasswordResetCall::OPERATION);
            $this->accounts->revokeSessions($accountId);
            $this->audit->record($actor, AuditLog::ACCOUNT_PASSWORD_RESET_CODE_ISSUED, 'account', $accountId, ['expires_at' => $answer->expiresAt]);
            $loginName = $account->loginName;
            $personId = $account->personId;
        });

        return new PasswordResetCard($accountId, $loginName, $answer->code, $answer->expiresAt, $personId);
    }

    /** @param callable(): void $work */
    private function inTransaction(callable $work): void
    {
        $pdo = DB::getInstance();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Der Aufruf an den Anmeldedienst folgt erst, wenn die lokale Wirkung festgeschrieben ist.');
        }
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
