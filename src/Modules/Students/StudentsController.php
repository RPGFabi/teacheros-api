<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte der Schueler/innen (Ticket #72). Modulpruefung und Rechte (`students.view`, `students.manage`) stehen an der Route
 * ({@see StudentRoutes}); Fehler mit Code uebersetzt der ApiRouter. Den Dienst bringt das Modul mit ({@see StudentsModule}).
 * Antworten auf Anlegen, Umbenennen, Detail, Austritt, Ruecknahme und Rueckkehr tragen neben der Schueler/in (mit `status`) den
 * Dublettenhinweis `possible_duplicates` und die Austritte als Historie `leaves`. Die Liste filtert mit `status=active|left|all`
 * (Standard `active`, Ticket #75).
 */
final class StudentsController
{
    public function __construct(private readonly Students $students, private readonly Clock $clock)
    {
    }

    public function index(Request $request, Response $response): void
    {
        $search = $request->getQuery('q', '');
        if (!is_string($search)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Suchtext als Text angeben (q).');
        }
        $status = $request->getQuery('status', StudentLeaveRules::STATUS_ACTIVE);
        if (!in_array($status, [StudentLeaveRules::STATUS_ACTIVE, StudentLeaveRules::STATUS_LEFT, 'all'], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Status als active, left oder all angeben (status).');
        }
        $page = $this->students->list(
            $search,
            self::number($request->getQuery('page'), 1, 1_000_000, 'page', 1),
            self::number($request->getQuery('per_page'), 1, Students::MAX_PER_PAGE, 'per_page', Students::DEFAULT_PER_PAGE),
            $status === 'all' ? null : $status,
        );
        $response->json([
            'students' => array_map(static fn (Student $s): array => $s->toArray(), $page['students']),
            'page' => $page['page'],
            'per_page' => $page['per_page'],
            'total' => $page['total'],
        ]);
    }

    public function show(Request $request, Response $response): void
    {
        $this->respond($response, $this->students->get((string) $request->getParam('id')));
    }

    /** Hinweise vor dem Austritt (Ticket #89); der Austritt selbst bleibt unberuehrt. */
    public function leaveWarnings(Request $request, Response $response): void
    {
        $response->json(['warnings' => $this->students->leaveWarnings((string) $request->getParam('id'))]);
    }

    public function create(Request $request, Response $response): void
    {
        $input = StudentInput::fromInput($request->getBody('first_name'), $request->getBody('last_name'), $request->getBody('birth_date'), $this->clock);
        $this->respond($response, $this->students->create(AuthenticationMiddleware::actor(), $input), 201);
    }

    public function update(Request $request, Response $response): void
    {
        $student = $this->students->rename(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('first_name'), $request->getBody('last_name'));
        $this->respond($response, $student);
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->students->delete(AuthenticationMiddleware::actor(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    public function leave(Request $request, Response $response): void
    {
        $this->respond($response, $this->students->leave(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('last_day')));
    }

    public function withdrawLeave(Request $request, Response $response): void
    {
        $this->respond($response, $this->students->withdrawLeave(AuthenticationMiddleware::actor(), (string) $request->getParam('id')));
    }

    public function return(Request $request, Response $response): void
    {
        $this->respond($response, $this->students->return(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('returns_on')));
    }

    private function respond(Response $response, Student $student, int $status = 200): void
    {
        $response->json([
            'student' => $student->toArray(),
            'possible_duplicates' => $this->students->possibleDuplicates($student),
            'leaves' => array_map(static fn (StudentLeave $l): array => $l->toArray(), $this->students->leavesOf($student)),
        ], $status);
    }

    /** Ganze Zahl im Bereich; fehlt der Parameter, gilt $default. */
    private static function number(mixed $value, int $min, int $max, string $name, int $default): int
    {
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[0-9]{1,9}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new CodedException('invalid_request', 400, "Bitte {$name} als ganze Zahl von {$min} bis {$max} angeben.");
        }
        return (int) $value;
    }
}
