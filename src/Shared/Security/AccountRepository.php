<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;

/** Liest Konten bei jedem Aufruf frisch aus der Datenbank (kein Cache, ADR 0002 B1). */
final class AccountRepository
{
    private const COLUMNS = '`public_user_id`, `status`, `mfa_required`, `email`, `login_name`, `inactive_reason`, `person_id`,
        UNIX_TIMESTAMP(`sessions_valid_after`) AS sessions_valid_after_ts, UNIX_TIMESTAMP(`inactive_since`) AS inactive_since_ts';

    public function findByPublicUserId(string $publicUserId): ?Account
    {
        return $this->findOne('`public_user_id` = :v', $publicUserId);
    }

    /**
     * Sperrt die Zeile des Kontos (`FOR UPDATE`; nur in einer Transaktion: gleichzeitige Aenderungen desselben Kontos
     * laufen nacheinander) und liest es danach frisch.
     *
     * @throws CodedException `account_not_found` (404)
     */
    public function lock(string $publicUserId): Account
    {
        $lock = DB::getInstance()->prepare('SELECT `id` FROM `accounts` WHERE `public_user_id` = :id FOR UPDATE');
        $lock->execute(['id' => $publicUserId]);
        if ($lock->fetchColumn() === false) {
            throw new CodedException('account_not_found', 404, 'Das Konto gibt es nicht.');
        }
        return $this->findByPublicUserId($publicUserId) ?? throw new CodedException('account_not_found', 404, 'Das Konto gibt es nicht.');
    }

    public function findByEmail(string $email): ?Account
    {
        return $this->findOne('`email` = :v', $email);
    }

    public function findByLoginName(string $loginName): ?Account
    {
        return $this->findOne('`login_name` = :v', $loginName);
    }

    /**
     * Alle Konten fuer die Kontenliste, aelteste zuerst. `invited_at` als ISO-8601 (UTC) oder null.
     *
     * Deaktivierte Konten tragen zusaetzlich `inactive_since` (ISO-8601, UTC), sonst null, und `login_sync_pending`
     * ("Abgleich offen" der Sperre, Ticket #42; nur bei deaktivierten Konten true) und `password_reset_pending` ("Reset unvollstaendig",
     * Ticket #30). `person` ist die Person des Kontos mit Namen
     * (Ticket #99), null beim Schuladmin.
     *
     * @return list<array{id:string,email:?string,login_name:string,status:string,invited_at:?string,inactive_since:?string,login_sync_pending:bool,password_reset_pending:bool,person:?array{id:string,first_name:string,last_name:string}}>
     */
    public function listAll(): array
    {
        $rows = DB::getInstance()->prepare(
            'SELECT a.`public_user_id`, a.`email`, a.`login_name`, a.`status`, UNIX_TIMESTAMP(a.`invited_at`) AS invited_ts, UNIX_TIMESTAMP(a.`inactive_since`) AS inactive_ts,
                EXISTS (SELECT 1 FROM `account_open_calls` c WHERE c.`account_id` = a.`public_user_id` AND c.`operation` = :disable_login) AS login_sync_pending,
                EXISTS (SELECT 1 FROM `account_open_calls` c WHERE c.`account_id` = a.`public_user_id` AND c.`operation` = :reset_password) AS password_reset_pending,
                p.`id` AS person_id, p.`first_name`, p.`last_name`
             FROM `accounts` a LEFT JOIN `persons` p ON p.`id` = a.`person_id` ORDER BY a.`id`'
        );
        $rows->execute(['disable_login' => DisableLoginCall::OPERATION, 'reset_password' => PasswordResetCall::OPERATION]);
        $rows = $rows->fetchAll();
        return array_map(static fn (array $r) => [
            'id' => $r['public_user_id'],
            'email' => $r['email'],
            'login_name' => $r['login_name'],
            'status' => $r['status'],
            'invited_at' => $r['invited_ts'] === null ? null : gmdate('c', (int) $r['invited_ts']),
            'inactive_since' => $r['status'] === AccountStatus::Inactive->value && $r['inactive_ts'] !== null ? gmdate('c', (int) $r['inactive_ts']) : null,
            'login_sync_pending' => $r['status'] === AccountStatus::Inactive->value && (bool) $r['login_sync_pending'],
            'password_reset_pending' => (bool) $r['password_reset_pending'],
            'person' => self::person($r),
        ], $rows);
    }

