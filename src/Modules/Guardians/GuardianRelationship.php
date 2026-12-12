<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Shared\Exceptions\CodedException;

/** Beziehung einer erziehungsberechtigten Person zum Kind (Ticket #100). Ein Feld "sorgeberechtigt" gibt es bewusst nicht. */
enum GuardianRelationship: string
{
    case Mother = 'mother';
    case Father = 'father';
    case LegalGuardian = 'legal_guardian';
    case FosterParent = 'foster_parent';
    case Other = 'other';

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $value): self
    {
        return (is_string($value) ? self::tryFrom($value) : null)
            ?? throw new CodedException('invalid_request', 400, 'Bitte die Beziehung als mother, father, legal_guardian, foster_parent oder other angeben.');
    }
}
