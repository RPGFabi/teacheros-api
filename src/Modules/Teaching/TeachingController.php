<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Teaching;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte des Unterrichtszugangs (Ticket #20), nur lesend. Modulpruefung und Recht (`teaching.view`) stehen an der Route
 * ({@see TeachingRoutes}), die Objektfrage stellt {@see Teaching} ueber {@see TeachingAccessPolicy}.
 *
 * - `GET /api/teaching`: die heute gueltigen Klassenleitungen und Fachgruppen-Zuordnungen des eigenen Kontos
 * - `GET /api/teaching/classes/:id/students`: die heutigen Mitglieder einer heute geleiteten Klasse
 * - `GET /api/teaching/teaching-groups/:id/students`: die heutigen Mitglieder einer heute zugeordneten Fachgruppe
 */
final class TeachingController
{
    public function __construct(private readonly Teaching $teaching)
    {
    }

    public function overview(Request $request, Response $response): void
    {
        $response->json($this->teaching->overview(self::account()));
    }

    public function classStudents(Request $request, Response $response): void
    {
        $response->json($this->teaching->classStudents(self::account(), (string) $request->getParam('id')));
    }

    public function teachingGroupStudents(Request $request, Response $response): void
    {
        $response->json($this->teaching->teachingGroupStudents(self::account(), (string) $request->getParam('id')));
    }

    private static function account(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
