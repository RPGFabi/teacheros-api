<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Extension\GuardRegistry;

/**
 * Erweiterungspunkt der Schueler/innen fuer Hinweise vor dem Austritt (Ticket #89): sammelt die {@see StudentLeaveWarning}s der Module.
 * Ohne Anmeldung gibt es keine Hinweise, der Austritt verhaelt sich wie zuvor.
 */
final class StudentLeaveWarnings extends GuardRegistry
{
    public function register(StudentLeaveWarning $warning): void
    {
        $this->add($warning);
    }

    /** @return list<array{code:string,message:string,count:int}> */
    public function warningsFor(string $studentId): array
    {
        $warnings = [];
        foreach ($this->guards() as $guard) {
            if ($guard instanceof StudentLeaveWarning) {
                array_push($warnings, ...$guard->warningsFor($studentId));
            }
        }
        return $warnings;
    }
}
