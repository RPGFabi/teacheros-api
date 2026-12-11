<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Anmeldung des Unterrichtszugangs (Ticket #20): nur die Routen; er liest Zuordnungen und Mitgliedschaften und meldet nichts an. */
final class TeachingModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        TeachingRoutes::register($router, $this->controller());
    }

    /** Der Controller mit dem Dienst dieser Anwendung; auch fuer die Probe-Routen der Tests, dort mit fester Uhr. */
    public function controller(Clock $clock = new SystemClock()): TeachingController
    {
        return new TeachingController(new Teaching($clock));
    }
}
