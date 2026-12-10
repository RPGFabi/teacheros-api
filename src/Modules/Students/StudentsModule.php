<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Anmeldung der Schueler/innen (Ticket #72) an einer Stelle: die Routen. Der eigene Erweiterungspunkt {@see StudentLinkGuards}
 * gehoert diesem Modul; es reicht dieselbe Instanz an den Dienst weiter, bei der sich die Mitgliedschafts-Module anmelden
 * (`$points->get(StudentLinkGuards::class)->register(...)`).
 */
final class StudentsModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        StudentRoutes::register($router, $this->controller($points));
    }

    /** Der Controller mit dem Dienst dieser Anwendung; auch fuer die Probe-Routen der Tests. */
    public function controller(ExtensionPoints $points, Clock $clock = new SystemClock()): StudentsController
    {
        return new StudentsController(new Students(linkGuards: $points->get(StudentLinkGuards::class)), $clock);
    }
}
