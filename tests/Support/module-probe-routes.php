<?php

declare(strict_types=1);

// Test-Routen (nur bei APP_ENV=test ueber TEST_ROUTES geladen, siehe AppBootstrap::registerTestRoutes). Die Datei bekommt
// den Router und die Erweiterungspunkte der Anwendung und meldet sich daran an, wie es ein spaeteres Modul tut.
// Solange es keine echte Fachroute gibt, steht die Probe-Route stellvertretend fuer eine Route des Moduls `observe`:
// gebaut wie jede kuenftige Fachroute ueber ModuleGate::route() und mit einem Recht dahinter.

use Hoelzle\Core\Database\DB;
use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Modules\ClassLeaders\ClassLeaderKind;
use TeacherOS\Modules\ClassLeaders\ClassLeaderRoutes;
use TeacherOS\Modules\ClassLeaders\ClassLeadersModule;
use TeacherOS\Modules\ClassMemberships\ClassMembershipKind;
use TeacherOS\Modules\ClassMemberships\ClassMembershipRoutes;
use TeacherOS\Modules\ClassMemberships\ClassMembershipsModule;
use TeacherOS\Modules\TeachingGroupMemberships\TeachingGroupMembershipKind;
use TeacherOS\Modules\TeachingGroupMemberships\TeachingGroupMembershipRoutes;
use TeacherOS\Modules\TeachingGroupMemberships\TeachingGroupMembershipsModule;
use TeacherOS\Modules\Classes\ClassesModule;
use TeacherOS\Modules\Inventory\InventoryModule;
use TeacherOS\Modules\Inventory\InventoryRoutes;
use TeacherOS\Modules\Inventory\ItemLinkGuard;
use TeacherOS\Modules\Inventory\ItemLinkGuards;
use TeacherOS\Modules\Inventory\NumberAllocator;
use TeacherOS\Modules\Classes\ClassLinkGuard;
use TeacherOS\Modules\Classes\ClassLinkGuards;
use TeacherOS\Modules\Classes\ClassRoutes;
use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Modules\Students\StudentLinkGuard;
use TeacherOS\Modules\Students\StudentLinkGuards;
use TeacherOS\Modules\Students\StudentRoutes;
use TeacherOS\Modules\StudentImports\StudentImportRoutes;
use TeacherOS\Modules\StudentImports\StudentImportsModule;
use TeacherOS\Modules\Students\StudentsModule;
use TeacherOS\Modules\SchoolSettings\SchoolLimits;
use TeacherOS\Modules\SchoolYears\SchoolYearGuard;
use TeacherOS\Modules\SchoolYears\SchoolYearGuards;
use TeacherOS\Modules\SchoolYears\SchoolYearObjection;
use TeacherOS\Modules\SchoolYears\SchoolYearSpan;
use TeacherOS\Modules\SchoolYears\SchoolYearRoutes;
use TeacherOS\Modules\SchoolYears\SchoolYearsModule;
use TeacherOS\Modules\Subjects\SubjectLinkGuard;
use TeacherOS\Modules\Subjects\SubjectLinkGuards;
use TeacherOS\Modules\Subjects\SubjectRoutes;
use TeacherOS\Modules\Subjects\SubjectsModule;
use TeacherOS\Modules\TeacherAssignments\TeacherAssignmentKind;
use TeacherOS\Modules\TeacherAssignments\TeacherAssignmentRoutes;
use TeacherOS\Modules\TeacherAssignments\TeacherAssignmentsModule;

use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalGuard;
use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalGuards;
use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalObjection;
use TeacherOS\Modules\TeachingGroups\TeachingGroupLinkGuard;
use TeacherOS\Modules\TeachingGroups\TeachingGroupLinkGuards;
use TeacherOS\Modules\TeachingGroups\TeachingGroupRoutes;
use TeacherOS\Modules\TeachingGroups\TeachingGroupsModule;
use TeacherOS\Shared\Assignments\AssignmentRules;
use TeacherOS\Shared\Assignments\AssignmentSchoolYearGuard;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Extension\ExtensionPoints;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Modules\Teaching\TeachingModule;
use TeacherOS\Modules\Teaching\TeachingRoutes;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Test-Pruefung fuer den Erweiterungspunkt der Schuljahre (Ticket #56): meldet sich wie ein spaeteres Modul an und
 * erhebt Einwand gegen Aendern oder Loeschen genau der Schuljahre, die der Test in `test_school_year_blocks` eintraegt
 * (`HttpTestApp::blockSchoolYear`). Ohne Eintrag hat sie nichts einzuwenden.
 */
final class TestSchoolYearGuard implements SchoolYearGuard
{
    public function objectionToUpdate(SchoolYear $year, SchoolYearSpan $newSpan): ?SchoolYearObjection
    {
        return $this->blocked($year->id, 'update') ? new SchoolYearObjection('test_update_blocked', 'Test: Aendern gesperrt.') : null;
    }

    public function objectionToDeletion(SchoolYear $year): ?SchoolYearObjection
    {
        return $this->blocked($year->id, 'delete') ? new SchoolYearObjection('test_delete_blocked', 'Test: Loeschen gesperrt.') : null;
    }

    private function blocked(string $schoolYearId, string $action): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_school_year_blocks` WHERE `school_year_id` = :id AND `action` = :action');
        $stmt->execute(['id' => $schoolYearId, 'action' => $action]);
        return $stmt->fetchColumn() !== false;
    }
}

/**
 * Test-Verknuepfung fuer den Erweiterungspunkt der Klassen (Ticket #57), wie es spaeter #18/#19 tun: verknuepft ist, was in
 * `test_class_links` steht (`HttpTestApp::linkClass`).
 */
final class TestClassLinkGuard implements ClassLinkGuard
{
    public function label(): string
    {
        return 'Testverknüpfung';
    }

    public function isLinked(string $classId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_class_links` WHERE `class_id` = :id');
        $stmt->execute(['id' => $classId]);
        return $stmt->fetchColumn() !== false;
    }
}

