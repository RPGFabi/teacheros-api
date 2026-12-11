<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Operations;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Outbox\OutboxClock;
use TeacherOS\Shared\Outbox\OutboxDigest;
use TeacherOS\Shared\Outbox\OutboxRepository;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\AccountAction;
use TeacherOS\Shared\Security\ActorPermissions;
use TeacherOS\Shared\Security\MfaRequirementSync;
use TeacherOS\Shared\Security\PermissionCatalog;

final class OutboxStatus
{
    public function __construct(
        private readonly OutboxRepository $repository = new OutboxRepository(),
        private readonly OutboxClock $clock = new OutboxClock(),
    ) {
    }

    public function read(Actor $actor): array
    {
        $rights = $this->rights($actor);
        $events = $this->repository->events();
        $names = [];
        if ($rights->can(PermissionCatalog::ACCOUNTS_VIEW)) {
            $names = DB::getInstance()->query('SELECT public_user_id, login_name FROM accounts')->fetchAll(\PDO::FETCH_KEY_PAIR);
        }
        return [
            'warning' => $events !== [] && ($this->repository->warningActive() || OutboxDigest::warning($events, $this->clock->now())),
            'events' => array_map(function (array $event) use ($rights, $names): array {
                return [
                    'account_id' => $event['account_id'],
                    'account_name' => $names[$event['account_id']] ?? null,
                    'operation' => $event['operation'],
                    'attempts' => (int) $event['attempts'],
                    'paused' => (bool) $event['paused'],
                    'rejection_code' => $event['rejection_code'] === null ? null : OutboxDigest::safeCode($event['rejection_code']),
                    'first_failed_at' => self::iso($event['first_failed_at']),
                    'last_attempt_at' => self::iso($event['last_attempt_at']),
                    'next_attempt_at' => (bool) $event['paused'] ? null : self::iso($event['next_attempt_at']),
                    'retry_allowed' => self::mayRetry($rights, $event['operation']),
                ];
            }, $events),
            'worker' => array_map(self::iso(...), array_diff_key($this->repository->workerState(), ['last_error' => true])),
            'worker_failed' => $this->repository->workerState()['last_error'] !== null,
            'mail_delivery_failed' => $events !== [] && $this->repository->mailDeliveryFailed(),
        ];
    }

    /** Leserecht allein erlaubt keine administrativen Schreibaktionen. */
    public function retry(Actor $actor, string $accountId, string $operation): void
    {
        $rights = $this->rights($actor);
        if (!in_array($operation, [...OutboxRepository::CALLS, OutboxRepository::MFA], true)) {
            throw new CodedException('invalid_request', 400, 'Dieser Abgleich ist nicht bekannt.');
        }
        if (!self::mayRetry($rights, $operation)) {
            throw new CodedException('forbidden', 403, 'Sie haben kein Recht, diesen Abgleich erneut auszufuehren.');
        }
        if ($operation === OutboxRepository::MFA) {
            (new MfaRequirementSync())->retry($accountId);
        } else {
            (new AccessAdministration())->performAccountAction($actor, AccountAction::ResyncLogin, $accountId, onlyOperation: $operation);
        }
    }

    private function rights(Actor $actor): ActorPermissions
    {
        $rights = new ActorPermissions($actor->accountId);
        if (!$rights->can(PermissionCatalog::OPERATIONS_VIEW)) {
            throw new CodedException('forbidden', 403, 'Sie haben kein Recht, Betriebshinweise anzusehen.');
        }
        return $rights;
    }

    private static function mayRetry(ActorPermissions $rights, string $operation): bool
    {
        $required = $operation === OutboxRepository::MFA ? PermissionCatalog::ADMINISTRATION : PermissionCatalog::ACCOUNT_ACTION_RIGHTS;
        return $rights->can(PermissionCatalog::ACCOUNTS_VIEW)
            && array_any($required, $rights->can(...));
    }

    private static function iso(mixed $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('c', (int) $timestamp);
    }
}
