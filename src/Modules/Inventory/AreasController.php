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

/**
 * Endpunkte der Inventarbereiche (Ticket #86): Lesen mit `inventory.view` oder `inventory.manage` (die Liste zeigt jedem, was er
 * sehen darf), Einrichten nur mit `inventory.manage`. Anmeldung, Modulpruefung und Recht stehen an der Route.
 */
final class AreasController implements InventoryRouteSection
{
    public function __construct(private readonly Areas $areas, private readonly LoanAccess $loanAccess = new LoanAccess())
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $read = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/areas', [$this, 'index'], $read);
        $manage = ModuleGate::route($moduleId, [RequirePermission::for(PermissionCatalog::INVENTORY_MANAGE)]);
        $router->get($path . '/accounts', [$this, 'accounts'], $manage);
        $router->post($path . '/areas', [$this, 'create'], $manage);
        $router->post($path . '/areas/:id/update', [$this, 'update'], $manage);
        $router->post($path . '/areas/:id/responsibles', [$this, 'setResponsibles'], $manage);
        $router->post($path . '/areas/:id/selected-accounts', [$this, 'setSelectedAccounts'], $manage);
        $router->post($path . '/areas/:id/delete', [$this, 'delete'], $manage);
    }

    public function index(Request $request, Response $response): void
    {
        // `has_open_books`: der Abschnitt "Offene Buecher" gehoert auch der Klassenleitung, die den Bereich selbst nicht sieht (17.17 Nr. 9).
        $response->json(['areas' => $this->areas->list(self::account()), 'has_open_books' => $this->loanAccess->hasOpenBooks(self::account())]);
    }

    /** Die waehlbaren Konten fuer Verantwortliche und ausgewaehlte Konten. */
    public function accounts(Request $request, Response $response): void
    {
        $response->json(['accounts' => $this->areas->selectableAccounts()]);
    }

    public function create(Request $request, Response $response): void
    {
        $area = $this->areas->create(self::account(), $request->getBody('name'), $request->getBody('kind'), $request->getBody('visibility'), $request->getBody('withdrawal'));
        $response->json(['area' => $this->one($area->id)], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $area = $this->areas->update(self::account(), (string) $request->getParam('id'), $request->getBody('name'), $request->getBody('visibility'), $request->getBody('withdrawal'));
        $response->json(['area' => $this->one($area->id)]);
    }

    public function setResponsibles(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->areas->setResponsibles(self::account(), $id, $request->getBody('account_ids'));
        $response->json(['area' => $this->one($id)]);
    }

    public function setSelectedAccounts(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->areas->setSelectedAccounts(self::account(), $id, $request->getBody('account_ids'));
        $response->json(['area' => $this->one($id)]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->areas->delete(self::account(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    /** Der Bereich in der Form der Liste (fuer den Verwalter, der alle sieht). */
    private function one(string $id): array
    {
        foreach ($this->areas->list(self::account()) as $area) {
            if ($area['id'] === $id) {
                return $area;
            }
        }
        return [];
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
