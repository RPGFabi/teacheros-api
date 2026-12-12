<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Modules\Students\StudentLinkGuards;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Anmeldung der Erziehungsberechtigten (Ticket #100): die Routen und die Pruefung am Erweiterungspunkt der Schueler/innen (eine
 * Schueler/in mit gespeicherter Zuordnung oder Notfallkontakten wird nicht geloescht).
 */
final class GuardiansModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        GuardianRoutes::register($router, $this->controller());
        $points->get(StudentLinkGuards::class)->register(new GuardianStudentLinkGuard());
    }

    /** Der Controller dieser Anwendung; auch fuer die Probe-Routen der Tests (mit fester Uhr). */
    public function controller(Clock $clock = new SystemClock()): GuardiansController
    {
        return new GuardiansController(new Guardians($clock));
    }
}
