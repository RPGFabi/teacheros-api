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
 * Endpunkte der Buchausleihe (Ticket #89): Recht `inventory.view` oder `inventory.manage`, dann die Regeln von {@see Loans}
 * (Ausgeben und Zuruecknehmen: Verantwortliche; Lesen: Verantwortliche und die Klassenleitung ihrer Klasse). Alle Routen liegen unter
 * `/books/...`; Ausgeben und Zuruecknehmen schreiben (POST), der Rest liest.
 */
final class LoansController implements InventoryRouteSection
{
    public function __construct(private readonly Loans $loans)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $route = ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]);
        $router->get($path . '/books/classes', [$this, 'classes'], $route);
        $router->get($path . '/books/classes/:id/students', [$this, 'classStudents'], $route);
        $router->get($path . '/books/students/:id/loans', [$this, 'ofStudent'], $route);
        $router->get($path . '/books/copies/:id/loans', [$this, 'ofCopy'], $route);
        $router->get($path . '/books/loans', [$this, 'index'], $route);
        $router->post($path . '/books/loans', [$this, 'issue'], $route);
        $router->post($path . '/books/loans/return', [$this, 'takeBack'], $route);
        $router->post($path . '/books/loans/:id/lost', [$this, 'lose'], $route);
    }

    public function classes(Request $request, Response $response): void
    {
        $response->json($this->loans->classes(self::account()));
    }

    public function classStudents(Request $request, Response $response): void
    {
        $response->json($this->loans->classStudents(self::account(), (string) $request->getParam('id')));
    }

    public function ofStudent(Request $request, Response $response): void
    {
        $status = $request->getQuery('status', 'open');
        if (!in_array($status, ['open', 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als open oder all angeben (status).');
        }
        $response->json($this->loans->ofStudent(self::account(), (string) $request->getParam('id'), $status === 'open'));
    }

    public function ofCopy(Request $request, Response $response): void
    {
        $response->json($this->loans->ofCopy(self::account(), (string) $request->getParam('id')));
    }

    public function index(Request $request, Response $response): void
    {
        $status = $request->getQuery('status', 'open');
        if (!in_array($status, ['open', 'returned', 'lost', 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als open, returned, lost oder all angeben (status).');
        }
        $classId = $request->getQuery('class_id');
        if ($classId !== null && !is_string($classId)) {
            throw new CodedException('invalid_request', 400, 'Bitte die Klasse als Kennung angeben (class_id).');
        }
        $without = $request->getQuery('without_class');
        if ($without !== null && $without !== '1') {
            throw new CodedException('invalid_request', 400, 'Bitte without_class als 1 angeben.');
        }
        $response->json($this->loans->list(self::account(), Page::fromRequest($request), $status === 'all' ? null : $status, $classId, $without === '1'));
    }

    public function issue(Request $request, Response $response): void
    {
        $response->json($this->loans->issue(self::account(), $request->getBody('student_id'), $request->getBody('number'), $request->getBody('damage')), 201);
    }

    public function takeBack(Request $request, Response $response): void
    {
        $response->json($this->loans->takeBack(self::account(), $request->getBody('number'), $request->getBody('damage')));
    }

    public function lose(Request $request, Response $response): void
    {
        $response->json($this->loans->lose(self::account(), (string) $request->getParam('id')));
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