/**
 * Test-Verknuepfung fuer den Erweiterungspunkt der Schueler/innen (Ticket #72), wie es spaeter die Mitgliedschaften tun: verknuepft ist,
 * was in `test_student_links` steht (`HttpTestApp::linkStudent`).
 */
final class TestStudentLinkGuard implements StudentLinkGuard
{
    public function label(): string
    {
        return 'Testverknüpfung';
    }

    public function isLinked(string $studentId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_student_links` WHERE `student_id` = :id');
        $stmt->execute(['id' => $studentId]);
        return $stmt->fetchColumn() !== false;
    }
}

/**
 * Test-Verknuepfung fuer den Erweiterungspunkt der Faecher (Ticket #63), wie es spaeter die Fachgruppen tun: verknuepft ist,
 * was in `test_subject_links` steht (`HttpTestApp::linkSubject`).
 */
final class TestSubjectLinkGuard implements SubjectLinkGuard
{
    public function label(): string
    {
        return 'Testverknüpfung';
    }

    public function isLinked(string $subjectId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_subject_links` WHERE `subject_id` = :id');
        $stmt->execute(['id' => $subjectId]);
        return $stmt->fetchColumn() !== false;
    }
}

/**
 * Test-Verknuepfung fuer den Erweiterungspunkt der Fachgruppen (Ticket #65), wie es spaeter #67 tut: verknuepft ist, was in
 * `test_teaching_group_links` steht (`HttpTestApp::linkTeachingGroup`).
 */
final class TestTeachingGroupLinkGuard implements TeachingGroupLinkGuard
{
    public function label(): string
    {
        return 'Testverknüpfung';
    }

    public function isLinked(string $teachingGroupId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_teaching_group_links` WHERE `teaching_group_id` = :id');
        $stmt->execute(['id' => $teachingGroupId]);
        return $stmt->fetchColumn() !== false;
    }
}

/**
 * Test-Einwand gegen das Entfernen einer Klasse aus einer Fachgruppe (Ticket #65), wie es spaeter #19 tut: abgelehnt wird,
 * was in `test_teaching_group_class_blocks` steht (`HttpTestApp::blockClassRemoval`).
 */
final class TestTeachingGroupClassRemovalGuard implements TeachingGroupClassRemovalGuard
{
    public function objectionToRemoval(string $teachingGroupId, string $classId): ?TeachingGroupClassRemovalObjection
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_teaching_group_class_blocks` WHERE `teaching_group_id` = :group AND `class_id` = :class');
        $stmt->execute(['group' => $teachingGroupId, 'class' => $classId]);
        return $stmt->fetchColumn() === false ? null : new TeachingGroupClassRemovalObjection('test_class_removal_blocked', 'Test: Entfernen der Klasse gesperrt.');
    }
}

/**
 * Test-Verknuepfung fuer den Erweiterungspunkt der Einzelstuecke des Inventars (Ticket #86), wie es spaeter Schaeden und
 * Buchausleihen tun: verknuepft ist, was in `test_item_links` steht.
 */
final class TestItemLinkGuard implements ItemLinkGuard
{
    public function label(): string
    {
        return 'Testverknüpfung';
    }

    public function isLinked(string $itemId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `test_item_links` WHERE `item_id` = :id');
        $stmt->execute(['id' => $itemId]);
        return $stmt->fetchColumn() !== false;
    }
}

