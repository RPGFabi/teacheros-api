<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

use Hoelzle\Core\Database\DB;

/** Nur Wiederholungs-/Betriebsmetadaten. Die fachliche Wirkung bleibt bei OpenCalls bzw. MfaRequirementSync. */
final class OutboxRepository
{
    public const MFA = 'mfa_requirement';
    public const CALLS = ['disable_login', 'revoke_sessions', 'reset_totp'];

    /** @return array<string,mixed>|null */
    public function state(string $accountId, string $operation): ?array
    {
        [$table, $prefix, $where, $parameters] = $this->source($accountId, $operation);
        $error = $operation === self::MFA ? 'mfa_sync_rejection_code' : 'rejection_code';
        $stmt = DB::getInstance()->prepare("SELECT {$prefix}attempts AS attempts, {$prefix}paused AS paused,
            UNIX_TIMESTAMP({$prefix}first_failed_at) AS first_failed_at,
            UNIX_TIMESTAMP({$prefix}last_attempt_at) AS last_attempt_at,
            UNIX_TIMESTAMP({$prefix}next_attempt_at) AS next_attempt_at, $error AS rejection_code
            FROM $table WHERE $where");
        $stmt->execute($parameters);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public function due(string $accountId, string $operation, int $now): bool
    {
        $state = $this->state($accountId, $operation);
        return $state !== null && !(bool) $state['paused']
            && ($state['next_attempt_at'] === null || (int) $state['next_attempt_at'] <= $now);
    }

    /** Unter der Sperre des Kontos in der Transaktion des fachlichen Abgleichs aufrufen. */
    public function failed(string $accountId, string $operation, int $now, ?string $rejection): void
    {
        $state = $this->state($accountId, $operation);
        if ($state === null) {
            return;
        }
        [$table, $prefix, $where, $parameters] = $this->source($accountId, $operation);
        $attempts = min(4294967295, (int) $state['attempts'] + 1);
        $errorUpdate = $operation === self::MFA ? ', mfa_sync_rejection_code = COALESCE(?, mfa_sync_rejection_code)' : '';
        $stmt = DB::getInstance()->prepare("UPDATE $table SET {$prefix}attempts = ?,
            {$prefix}first_failed_at = COALESCE({$prefix}first_failed_at, FROM_UNIXTIME(?)),
            {$prefix}last_attempt_at = FROM_UNIXTIME(?), {$prefix}next_attempt_at = FROM_UNIXTIME(?),
            {$prefix}paused = ? $errorUpdate WHERE $where");
        $values = [$attempts, $now, $now, $now + RetryPolicy::delay($attempts), $rejection !== null ? 1 : 0];
        $stmt->execute([...$values, ...($operation === self::MFA ? [$rejection] : []), ...$parameters]);
    }

    /** Erfolg der MFA-Spiegelung; alle anderen Erfolge entfernen den vorhandenen offenen Aufruf. */
    public function mfaSucceeded(array $accountIds): void
    {
        foreach ($accountIds as $id) {
            DB::getInstance()->prepare('UPDATE accounts SET mfa_sync_pending = 0, mfa_sync_attempts = 0,
                mfa_sync_first_failed_at = NULL, mfa_sync_last_attempt_at = NULL, mfa_sync_next_attempt_at = NULL,
                mfa_sync_paused = 0, mfa_sync_rejection_code = NULL WHERE public_user_id = ?')->execute([$id]);
        }
    }

    /** @return list<string> Kandidaten; vor dem Ausfuehren unter der Kontosperre immer neu pruefen. */
    public function candidates(int $now, int $limit): array
    {
        $stmt = DB::getInstance()->prepare("SELECT a.public_user_id FROM accounts a WHERE
            (a.mfa_sync_pending = 1 AND a.mfa_sync_paused = 0
                AND (a.mfa_sync_next_attempt_at IS NULL OR a.mfa_sync_next_attempt_at <= FROM_UNIXTIME(?)))
            OR EXISTS (SELECT 1 FROM account_open_calls c WHERE c.account_id = a.public_user_id
                AND c.operation IN ('disable_login','revoke_sessions','reset_totp') AND c.paused = 0
                AND (c.next_attempt_at IS NULL OR c.next_attempt_at <= FROM_UNIXTIME(?)))
            ORDER BY a.id LIMIT " . max(1, min(1000, $limit)));
        $stmt->execute([$now, $now]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Ohne Namen oder E-Mail; technische Ereignisse fuer berechtigte Betriebshinweise und Sammelmails. */
    public function events(): array
    {
        return DB::getInstance()->query("SELECT c.account_id, c.operation, c.attempts, c.paused, c.rejection_code,
                UNIX_TIMESTAMP(c.first_failed_at) AS first_failed_at, UNIX_TIMESTAMP(c.last_attempt_at) AS last_attempt_at,
                UNIX_TIMESTAMP(c.next_attempt_at) AS next_attempt_at
            FROM account_open_calls c JOIN accounts a ON a.public_user_id = c.account_id
            WHERE c.operation IN ('disable_login','revoke_sessions','reset_totp')
                AND (c.operation <> 'disable_login' OR (a.status = 'inactive' AND a.inactive_reason IS NOT NULL))
            UNION ALL
            SELECT public_user_id, 'mfa_requirement', mfa_sync_attempts, mfa_sync_paused, mfa_sync_rejection_code,
                UNIX_TIMESTAMP(mfa_sync_first_failed_at), UNIX_TIMESTAMP(mfa_sync_last_attempt_at),
                UNIX_TIMESTAMP(mfa_sync_next_attempt_at)
            FROM accounts WHERE mfa_sync_pending = 1
            ORDER BY first_failed_at, account_id, operation")->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function workerState(): array
    {
        return DB::getInstance()->query('SELECT UNIX_TIMESTAMP(last_started_at) AS last_started_at,
            UNIX_TIMESTAMP(last_finished_at) AS last_finished_at, last_error FROM outbox_worker_state WHERE id = 1')
            ->fetch(\PDO::FETCH_ASSOC);
    }

    public function mailDeliveryFailed(): bool
    {
        return (bool) DB::getInstance()->query('SELECT EXISTS (
            SELECT 1 FROM outbox_digest_deliveries WHERE last_error IS NOT NULL
        )')->fetchColumn();
    }

    /** Nach Commit bzw. beim Betriebsabgleich: eine vollstaendig behobene Stoerung beendet die Versandfolge. */
    public function clearIfResolved(): void
    {
        if ($this->events() === []) {
            DB::getInstance()->exec('UPDATE outbox_worker_state SET warning_since = NULL WHERE id = 1');
            DB::getInstance()->exec('DELETE FROM outbox_digest_deliveries');
        }
    }

    public function warningActive(): bool
    {
        $since = DB::getInstance()->query('SELECT warning_since FROM outbox_worker_state WHERE id = 1')->fetchColumn();
        return $since !== false && $since !== null;
    }

    /** @return array{string,string,string,array} Tabellen/Spalten sind fest vorgegeben, keine Eingabe wird als SQL eingesetzt. */
    private function source(string $accountId, string $operation): array
    {
        return $operation === self::MFA
            ? ['accounts', 'mfa_sync_', 'public_user_id = ? AND mfa_sync_pending = 1', [$accountId]]
            : ['account_open_calls', '', 'account_id = ? AND operation = ?', [$accountId, $operation]];
    }
}
