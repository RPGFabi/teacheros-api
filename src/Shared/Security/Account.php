<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

final class Account
{
    public function __construct(
        public readonly string $publicUserId,
        public readonly AccountStatus $status,
        public readonly bool $mfaRequired,
        public readonly ?string $email = null,
        public readonly string $loginName = '',
        public readonly AccountLockState $lockState = new AccountLockState(),
        /** Die Person, zu der das Konto gehoert (Ticket #99, ADR 0009); null nur beim Schuladmin (und bei Konten aus Testaufbauten). */
        public readonly ?string $personId = null,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === AccountStatus::Active;
    }

    /** Der offene Aufruf $operation dieses Kontos oder null, wenn er nicht offen ist (Ticket #47). */
    public function openCall(string $operation): ?OpenCall
    {
        return $this->lockState->openCall($operation);
    }

    /** "Abgleich offen" der Sperre: ein deaktiviertes Konto, dessen Deaktivierung dem Anmeldedienst noch nicht gemeldet ist (Ticket #42). */
    public function awaitsLoginSync(): bool
    {
        return $this->status === AccountStatus::Inactive && $this->openCall(DisableLoginCall::OPERATION) !== null;
    }

    /** Ist ein Token, das um $issuedAt ausgestellt wurde, durch die Sitzungsgrenze widerrufen? Siehe {@see AccountLockState::revokes()}. */
    public function revokes(?int $issuedAt): bool
    {
        return $this->lockState->revokes($issuedAt);
    }
}
