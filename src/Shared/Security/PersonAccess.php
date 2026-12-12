<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Zugriff eines Kontos auf die Daten "seiner" Person (Ticket #99, ADR 0009; Grundlage fuer #30): Rolle und Verknuepfung sind
 * unabhaengig. Die Verknuepfung vergibt keine Rolle und kein Recht, und ein Recht aus der Rolle gilt fuer eine Person nur, wenn das
 * Konto mit ihr verknuepft ist. Es braucht beides. Deaktivierte Konten haben keinen Zugriff. Die Zuordnung von Erziehungsberechtigten
 * zu ihren Kindern kommt mit dem Folgeticket als weitere Verknuepfung hinzu.
 */
final class PersonAccess
{
    public function __construct(private readonly AccountRepository $accounts = new AccountRepository())
    {
    }

    /** Darf das Konto $accountId das Recht $permission an der Person $personId ausueben, weil es zu ihr gehoert? */
    public function allows(string $accountId, string $personId, string $permission): bool
    {
        $account = $this->accounts->findByPublicUserId($accountId);
        if ($account === null || $account->status === AccountStatus::Inactive || $account->personId !== $personId) {
            return false;
        }
        return PermissionCatalog::service()->can($accountId, $permission);
    }
}
