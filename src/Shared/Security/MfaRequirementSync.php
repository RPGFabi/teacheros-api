<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\AuthService\AuthServiceUnavailableException;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Outbox\OutboxClock;
use TeacherOS\Shared\Outbox\OutboxRepository;

/** Spiegelt die vorhandene MFA-Markierung; Kontosperren schuetzen neuere Entscheidungen. */
final class MfaRequirementSync
{
    public function __construct(
        private readonly AuthServiceClient $authService = new AuthServiceClient(),
        private readonly OutboxClock $clock = new OutboxClock(),
        private readonly OutboxRepository $retry = new OutboxRepository(),
    ) {
    }

    public function pushPending(?string $onlyAccountId = null): void
    {
        $this->sync($onlyAccountId, false);
    }

    /** Ausdruecklicher manueller Versuch, auch fuer eine pausierte fachliche Ablehnung. */
    public function retry(string $accountId): void
    {
        if ($this->retry->state($accountId, OutboxRepository::MFA) === null) {
            throw new CodedException('sync_not_pending', 409, 'Es ist kein Abgleich der MFA-Pflicht offen.');
        }
        if (($failure = $this->sync($accountId, true)) !== null) {
            throw $failure;
        }
    }

    private function sync(?string $only, bool $force): ?CodedException
    {
        $pdo = DB::getInstance();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Die MFA-Pflicht wird erst nach dem Commit gespiegelt.');
        }
        $select = $pdo->prepare('SELECT public_user_id FROM accounts WHERE mfa_sync_pending = 1'
            . ($only === null ? '' : ' AND public_user_id = ?') . ' ORDER BY public_user_id');
        $select->execute($only === null ? [] : [$only]);
        $failure = null;
        foreach (array_chunk($select->fetchAll(\PDO::FETCH_COLUMN), 200) as $ids) {
            $result = Transactions::run(function () use ($pdo, $ids, $force): ?CodedException {
                $stmt = $pdo->prepare('SELECT public_user_id, mfa_required FROM accounts WHERE public_user_id IN ('
                    . implode(',', array_fill(0, count($ids), '?')) . ') AND mfa_sync_pending = 1 ORDER BY public_user_id FOR UPDATE');
                $stmt->execute($ids);
                $groups = [0 => [], 1 => []];
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if ($force || $this->retry->due($row['public_user_id'], OutboxRepository::MFA, $this->clock->now())) {
                        $groups[(int) $row['mfa_required']][] = $row['public_user_id'];
                    }
                }
                $first = null;
                foreach ($groups as $required => $members) {
                    if ($members === []) {
                        continue;
                    }
                    try {
                        $this->authService->setMfaRequirement($members, $required === 1);
                        $this->retry->mfaSucceeded($members);
                    } catch (CodedException $e) {
                        foreach ($members as $id) {
                            $this->retry->failed($id, OutboxRepository::MFA, $this->clock->now(),
                                $e instanceof AuthServiceUnavailableException ? null : $e->errorCode);
                        }
                        $first ??= $e;
                        if ($e instanceof AuthServiceUnavailableException) {
                            break;
                        }
                    }
                }
                return $first;
            });
            $failure ??= $result;
            if ($result instanceof AuthServiceUnavailableException) {
                break;
            }
        }
        $this->retry->clearIfResolved();
        return $failure;
    }
}
