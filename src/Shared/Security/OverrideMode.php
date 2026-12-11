<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Modus eines Einzelrechts (ADR 0002 B4, Ticket #36), wie ihn `php-permissions` speichert: zusaetzlich zu den Rollen gewaehrt
 * (`added`) oder trotz Rolle entzogen (`removed`). Der Wert steht im Audit-Kontext `mode`.
 */
enum OverrideMode: string
{
    case Added = 'added';
    case Removed = 'removed';

    /** Herkunft (`sources[].kind`) eines Rechts mit diesem Einzelrecht in der Lesesicht ({@see AccountAccessView}). */
    public function sourceKind(): string
    {
        return match ($this) {
            self::Added => 'individual',
            self::Removed => 'withdrawn',
        };
    }
}
