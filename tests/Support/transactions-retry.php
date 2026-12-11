<?php

declare(strict_types=1);

// Test-Hilfsskript (Review #74): laesst Transactions::run gegen die Test-DB eine Arbeit ausfuehren, die simuliert scheitert.
//   php tests/Support/transactions-retry.php once|always|other|nested
// once: der erste Durchlauf ist ein Deadlock-Opfer (1213), der zweite gelingt; always: jeder Durchlauf ist ein Deadlock-Opfer;
// nested: eine innere Arbeit scheitert, die aeussere laeuft weiter (Ticket #21); other: ein anderer Fehler (1062). Ausgabe: {"runs":n,"result":?string,"error":?int,"in_transaction":bool}.

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Database\Transactions;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

Application::initialize(dirname(__DIR__, 2));
Config::load();

$scenario = $argv[1] ?? 'once';
$runs = 0;
$fail = static function (int $number): never {
    $e = new \PDOException('simuliert');
    $e->errorInfo = ['40001', $number, 'simuliert'];
    throw $e;
};
$result = null;
$error = null;
try {
    $result = Transactions::run(function () use (&$runs, $scenario, $fail): string {
        $runs++;
        DB::getInstance()->query('SELECT 1')->fetchColumn();
        if ($scenario === 'nested') {
            $note = static fn (string $key) => DB::getInstance()->prepare('INSERT INTO `app_meta` (`meta_key`, `meta_value`) VALUES (?, ?)')->execute([$key, 'x']);
            $note('nested_outer');
            try {
                Transactions::run(static function () use ($note, $fail): void {
                    $note('nested_inner');
                    $fail(MysqlError::DUPLICATE_ENTRY);
                });
            } catch (\PDOException) {
            }
            $stmt = DB::getInstance()->query("SELECT GROUP_CONCAT(`meta_key`) FROM `app_meta` WHERE `meta_key` LIKE 'nested%'");
            DB::getInstance()->exec("DELETE FROM `app_meta` WHERE `meta_key` LIKE 'nested%'");
            return (string) $stmt->fetchColumn();
        }
        match (true) {
            $scenario === 'other' => $fail(MysqlError::DUPLICATE_ENTRY),
            $scenario === 'always', $runs === 1 => $fail(MysqlError::DEADLOCK),
            default => null,
        };
        return 'ok';
    });
} catch (\PDOException $e) {
    $error = MysqlError::of($e);
}
echo json_encode(['runs' => $runs, 'result' => $result, 'error' => $error, 'in_transaction' => DB::getInstance()->inTransaction()], JSON_THROW_ON_ERROR);
