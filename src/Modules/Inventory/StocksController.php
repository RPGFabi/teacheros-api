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

/** Endpunkte der Bestaende (Ticket #86): Recht `inventory.view` oder `inventory.manage`, dann die Policy des Bereichs ({@see Stocks}). */
final class StocksController implements InventoryRouteSection
{
    public function __construct(private readonly Stocks $stocks)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/stocks', [$this, 'index'], $view);
        $router->get($path . '/stocks/:id', [$this, 'show'], $view);
        $router->get($path . '/stocks/:id/entries', [$this, 'entries'], $view);
        $router->post($path . '/stocks', [$this, 'create'], $view);
        $router->post($path . '/stocks/:id/update', [$this, 'update'], $view);
        $router->post($path . '/stocks/:id/receipt', [$this, 'receipt'], $view);
        $router->post($path . '/stocks/:id/correction', [$this, 'correction'], $view);
        $router->post($path . '/stocks/:id/discard', [$this, 'discard'], $view);
        $router->post($path . '/stocks/:id/delete', [$this, 'delete'], $view);
    }

    public function index(Request $request, Response $response): void
    {
        $areaId = $request->getQuery('area_id');
        if ($areaId !== null && !is_string($areaId)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Inventarbereich als Kennung angeben (area_id).');
        }
        // Mindestbestand (Ticket #87): nur Bestaende unter ihrer Grenze.
        $below = $request->getQuery('below_minimum', '0');
        if (!in_array($below, ['0', '1', 'true', 'false'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte below_minimum als 1 oder 0 angeben.');
        }
        $response->json($this->stocks->list(self::account(), Page::fromRequest($request), $areaId, $below === '1' || $below === 'true'));
    }

    public function show(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->get(self::account(), (string) $request->getParam('id'))]);
    }

    public function entries(Request $request, Response $response): void
    {
        $response->json($this->stocks->entries(self::account(), (string) $request->getParam('id'), Page::fromRequest($request)));
    }

    public function create(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->create(self::account(), $request->getBody('area_id'), $this->input($request))], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->update(self::account(), (string) $request->getParam('id'), $this->input($request))]);
    }

    public function receipt(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->receive(self::account(), (string) $request->getParam('id'), $request->getBody('quantity'), $request->getBody('reason'))]);
    }

    public function correction(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->correct(self::account(), (string) $request->getParam('id'), $request->getBody('quantity'), $request->getBody('reason'))]);
    }

    public function discard(Request $request, Response $response): void
    {
        $response->json(['stock' => $this->stocks->discard(self::account(), (string) $request->getParam('id'), $request->getBody('quantity'), $request->getBody('day'), $request->getBody('reason'))]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->stocks->delete(self::account(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    private function input(Request $request): StockInput
    {
        return StockInput::fromInput($request->getBody('name'), $request->getBody('unit'), $request->getBody('minimum'), $request->getBody('description'), $request->getBody('location_id'));
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
