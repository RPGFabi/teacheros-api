<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use Hoelzle\Core\Database\DB;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonDirectory;
use TeacherOS\Modules\Persons\PersonRepository;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\AuthService\InviteAnswer;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\Account;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\AccountStatus;
use TeacherOS\Shared\Security\ActorPermissions;
use TeacherOS\Shared\Security\AdminProtection;
use TeacherOS\Shared\Security\MfaRequirementSync;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\SchuladminAccount;
use TeacherOS\Shared\Uuid;

/**
 * Einladung (GLOSSARY.md): der einzige Weg, auf dem ein Konto entsteht (ADR 0002 G5).
 *
 * Ablauf: zuerst der idempotente Aufruf des Anmeldedienstes, danach Konto, Rolle und Audit-Eintrag
 * in einer DB-Transaktion. Scheitert der Anmeldedienst, ist lokal nichts passiert; scheitert danach
 * die Transaktion, bringt die Wiederholung denselben Endzustand (zweite Mail als Nebenwirkung).
 *
 * Person (Ticket #99, ADR 0009): Jede Einladung im Web gehoert zu einer Person, einer vorhandenen oder einer, die in derselben
 * Transaktion wie das Konto entsteht; faellt der Anmeldedienst aus, entsteht also auch keine Person. Eine Person hat hoechstens ein
 * Konto (Pruefung vorab, in der Transaktion unter Sperre und als Eindeutigkeit der Datenbank). Nur der Schuladmin hat keine Person.
 */
