<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen der Fachgruppenmitgliedschaften (Ticket #74): Anmeldung, Modulpruefung (`core`), dann das Recht, in dieser Reihenfolge
 * ({@see ModuleGate::route()}). Lesen mit `students.view`, Aendern mit `students.manage`. Modul und Pfad sind nur fuer Tests
 * austauschbar (tests/Support/module-probe-routes.php). Nur GET/POST (CORS): Sammelhinzufuegen ist `POST .../from-class`, Beenden
 * und Loeschen `POST .../:id/end|delete`.
 */
final class TeachingGroupMembershipRoutes
{
    public static function register(ApiRouter $router, TeachingGroupMembershipsController $controller, string $moduleId = ModuleCatalog::CORE, string $path = '/api/teaching-group-memberships'): void
    {
        $router->get($path, [$controller, 'index'], ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_VIEW)]));
        $manage = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_MANAGE)]);
        $router->post($path, [$controller, 'create'], $manage);
        $router->post($path . '/from-class', [$controller, 'addClass'], $manage);
        $router->post($path . '/:id/end', [$controller, 'end'], $manage);
        $router->post($path . '/:id/delete', [$controller, 'delete'], $manage);
    }
}
