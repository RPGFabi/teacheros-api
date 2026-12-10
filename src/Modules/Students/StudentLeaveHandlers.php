<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Extension\GuardRegistry;

/**
 * Erweiterungspunkt der Schueler/innen fuer den Austritt (Ticket #75): sammelt die {@see StudentLeaveHandler} der Module und ruft
 * sie in der Reihenfolge der Anmeldung. Ohne Anmeldung aendert ein Austritt nur die Schuelerschaft.
 */
final class StudentLeaveHandlers extends GuardRegistry
{
    public function register(StudentLeaveHandler $handler): void
    {
        $this->add($handler);
    }

    public function onLeave(Actor $actor, string $studentId, string $lastDay, string $today): void
    {
        foreach ($this->guards() as $handler) {
            if ($handler instanceof StudentLeaveHandler) {
                $handler->onLeave($actor, $studentId, $lastDay, $today);
            }
        }
    }
}