final class AccountInvitations
{
    public function __construct(
        private readonly AuthServiceClient $authService = new AuthServiceClient(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly AccessAdministration $access = new AccessAdministration(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly SchuladminAccount $schuladmin = new SchuladminAccount(),
        private readonly PersonRepository $persons = new PersonRepository(),
    ) {
    }

    /**
     * Laedt den Schuladmin ein (CLI, Akteur `cli`): das eine technische Erstkonto der Schulinstanz (ADR 0002, Nachtrag #98).
     * Ist das Schuladmin-Konto schon angenommen worden (aktiv oder deaktiviert), lehnt der Aufruf ab (`admin_exists`); ein verlorener
     * Zugang wird mit {@see self::restoreSchuladmin()} wiederhergestellt. Eine noch nicht angenommene Einladung darf erneut ergehen,
     * auch an eine andere Adresse: die fruehere wird dann ersetzt (beim Anmeldedienst geloescht, lokal entfernt, mit eigenem
     * Audit-Eintrag `account.invitation_withdrawn`).
     *
     * E-Mail und Anmeldename sind schon normalisiert ({@see InvitationIdentifiers}).
     *
     * @throws CodedException `already_active`, `account_inactive`, `account_in_use`, `username_taken`, `email_taken`, `admin_exists`,
     *                        `operation_in_progress`
     * @throws \TeacherOS\Shared\AuthService\AuthServiceUnavailableException
     */
    public function inviteFirstSchuladmin(?string $email, ?string $loginName): InvitationResult
    {
        return $this->schuladmin->exclusively(fn () => $this->inviteSchuladminExclusively($email, $loginName));
    }

    private function inviteSchuladminExclusively(?string $email, ?string $loginName): InvitationResult
    {
        $actor = Actor::cli();
        $target = $this->findTarget($email, $loginName);

        $holders = $this->schuladmin->ids();
        foreach ($holders as $id) {
            if ($this->accounts->findByPublicUserId($id)?->status !== AccountStatus::Invited) {
                throw new CodedException('admin_exists', 409, 'Es gibt schon ein Schuladmin-Konto. Einen verlorenen Zugang stellt bin/restore-schuladmin.php wieder her.');
            }
        }
        if ($target !== null && !in_array($target->publicUserId, $holders, true) && $this->hasAccess($target->publicUserId)) {
            throw new CodedException('account_in_use', 409, 'Dieses Konto hat schon Rollen oder Rechte und kann nicht Schuladmin werden.');
        }
        if ($target?->personId !== null) {
            throw new CodedException('account_has_person', 409, 'Dieses Konto gehört zu einer Person und kann nicht Schuladmin werden. Der Schuladmin ist ein technisches Konto ohne Person.');
        }
        $replaced = array_values(array_filter($holders, static fn (string $id) => $id !== $target?->publicUserId));

        $answer = $this->authService->invite($email, $loginName);
        foreach ($replaced as $oldId) {
            $this->authService->deleteUser($oldId);
        }
        $name = $this->loginNameFor($answer, $target, $email, $loginName);
        $reinvited = $target !== null || $replaced !== [];

        $invitedAt = null;
        $this->transaction(function () use ($target, $answer, $email, $name, $actor, $replaced, $reinvited, &$invitedAt): void {
            SchuladminAccount::lockMutex();
            foreach ($replaced as $oldId) {
                $this->access->revokeAllRoles($oldId, $actor);
                $this->audit->record($actor, AuditLog::ACCOUNT_INVITATION_WITHDRAWN, 'account', $oldId);
                $this->accounts->delete($oldId);
            }
            $invitedAt = $this->storeInvitation($target, $answer, $email, $name);
            $this->audit->record(
                $actor,
                $reinvited ? AuditLog::ACCOUNT_REINVITED : AuditLog::ACCOUNT_INVITED,
                'account',
                $answer->publicUserId,
                $replaced === [] ? null : ['replaces_invitations' => count($replaced)],
            );
            $this->access->grantSchuladmin($answer->publicUserId, $actor);
        });

        return new InvitationResult($answer->publicUserId, $email, $name, $reinvited, $invitedAt, $answer->inviteCode, $answer->expiresAt);
    }

    /**
     * Stellt den Zugang des Schuladmins neu aus (CLI, Akteur `cli`; ADR 0002, Nachtrag #98): Das bisherige Konto wird beim
     * Anmeldedienst geloescht (Passwort, TOTP und Sitzungen fallen weg) und durch eine neue Einladung mit eigener Kontokennung ersetzt.
     * Passwort und TOTP richtet die Person bei der Annahme neu ein. Ohne Angabe bleiben E-Mail und Anmeldename; weitere Rollen des alten
     * Kontos werden nicht uebernommen.
     *
     * Reihenfolge: erst der alte Zugang (Anmeldedienst, dann die lokale Sitzungsgrenze), dann die neue Einladung, zuletzt der Tausch in
     * einer Transaktion. Bricht es dazwischen ab, ist der alte Zugang beendet und die Wiederholung fuehrt zu Ende.
     *
     * @throws CodedException `admin_not_found`, `username_taken`, `email_taken`, `already_active`, `operation_in_progress` (alle 409)
     * @throws \TeacherOS\Shared\AuthService\AuthServiceUnavailableException
     */
    public function restoreSchuladmin(?string $email = null, ?string $loginName = null): InvitationResult
    {
        return $this->schuladmin->exclusively(fn () => $this->restoreSchuladminExclusively($email, $loginName));
    }

    private function restoreSchuladminExclusively(?string $email, ?string $loginName): InvitationResult
    {
        $actor = Actor::cli();
        $id = $this->schuladmin->ids()[0] ?? null;
        $old = $id === null ? null : $this->accounts->findByPublicUserId($id);
        if ($old === null) {
            throw new CodedException('admin_not_found', 409, 'Es gibt noch kein Schuladmin-Konto. Das erste richtet bin/invite-first-admin.php ein.');
        }
        $loginName ??= $this->ownLoginName($old);
        $email ??= $old->email;
        $this->assertFreeFor($old, $email, $loginName);

        $this->authService->deleteUser($old->publicUserId);
        $this->access->endLocalSessions($old->publicUserId);

        $answer = $this->authService->invite($email, $loginName);
        if ($answer->alreadyActive) {
            throw new CodedException('already_active', 409, 'Beim Anmeldedienst gibt es unter dieser E-Mail-Adresse oder diesem Anmeldenamen schon ein anderes aktives Konto.');
        }
        $name = $this->loginNameFor($answer, null, $email, $loginName);

        $invitedAt = null;
        $this->transaction(function () use ($old, $answer, $email, $name, $actor, &$invitedAt): void {
            SchuladminAccount::lockMutex();
            $this->access->revokeAllRoles($old->publicUserId, $actor);
            $this->accounts->delete($old->publicUserId);
            $invitedAt = $this->storeInvitation(null, $answer, $email, $name);
            $this->audit->record($actor, AuditLog::ACCOUNT_ACCESS_RESTORED, 'account', $answer->publicUserId, ['replaces' => $old->publicUserId]);
            $this->access->grantSchuladmin($answer->publicUserId, $actor);
        });

        return new InvitationResult($answer->publicUserId, $email, $name, true, $invitedAt, $answer->inviteCode, $answer->expiresAt);
    }

    /** Hat das Konto Rollen oder Einzelrechte? */
    private function hasAccess(string $publicUserId): bool
    {
        $access = PermissionCatalog::service()->getUserAccess($publicUserId);
        return $access['role_ids'] !== [] || $access['overrides'] !== [];
    }

    /** Der eigene Anmeldename des Kontos oder null, wenn es sich mit der E-Mail-Adresse anmeldet. */
    private function ownLoginName(Account $account): ?string
    {
        return strcasecmp($account->loginName, (string) $account->email) === 0 ? null : $account->loginName;
    }

    /** @throws CodedException `email_taken`, `username_taken`, wenn ein anderes Konto als $account sie hat */
    private function assertFreeFor(Account $account, ?string $email, ?string $loginName): void
    {
        $byEmail = $email !== null ? $this->accounts->findByEmail($email) : null;
        if ($byEmail !== null && $byEmail->publicUserId !== $account->publicUserId) {
            throw new CodedException('email_taken', 409, 'Die E-Mail-Adresse gehoert schon zu einem anderen Konto.');
        }
        $byName = $this->accounts->findByLoginName($loginName ?? (string) $email);
        if ($byName !== null && $byName->publicUserId !== $account->publicUserId) {
            throw new CodedException('username_taken', 409, 'Der Anmeldename ist schon vergeben.');
        }
    }

    /**
     * Laedt ein Konto per E-Mail und/oder Anmeldename ein (Web, Akteur ist das einladende Konto). Gehoert die E-Mail schon einem
     * noch nicht angenommenen Konto (ohne E-Mail: der Anmeldename), ist das eine erneute Einladung desselben
     * Kontos (Wiederholung gefahrlos). Ohne E-Mail liefert das Ergebnis einmalig den Einladungscode.
     * Rollen werden hier nicht vergeben. E-Mail und Anmeldename sind schon normalisiert ({@see InvitationIdentifiers}).
     *
     * Das Konto gehoert zu $person (Ticket #99). Eine erneute Einladung muss dieselbe Person nennen, die das Konto schon hat. Gibt es
     * eine neue Person mit diesem Namen schon, kommt der Dublettenhinweis (`person_duplicate` mit den vorhandenen Personen in
     * `candidates`, so weit der Akteur sie sehen darf), ausser $person erlaubt das ausdruecklich; zusammengefuehrt wird nie.
     *
     * @throws CodedException `already_active`, `account_inactive`, `username_taken`, `email_taken`, `schuladmin_protected`,
     *                        `schuladmin_required`, `person_not_found` (404), `person_has_account`, `account_has_other_person`,
     *                        `person_duplicate` (alle 409, wo nicht anders genannt)
     * @throws \TeacherOS\Shared\AuthService\AuthServiceUnavailableException
     */
    public function invite(?string $email, ?string $loginName, Actor $actor, PersonChoice $person): InvitationResult
    {
        $target = $this->findTarget($email, $loginName);
        $this->assertNotProtected($target, $actor);
        $this->assertPersonFits($target, $person, $actor);
        return $this->send($target, $email, $loginName, $actor, $person);
    }

    /**
     * Vorabpruefung der Person, bevor der Anmeldedienst gefragt wird (ohne Sperre; in der Transaktion prueft {@see self::bindPerson()}
     * noch einmal unter Sperre, und die Datenbank erzwingt "eine Person, ein Konto").
     */
    private function assertPersonFits(?Account $target, PersonChoice $person, Actor $actor): void
    {
        if ($target?->personId !== null && $person->personId !== $target->personId) {
            throw new CodedException('account_has_other_person', 409, 'Dieses Konto gehört schon zu einer anderen Person. Ein Konto hängt man im Kontodetail ausdrücklich um.');
        }
        if ($person->personId !== null) {
            if (!$this->persons->exists($person->personId)) {
                throw self::personNotFound();
            }
            $holder = $this->accounts->findByPerson($person->personId);
            if ($holder !== null && $holder !== $target?->publicUserId) {
                throw self::personHasAccount();
            }
            return;
        }
        $same = $person->allowDuplicate || $person->newName === null ? [] : $this->persons->idsWithName($person->newName);
        if ($same !== []) {
            throw new CodedException(
                'person_duplicate',
                409,
                'Es gibt schon eine Person mit diesem Namen. Bitte die vorhandene Person wählen oder ausdrücklich eine neue anlegen.',
                ['candidates' => (new PersonDirectory())->describe($actor->accountId, $same)],
            );
        }
    }

    /**
     * In der Transaktion zuerst (sperrend, vor jedem nicht sperrenden Lesen): die Person des Kontos sperren oder neu anlegen. Haengt
     * inzwischen ein anderes Konto an ihr, lehnt der Aufruf ab.
     *
     * @return string die Kennung der Person
     */
    private function bindPerson(PersonChoice $person, ?Account $target, Actor $actor): string
    {
        if ($person->personId === null) {
            $id = Uuid::v4();
            $this->persons->insert($id, $person->newName ?? throw new \LogicException('Neue Person ohne Namen'), null);
            $this->audit->record($actor, AuditLog::PERSON_CREATED, 'person', $id);
            return $id;
        }
        if (!$this->persons->lock($person->personId)) {
            throw self::personNotFound();
        }
        $holder = $this->accounts->lockByPerson($person->personId);
        if ($holder !== null && $holder !== $target?->publicUserId) {
            throw self::personHasAccount();
        }
        return $person->personId;
    }

    private static function personNotFound(): CodedException
    {
        return new CodedException('person_not_found', 404, 'Die Person gibt es nicht.');
    }

    private static function personHasAccount(): CodedException
    {
        return new CodedException('person_has_account', 409, 'Diese Person hat schon ein Konto. Eine Person hat höchstens ein Konto.');
    }

    /**
     * Laedt ein noch nicht angenommenes Konto erneut ein; die vorige Einladung wird dadurch ungueltig.
     *
     * @throws CodedException `account_not_found` (404), `already_active`, `account_inactive`, `schuladmin_protected`, `schuladmin_required`
     * @throws \TeacherOS\Shared\AuthService\AuthServiceUnavailableException
     */
    public function reinvite(string $publicUserId, Actor $actor): InvitationResult
    {
        $target = $this->accounts->findByPublicUserId($publicUserId)
            ?? throw new CodedException('account_not_found', 404, 'Das Konto gibt es nicht.');
        $this->assertInvitable($target);
        $this->assertNotProtected($target, $actor);

        return $this->send($target, $target->email, $this->ownLoginName($target), $actor, null);
    }

    /**
     * Wer ein Konto erneut einlaedt, bekommt den Einladungscode und koennte es selbst annehmen. Darum gilt fuer Schuladmin und Admins
     * dieselbe Sonderregel wie beim Zuruecksetzen ({@see AdminProtection}).
     */
    private function assertNotProtected(?Account $target, Actor $actor): void
    {
        $refusal = $target === null ? null : (new AdminProtection(new ActorPermissions($actor->accountId)))->accountRefusal($target->publicUserId);
        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * Anmeldedienst, dann Person, Konto und Audit-Eintrag in einer Transaktion (ohne Rolle). $person ist null nur bei der erneuten
     * Einladung eines bestehenden Kontos ueber seine Kennung: es behaelt seine Person.
     */
    private function send(?Account $target, ?string $email, ?string $loginName, Actor $actor, ?PersonChoice $person): InvitationResult
    {
        $answer = $this->authService->invite($email, $loginName);
        $name = $this->loginNameFor($answer, $target, $email, $loginName);

        $invitedAt = null;
        $personId = $target?->personId;
        $this->transaction(function () use ($target, $answer, $email, $name, $actor, $person, &$invitedAt, &$personId): void {
            if ($person !== null) {
                $personId = $this->bindPerson($person, $target, $actor);
            }
            $invitedAt = $this->storeInvitation($target, $answer, $email, $name, $personId);
            $this->audit->record(
                $actor,
                $target !== null ? AuditLog::ACCOUNT_REINVITED : AuditLog::ACCOUNT_INVITED,
                'account',
                $answer->publicUserId,
                $personId === null ? null : ['person_id' => $personId],
            );
        });

        return new InvitationResult($answer->publicUserId, $email, $name, $target !== null, $invitedAt, $answer->inviteCode, $answer->expiresAt, $personId);
    }

    /** Der Anmeldename, den das Konto behaelt: wie der Anmeldedienst ihn nennt, sonst der bekannte oder gesendete, sonst die E-Mail. */
    private function loginNameFor(InviteAnswer $answer, ?Account $target, ?string $email, ?string $loginName): string
    {
        return $answer->username ?? $target?->loginName ?? $loginName ?? (string) $email;
    }

    /**
     * Legt das Konto als `invited` an bzw. setzt "Eingeladen am" neu; liefert "Eingeladen am" (ISO 8601, UTC). Ein bestehendes Konto
     * ohne Person bekommt $personId.
     */
    private function storeInvitation(?Account $target, InviteAnswer $answer, ?string $email, string $name, ?string $personId = null): ?string
    {
        if ($target !== null) {
            $this->accounts->markInvitedNow($target->publicUserId);
            if ($target->personId === null && $personId !== null) {
                $this->accounts->setPerson($target->publicUserId, $personId);
            }
        } else {
            $this->accounts->create($answer->publicUserId, AccountStatus::Invited, $email, $name, $personId);
        }
        return $this->accounts->invitedAt($answer->publicUserId);
    }

    /** Fuehrt $work in einer DB-Transaktion aus; Eindeutigkeitsverletzungen werden zu `email_taken`/`username_taken`/`person_has_account`. */
    private function transaction(callable $work): void
    {
        $pdo = DB::getInstance();
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\PDOException $e) {
            $pdo->rollBack();
            throw $this->conflictFrom($e) ?? $e;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        // Rollen des Schuladmins oder ersetzter Einladungen aendern die MFA-Pflicht (G2, Ticket #15).
        (new MfaRequirementSync($this->authService))->pushPending();
    }

    /**
     * Das lokale Konto, das diese Einladung erneuert (nach E-Mail, sonst nach Anmeldename), oder null.
     * Aktive Konten und fremde Namen werden hier abgewiesen, bevor der Anmeldedienst gefragt wird.
     */
    private function findTarget(?string $email, ?string $loginName): ?Account
    {
        $byEmail = $email !== null ? $this->accounts->findByEmail($email) : null;
        $byName = $loginName !== null ? $this->accounts->findByLoginName($loginName) : null;
        $target = $email !== null ? $byEmail : $byName;

        if ($email !== null && $byName !== null && $byName->publicUserId !== $byEmail?->publicUserId) {
            throw new CodedException('username_taken', 409, 'Der Anmeldename ist schon vergeben.');
        }
        if ($byEmail !== null && $loginName !== null && strcasecmp($loginName, $byEmail->loginName) !== 0) {
            throw new CodedException('email_taken', 409, 'Die E-Mail-Adresse gehoert schon zu einem anderen Konto.');
        }
        if ($target !== null) {
            $this->assertInvitable($target);
        }
        return $target;
    }

    private function assertInvitable(Account $account): void
    {
        if ($account->status === AccountStatus::Active) {
            throw new CodedException('already_active', 409, 'Das Konto ist schon aktiv.');
        }
        if ($account->status === AccountStatus::Inactive) {
            throw new CodedException('account_inactive', 409, 'Das Konto ist deaktiviert und kann nicht eingeladen werden.');
        }
    }

    private function conflictFrom(\PDOException $e): ?CodedException
    {
        if ((string) $e->getCode() !== '23000') {
            return null;
        }
        return match (true) {
            str_contains($e->getMessage(), 'uq_accounts_email') => new CodedException('email_taken', 409, 'Die E-Mail-Adresse ist schon vergeben.'),
            str_contains($e->getMessage(), 'uq_accounts_login_name') => new CodedException('username_taken', 409, 'Der Anmeldename ist schon vergeben.'),
            str_contains($e->getMessage(), 'uq_accounts_person') => self::personHasAccount(),
            default => null,
        };
    }
}
