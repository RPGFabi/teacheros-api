<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen des Schuelerimports (Ticket #21): Anmeldung, Modulpruefung (`core`), dann beide Rechte. `students.manage` zum Aendern,
 * `students.view`, weil der Probelauf vorhandene Schueler/innen zeigt. Modul und Pfad sind nur fuer Tests austauschbar.
 */
final class StudentImportRoutes
{
    public static function register(ApiRouter $router, StudentImportsController $controller, string $moduleId = ModuleCatalog::CORE, string $path = '/api/students/imports'): void
    {
        $import = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::STUDENTS_VIEW), RequirePermission::for(PermissionCatalog::STUDENTS_MANAGE)]);
        $router->post($path . '/inspect', [$controller, 'inspect'], $import);
        $router->post($path . '/preview', [$controller, 'preview'], $import);
        $router->post($path . '/:id/commit', [$controller, 'commit'], $import);
    }
}
