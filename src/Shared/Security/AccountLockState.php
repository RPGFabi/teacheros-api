<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Der Sperrzustand eines Kontos (ADR 0002 B2, Nachtraege #12 und #16): Sitzungsgrenze, seit wann und warum es deaktiviert ist,
 * und "Abgleich offen", also die dem Anmeldedienst noch nicht gemeldeten Aufrufe (Ticket #47).
 */
final class AccountLockState
{
    /**
     * @param int|null $sessionsValidAfter Unix-Zeit: Tokens mit `iat` bis einschliesslich dieser Zeit sind widerrufen (ADR 0002 B2); null = keine Grenze
     * @param int|null $inactiveSince Unix-Zeit der Deaktivierung
     * @param list<OpenCall> $openCalls die dem Anmeldedienst noch nicht gemeldeten Aufrufe, ungeordnet; die feste Reihenfolge kennt {@see OpenCalls}
     */
    public function __construct(
        public readonly ?int $sessionsValidAfter = null,
        public readonly ?int $inactiveSince = null,
        public readonly ?InactiveReason $inactiveReason = null,
        public readonly array $openCalls = [],
    ) {
    }

    /** Der offene Aufruf $operation oder null, wenn er nicht offen ist (Ticket #47). */
    public function openCall(string $operation): ?OpenCall
    {
        foreach ($this->openCalls as $call) {
            if ($call->operation === $operation) {
                return $call;
            }
        }
        return null;
    }

    public function hasOpenCalls(): bool
    {
        return $this->openCalls !== [];
    }

    /**
     * Ist ein Token, das um $issuedAt ausgestellt wurde, durch die Sitzungsgrenze widerrufen? Ohne `iat` fail-closed.
     * Gleichheit widerruft (`iat <= Grenze`): `iat` und Grenze haben Sekundenaufloesung, ein Token aus der Sekunde
     * der Deaktivierung kann vor ihr entstanden sein (ADR 0002 B2).
     */
    public function revokes(?int $issuedAt): bool
    {
        return $this->sessionsValidAfter !== null && ($issuedAt === null || $issuedAt <= $this->sessionsValidAfter);
    }
}
