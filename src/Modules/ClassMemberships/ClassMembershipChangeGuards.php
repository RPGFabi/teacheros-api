<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Extension\GuardRegistry;

/**
 * Erweiterungspunkt der Klassenmitgliedschaften gegen das Verkuerzen oder Loeschen: sammelt die {@see ClassMembershipChangeGuard}s
 * der Module und fragt sie in der Reihenfolge der Anmeldung; der erste Einwand gewinnt. Ohne Anmeldung hat niemand etwas
 * einzuwenden.
 */
final class ClassMembershipChangeGuards extends GuardRegistry
{
    public function register(ClassMembershipChangeGuard $guard): void
    {
        $this->add($guard);
    }

    /** @throws CodedException 409 mit Code und Meldung des ersten Einwands */
    public function assertAllowed(string $studentId, string $fromDay): void
    {
        foreach ($this->guards() as $guard) {
            $objection = $guard->objectionAfterChange($studentId, $fromDay);
            if ($objection !== null) {
                throw $objection->exception();
            }
        }
    }
}
