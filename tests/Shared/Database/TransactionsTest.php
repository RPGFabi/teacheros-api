<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Shared\Database;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;

/** Transaktionen wiederholen ein Deadlock-Opfer, hoechstens dreimal; andere Fehler nicht (Review #74). Ueber tests/Support/transactions-retry.php. */
final class TransactionsTest extends TestCase
{
    /** @return array{runs:int,result:?string,error:?int,in_transaction:bool} */
    private function scenario(string $scenario): array
    {
        $r = HttpTestApp::boot()->cli('tests/Support/transactions-retry.php', [$scenario]);
        $this->assertSame(['', 0], [$r['err'], $r['code']], $r['out']);
        return json_decode($r['out'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function testEinDeadlockOpferLaeuftVonVorn(): void
    {
        $this->assertSame(['runs' => 2, 'result' => 'ok', 'error' => null, 'in_transaction' => false], $this->scenario('once'));
    }

    public function testNachDreiDeadlocksKommtDerFehlerDurch(): void
    {
        $this->assertSame(['runs' => 3, 'result' => null, 'error' => 1213, 'in_transaction' => false], $this->scenario('always'));
    }

    public function testAndereFehlerWerdenNichtWiederholt(): void
    {
        $this->assertSame(['runs' => 1, 'result' => null, 'error' => 1062, 'in_transaction' => false], $this->scenario('other'));
    }

    public function testVerschachteltNimmtNurDieInnereArbeitZurueck(): void
    {
        $this->assertSame(['runs' => 1, 'result' => 'nested_outer', 'error' => null, 'in_transaction' => false], $this->scenario('nested'));
    }
}
