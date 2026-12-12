<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/**
 * Routen der Erziehungsberechtigten (Ticket #100): Anmeldung, Modulpruefung (`core`), dann das Recht ({@see ModuleGate::route()}).
 * Lesen mit `guardians.view` oder `guardians.manage` (wer verwaltet, sieht auch, was er verwaltet), Aendern mit `guardians.manage`,
 * auch Kontaktdaten und weitere Notfallkontakte. Modul und Praefix sind nur fuer Tests austauschbar. Nur GET/POST (CORS).
 */
final class GuardianRoutes
{
    public static function register(ApiRouter $router, GuardiansController $controller, string $moduleId = ModuleCatalog::CORE, string $prefix = '/api'): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::GUARDIANS_VIEW, PermissionCatalog::GUARDIANS_MANAGE])]);
        $manage = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::GUARDIANS_MANAGE)]);
        $router->get($prefix . '/students/:id/guardians', [$controller, 'index'], $view);
        $router->post($prefix . '/students/:id/guardians', [$controller, 'add'], $manage);
        $router->post($prefix . '/guardian-links/:id/update', [$controller, 'update'], $manage);
        $router->post($prefix . '/guardian-links/:id/end', [$controller, 'end'], $manage);
        $router->post($prefix . '/guardian-links/:id/delete', [$controller, 'delete'], $manage);
        $router->post($prefix . '/persons/:id/contact-details', [$controller, 'contactDetails'], $manage);
        $router->post($prefix . '/students/:id/emergency-contacts', [$controller, 'addEmergencyContact'], $manage);
        $router->post($prefix . '/emergency-contacts/:id/update', [$controller, 'updateEmergencyContact'], $manage);
        $router->post($prefix . '/emergency-contacts/:id/delete', [$controller, 'deleteEmergencyContact'], $manage);
    }
}
