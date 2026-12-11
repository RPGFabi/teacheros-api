<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security\Administration;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\MfaRequirementSync;

/**
 * Transaktionshilfe der Rechteverwaltung. Nur fuer die Teile hinter {@see \TeacherOS\Shared\Security\AccessAdministration}.
 *
 * @internal
 */
final class AdministrationTransaction
{
    /**
     * Fuehrt $work in einer Transaktion aus (oder in der des Aufrufers). Wer die Transaktion selbst oeffnet, spiegelt nach
     * dem Commit geaenderte MFA-Pflichten an den Anmeldedienst (Ticket #15); bei einer fremden Transaktion tut das deren Besitzer.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $pdo = DB::getInstance();
        if ($pdo->inTransaction()) {
            return $work();
        }
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        (new MfaRequirementSync())->pushPending();
        return $result;
    }

    /** @throws CodedException die Ablehnung, wenn es eine gibt */
    public static function refuse(?CodedException $refusal): void
    {
        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /** @throws CodedException `role_not_found` (404) */
    public static function lockRole(string $roleId): void
    {
        $stmt = DB::getInstance()->prepare('SELECT `id` FROM `permission_roles` WHERE `id` = :id FOR UPDATE');
        $stmt->execute(['id' => $roleId]);
        if ($stmt->fetchColumn() === false) {
            throw new CodedException('role_not_found', 404, 'Die Rolle gibt es nicht.');
        }
    }
}
