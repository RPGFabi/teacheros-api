<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen der Klassenmitgliedschaften (Ticket #73): Anmeldung, Modulpruefung (`core`), dann das Recht, in dieser Reihenfolge
 * ({@see ModuleGate::route()}). Lesen mit `students.view`, Aendern mit `students.manage`. Modul und Pfad sind nur fuer Tests
 * austauschbar (tests/Support/module-probe-routes.php). Nur GET/POST (CORS): Beenden, Loeschen und Klassenwechsel sind
 * `POST .../:id/end|delete|change`. Die Zielklassen eines Wechsels (`GET .../:id/change-targets`) brauchen nur `students.manage`, nicht
 * `classes.view`.
 */
final class ClassMembershipRoutes
{
    public static function register(ApiRouter $router, ClassMembershipsController $controller, string $moduleId = ModuleCatalog::CORE, string $path = '/api/class-memberships'): void
    {
        $router->get($path, [$controller, 'index'], ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_VIEW)]));
        $manage = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_MANAGE)]);
        $router->post($path, [$controller, 'create'], $manage);
        $router->post($path . '/:id/end', [$controller, 'end'], $manage);
        $router->post($path . '/:id/delete', [$controller, 'delete'], $manage);
        $router->post($path . '/:id/change', [$controller, 'change'], $manage);
        $router->get($path . '/:id/change-targets', [$controller, 'changeTargets'], $manage);
    }
}
