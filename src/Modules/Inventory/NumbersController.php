<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\AuthenticationMiddleware;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/** Endpunkt der Nummernsuche (Ticket #86): `GET .../lookup?number=`, Recht `inventory.view` oder `inventory.manage`, dann die Policy des Traegers. */
final class NumbersController implements InventoryRouteSection
{
    public function __construct(private readonly NumberLookup $lookup)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $router->get($path . '/lookup', [$this, 'lookup'], ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]));
    }

    public function lookup(Request $request, Response $response): void
    {
        $response->json($this->lookup->find(AuthenticationMiddleware::current()->account->publicUserId, $request->getQuery('number')));
    }
}
