<?php

declare(strict_types=1);

namespace TeacherOS\Shared\AuthService;

/**
 * Antwort des Anmeldedienstes auf `POST /internal/users/password-reset-code` (Ticket #30): der neue Einmal-Code und sein Ablauf
 * (ISO 8601, UTC). Der Code wird nie gespeichert, nur einmal an die Verwaltung ausgegeben.
 */
final class PasswordResetAnswer
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $code,
        public readonly string $expiresAt,
    ) {
    }
}
