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

/** Endpunkt der Entnahme (Ticket #87): Recht `inventory.view` oder `inventory.manage`, dann die Policy des Bereichs ({@see Withdrawals}). */
final class WithdrawalsController implements InventoryRouteSection
{
    public function __construct(private readonly Withdrawals $withdrawals)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $view = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->post($path . '/stocks/:id/withdrawal', [$this, 'withdraw'], $view);
    }

    public function withdraw(Request $request, Response $response): void
    {
        $stock = $this->withdrawals->withdraw(
            AuthenticationMiddleware::current()->account->publicUserId,
            (string) $request->getParam('id'),
            $request->getBody('quantity'),
            $request->getBody('day'),
            $request->getBody('reason'),
        );
        $response->json(['stock' => $stock]);
    }
}
