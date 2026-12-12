<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonDirectory;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\AccountStatus;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * HTTP-Endpunkte der Kontenverwaltung (Ticket #26). Rechte pruefen die Routen
 * (`accounts.view`, `accounts.invite`), Fehler mit Code uebersetzt der ApiRouter. Jede Einladung nennt die Person des Kontos
 * (Ticket #99): `person_id` oder `person` (`first_name`, `last_name`) mit `allow_duplicate`; die Personensuche dazu ist
 * {@see self::persons()}.
 */
final class AccountsController
{
    public static function index(Request $request, Response $response): void
    {
        $response->json(['accounts' => (new AccountRepository())->listAll()]);
    }

    public static function invite(Request $request, Response $response): void
    {
        $ids = InvitationIdentifiers::from($request->getBody('email'), $request->getBody('login_name'));

        $person = PersonChoice::fromInput($request->getBody('person_id'), $request->getBody('person'), $request->getBody('allow_duplicate'));

        $result = (new AccountInvitations())->invite($ids->email, $ids->loginName, self::actor(), $person);
        $response->json(self::payload($result), 201);
    }

    /**
     * Personensuche fuer Einladen und Umhaengen (`q`: Teile von Vor- und Nachname): hoechstens 20 Treffer mit "Konto ja/nein";
     * Geburtsdatum und Klasse nur mit `students.view` ({@see PersonDirectory}).
     */
    public static function persons(Request $request, Response $response): void
    {
        $search = $request->getQuery('q', '');
        if (!is_string($search)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Suchtext als Text angeben (q).');
        }
        $response->json(['persons' => (new PersonDirectory())->search(self::actor()->accountId, $search)]);
    }

    public static function reinvite(Request $request, Response $response): void
    {
        $result = (new AccountInvitations())->reinvite((string) $request->getParam('id'), self::actor());
        $response->json(self::payload($result));
    }

    /**
     * `POST /api/accounts/:id/password-reset` (Ticket #30): startet oder setzt einen verwalteten Passwort-Reset fort und stellt einen neuen
     * Einmal-Code aus. Nur bei bestaetigtem Erfolg enthaelt die Antwort die Karte mit `reset_code` (einmalig, nirgends gespeichert); sonst
     * `password_reset_incomplete` und der Zugang bleibt gesperrt ({@see PasswordResets}).
     */
    public static function resetPassword(Request $request, Response $response): void
    {
        $card = (new PasswordResets())->issue(self::actor(), (string) $request->getParam('id'));
        $response->json([
            'account' => [
                'id' => $card->accountId,
                'login_name' => $card->loginName,
                'person' => $card->personId === null ? null : ((new AccountRepository())->persons([$card->accountId])[$card->accountId] ?? null),
            ],
            'reset_code' => $card->code,
            'reset_expires_at' => $card->expiresAt,
        ]);
    }

    private static function actor(): Actor
    {
        return Actor::account(AuthenticationMiddleware::current()->account->publicUserId);
    }

    /**
     * `invite_code` und `invite_expires_at` stehen nur im Ergebnis dieses Aufrufs (einmalig) und werden nirgends
     * gespeichert; `null`, wenn der Anmeldedienst sie nicht liefert (kein Code bei Einladung per E-Mail).
     */
    private static function payload(InvitationResult $result): array
    {
        return [
            'account' => [
                'id' => $result->publicUserId,
                'email' => $result->email,
                'login_name' => $result->loginName,
                'status' => AccountStatus::Invited->value,
                'invited_at' => $result->invitedAt,
                'person' => $result->personId === null ? null : ((new AccountRepository())->persons([$result->publicUserId])[$result->publicUserId] ?? null),
            ],
            'invite_code' => $result->inviteCode,
            'invite_expires_at' => $result->inviteExpiresAt,
        ];
    }
}
