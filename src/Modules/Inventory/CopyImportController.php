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
 * Endpunkt der CSV-Uebernahme (Ticket #88): `POST .../books/import` mit `file` (base64) und `commit` (Vorgabe false = Vorschau).
 * Vorschau 200, Uebernahme 201; hat eine Zeile einen Fehler, ist die Antwort auch bei `commit` 409 `import_has_errors` mit denselben
 * Zeilen wie die Vorschau und es wurde nichts uebernommen ({@see CopyImports}).
 */
final class CopyImportController implements InventoryRouteSection
{
    public function __construct(private readonly CopyImports $imports)
    {
    }

    public function register(ApiRouter $router, string $moduleId, string $path): void
    {
        $router->post($path . '/books/import', [$this, 'import'], ModuleGate::route($moduleId, [RequirePermission::forAny([PermissionCatalog::INVENTORY_VIEW, PermissionCatalog::INVENTORY_MANAGE])]));
    }

    public function import(Request $request, Response $response): void
    {
        $commit = $request->getBody('commit', false);
        if (!is_bool($commit)) {
            throw new CodedException('invalid_request', 400, 'Bitte angeben, ob übernommen werden soll (commit: true oder false).');
        }
        $result = $this->imports->run(AuthenticationMiddleware::current()->account->publicUserId, $request->getBody('file'), $commit);
        if ($commit && !$result['committed']) {
            $response->json(['error' => 'In der Datei gibt es Fehler. Es wurde nichts übernommen.', 'code' => 'import_has_errors'] + $result, 409);
            return;
        }
        $response->json($result, $commit ? 201 : 200);
    }
}
