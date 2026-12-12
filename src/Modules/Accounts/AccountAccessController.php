<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\AccountAccessView;
use TeacherOS\Shared\Security\AccountAction;
use TeacherOS\Shared\Security\AuthenticationMiddleware;
use TeacherOS\Shared\Security\PermissionOverrideAction;
use TeacherOS\Shared\Security\RoleAssignmentAction;

/**
 * Zuweisungen und Aktionen eines Kontos: Kontodetail lesen (Ticket #34), Rollen einzeln vergeben und entziehen
 * ({@see RoleAssignmentAction}), Einzelrechte gewaehren, entziehen und zuruecksetzen ({@see PermissionOverrideAction},
 * Ticket #36) und die Aktionen am Konto selbst ({@see AccountAction}). Rechte prueft jeweils die Route, Fehler mit Code
 * uebersetzt der ApiRouter. Alle Aenderungen laufen ueber {@see AccessAdministration}; jede Antwort ist die aktuelle
 * Lesesicht. Scheitert bei einer Kontoaktion nur der Abgleich mit dem Anmeldedienst, ist die Antwort 200 und die Lesesicht
 * nennt den Aufruf in `account.open_calls` ("Abgleich offen").
 */
final class AccountAccessController
{
    public static function show(Request $request, Response $response): void
    {
        $response->json(self::view((string) $request->getParam('id')));
    }

    public static function assign(Request $request, Response $response): void
    {
        $roleId = $request->getBody('role_id');
        if (!is_string($roleId) || trim($roleId) === '') {
            throw new CodedException('role_required', 400, 'Bitte eine Rolle angeben.');
        }
        self::changeRole($request, $response, trim($roleId), RoleAssignmentAction::Assign);
    }

    public static function revoke(Request $request, Response $response): void
    {
        self::changeRole($request, $response, (string) $request->getParam('roleId'), RoleAssignmentAction::Revoke);
    }

    /** Handler fuer `POST /api/accounts/:id/permissions/<aktion>` mit `{permission}`. */
    public static function permissionOverride(PermissionOverrideAction $action): \Closure
    {
        return static function (Request $request, Response $response) use ($action): void {
            $permission = self::permissionFrom($request);
            self::change($request, $response, fn (Actor $actor, string $accountId) => (new AccessAdministration())->changePermissionOverride($actor, $accountId, $permission, $action));
        };
    }

    /** Handler fuer `POST /api/accounts/:id/<pfad der Aktion>` ({@see AccountAction::path()}). */
    public static function accountAction(AccountAction $action): \Closure
    {
        return static function (Request $request, Response $response) use ($action): void {
            self::change($request, $response, fn (Actor $actor, string $accountId) => (new AccessAdministration())->performAccountAction($actor, $action, $accountId));
        };
    }

    /**
     * `POST /api/accounts/:id/person` mit `person_id` oder `person` und `allow_duplicate` (Ticket #99): haengt das Konto auf eine
     * andere Person um und beendet alle seine Sitzungen ({@see AccountPersonLinks}). Scheitert nur das Unterrichten des Anmeldedienstes,
     * ist die Antwort 200 und `account.open_calls` nennt `revoke_sessions`.
     */
    public static function changePerson(Request $request, Response $response): void
    {
        $person = PersonChoice::fromInput($request->getBody('person_id'), $request->getBody('person'), $request->getBody('allow_duplicate'));
        self::change($request, $response, static function (Actor $actor, string $accountId) use ($person): void {
            (new AccountPersonLinks())->change($actor, $accountId, $person);
        });
    }

    private static function changeRole(Request $request, Response $response, string $roleId, RoleAssignmentAction $action): void
    {
        self::change($request, $response, fn (Actor $actor, string $accountId) => (new AccessAdministration())->changeRole($actor, $accountId, $roleId, $action));
    }

    /** Fuehrt eine Aenderung am Konto der Route aus und antwortet mit der aktuellen Lesesicht. @param callable(Actor, string): void $change */
    private static function change(Request $request, Response $response, callable $change): void
    {
        $accountId = (string) $request->getParam('id');
        $change(AuthenticationMiddleware::actor(), $accountId);
        $response->json(self::view($accountId));
    }

    private static function permissionFrom(Request $request): string
    {
        $permission = $request->getBody('permission');
        if (!is_string($permission) || trim($permission) === '') {
            throw new CodedException('permission_required', 400, 'Bitte ein Recht angeben.');
        }
        return trim($permission);
    }

    /** @return array<string,mixed> */
    private static function view(string $accountId): array
    {
        return (new AccountAccessView())->for($accountId, AuthenticationMiddleware::current()->account->publicUserId);
    }
}
