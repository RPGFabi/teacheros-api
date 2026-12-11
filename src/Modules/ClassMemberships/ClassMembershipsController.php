<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\Classes\SchoolClass;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte der Klassenmitgliedschaften (Ticket #73). Modulpruefung und Rechte (`students.view`, `students.manage`) stehen an der
 * Route ({@see ClassMembershipRoutes}); Fehler mit Code uebersetzt der ApiRouter.
 *
 * - `GET ?class_id=…&on=JJJJ-MM-TT`: Mitglieder der Klasse an dem Tag (ohne `on` heute) und, getrennt, die erst danach beginnenden
 *   (`upcoming`)
 * - `GET ?student_id=…`: alle Klassenmitgliedschaften der Schueler/in, die neueste zuerst
 * - beide Parameter zugleich: `400 invalid_request`
 */
final class ClassMembershipsController
{
    public function __construct(private readonly ClassMemberships $memberships)
    {
    }

    public function index(Request $request, Response $response): void
    {
        $classId = $request->getQuery('class_id');
        $studentId = $request->getQuery('student_id');
        if ($classId !== null && $studentId !== null) {
            throw new CodedException('invalid_request', 400, 'Bitte entweder die Klasse (class_id) oder die Schüler/in (student_id) angeben, nicht beide.');
        }
        if ($studentId !== null) {
            $studentId = self::string($studentId, 'die Schüler/in (student_id)');
            $response->json(['class_memberships' => self::arrays($this->memberships->ofStudent($studentId))]);
            return;
        }
        $classId = self::string($classId, 'die Klasse (class_id) oder die Schüler/in (student_id)');
        $on = $request->getQuery('on');
        $day = $on === null ? $this->memberships->today() : Validity::day($on, 'den Tag (on)');
        $response->json([
            'on' => $day,
            'class_memberships' => self::arrays($this->memberships->membersOn($classId, $day)),
            'upcoming' => self::arrays($this->memberships->upcomingIn($classId, $day)),
        ]);
    }

    /** Zielklassen fuer den Klassenwechsel der Mitgliedschaft `:id` (Recht `students.manage`): `{"classes": [...]}` wie `GET /api/classes/selectable`. */
    public function changeTargets(Request $request, Response $response): void
    {
        $classes = $this->memberships->changeTargets((string) $request->getParam('id'));
        $response->json(['classes' => array_map(static fn (SchoolClass $c): array => $c->toArray(), $classes)]);
    }

    public function create(Request $request, Response $response): void
    {
        $membership = $this->memberships->create(
            AuthenticationMiddleware::actor(),
            self::string($request->getBody('class_id'), 'die Klasse (class_id)'),
            self::string($request->getBody('student_id'), 'die Schüler/in (student_id)'),
            $request->getBody('starts_on'),
            $request->getBody('ends_on'),
        );
        $response->json(['class_membership' => $membership->toArray()], 201);
    }

    public function end(Request $request, Response $response): void
    {
        $membership = $this->memberships->end(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('ends_on'));
        $response->json(['class_membership' => $membership->toArray()]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->memberships->delete(AuthenticationMiddleware::actor(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    /** Klassenwechsel: `{class_id, changes_on}`; Antwort mit der beendeten (`ended`) und der neuen Mitgliedschaft (`class_membership`). */
    public function change(Request $request, Response $response): void
    {
        [$ended, $next] = $this->memberships->change(
            AuthenticationMiddleware::actor(),
            (string) $request->getParam('id'),
            self::string($request->getBody('class_id'), 'die neue Klasse (class_id)'),
            $request->getBody('changes_on'),
        );
        $response->json(['ended' => $ended->toArray(), 'class_membership' => $next->toArray()], 201);
    }

    /**
     * @param list<ClassMembershipView> $views
     * @return list<array<string,mixed>>
     */
    private static function arrays(array $views): array
    {
        return array_map(static fn (ClassMembershipView $v): array => $v->toArray(), $views);
    }

    /** @throws CodedException `invalid_request` (400) */
    private static function string(mixed $value, string $what): string
    {
        if (!is_string($value) || $value === '') {
            throw new CodedException('invalid_request', 400, "Bitte {$what} angeben.");
        }
        return $value;
    }
}
