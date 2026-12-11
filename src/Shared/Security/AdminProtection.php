<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Sonderregel zu Schuladmin und Admin (ADR 0002, Nachtrag #98), an EINER Stelle fuer Rollen, Aktionen am Konto und Einladungen:
 * - Die Rolle Schuladmin vergibt und entzieht niemand ueber die Verwaltung, und das Schuladmin-Konto laesst sich dort nicht sperren,
 *   zuruecksetzen oder neu einladen (409 `schuladmin_protected`); dafuer gibt es nur die CLI.
 * - Die Rolle Admin und Konten mit ihr aendert nur der Schuladmin (403 `schuladmin_required`).
 *
 * Sie haengt an den Rollen selbst, nie an Rechten: ein Admin hat alle Rechte (P2 haelt ihn nicht auf), und weder eine eigene Rolle
 * mit allen Rechten noch Einzelrechte machen jemanden zum Schuladmin. Der Betreiber (CLI) gilt als Schuladmin.
 */
final class AdminProtection
{
    public function __construct(
        private readonly ActorPermissions $actor,
        private readonly AccountRepository $accounts = new AccountRepository(),
    ) {
    }

    /** Warum der Akteur diese Rolle weder vergeben noch entziehen darf, sonst null. */
    public function roleRefusal(Role $role): ?CodedException
    {
        return match (true) {
            $role->isSchuladmin() => self::protected('Die Rolle Schuladmin lässt sich hier weder vergeben noch entziehen. Es gibt genau ein Schuladmin-Konto; der Betreiber richtet es auf dem Server ein.'),
            $role->isAdmin() && !$this->actorIsSchuladmin() => self::schuladminOnly('Die Rolle Admin vergibt und entzieht nur der Schuladmin.'),
            default => null,
        };
    }

    /** Warum der Akteur dieses Konto weder sperren, reaktivieren, zuruecksetzen noch neu einladen darf, sonst null. */
    public function accountRefusal(string $accountId): ?CodedException
    {
        return match (true) {
            $this->accounts->hasRole($accountId, StandardRoles::SCHULADMIN) => self::protected('Das Schuladmin-Konto lässt sich hier nicht ändern. Den Zugang stellt der Betreiber auf dem Server wieder her.'),
            $this->accounts->hasRole($accountId, StandardRoles::ADMIN) && !$this->actorIsSchuladmin() => self::schuladminOnly('Konten mit der Rolle Admin sperrt, reaktiviert, setzt zurück und lädt nur der Schuladmin neu ein.'),
            default => null,
        };
    }

    private function actorIsSchuladmin(): bool
    {
        return $this->actor->actorId === null || $this->accounts->hasRole($this->actor->actorId, StandardRoles::SCHULADMIN);
    }

    private static function protected(string $message): CodedException
    {
        return new CodedException('schuladmin_protected', 409, $message);
    }

    private static function schuladminOnly(string $message): CodedException
    {
        return new CodedException('schuladmin_required', 403, $message);
    }
}
