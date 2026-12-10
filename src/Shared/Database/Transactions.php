<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Database;

use Hoelzle\Core\Database\DB;

/** Transaktion und Namenssperre fuer Schreibaktionen: der eine gemeinsame Helfer, damit nicht jedes Modul seinen eigenen baut. */
final class Transactions
{
    /** Wie oft eine Transaktion insgesamt laeuft, wenn InnoDB sie wiederholt als Deadlock-Opfer abbricht. */
    private const DEADLOCK_ATTEMPTS = 3;

    /**
     * Fuehrt $work in einer Transaktion aus: Commit bei Erfolg, sonst Rollback und dieselbe Ausnahme wieder nach oben. Bricht
     * InnoDB die Transaktion als Opfer eines Deadlocks ab (1213, alles schon zurueckgerollt), laeuft $work von vorn, hoechstens
     * {@see self::DEADLOCK_ATTEMPTS}-mal. $work muss deshalb wiederholbar sein: Zustand ausserhalb der Datenbank nur zuweisen,
     * nicht anhaengen (oder am Anfang zuruecksetzen).
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     */
    public static function run(\Closure $work): mixed
    {
        $pdo = DB::getInstance();
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work();
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                // Nach einem Deadlock hat der Server schon zurueckgerollt; rollBack() wuerde dann selbst werfen.
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (!($e instanceof \PDOException && MysqlError::of($e) === MysqlError::DEADLOCK && $attempt < self::DEADLOCK_ATTEMPTS)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Wie {@see self::run()}, aber unter der benannten MySQL-Sperre `$lock`: zwei gleichzeitige Anfragen kommen
     * nacheinander dran und sehen jeweils den Stand der anderen. Wird die Sperre nicht binnen `$waitSeconds` frei, wirft
     * `$busy()` die Ausnahme des Aufrufers (so bleibt der Fehlercode beim Fachmodul).
     *
     * @template T
     * @param \Closure():\Throwable $busy
     * @param \Closure():T $work
     * @return T
     */
    public static function underLock(string $lock, int $waitSeconds, \Closure $busy, \Closure $work): mixed
    {
        $pdo = DB::getInstance();
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $acquire->execute([$lock, $waitSeconds]);
        if ((int) $acquire->fetchColumn() !== 1) {
            throw $busy();
        }
        try {
            return self::run($work);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }
}
