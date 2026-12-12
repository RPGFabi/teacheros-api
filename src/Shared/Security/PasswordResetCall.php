<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\AuthService\AuthServiceClient;

/**
 * Der offene Aufruf eines verwalteten Passwort-Resets (Ticket #30): offen ab dem lokalen Festschreiben (Sitzungsgrenze, Audit), bis der
 * Anmeldedienst den Reset bestaetigt und einen Code ausgestellt hat. Solange sperrt er jedes Token des Kontos ({@see TokenBlockingCall});
 * auch eine verlorene Antwort gibt den Zugriff nicht frei. Nachgeholt wird er nie automatisch ({@see ManualOnlyCall}): nur die
 * Verwaltung setzt ihn ueber {@see \TeacherOS\Modules\Accounts\PasswordResets} fort und bekommt dabei einen neuen Code.
 */
final class PasswordResetCall implements TokenBlockingCall, ManualOnlyCall
{
    public const OPERATION = 'reset_password';

    public function operation(): string
    {
        return self::OPERATION;
    }

    /** Hinfaellig wird der Reset nie von selbst: erst der bestaetigte Code beendet ihn. */
    public function isObsolete(Account $account): bool
    {
        return false;
    }

    public function execute(Account $account, AuthServiceClient $authService): void
    {
        throw new \LogicException('Der Passwort-Reset wird nur gezielt von der Verwaltung fortgesetzt (PasswordResets).');
    }
}