    /** "Eingeladen am" eines Kontos als ISO-8601 (UTC) oder null. */
    public function invitedAt(string $publicUserId): ?string
    {
        $stmt = DB::getInstance()->prepare('SELECT UNIX_TIMESTAMP(`invited_at`) FROM `accounts` WHERE `public_user_id` = :id');
        $stmt->execute(['id' => $publicUserId]);
        $ts = $stmt->fetchColumn();
        return $ts === false || $ts === null ? null : gmdate('c', (int) $ts);
    }

    /**
     * Legt ein Konto an. Ohne Anmeldenamen gilt die E-Mail, sonst die public_user_id (Entwickler-Skript). $personId verknuepft es mit
     * seiner Person (Ticket #99); hat die Person schon ein Konto, lehnt die Datenbank ab (`uq_accounts_person`).
     */
    public function create(string $publicUserId, AccountStatus $status = AccountStatus::Invited, ?string $email = null, ?string $loginName = null, ?string $personId = null): void
    {
        DB::getInstance()->prepare(
            'INSERT INTO `accounts` (`public_user_id`, `status`, `email`, `login_name`, `invited_at`, `person_id`)
             VALUES (:id, :status, :email, :login_name, IF(:status2 = :invited, CURRENT_TIMESTAMP, NULL), :person)'
        )->execute([
            'person' => $personId,
            'id' => $publicUserId,
            'status' => $status->value,
            'status2' => $status->value,
            'invited' => AccountStatus::Invited->value,
            'email' => $email,
            'login_name' => $loginName ?? $email ?? $publicUserId,
        ]);
    }

    /** Setzt "Eingeladen am" neu (erneute Einladung eines noch nicht angenommenen Kontos). */
    public function markInvitedNow(string $publicUserId): void
    {
        DB::getInstance()->prepare('UPDATE `accounts` SET `invited_at` = CURRENT_TIMESTAMP WHERE `public_user_id` = :id')
            ->execute(['id' => $publicUserId]);
    }

