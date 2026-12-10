<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Extension\LinkGuardRegistry;

/**
 * Erweiterungspunkt der Schueler/innen: sammelt die {@see StudentLinkGuard}s der Module (Grundlage {@see LinkGuardRegistry},
 * gleiches Muster wie `ClassLinkGuards`). Ohne Anmeldung gilt eine Schueler/in als unverknuepft.
 */
final class StudentLinkGuards extends LinkGuardRegistry
{
    public function register(StudentLinkGuard $guard): void
    {
        $this->add($guard);
    }

    protected function errorCode(): string
    {
        return 'student_linked';
    }

    protected function subject(): string
    {
        return 'Die Schüler/in';
    }

    protected function advice(): string
    {
        return 'Eine Schüler/in, die je einer Klasse oder Fachgruppe angehörte, bleibt erhalten.';
    }
}
