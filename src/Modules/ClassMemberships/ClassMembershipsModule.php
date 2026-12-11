<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Modules\Classes\ClassLinkGuards;
use TeacherOS\Modules\SchoolYears\SchoolYearGuards;
use TeacherOS\Modules\Students\StudentActivity;
use TeacherOS\Modules\Students\StudentLeaveHandlers;
use TeacherOS\Modules\Students\StudentLinkGuards;
use TeacherOS\Shared\Assignments\AssignmentRules;
use TeacherOS\Shared\Assignments\AssignmentSchoolYearGuard;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Anmeldung der Klassenmitgliedschaften (Ticket #73) an einer Stelle: die Routen, der Einwand gegen das Aendern eines Schuljahres,
 * aus dem Mitgliedschaften herausfielen oder dessen neues Ende gegoltene Tage kuerzte ({@see AssignmentSchoolYearGuard}), und die
 * Verknuepfungen "Klasse mit Mitgliedern" ({@see ClassMembershipsClassLinkGuard}, nur archivieren) und "Schueler/in mit
 * Mitgliedschaft" ({@see ClassMembershipsStudentLinkGuard}, nicht loeschen). Eigener Erweiterungspunkt: {@see ClassMembershipChangeGuards}
 * (Einwand gegen Beenden, Loeschen und Wechsel, z. B. der Fachgruppenmitgliedschaften). Ein Schuljahr mit Mitgliedschaften hat Klassen und
 * laesst sich deshalb schon nicht loeschen (`ClassesSchoolYearGuard`). Beim Austritt einer Schueler/in enden ihre Mitgliedschaften
 * ueber {@see ClassMembershipsLeaveHandler} (Ticket #75).
 */
final class ClassMembershipsModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(ClassMembershipKind::get()));
        $points->get(ClassLinkGuards::class)->register(new ClassMembershipsClassLinkGuard());
        $points->get(StudentLinkGuards::class)->register(new ClassMembershipsStudentLinkGuard());
        $points->get(StudentLeaveHandlers::class)->register(new ClassMembershipsLeaveHandler());
        ClassMembershipRoutes::register($router, $this->controller($points));
    }

    /** Der Controller mit dem Dienst dieser Anwendung; auch fuer die Probe-Routen der Tests, dort mit fester Uhr. */
    public function controller(ExtensionPoints $points, Clock $clock = new SystemClock()): ClassMembershipsController
    {
        return new ClassMembershipsController($this->service($points, $clock));
    }

    /** Der Dienst mit den Erweiterungspunkten dieser Anwendung, auch fuer Module, die ihn benutzen (Schuelerimport, Ticket #21). */
    public function service(ExtensionPoints $points, Clock $clock = new SystemClock()): ClassMemberships
    {
        return new ClassMemberships(
            rules: new AssignmentRules($clock),
            activity: new StudentActivity($clock),
            changeGuards: $points->get(ClassMembershipChangeGuards::class),
        );
    }
}
