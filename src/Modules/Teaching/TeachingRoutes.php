<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen des Unterrichtszugangs (Ticket #20): Anmeldung, Modulpruefung (`core`), dann das Recht `teaching.view`
 * ({@see ModuleGate::route()}); danach die Policy im Dienst (ADR 0002 B6). Modul und Pfad sind nur fuer Tests austauschbar
 * (tests/Support/module-probe-routes.php).
 */
final class TeachingRoutes
{
    public static function register(ApiRouter $router, TeachingController $controller, string $moduleId = ModuleCatalog::CORE, string $path = '/api/teaching'): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::TEACHING_VIEW)]);
        $router->get($path, [$controller, 'overview'], $view);
        $router->get($path . '/classes/:id/students', [$controller, 'classStudents'], $view);
        $router->get($path . '/teaching-groups/:id/students', [$controller, 'teachingGroupStudents'], $view);
    }
}