return static function (ApiRouter $router, ExtensionPoints $points): void {
    $router->get(
        '/api/test/observe-probe',
        static function (Request $request, Response $response): void {
            $response->json(['ok' => true]);
        },
        ModuleGate::route(ModuleCatalog::OBSERVE, [RequirePermission::for(PermissionCatalog::ACCOUNTS_VIEW)]),
    );

    // Die echten Schuljahr- und Klassen-Routen (Tickets #54, #55) unter einem Modul ohne Freigabe: beweist, dass die
    // Modulpruefung vor den Rechten laeuft. Mit den Diensten der Anwendung, also denselben Erweiterungspunkten.
    SchoolYearRoutes::register($router, (new SchoolYearsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-school-years');
    ClassRoutes::register($router, (new ClassesModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-classes');
    SubjectRoutes::register($router, (new SubjectsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-subjects');
    TeachingGroupRoutes::register($router, (new TeachingGroupsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-teaching-groups');
    StudentRoutes::register($router, (new StudentsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-students');

    // Lehrkraft-Zuordnung (Ticket #67): unter `observe` (Modulpruefung vor den Rechten) und, unter `core`, mit einer Uhr, deren
    // heutiger Tag der Test je Request in TEST_TODAY mitgibt ("Test mit festem Datum"; ohne Angabe die echte Uhr).
    TeacherAssignmentRoutes::register($router, (new TeacherAssignmentsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-teacher-assignments');
    $today = $_SERVER['TEST_TODAY'] ?? getenv('TEST_TODAY');
    TeacherAssignmentRoutes::register(
        $router,
        (new TeacherAssignmentsModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-teacher-assignments',
    );

    // Klassenleitung (Ticket #68): wie die Lehrkraft-Zuordnung unter `observe` und, unter `core`, mit der Test-Uhr (TEST_TODAY).
    ClassLeaderRoutes::register($router, (new ClassLeadersModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-class-leaders');
    ClassLeaderRoutes::register(
        $router,
        (new ClassLeadersModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-class-leaders',
    );

    // Klassenmitgliedschaften (Ticket #73): unter `observe` und, unter `core`, mit der Test-Uhr (TEST_TODAY).
    ClassMembershipRoutes::register($router, (new ClassMembershipsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-class-memberships');
    ClassMembershipRoutes::register(
        $router,
        (new ClassMembershipsModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-class-memberships',
    );

    // Schueler/innen mit Austritt und Rueckkehr (Ticket #75): unter `core` mit der Test-Uhr (TEST_TODAY).
    StudentRoutes::register(
        $router,
        (new StudentsModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-students',
    );

    // Schuelerimport (Ticket #21): unter `observe` und, unter `core`, mit der Test-Uhr (TEST_TODAY).
    StudentImportRoutes::register($router, (new StudentImportsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-student-imports');
    StudentImportRoutes::register(
        $router,
        (new StudentImportsModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-student-imports',
    );

    // Fachgruppenmitgliedschaften (Ticket #74): unter `observe` und, unter `core`, mit der Test-Uhr (TEST_TODAY).
    TeachingGroupMembershipRoutes::register($router, (new TeachingGroupMembershipsModule())->controller($points), ModuleCatalog::OBSERVE, '/api/test/observe-teaching-group-memberships');
    TeachingGroupMembershipRoutes::register(
        $router,
        (new TeachingGroupMembershipsModule())->controller($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-teaching-group-memberships',
    );

    // Unterrichtszugang (Ticket #20): unter `observe` und, unter `core`, mit der Test-Uhr (TEST_TODAY).
    TeachingRoutes::register($router, (new TeachingModule())->controller(), ModuleCatalog::OBSERVE, '/api/test/observe-teaching');
    TeachingRoutes::register(
        $router,
        (new TeachingModule())->controller(is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::CORE,
        '/api/test/dated-teaching',
    );

    // Schuljahr-Einwaende der Zuordnungen mit fester Uhr: die echten Einwaende (die der Module) kennen die echte Uhr; mit TEST_TODAY
    // meldet sich zusaetzlich je Art ein Einwand mit dem festen Tag an ("Test mit festem Datum").
    if (is_string($today) && $today !== '') {
        $dated = new AssignmentRules(new FixedClock($today));
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(TeacherAssignmentKind::get(), rules: $dated));
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(ClassLeaderKind::get(), rules: $dated));
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(ClassMembershipKind::get(), rules: $dated));
        $points->get(SchoolYearGuards::class)->register(new AssignmentSchoolYearGuard(TeachingGroupMembershipKind::get(), rules: $dated));
    }

    // Stellvertretend fuer ein spaeteres Zuordnungs-Modul (#67, #68): liest die Obergrenzen der Schuleinstellungen
    // ausschliesslich ueber den Dienst SchoolLimits, ohne deren Speicherung zu kennen.
    $router->get(
        '/api/test/school-limits',
        static function (Request $request, Response $response): void {
            $limits = new SchoolLimits();
            $response->json([
                'max_teachers_per_teaching_group' => $limits->maxTeachersPerTeachingGroup(),
                'max_class_leaders_per_class' => $limits->maxClassLeadersPerClass(),
            ]);
        },
        ModuleGate::route(ModuleCatalog::CORE, [RequirePermission::for(PermissionCatalog::ACCOUNTS_VIEW)]),
    );

    // Stellvertretend fuer #30 (Ticket #99): darf das angemeldete Konto das Recht `permission` an der Person `id` ausueben, weil es
    // zu ihr gehoert? Ohne Recht an der Route: die Antwort sagt nur, was PersonAccess entscheidet.
    $router->get(
        '/api/test/person-access/:id',
        static function (Request $request, Response $response): void {
            $account = \TeacherOS\Shared\Security\AuthenticationMiddleware::current()->account->publicUserId;
            $allowed = (new \TeacherOS\Shared\Security\PersonAccess())->allows($account, (string) $request->getParam('id'), (string) $request->getQuery('permission', ''));
            $response->json(['allowed' => $allowed]);
        },
        ModuleGate::route(ModuleCatalog::CORE, []),
    );

    // Erziehungsberechtigte (Ticket #100): unter `observe` (Modulpruefung vor den Rechten) und, unter `core`, mit der Test-Uhr
    // (TEST_TODAY) unter /api/test/dated/... . Dazu die serverseitige Pruefung der Einsicht: darf die Person `person` (oder, ohne
    // Angabe, das angemeldete Konto) heute Daten des Kindes `id` sehen, und darf die Schule sie kontaktieren?
    $guardianClock = is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock();
    \TeacherOS\Modules\Guardians\GuardianRoutes::register($router, (new \TeacherOS\Modules\Guardians\GuardiansModule())->controller(), ModuleCatalog::OBSERVE, '/api/test/observe');
    \TeacherOS\Modules\Guardians\GuardianRoutes::register($router, (new \TeacherOS\Modules\Guardians\GuardiansModule())->controller($guardianClock), ModuleCatalog::CORE, '/api/test/dated');
    $router->get(
        '/api/test/guardian-access/:id',
        static function (Request $request, Response $response) use ($guardianClock): void {
            $access = new \TeacherOS\Modules\Guardians\GuardianAccess($guardianClock);
            $student = (string) $request->getParam('id');
            $person = $request->getQuery('person');
            if (is_string($person) && $person !== '') {
                $response->json(['view' => $access->personMayView($person, $student), 'contact' => $access->personMayBeContacted($person, $student)]);
                return;
            }
            $account = \TeacherOS\Shared\Security\AuthenticationMiddleware::current()->account->publicUserId;
            $response->json(['view' => $access->accountMayView($account, $student)]);
        },
        ModuleGate::route(ModuleCatalog::CORE, []),
    );

    // Inventar (Ticket #86): unter `observe` (Modulpruefung vor den Rechten) und, unter dem echten Modul, mit der Test-Uhr (TEST_TODAY).
    $inventory = new InventoryModule();
    InventoryRoutes::register($router, $inventory->services($points), ModuleCatalog::OBSERVE, '/api/test/observe-inventory');
    InventoryRoutes::register(
        $router,
        $inventory->services($points, is_string($today) && $today !== '' ? new FixedClock($today) : new \TeacherOS\Shared\Clock\SystemClock()),
        ModuleCatalog::INVENTORY,
        '/api/test/dated-inventory',
    );
    // Stellvertretend fuer die Buecher (Ticket #88): reserviert einen fremden Strichcode ueber die Nummernvergabe, wie es der Import tut.
    $router->post(
        '/api/test/inventory-reserve',
        static function (Request $request, Response $response): void {
            $barcode = (new NumberAllocator())->reserve((string) $request->getBody('barcode'), 'copy', '00000000-0000-4000-8000-000000000000');
            $response->json(['barcode' => $barcode], 201);
        },
        ModuleGate::route(ModuleCatalog::INVENTORY, [RequirePermission::for(PermissionCatalog::INVENTORY_MANAGE)]),
    );

    // Die Test-Pruefungen haengen hinter den echten (Tickets #56, #57, #63, #65).
    $points->get(SchoolYearGuards::class)->register(new TestSchoolYearGuard());
    $points->get(ClassLinkGuards::class)->register(new TestClassLinkGuard());
    $points->get(SubjectLinkGuards::class)->register(new TestSubjectLinkGuard());
    $points->get(TeachingGroupLinkGuards::class)->register(new TestTeachingGroupLinkGuard());
    $points->get(StudentLinkGuards::class)->register(new TestStudentLinkGuard());
    $points->get(ItemLinkGuards::class)->register(new TestItemLinkGuard());
    $points->get(TeachingGroupClassRemovalGuards::class)->register(new TestTeachingGroupClassRemovalGuard());
};
