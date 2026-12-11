<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln, wann ein Akteur ein Konto deaktivieren darf (ADR 0002 B2 und Nachtrag #12). Eine Quelle fuer die
 * Ausfuehrung ({@see AccessAdministration::deactivateAccount()}) und die Lesesicht ({@see AccountAccessView}:
 * gesperrte Aktion mit Begruendung). Pruefreihenfolge: der gemeinsame Kern {@see AccountActionRules}, danach der Status (409).
 *
 * Eine Instanz gilt fuer einen Akteur; Rechte liest sie frisch aus der Datenbank.
 */
final class AccountDeactivationRules
{
    private readonly AccountActionRules $common;

    /** @param string|null $actorId Konto des Akteurs; null = Betreiber (CLI), von P2 ausgenommen wie ein Wildcard-Konto */
    public function __construct(?string $actorId)
    {
        $this->common = new AccountActionRules($actorId, AccountAction::Deactivate);
    }

    public function refusal(Account $target): ?CodedException
    {
        if (($refusal = $this->common->refusal($target)) !== null) {
            return $refusal;
        }
        return $target->isActive()
            ? null
            : new CodedException('account_not_active', 409, 'Nur aktive Konten lassen sich deaktivieren.');
    }
}
