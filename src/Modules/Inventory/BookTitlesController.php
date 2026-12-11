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

/** Endpunkte der Buchtitel (Ticket #88): Recht `inventory.view` oder `inventory.manage`, dann die Policy der Buecherverwaltung ({@see BookTitles}). */
final class BookTitlesController implements InventoryRouteSection
{
    public function __construct(private readonly BookTitles $titles)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $route = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/books/titles', [$this, 'index'], $route);
        $router->get($path . '/books/titles/:id', [$this, 'show'], $route);
        $router->post($path . '/books/titles', [$this, 'create'], $route);
        $router->post($path . '/books/titles/:id/update', [$this, 'update'], $route);
        $router->post($path . '/books/titles/:id/delete', [$this, 'delete'], $route);
    }

    public function index(Request $request, Response $response): void
    {
        $response->json($this->titles->list(self::account(), Page::fromRequest($request)));
    }

    public function show(Request $request, Response $response): void
    {
        $response->json(['title' => $this->titles->get(self::account(), (string) $request->getParam('id'))]);
    }

    public function create(Request $request, Response $response): void
    {
        $input = BookTitleInput::fromInput($request->getBody('title'), $request->getBody('isbn'));
        $response->json(['title' => $this->titles->create(self::account(), $input)], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $input = BookTitleInput::fromInput($request->getBody('title'), $request->getBody('isbn'));
        $response->json(['title' => $this->titles->update(self::account(), (string) $request->getParam('id'), $input)]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->titles->delete(self::account(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
