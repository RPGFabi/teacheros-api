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

/** Endpunkte der Einzelstuecke (Ticket #86): Recht `inventory.view` oder `inventory.manage`, dann die Policy des Bereichs ({@see Items}). */
final class ItemsController implements InventoryRouteSection
{
    public function __construct(private readonly Items $items)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/items', [$this, 'index'], $view);
        $router->get($path . '/items/:id', [$this, 'show'], $view);
        $router->post($path . '/items', [$this, 'create'], $view);
        $router->post($path . '/items/:id/update', [$this, 'update'], $view);
        $router->post($path . '/items/:id/discard', [$this, 'discard'], $view);
        $router->post($path . '/items/:id/restore', [$this, 'restore'], $view);
        $router->post($path . '/items/:id/delete', [$this, 'delete'], $view);
    }

    public function index(Request $request, Response $response): void
    {
        $status = $request->getQuery('status', 'present');
        if (!in_array($status, ['present', 'discarded', 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als present, discarded oder all angeben (status).');
        }
        $areaId = $request->getQuery('area_id');
        if ($areaId !== null && !is_string($areaId)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Inventarbereich als Kennung angeben (area_id).');
        }
        $response->json($this->items->list(self::account(), Page::fromRequest($request), $areaId, $status === 'all' ? null : $status));
    }

    public function show(Request $request, Response $response): void
    {
        $response->json(['item' => $this->items->get(self::account(), (string) $request->getParam('id'))]);
    }

    public function create(Request $request, Response $response): void
    {
        $input = ItemInput::fromInput($request->getBody('name'), $request->getBody('description'), $request->getBody('location_id'));
        $response->json(['item' => $this->items->create(self::account(), $request->getBody('area_id'), $input)], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $input = ItemInput::fromInput($request->getBody('name'), $request->getBody('description'), $request->getBody('location_id'));
        $response->json(['item' => $this->items->update(self::account(), (string) $request->getParam('id'), $input)]);
    }

    public function discard(Request $request, Response $response): void
    {
        $response->json(['item' => $this->items->discard(self::account(), (string) $request->getParam('id'), $request->getBody('day'), $request->getBody('reason'))]);
    }

    public function restore(Request $request, Response $response): void
    {
        $response->json(['item' => $this->items->restore(self::account(), (string) $request->getParam('id'))]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->items->delete(self::account(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