    /** Hebt ein `invited`-Konto auf `active`. @return bool true nur, wenn dieser Aufruf den Wechsel vollzogen hat */
    public function activateIfInvited(string $publicUserId): bool
    {
        $stmt = DB::getInstance()->prepare('UPDATE `accounts` SET `status` = :active WHERE `public_user_id` = :id AND `status` = :invited');
        $stmt->execute(['id' => $publicUserId, 'active' => AccountStatus::Active->value, 'invited' => AccountStatus::Invited->value]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Deaktiviert ein aktives Konto: Status, Grund, `inactive_since` und `sessions_valid_after` (ADR 0002 B2) in einem
     * Schritt. Den offenen Aufruf der Sperre ({@see self::addOpenCall()}) traegt der Aufrufer in derselben Transaktion
     * ein; er prueft auch die Regeln und sperrt.
     *
     * @return bool true nur, wenn dieser Aufruf den Wechsel vollzogen hat
     */
    public function deactivate(string $publicUserId, InactiveReason $reason): bool
    {
        $stmt = DB::getInstance()->prepare(
            'UPDATE `accounts` SET `status` = :inactive, `inactive_reason` = :reason, `inactive_since` = CURRENT_TIMESTAMP, `sessions_valid_after` = CURRENT_TIMESTAMP
             WHERE `public_user_id` = :id AND `status` = :active'
        );
        $stmt->execute(['id' => $publicUserId, 'inactive' => AccountStatus::Inactive->value, 'reason' => $reason->value, 'active' => AccountStatus::Active->value]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Setzt die Sitzungsgrenze `sessions_valid_after` auf jetzt (ADR 0002 B2, Sitzungswiderruf, Ticket #48): Tokens mit `iat`
     * bis zu dieser Sekunde sind widerrufen. Den offenen Aufruf ({@see self::addOpenCall()}) traegt der Aufrufer in derselben
     * Transaktion ein; er prueft auch die Regeln und sperrt.
     */
    public function revokeSessions(string $publicUserId): void
    {
        DB::getInstance()->prepare('UPDATE `accounts` SET `sessions_valid_after` = CURRENT_TIMESTAMP WHERE `public_user_id` = :id')
            ->execute(['id' => $publicUserId]);
    }

    /**
     * Reaktiviert ein deaktiviertes Konto: Status `active`, Grund, `inactive_since` und der offene Aufruf der Sperre entfallen.
     * `sessions_valid_after` bleibt, alte Tokens bleiben ungueltig (ADR 0002 B2). Der Aufrufer prueft Regeln, hat den
     * Anmeldedienst unterrichtet und sperrt in seiner Transaktion.
     *
     * @return bool true nur, wenn dieser Aufruf den Wechsel vollzogen hat
     */
    public function reactivate(string $publicUserId): bool
    {
        $stmt = DB::getInstance()->prepare(
            'UPDATE `accounts` SET `status` = :active, `inactive_reason` = NULL, `inactive_since` = NULL
             WHERE `public_user_id` = :id AND `status` = :inactive'
        );
        $stmt->execute(['id' => $publicUserId, 'active' => AccountStatus::Active->value, 'inactive' => AccountStatus::Inactive->value]);
        $changed = $stmt->rowCount() === 1;
        if ($changed) {
            $this->removeOpenCall($publicUserId, DisableLoginCall::OPERATION);
        }
        return $changed;
    }

    /**
     * Traegt einen offenen Aufruf ein ("Abgleich offen", Ticket #47); ein schon offener Aufruf bleibt einer, sein Code
     * wird leer. Der Aufrufer sperrt das Konto und schreibt in derselben Transaktion die lokale Wirkung.
     */
    public function addOpenCall(string $publicUserId, string $operation): void
    {
        DB::getInstance()->prepare(
            'INSERT INTO `account_open_calls` (`account_id`, `operation`) VALUES (:id, :operation) ON DUPLICATE KEY UPDATE `rejection_code` = NULL, attempts = 0, first_failed_at = NULL, last_attempt_at = NULL, next_attempt_at = NULL, paused = 0'
        )->execute(['id' => $publicUserId, 'operation' => $operation]);
    }

    /** Nimmt einen offenen Aufruf aus der Menge (der Anmeldedienst ist unterrichtet oder der Aufruf ist hinfaellig). */
    public function removeOpenCall(string $publicUserId, string $operation): void
    {
        DB::getInstance()->prepare('DELETE FROM `account_open_calls` WHERE `account_id` = :id AND `operation` = :operation')
            ->execute(['id' => $publicUserId, 'operation' => $operation]);
    }

    /** Haelt fest, mit welchem Code der Anmeldedienst einen offenen Aufruf fachlich abgelehnt hat; der Aufruf bleibt offen. */
    public function rejectOpenCall(string $publicUserId, string $operation, string $code): void
    {
        DB::getInstance()->prepare('UPDATE `account_open_calls` SET `rejection_code` = :code WHERE `account_id` = :id AND `operation` = :operation')
            ->execute(['id' => $publicUserId, 'operation' => $operation, 'code' => $code]);
    }

    /** @return list<OpenCall> die offenen Aufrufe des Kontos, ungeordnet ({@see OpenCalls::ordered()}) */
    private function openCallsOf(string $publicUserId): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `operation`, `rejection_code` FROM `account_open_calls` WHERE `account_id` = :id ORDER BY `id`');
        $stmt->execute(['id' => $publicUserId]);
        return array_map(static fn (array $r) => new OpenCall($r['operation'], $r['rejection_code']), $stmt->fetchAll());
    }

    /** Die Kennung des Kontos, das zur Person gehoert, oder null (ohne Sperre). */
    public function findByPerson(string $personId): ?string
    {
        $stmt = DB::getInstance()->prepare('SELECT `public_user_id` FROM `accounts` WHERE `person_id` = :person');
        $stmt->execute(['person' => $personId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /**
     * Die Kennung des Kontos, das zur Person gehoert, oder null. Innerhalb einer Transaktion ist der Indexeintrag bis zum Ende gesperrt
     * (`FOR UPDATE`): Bis dahin haengt sich kein anderes Konto an diese Person.
     */
    public function lockByPerson(string $personId): ?string
    {
        $stmt = DB::getInstance()->prepare('SELECT `public_user_id` FROM `accounts` WHERE `person_id` = :person FOR UPDATE');
        $stmt->execute(['person' => $personId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /** Verknuepft das Konto mit der Person (Ticket #99). Der Aufrufer prueft die Regeln und sperrt in seiner Transaktion. */
    public function setPerson(string $publicUserId, string $personId): void
    {
        DB::getInstance()->prepare('UPDATE `accounts` SET `person_id` = :person WHERE `public_user_id` = :id')
            ->execute(['id' => $publicUserId, 'person' => $personId]);
    }

    /**
     * Die Personen (Kennung, Vor- und Nachname) der Konten mit diesen Kennungen; Konten ohne Person und unbekannte fehlen.
     *
     * @param list<string> $publicUserIds
     * @return array<string,array{id:string,first_name:string,last_name:string}> nach Kontokennung
     */
    public function persons(array $publicUserIds): array
    {
        if ($publicUserIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT a.`public_user_id`, p.`id` AS person_id, p.`first_name`, p.`last_name` FROM `accounts` a JOIN `persons` p ON p.`id` = a.`person_id`
             WHERE a.`public_user_id` IN (' . implode(',', array_fill(0, count($publicUserIds), '?')) . ')'
        );
        $stmt->execute(array_values($publicUserIds));
        $persons = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $persons[$r['public_user_id']] = self::person($r);
        }
        return $persons;
    }

    /** @param array<string,mixed> $r Zeile mit `person_id`, `first_name`, `last_name` (aus einem Join) */
    private static function person(array $r): ?array
    {
        return $r['person_id'] === null ? null : ['id' => $r['person_id'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name']];
    }

    public function delete(string $publicUserId): void
    {
        DB::getInstance()->prepare('DELETE FROM `accounts` WHERE `public_user_id` = :id')->execute(['id' => $publicUserId]);
    }

    /** Hat das Konto die Rolle $roleKey, gleich welchen Status es hat? */
    public function hasRole(string $publicUserId, string $roleKey): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `permission_user_roles` ur JOIN `permission_roles` r ON r.`id` = ur.`role_id` WHERE ur.`user_uuid` = :id AND r.`role_key` = :role'
        );
        $stmt->execute(['id' => $publicUserId, 'role' => $roleKey]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Die Konten mit der Rolle $roleKey, die nicht deaktiviert sind (eingeladen oder aktiv), nach Anmeldename (ohne
     * Gross-/Kleinschreibung), dann Kennung: wen man einer Sache zuordnen kann (Lehrkraft-Zuordnung, ADR 0007).
     *
     * @return list<array{id:string,email:?string,login_name:string,status:string}>
     */
    public function assignableWithRole(string $roleKey): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT a.`public_user_id` AS id, a.`email`, a.`login_name`, a.`status` FROM `accounts` a
             JOIN `permission_user_roles` ur ON ur.`user_uuid` = a.`public_user_id`
             JOIN `permission_roles` r ON r.`id` = ur.`role_id`
             WHERE r.`role_key` = :role AND a.`status` <> :inactive ORDER BY a.`login_name`, a.`public_user_id`'
        );
        $stmt->execute(['role' => $roleKey, 'inactive' => AccountStatus::Inactive->value]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Hat das Konto die Rolle $roleKey und ist nicht deaktiviert? Mit $lock innerhalb einer Transaktion wird die Zeile des
     * Kontos fuer die Dauer der Aenderung gesperrt (ein gleichzeitiges Deaktivieren kommt danach dran).
     */
    public function isAssignableWithRole(string $publicUserId, string $roleKey, bool $lock = false): bool
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `accounts` a
             JOIN `permission_user_roles` ur ON ur.`user_uuid` = a.`public_user_id`
             JOIN `permission_roles` r ON r.`id` = ur.`role_id`
             WHERE a.`public_user_id` = :id AND r.`role_key` = :role AND a.`status` <> :inactive' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['id' => $publicUserId, 'role' => $roleKey, 'inactive' => AccountStatus::Inactive->value]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Alle Konten, die nicht deaktiviert sind (eingeladen oder aktiv), nur mit Anmeldename, nach Anmeldename: wen eine Auswahl
     * anbieten darf (z. B. Verantwortliche eines Inventarbereichs).
     *
     * @return list<array{id:string,login_name:string}>
     */
    public function notDeactivatedRefs(): array
    {
        $stmt = DB::getInstance()->prepare('SELECT `public_user_id` AS id, `login_name` FROM `accounts` WHERE `status` <> :inactive ORDER BY `login_name`, `public_user_id`');
        $stmt->execute(['inactive' => AccountStatus::Inactive->value]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Welche dieser Konten gibt es und sind nicht deaktiviert (eingeladen oder aktiv)? Mit $lock innerhalb einer Transaktion werden die
     * Zeilen fuer die Dauer der Aenderung gegen ein gleichzeitiges Deaktivieren gesperrt (gemeinsame Sperre).
     *
     * @param list<string> $publicUserIds
     * @return list<string> die gefundenen Kennungen
     */
    public function notDeactivatedIds(array $publicUserIds, bool $lock = false): array
    {
        if ($publicUserIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT `public_user_id` FROM `accounts` WHERE `status` <> ? AND `public_user_id` IN (' . implode(',', array_fill(0, count($publicUserIds), '?')) . ')' . ($lock ? ' LOCK IN SHARE MODE' : '')
        );
        $stmt->execute([AccountStatus::Inactive->value, ...array_values($publicUserIds)]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Die Anmeldenamen der Konten mit diesen Kennungen (jeder Status); unbekannte fehlen. Nur der Name, keine E-Mail und kein
     * Status: fuer Ausgaben, die ein Konto nur benennen.
     *
     * @param list<string> $publicUserIds
     * @return array<string,string> Anmeldename nach Kennung
     */
    public function loginNames(array $publicUserIds): array
    {
        if ($publicUserIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(
            'SELECT `public_user_id`, `login_name` FROM `accounts` WHERE `public_user_id` IN (' . implode(',', array_fill(0, count($publicUserIds), '?')) . ')'
        );
        $stmt->execute(array_values($publicUserIds));
        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function findOne(string $where, string $value): ?Account
    {
        $stmt = DB::getInstance()->prepare('SELECT ' . self::COLUMNS . ' FROM `accounts` WHERE ' . $where);
        $stmt->execute(['v' => $value]);
        $row = $stmt->fetch();
        return $row === false
            ? null
            : new Account(
                $row['public_user_id'],
                AccountStatus::from($row['status']),
                (bool) $row['mfa_required'],
                $row['email'],
                $row['login_name'],
                new AccountLockState(
                    $row['sessions_valid_after_ts'] === null ? null : (int) $row['sessions_valid_after_ts'],
                    $row['inactive_since_ts'] === null ? null : (int) $row['inactive_since_ts'],
                    $row['inactive_reason'] === null ? null : InactiveReason::tryFrom($row['inactive_reason']),
                    $this->openCallsOf($row['public_user_id']),
                ),
                $row['person_id'],
            );
    }
}
