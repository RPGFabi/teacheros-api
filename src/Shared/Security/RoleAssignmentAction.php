<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Audit\AuditLog;

/**
 * Was die Verwaltung mit einer Rolle an einem Konto tun kann (ADR 0002 B4, Ticket #34): vergeben oder entziehen. Der Wert ist
 * der Name der Aktion in `role_actions` der Lesesicht ({@see AccountAccessView}) und im Web.
 */
enum RoleAssignmentAction: string
{
    case Assign = 'assign';
    case Revoke = 'revoke';

    /** Die Aktion, die fuer ein Konto moeglich ist: wer die Rolle hat, dem kann sie entzogen werden, sonst vergeben. */
    public static function forHeld(bool $held): self
    {
        return $held ? self::Revoke : self::Assign;
    }

    /** Hat das Konto die Rolle nach der Aktion? */
    public function grantsRole(): bool
    {
        return $this === self::Assign;
    }

    public function auditAction(): string
    {
        return match ($this) {
            self::Assign => AuditLog::ROLE_ASSIGNED,
            self::Revoke => AuditLog::ROLE_REVOKED,
        };
    }
}
