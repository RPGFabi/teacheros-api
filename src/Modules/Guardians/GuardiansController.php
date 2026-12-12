<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte der Erziehungsberechtigten (Ticket #100). Modulpruefung und Rechte stehen an der Route ({@see GuardianRoutes}); Fehler mit
 * Code uebersetzt der ApiRouter. Jede Aenderung antwortet mit der aktuellen Uebersicht des Kindes.
 */
final class GuardiansController
{
    public function __construct(private readonly Guardians $guardians)
    {
    }

    public function index(Request $request, Response $response): void
    {
        $response->json($this->guardians->overview(self::viewer(), (string) $request->getParam('id')));
    }

    public function add(Request $request, Response $response): void
    {
        $studentId = (string) $request->getParam('id');
        $link = $this->guardians->add(
            AuthenticationMiddleware::actor(),
            $studentId,
            PersonChoice::fromInput($request->getBody('person_id'), $request->getBody('person'), $request->getBody('allow_duplicate')),
            $request->getBody('relationship'),
            $request->getBody('can_view'),
            $request->getBody('can_contact'),
            $request->getBody('starts_on'),
            $request->getBody('ends_on'),
        );
        $response->json(['id' => $link->id, ...$this->guardians->overview(self::viewer(), $studentId)], 201);
    }

    public function update(Request $request, Response $response): void
    {
        $link = $this->guardians->update(
            AuthenticationMiddleware::actor(),
            (string) $request->getParam('id'),
            $request->getBody('relationship'),
            $request->getBody('can_view'),
            $request->getBody('can_contact'),
        );
        $response->json($this->guardians->overview(self::viewer(), $link->studentId));
    }

    public function end(Request $request, Response $response): void
    {
        $link = $this->guardians->end(AuthenticationMiddleware::actor(), (string) $request->getParam('id'), $request->getBody('ends_on'));
        $response->json($this->guardians->overview(self::viewer(), $link->studentId));
    }

    public function delete(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->guardians->delete(AuthenticationMiddleware::actor(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    public function contactDetails(Request $request, Response $response): void
    {
        $details = $this->guardians->setContactDetails(
            AuthenticationMiddleware::actor(),
            (string) $request->getParam('id'),
            ContactDetails::fromInput($request->getBody('phones'), $request->getBody('address')),
        );
        $response->json(['person_id' => (string) $request->getParam('id'), ...$details->toArray()]);
    }

    public function addEmergencyContact(Request $request, Response $response): void
    {
        $contact = $this->guardians->addEmergencyContact(
            AuthenticationMiddleware::actor(),
            (string) $request->getParam('id'),
            $request->getBody('name'),
            $request->getBody('relationship'),
            $request->getBody('phone'),
        );
        $response->json(['emergency_contact' => $contact], 201);
    }

    public function updateEmergencyContact(Request $request, Response $response): void
    {
        $contact = $this->guardians->updateEmergencyContact(
            AuthenticationMiddleware::actor(),
            (string) $request->getParam('id'),
            $request->getBody('name'),
            $request->getBody('relationship'),
            $request->getBody('phone'),
        );
        $response->json(['emergency_contact' => $contact]);
    }

    public function deleteEmergencyContact(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $this->guardians->deleteEmergencyContact(AuthenticationMiddleware::actor(), $id);
        $response->json(['deleted' => true, 'id' => $id]);
    }

    private static function viewer(): string
    {
        return AuthenticationMiddleware::current()->account->publicUserId;
    }
}
