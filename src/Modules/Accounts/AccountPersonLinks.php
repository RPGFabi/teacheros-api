<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonDirectory;
use TeacherOS\Modules\Persons\PersonRepository;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\Account;
use TeacherOS\Shared\Security\AccountPersonRules;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\SessionEndingCall;
use TeacherOS\Shared\Security\SessionTermination;
use TeacherOS\Shared\Uuid;

/**
 * Ein Konto auf eine andere Person umhaengen (Ticket #99, ADR 0009), wenn es falsch verknuepft ist. Ein Loesen ohne neue Person gibt
 * es nicht, sonst bliebe ein Konto ohne Person. Regeln: {@see AccountPersonRules}. Die neue Person ist eine vorhandene ohne Konto
 * oder eine, die im selben Schritt entsteht (mit Dublettenhinweis wie beim Einladen).
 *
 * Alle Sitzungen des Kontos enden sofort: Umhaengen, Sitzungsgrenze, offener Aufruf `revoke_sessions` und der Audit-Eintrag
 * `account.person_changed` (mit beiden Personen-Kennungen) laufen in einer Transaktion ({@see SessionTermination}), danach wird der
 * Anmeldedienst unterrichtet. Scheitert das, bleibt der Aufruf offen ("Abgleich offen") und jedes Token des Kontos gesperrt.
 */
final class AccountPersonLinks
{
    public function __construct(
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly PersonRepository $persons = new PersonRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly AuthServiceClient $authService = new AuthServiceClient(),
        private readonly AccountPersonRules $rules = new AccountPersonRules(),
    ) {
    }

    /**
     * @return CodedException|null null, wenn der Anmeldedienst das Sitzungsende bestaetigt hat; sonst der Grund, warum es offen bleibt
     * @throws CodedException `account_not_found`, `person_not_found` (404), `forbidden`, `self_person_change`, `schuladmin_required` (403),
     *                        `schuladmin_protected`, `same_person`, `person_has_account`, `person_duplicate` (409)
     */
    public function change(Actor $actor, string $accountId, PersonChoice $choice): ?CodedException
    {
        $account = $this->accounts->findByPublicUserId($accountId)
            ?? throw new CodedException('account_not_found', 404, 'Das Konto gibt es nicht.');
        $refusal = $this->rules->refusal($actor->accountId, $account);
        if ($refusal !== null) {
            throw $refusal;
        }
        $this->precheck($actor, $account, $choice);

        try {
            return (new SessionTermination($this->audit, $this->accounts, $this->authService))->terminate(
                $actor,
                $accountId,
                SessionEndingCall::REVOKE_SESSIONS,
                AuditLog::ACCOUNT_PERSON_CHANGED,
                [],
                precondition: fn (Account $locked): ?CodedException => $this->rules->refusal($actor->accountId, $locked),
                effect: fn (Account $locked): array => $this->relink($actor, $locked, $choice),
            );
        } catch (\PDOException $e) {
            if (MysqlError::of($e) === MysqlError::DUPLICATE_ENTRY && str_contains($e->getMessage(), 'uq_accounts_person')) {
                throw self::personHasAccount();
            }
            throw $e;
        }
    }

    /** Vorab ohne Sperre, damit der Dublettenhinweis und klare Ablehnungen vor jeder Aenderung kommen. */
    private function precheck(Actor $actor, Account $account, PersonChoice $choice): void
    {
        if ($choice->personId !== null) {
            if ($choice->personId === $account->personId) {
                throw self::samePerson();
            }
            if (!$this->persons->exists($choice->personId)) {
                throw self::personNotFound();
            }
            if ($this->accounts->findByPerson($choice->personId) !== null) {
                throw self::personHasAccount();
            }
            return;
        }
        $same = $choice->allowDuplicate || $choice->newName === null ? [] : $this->persons->idsWithName($choice->newName);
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
     * In der Transaktion, nach dem Sperren der Kontozeile: neue Person sperren oder anlegen, Konto umhaengen.
     *
     * @return array{from_person_id:?string,to_person_id:string} Kontext des Audit-Eintrags
     */
    private function relink(Actor $actor, Account $account, PersonChoice $choice): array
    {
        if ($choice->personId === null) {
            $personId = Uuid::v4();
            $this->persons->insert($personId, $choice->newName ?? throw new \LogicException('Neue Person ohne Namen'), null);
            $this->audit->record($actor, AuditLog::PERSON_CREATED, 'person', $personId);
        } else {
            $personId = $choice->personId;
            if (!$this->persons->lock($personId)) {
                throw self::personNotFound();
            }
            $holder = $this->accounts->lockByPerson($personId);
            if ($holder === $account->publicUserId) {
                throw self::samePerson();
            }
            if ($holder !== null) {
                throw self::personHasAccount();
            }
        }
        $this->accounts->setPerson($account->publicUserId, $personId);
        return ['from_person_id' => $account->personId, 'to_person_id' => $personId];
    }

    private static function samePerson(): CodedException
    {
        return new CodedException('same_person', 409, 'Das Konto gehört schon zu dieser Person.');
    }

    private static function personNotFound(): CodedException
    {
        return new CodedException('person_not_found', 404, 'Die Person gibt es nicht.');
    }

    private static function personHasAccount(): CodedException
    {
        return new CodedException('person_has_account', 409, 'Diese Person hat schon ein Konto. Eine Person hat höchstens ein Konto.');
    }
}
