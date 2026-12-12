<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Wer ein Konto auf eine andere Person umhaengen darf (Ticket #99, ADR 0009), in dieser Reihenfolge: das Recht
 * `accounts.link_person`; nie am eigenen Konto; das Schuladmin-Konto hat keine Person und laesst sich nicht verknuepfen; Admin-Konten
 * haengt nur der Schuladmin um ({@see AdminProtection}). Beim Einladen genuegt das Einladungsrecht, dort gelten diese Regeln nicht.
 */
final class AccountPersonRules
{
    public function __construct(private readonly AccountRepository $accounts = new AccountRepository())
    {
    }

    /** Warum der Betrachter dieses Konto nicht umhaengen darf, sonst null ($viewerId null: der Betreiber). */
    public function refusal(?string $viewerId, Account $account): ?CodedException
    {
        if ($viewerId !== null && !PermissionCatalog::service()->can($viewerId, PermissionCatalog::ACCOUNTS_LINK_PERSON)) {
            return new CodedException('forbidden', 403, 'Dafür fehlt Ihnen das Recht, Konten mit Personen zu verknüpfen.');
        }
        if ($viewerId !== null && $viewerId === $account->publicUserId) {
            return new CodedException('self_person_change', 403, 'Ihr eigenes Konto können Sie nicht auf eine andere Person umhängen.');
        }
        if ($this->accounts->hasRole($account->publicUserId, StandardRoles::SCHULADMIN)) {
            return new CodedException('schuladmin_protected', 409, 'Das Schuladmin-Konto ist ein technisches Konto ohne Person und lässt sich nicht verknüpfen.');
        }
        if (
            $viewerId !== null
            && $this->accounts->hasRole($account->publicUserId, StandardRoles::ADMIN)
            && !$this->accounts->hasRole($viewerId, StandardRoles::SCHULADMIN)
        ) {
            return new CodedException('schuladmin_required', 403, 'Konten mit der Rolle Admin hängt nur der Schuladmin auf eine andere Person um.');
        }
        return null;
    }
}
