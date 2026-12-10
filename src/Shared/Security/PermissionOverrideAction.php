<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Audit\AuditLog;

/**
 * Was die Verwaltung mit einem Einzelrecht an einem Konto tun kann (ADR 0002 B4, Ticket #36). Der Wert ist der Name der Aktion
 * in `permission_actions` der Lesesicht ({@see AccountAccessView}), der letzte Teil der Route
 * (`/api/accounts/:id/permissions/<wert>`) und der Name im Web.
 */
enum PermissionOverrideAction: string
{
    /** Einzelrecht gewaehren (Modus `added`; ersetzt ein entzogenes). */
    case Grant = 'grant';
    /** Einzelrecht entziehen (Modus `removed`), trotz Rolle. */
    case Withdraw = 'withdraw';
    /** Einzelrecht zuruecksetzen: es gilt wieder, was die Rollen ergeben. */
    case Clear = 'clear';

    /**
     * Die eine fuer ein Recht moegliche Aktion: zuruecksetzen, wenn das Konto ein Einzelrecht dazu hat, sonst entziehen, wenn es
     * das Recht effektiv hat, sonst gewaehren.
     */
    public static function forState(bool $hasOverride, bool $effective): self
    {
        return $hasOverride ? self::Clear : ($effective ? self::Withdraw : self::Grant);
    }

    /** Der Modus, den das Einzelrecht nach der Aktion hat; null beim Zuruecksetzen (kein Einzelrecht mehr). */
    public function resultingMode(): ?OverrideMode
    {
        return match ($this) {
            self::Grant => OverrideMode::Added,
            self::Withdraw => OverrideMode::Removed,
            self::Clear => null,
        };
    }

    public function auditAction(): string
    {
        return match ($this) {
            self::Grant => AuditLog::PERMISSION_GRANTED,
            self::Withdraw => AuditLog::PERMISSION_WITHDRAWN,
            self::Clear => AuditLog::PERMISSION_OVERRIDE_CLEARED,
        };
    }
}
