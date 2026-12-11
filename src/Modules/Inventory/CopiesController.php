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

/**
 * Endpunkte der Exemplare (Ticket #88): Recht `inventory.view` oder `inventory.manage`, dann die Policy der Buecherverwaltung
 * ({@see Copies}). Austragen, Zurueckholen und Loeschen eines Exemplars sind die Endpunkte der Einzelstuecke (`/items/:id/...`).
 */
final class CopiesController implements InventoryRouteSection
{
    public function __construct(private readonly Copies $copies)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $route = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/books/copies', [$this, 'index'], $route);
        $router->get($path . '/books/copies/:id', [$this, 'show'], $route);
        $router->post($path . '/books/titles/:id/copies', [$this, 'create'], $route);
        $router->post($path . '/books/titles/:id/adopt', [$this, 'adopt'], $route);
    }

    public function index(Request $request, Response $response): void
    {
        $status = $request->getQuery('status', 'present');
        if (!in_array($status, ['present', 'discarded', 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als present, discarded oder all angeben (status).');
        }
        $titleId = $request->getQuery('title_id');
        if ($titleId !== null && !is_string($titleId)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Buchtitel als Kennung angeben (title_id).');
        }
        $response->json($this->copies->list(self::account(), Page::fromRequest($request), $titleId, $status === 'all' ? null : $status));
    }

    public function show(Request $request, Response $response): void
    {
        $response->json(['copy' => $this->copies->get(self::account(), (string) $request->getParam('id'))]);
    }

    public function create(Request $request, Response $response): void
    {
        $result = $this->copies->create(self::account(), (string) $request->getParam('id'), $request->getBody('quantity'), $request->getBody('request_id'));
        $response->json($result, $result['replayed'] ? 200 : 201);
    }

    public function adopt(Request $request, Response $response): void
    {
        $result = $this->copies->adopt(self::account(), (string) $request->getParam('id'), $request->getBody('barcode'));
        $response->json($result, $result['already_adopted'] ? 200 : 201);
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
