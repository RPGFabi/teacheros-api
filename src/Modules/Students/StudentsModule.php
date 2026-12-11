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
 * (`$points->get(StudentLinkGuards::class)->register(...)`). Ebenso {@see StudentLeaveHandlers}: Dort melden die
 * Mitgliedschafts-Module an, was beim Austritt mit ihren Mitgliedschaften geschieht (Ticket #75), und {@see StudentLeaveWarnings}:
 * Dort melden Module Hinweise vor dem Austritt an, die ihn nie blockieren (Ticket #89).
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
        return new StudentsController($this->service($points, $clock), $clock);
    }

    /** Der Dienst mit den Erweiterungspunkten dieser Anwendung, auch fuer Module, die ihn benutzen (Schuelerimport, Ticket #21). */
    public function service(ExtensionPoints $points, Clock $clock = new SystemClock()): Students
    {
        return new Students(linkGuards: $points->get(StudentLinkGuards::class), leaveHandlers: $points->get(StudentLeaveHandlers::class), clock: $clock, leaveWarnings: $points->get(StudentLeaveWarnings::class));
    }
}
