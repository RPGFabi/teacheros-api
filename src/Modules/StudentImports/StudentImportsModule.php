<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Modules\ClassMemberships\ClassMembershipsModule;
use TeacherOS\Modules\Students\StudentsModule;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Anmeldung des Schuelerimports (Ticket #21): nur Routen. Er schreibt ueber die Dienste der Schueler/innen und der
 * Klassenmitgliedschaften mit deren Erweiterungspunkten, also auch mit den Einwaenden der Fachgruppenmitgliedschaften.
 */
final class StudentImportsModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        StudentImportRoutes::register($router, $this->controller($points));
    }

    /** Der Controller mit dem Dienst dieser Anwendung; auch fuer die Probe-Routen der Tests, dort mit fester Uhr. */
    public function controller(ExtensionPoints $points, Clock $clock = new SystemClock()): StudentImportsController
    {
        return new StudentImportsController(new StudentImports(
            new ImportPlanner($clock),
            (new StudentsModule())->service($points, $clock),
            (new ClassMembershipsModule())->service($points, $clock),
        ), $clock);
    }
}
