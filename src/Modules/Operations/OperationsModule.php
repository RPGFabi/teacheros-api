<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Operations;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Bootstrap\ApiRouter;
use TeacherOS\Bootstrap\ModuleRegistration;
use TeacherOS\Shared\Extension\ExtensionPoints;
use TeacherOS\Shared\Modules\ModuleGate;
use TeacherOS\Shared\Security\AuthenticationMiddleware;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\RequirePermission;

final class OperationsModule implements ModuleRegistration
{
    public function register(ApiRouter $router, ExtensionPoints $points): void
    {
        $middleware = ModuleGate::route('core', [RequirePermission::for(PermissionCatalog::OPERATIONS_VIEW)]);
        $status = new OutboxStatus();
        $router->get('/api/operations/outbox', static function (Request $request, Response $response) use ($status): void {
            $response->json(['outbox' => $status->read(AuthenticationMiddleware::actor())]);
        }, $middleware);
        $router->post('/api/operations/outbox/:id/:operation/retry', static function (Request $request, Response $response) use ($status): void {
            $status->retry(AuthenticationMiddleware::actor(), $request->getParam('id'), $request->getParam('operation'));
            $response->json(['outbox' => $status->read(AuthenticationMiddleware::actor())]);
        }, $middleware);
    }
}
