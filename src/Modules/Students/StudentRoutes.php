<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen der Schueler/innen (Ticket #72; Austritt, Ruecknahme und Rueckkehr: #75): Anmeldung, Modulpruefung (`core`), dann das Recht, in dieser Reihenfolge
 * ({@see ModuleGate::route()}). Modul und Pfad sind nur fuer Tests austauschbar (tests/Support/module-probe-routes.php).
 * Nur GET/POST, weil der CORS-Standard nur diese zulaesst.
 */
final class StudentRoutes
{
    public static function register(ApiRouter $router, StudentsController $controller, string $moduleId = ModuleCatalog::CORE, string $path = '/api/students'): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_VIEW)]);
        $router->get($path, [$controller, 'index'], $view);
        $router->get($path . '/:id', [$controller, 'show'], $view);
        $manage = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_MANAGE)]);
        $router->post($path, [$controller, 'create'], $manage);
        $router->post($path . '/:id/update', [$controller, 'update'], $manage);
        $router->post($path . '/:id/delete', [$controller, 'delete'], $manage);
        $router->get($path . '/:id/leave-warnings', [$controller, 'leaveWarnings'], $manage);
        $router->post($path . '/:id/leave', [$controller, 'leave'], $manage);
        $router->post($path . '/:id/withdraw-leave', [$controller, 'withdrawLeave'], $manage);
        $router->post($path . '/:id/return', [$controller, 'return'], $manage);
    }
}
