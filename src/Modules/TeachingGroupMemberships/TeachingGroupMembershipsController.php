<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte der Fachgruppenmitgliedschaften (Ticket #74). Modulpruefung und Rechte (`students.view`, `students.manage`) stehen an
 * der Route ({@see TeachingGroupMembershipRoutes}); Fehler mit Code uebersetzt der ApiRouter.
 *
 * - `GET ?teaching_group_id=…&on=JJJJ-MM-TT`: Mitglieder der Fachgruppe an dem Tag (ohne `on` heute)
 * - `GET ?student_id=…`: alle Fachgruppenmitgliedschaften der Schueler/in, die neueste zuerst
 */
final class TeachingGroupMembershipsController
{
    public function __construct(private readonly TeachingGroupMemberships $memberships)
    {
    }

    public function index(Request $request, Response $response): void
    {
        $groupId = $request->getQuery('teaching_group_id');
        $studentId = $request->getQuery('student_id');
        if (is_string($studentId) && $studentId !== '' && $groupId === null) {
            $response->json(['teaching_group_memberships' => self::arrays($this->memberships->ofStudent($studentId))]);
            return;
        }
        $groupId = self::string($groupId, 'die Fachgruppe (teaching_group_id) oder die Schüler/in (student_id)');
        $on = $request->getQuery('on');
        $day = $on === null ? $this->memberships->today() : Validity::day($on, 'den Tag (on)');
        $response->json(['on' => $day, 'teaching_group_memberships' => self::arrays($this->memberships->membersOn($groupId, $day))]);
    }

    public function create(Request $request, Response $response): void
    {
        $membership = $this->memberships->create(
            AuthenticationMiddleware::actor(),
            self::string($request->getBody('teaching_group_id'), 'die Fachgruppe (teaching_group_id)'),
            self::string($request->getBody('student_id'), 'die Schüler/in (student_id)'),
            $request->getBody('starts_on'),
            $request->getBody('ends_on'),
        );
        $response->json(['teaching_group_membership' => $membership->toArray()], 201);
    }

    /** Sammelhinzufuegen: `{teaching_group_id, class_id, on?}`; Antwort `{on, added, skipped}`. */
    public function addClass(Request $request, Response $response): void
    {
        $result = $this->memberships->addClass(
            AuthenticationMiddleware::actor(),
            self::string($request->getBody('teaching_group_id'), 'die Fachgruppe (teaching_group_id)'),
            self::string($request->getBody('class_id'), 'die Klasse (class_id)'),
            $request->getBody('on'),
        );
        $response->json($result->toArray(), 201);
    }

    public function end(Request $request, Response $response): void
    {
        $membership = $this->memberships->end(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('ends_on'));
        $response->json(['teaching_group_membership' => $membership->toArray()]);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->memberships->delete(AuthenticationMiddleware::actor(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    /**
     * @param list<TeachingGroupMembershipView> $views
     * @return list<array<string,mixed>>
     */
    private static function arrays(array $views): array
    {
        return array_map(static fn (TeachingGroupMembershipView $v): array => $v->toArray(), $views);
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
