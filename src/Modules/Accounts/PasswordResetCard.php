<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

/**
 * Ergebnis eines bestaetigten Passwort-Resets (Ticket #30): was auf die Reset-Karte gehoert. `code` gibt es nur in dieser einen Antwort;
 * er wird weder gespeichert noch protokolliert. `expiresAt` ist ISO 8601 (UTC), 72 Stunden ab Ausstellung.
 */
final class PasswordResetCard
{
    public function __construct(
        public readonly string $accountId,
        public readonly string $loginName,
        #[\SensitiveParameter] public readonly string $code,
        public readonly string $expiresAt,
        public readonly ?string $personId,
    ) {
    }
}
