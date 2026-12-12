<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\AuthenticationMiddleware;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

/** Endpunkte der Lagerorte (Ticket #86): Recht `inventory.view` oder `inventory.manage`, dann die Policy des Bereichs ({@see StorageLocations}). */
final class StorageLocationsController implements InventoryRouteSection
{
    public function __construct(private readonly StorageLocations $locations)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/locations', [$this, 'index'], $view);
        $router->post($path . '/locations', [$this, 'create'], $view);
        $router->post($path . '/locations/:id/update', [$this, 'update'], $view);
        $router->post($path . '/locations/:id/delete', [$this, 'delete'], $view);
    }

    public function index(Request $request, Response $response): void
    {
        $areaId = $request->getQuery('area_id');
        if (!is_string($areaId) || $areaId === '') {
            throw new CodedException('invalid_request', 400, 'Bitte den Inventarbereich angeben (area_id).');
        }
        $response->json(['locations' => $this->locations->list(self::account(), $areaId)]);
    }

    public function create(Request $request, Response $response): void
    {
        $response->json(['location' => $this->locations->create(self::account(), $request->getBody('area_id'), $request->getBody('name'))], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $response->json(['location' => $this->locations->rename(self::account(), (string) $request->getParam('id'), $request->getBody('name'))]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->locations->delete(self::account(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
