<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Modules\ClassMemberships\ClassMembershipChangeGuards;
use TeacherOS\Modules\SchoolYears\SchoolYearGuards;
use TeacherOS\Modules\Students\StudentActivity;
use TeacherOS\Modules\Students\StudentLeaveHandlers;
use TeacherOS\Modules\Students\StudentLinkGuards;
use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalGuards;
use TeacherOS\Modules\TeachingGroups\TeachingGroupLinkGuards;
use TeacherOS\Shared\Assignments\AssignmentRules;
use TeacherOS\Shared\Assignments\AssignmentSchoolYearGuard;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Extension\ExtensionPoints;

/**
 * Anmeldung der Fachgruppenmitgliedschaften (Ticket #74) an einer Stelle: die Routen, der Einwand gegen das Aendern eines
 * Schuljahres, aus dem Mitgliedschaften herausfielen oder dessen neues Ende gegoltene Tage kuerzte ({@see AssignmentSchoolYearGuard}),
 * die Verknuepfungen "Fachgruppe mit Mitgliedern" ({@see TeachingGroupMembershipsLinkGuard}, nur archivieren) und "Schueler/in mit
 * Mitgliedschaft" ({@see TeachingGroupMembershipsStudentLinkGuard}, nicht loeschen) und der Einwand gegen das Entfernen einer Klasse,
 * aus der Mitglieder kommen ({@see TeachingGroupMembershipsClassRemovalGuard}), und der Einwand gegen das Beenden, Loeschen oder
 * Wechseln einer Klassenmitgliedschaft, an der eine kuenftige Mitgliedschaft haengt ({@see TeachingGroupMembershipsClassChangeGuard}).
 * Beim Austritt enden die Mitgliedschaften ueber {@see TeachingGroupMembershipsLeaveHandler} (Ticket #75). Ein Schuljahr mit
 * Mitgliedschaften hat Fachgruppen und laesst sich deshalb schon nicht loeschen (`TeachingGroupsSchoolYearGuard`).
 */
final class TeachingGroupMembershipsModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(TeachingGroupMembershipKind::get()));
        $points->get(TeachingGroupLinkGuards::class)->register(new TeachingGroupMembershipsLinkGuard());
        $points->get(StudentLinkGuards::class)->register(new TeachingGroupMembershipsStudentLinkGuard());
        $points->get(TeachingGroupClassRemovalGuards::class)->register(new TeachingGroupMembershipsClassRemovalGuard());
        $points->get(StudentLeaveHandlers::class)->register(new TeachingGroupMembershipsLeaveHandler());
        $points->get(ClassMembershipChangeGuards::class)->register(new TeachingGroupMembershipsClassChangeGuard());
        TeachingGroupMembershipRoutes::register($router, $this->controller($points));
    }

    /** Der Controller mit dem Dienst dieser Anwendung; auch fuer die Probe-Routen der Tests, dort mit fester Uhr. */
    public function controller(ExtensionPoints $points, Clock $clock = new SystemClock()): TeachingGroupMembershipsController
    {
        return new TeachingGroupMembershipsController(new TeachingGroupMemberships(rules: new AssignmentRules($clock), activity: new StudentActivity($clock)));
    }
}
