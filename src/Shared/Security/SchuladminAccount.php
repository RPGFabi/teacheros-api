<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Das eine Schuladmin-Konto der Schulinstanz (GLOSSARY.md, ADR 0002, Nachtrag #98): Es entsteht nur per CLI und es gibt hoechstens eines.
 *
 * Zwei Sperren sichern das bei gleichzeitigen Aufrufen:
 * - {@see self::exclusively()} laesst die CLI-Befehle, die es einrichten oder wiederherstellen, samt ihren Aufrufen an den
 *   Anmeldedienst nacheinander laufen (benannte Sperre der Datenbank).
 * - {@see self::lockMutex()} sperrt in der Transaktion die Zeile der Rolle; wer die Rolle vergibt, prueft danach noch einmal.
 *   Sie steht als Erstes in der Transaktion, vor jedem nicht sperrenden Lesen (`innodb_snapshot_isolation`).
 */
final class SchuladminAccount
{
    private const WAIT_SECONDS = 30;

    /** @return list<string> public_user_ids der Konten mit der Rolle Schuladmin, gleich welchen Status */
    public function ids(): array
    {
        $stmt = DB::getInstance()->prepare(
            'SELECT a.`public_user_id` FROM `accounts` a
             JOIN `permission_user_roles` ur ON ur.`user_uuid` = a.`public_user_id`
             JOIN `permission_roles` r ON r.`id` = ur.`role_id`
             WHERE r.`role_key` = :role ORDER BY a.`id`'
        );
        $stmt->execute(['role' => StandardRoles::SCHULADMIN]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function lockMutex(): void
    {
        $stmt = DB::getInstance()->prepare('SELECT `id` FROM `permission_roles` WHERE `role_key` = :role FOR UPDATE');
        $stmt->execute(['role' => StandardRoles::SCHULADMIN]);
        $stmt->fetchAll();
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws CodedException `operation_in_progress` (409), wenn ein anderer Aufruf die Sperre zu lange haelt
     */
    public function exclusively(callable $work): mixed
    {
        $pdo = DB::getInstance();
        // Benannte Sperren gelten fuer den ganzen Datenbankserver, daher gehoert die Schulinstanz (Datenbank) in den Namen.
        $name = 'schuladmin_' . md5((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $lock = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $lock->execute([$name, self::WAIT_SECONDS]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new CodedException('operation_in_progress', 409, 'Das Schuladmin-Konto wird gerade von einem anderen Aufruf bearbeitet.');
        }
        try {
            return $work();
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
            $release->fetchAll();
        }
    }
}
