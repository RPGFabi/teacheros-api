<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Aktionen am Konto selbst (`account_actions` der Lesesicht, Tickets #41 bis #43, #47 bis #49), an EINER Stelle beschrieben
 * (Review #12): Route ({@see self::path()}), Recht ({@see self::right()}), Regeln ({@see self::refusal()}), wann die Lesesicht sie
 * anbietet ({@see self::isOffered()}), Audit-Eintrag und die Texte der gemeinsamen Regeln ({@see AccountActionRules}). Ausgefuehrt
 * wird jede ueber {@see AccessAdministration::performAccountAction()}.
 *
 * Der Wert der Aktion ist ihr Name in `account_actions` und im Web; er muss nicht der Name des Rechts sein (die
 * TOTP-Zuruecksetzung heisst `reset_totp`, ihr Recht `accounts.reset_mfa`). Die Reihenfolge der Faelle ist die der Lesesicht.
 * Eine neue Aktion braucht hier einen Fall, eine Regelklasse und ihren Ablauf in {@see Administration\AccountActions}.
 */
enum AccountAction: string
{
    /** Konto deaktivieren (Ticket #41); danach der Abgleich mit dem Anmeldedienst (Ticket #42). */
    case Deactivate = 'deactivate';
    /** Sitzungswiderruf durch die Verwaltung (Ticket #48): beendet alle Sitzungen eines aktiven Kontos. */
    case RevokeSessions = 'revoke_sessions';
    /** TOTP-Zuruecksetzung durch die Verwaltung (Ticket #49): schliesst den Sitzungswiderruf ein; fuer aktive und deaktivierte Konten. */
    case ResetTotp = 'reset_totp';
    /** "Abgleich wiederholen" (Tickets #42, #47): holt alle offenen Aufrufe nach; braucht nur ein Konto-Recht, keine weiteren Regeln. */
    case ResyncLogin = 'resync_login';
    /** Konto reaktivieren (Ticket #43): zuerst `enable-login` beim Anmeldedienst, dann lokal `active`. */
    case Reactivate = 'reactivate';

    /** Letzter Teil der Route `POST /api/accounts/:id/<path>`. */
    public function path(): string
    {
        return str_replace('_', '-', $this->value);
    }

    /** Das Recht, das die Aktion verlangt (ohne `accounts.view`, das die Route zusaetzlich verlangt); null beim Abgleich: dort genuegt eines der Konto-Rechte. */
    public function right(): ?string
    {
        return match ($this) {
            self::Deactivate, self::Reactivate => PermissionCatalog::ACCOUNTS_DEACTIVATE,
            self::RevokeSessions => PermissionCatalog::ACCOUNTS_REVOKE_SESSIONS,
            self::ResetTotp => PermissionCatalog::ACCOUNTS_RESET_MFA,
            self::ResyncLogin => null,
        };
    }

    /**
     * Warum der Akteur die Aktion an $target nicht ausfuehren darf, sonst null; eine Quelle fuer Ausfuehrung und Lesesicht.
     *
     * @param string|null $actorId Konto des Akteurs; null = Betreiber (CLI)
     * @param bool $lockAdmins true beim Ausfuehren in der Transaktion (P3 sperrt den Kreis der Schuladmins); false in der Lesesicht
     */
    public function refusal(?string $actorId, Account $target, bool $lockAdmins = false): ?CodedException
    {
        return match ($this) {
            self::Deactivate => (new AccountDeactivationRules($actorId, $lockAdmins))->refusal($target),
            self::Reactivate => (new AccountReactivationRules($actorId))->refusal($target),
            self::RevokeSessions => (new AccountRevocationRules($actorId))->refusal($target),
            self::ResetTotp => (new AccountTotpResetRules($actorId))->refusal($target),
            self::ResyncLogin => (new AccountActionRules($actorId, $this))->rightRefusal(),
        };
    }

    /** Nennt die Lesesicht die Aktion fuer dieses Konto? Den Abgleich nur, solange ein Aufruf offen ist; das Reaktivieren nur bei deaktivierten Konten. */
    public function isOffered(Account $account): bool
    {
        return match ($this) {
            self::ResyncLogin => $account->lockState->hasOpenCalls(),
            self::Reactivate => $account->status === AccountStatus::Inactive,
            self::Deactivate, self::RevokeSessions, self::ResetTotp => true,
        };
    }

    /** Aktion des Audit-Eintrags ({@see AuditLog}); null beim Abgleich, der keinen schreibt. */
    public function auditAction(): ?string
    {
        return match ($this) {
            self::Deactivate => AuditLog::ACCOUNT_DEACTIVATED,
            self::Reactivate => AuditLog::ACCOUNT_REACTIVATED,
            self::RevokeSessions => AuditLog::ACCOUNT_SESSIONS_REVOKED,
            self::ResetTotp => AuditLog::ACCOUNT_TOTP_RESET,
            self::ResyncLogin => null,
        };
    }

    /** Fehlercode, wenn der Akteur die Aktion am eigenen Konto ausfuehren will; der Abgleich kennt ihn nicht. */
    public function selfCode(): string
    {
        return match ($this) {
            self::Deactivate => 'self_deactivation',
            self::Reactivate => 'self_reactivation',
            self::RevokeSessions => 'self_revocation',
            self::ResetTotp => 'self_totp_reset',
            self::ResyncLogin => throw new \LogicException('Der Abgleich kennt keine Regel gegen sich selbst.'),
        };
    }

    /** "Dafuer fehlt Ihnen das Recht, ...": die Taetigkeit im Infinitiv. */
    public function missingRightMessage(): string
    {
        return 'Dafür fehlt Ihnen das Recht, ' . match ($this) {
            self::Deactivate => 'Konten zu deaktivieren',
            self::Reactivate => 'Konten zu reaktivieren',
            self::RevokeSessions => 'die Sitzungen von Konten zu beenden',
            self::ResetTotp => 'das TOTP von Konten zurückzusetzen',
            self::ResyncLogin => 'den Abgleich mit dem Anmeldedienst zu wiederholen',
        } . '.';
    }

    /** Meldung beim Versuch am eigenen Konto ({@see self::selfCode()}). */
    public function selfMessage(): string
    {
        return match ($this) {
            self::Deactivate => 'Sie können sich nicht selbst deaktivieren.',
            self::Reactivate => 'Sie können sich nicht selbst reaktivieren.',
            self::RevokeSessions => 'Für die eigenen Sitzungen gibt es „Mein Konto“; die Verwaltung beendet nur die Sitzungen anderer.',
            self::ResetTotp => 'Sie können Ihr eigenes TOTP nicht über die Verwaltung zurücksetzen.',
            self::ResyncLogin => throw new \LogicException('Der Abgleich kennt keine Regel gegen sich selbst.'),
        };
    }

    /** Meldung, wenn P2 greift (der Akteur besitzt nicht alle Rechte des Zielkontos). */
    public function permissionNotHeldMessage(): string
    {
        return match ($this) {
            self::Deactivate => 'Sie besitzen nicht alle Rechte dieses Kontos und dürfen es deshalb nicht deaktivieren.',
            self::Reactivate => 'Sie besitzen nicht alle Rechte dieses Kontos und dürfen es deshalb nicht reaktivieren.',
            self::RevokeSessions => 'Sie besitzen nicht alle Rechte dieses Kontos und dürfen deshalb seine Sitzungen nicht beenden.',
            self::ResetTotp => 'Sie besitzen nicht alle Rechte dieses Kontos und dürfen deshalb sein TOTP nicht zurücksetzen.',
            self::ResyncLogin => throw new \LogicException('Der Abgleich kennt keine Regel P2.'),
        };
    }
}
