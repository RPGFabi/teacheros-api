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

/** Endpunkte der Schaeden (Ticket #87): Recht `inventory.view` oder `inventory.manage`, dann die Policy des Bereichs ({@see Damages}). */
final class DamagesController implements InventoryRouteSection
{
    public function __construct(private readonly Damages $damages)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/damages', [$this, 'index'], $view);
        $router->get($path . '/items/:id/damages', [$this, 'ofItem'], $view);
        $router->post($path . '/damages', [$this, 'report'], $view);
        $router->post($path . '/damages/:id/repair', [$this, 'repair'], $view);
    }

    public function index(Request $request, Response $response): void
    {
        $status = $request->getQuery('status', 'all');
        if (!in_array($status, ['open', 'repaired', 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als open, repaired oder all angeben (status).');
        }
        $areaId = self::queryId($request, 'area_id', 'den Inventarbereich');
        $itemId = self::queryId($request, 'item_id', 'das Einzelstück');
        $response->json($this->damages->list(self::account(), Page::fromRequest($request), $areaId, $itemId, $status === 'all' ? null : $status));
    }

    /** Die Schaeden eines Einzelstuecks, die neuesten zuerst. */
    public function ofItem(Request $request, Response $response): void
    {
        $response->json($this->damages->list(self::account(), Page::fromRequest($request), null, (string) $request->getParam('id'), null));
    }

    public function report(Request $request, Response $response): void
    {
        $response->json(['damage' => $this->damages->report(self::account(), $request->getBody('item_id'), $request->getBody('description'), $request->getBody('day'))], 201);
    }

    public function repair(Request $request, Response $response): void
    {
        $response->json(['damage' => $this->damages->repair(self::account(), (string) $request->getParam('id'), $request->getBody('day'))]);
    }

    private static function queryId(Request $request, string $name, string $what): ?string
    {
        $value = $request->getQuery($name);
        if ($value !== null && !is_string($value)) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} als Kennung angeben ({$name}).");
        }
        return $value;
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
