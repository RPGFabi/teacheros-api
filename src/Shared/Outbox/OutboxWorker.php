<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\MfaRequirementSync;
use TeacherOS\Shared\Security\OpenCalls;

final class OutboxWorker
{
    public function __construct(
        private readonly OpenCalls $calls = new OpenCalls(),
        private readonly MfaRequirementSync $mfa = new MfaRequirementSync(),
        private readonly OutboxDigest $digest = new OutboxDigest(),
        private readonly OutboxClock $clock = new OutboxClock(),
        private readonly OutboxRepository $repository = new OutboxRepository(),
    ) {
    }

    public static function lockName(): string
    {
        return 'teacheros.outbox.' . substr(hash('sha256', Config::getString('DB_NAME')), 0, 24);
    }

    /** Anzahl Konten begrenzt, Zeitbudget zwischen Konten; ein globaler Lock wird bei Prozessabbruch vom DB-Server freigegeben. */
    public function run(int $limit = 100): array
    {
        $pdo = DB::getInstance();
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([self::lockName()]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new CodedException('outbox_busy', 409, 'Ein Abgleich laeuft bereits fuer diese Schulinstanz.');
        }
        $processed = 0;
        try {
            $pdo->prepare('UPDATE outbox_worker_state SET last_started_at = FROM_UNIXTIME(?), last_error = NULL WHERE id = 1')
                ->execute([$this->clock->now()]);
            $deadline = microtime(true) + 50;
            foreach ($this->repository->candidates($this->clock->now(), $limit) as $accountId) {
                $this->calls->attempt($accountId);
                $this->mfa->pushPending($accountId);
                $processed++;
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
            $sent = $this->digest->send();
            $pdo->prepare('UPDATE outbox_worker_state SET last_finished_at = FROM_UNIXTIME(?), last_error = NULL WHERE id = 1')
                ->execute([$this->clock->now()]);
            return ['processed_accounts' => $processed, 'sent_digests' => $sent, 'pending_events' => count($this->repository->events())];
        } catch (\Throwable $e) {
            $pdo->exec("UPDATE outbox_worker_state SET last_error = 'worker_failed' WHERE id = 1");
            throw $e;
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName()]);
        }
    }
}
