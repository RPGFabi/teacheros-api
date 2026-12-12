<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Outbox;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

final class OutboxIntegrationTest extends TestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const TARGET = '33333333-3333-4333-8333-333333333333';
    private const OTHER = '44444444-4444-4444-8444-444444444444';
    private HttpTestApp $app;
    private AuthStub $auth;
    private string $mailbox;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->pdo()->exec('UPDATE outbox_worker_state SET last_started_at = NULL, last_finished_at = NULL, last_error = NULL, warning_since = NULL');
        $this->auth = AuthStub::start();
        $this->mailbox = sys_get_temp_dir() . '/teacheros_outbox_mail_' . bin2hex(random_bytes(6));
        $this->app->createAccount(self::ADMIN, 'active', 'admin@fiktiv.test');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
        $this->app->createAccount(self::TARGET, 'active', 'fiktiv@schule.test');
    }

    protected function tearDown(): void
    {
        $this->auth->stop();
        @unlink($this->mailbox);
    }

    private function pending(string $operation, string $id = self::TARGET): void
    {
        if ($operation === 'mfa_requirement') {
            $this->app->pdo()->prepare('UPDATE accounts SET mfa_required = 1, mfa_sync_pending = 1 WHERE public_user_id = ?')->execute([$id]);
        } else {
            $this->app->addOpenCall($id, $operation);
            if ($operation === 'disable_login') {
                $this->app->pdo()->prepare("UPDATE accounts SET status = 'inactive', inactive_reason = 'admin_locked',
                    inactive_since = CURRENT_TIMESTAMP, sessions_valid_after = CURRENT_TIMESTAMP WHERE public_user_id = ?")->execute([$id]);
            }
        }
    }

    private function work(int $now, array $env = []): array
    {
        return $this->app->cli('tests/Support/outbox-worker.php', [], array_merge($this->auth->env(), [
            'TEST_OUTBOX_NOW' => (string) $now, 'TEST_OUTBOX_MAILBOX' => $this->mailbox,
            'TEST_OUTBOX_MAIL_FAIL' => '0', 'TEST_OUTBOX_CRASH' => '0',
        ], $env));
    }

    private function state(string $operation, string $id = self::TARGET): ?array
    {
        $sql = $operation === 'mfa_requirement'
            ? 'SELECT mfa_sync_attempts AS attempts, mfa_sync_paused AS paused,
                UNIX_TIMESTAMP(mfa_sync_next_attempt_at) AS next_attempt FROM accounts WHERE public_user_id = ? AND mfa_sync_pending = 1'
            : 'SELECT attempts, paused, UNIX_TIMESTAMP(next_attempt_at) AS next_attempt FROM account_open_calls WHERE account_id = ? AND operation = ?';
        $query = $this->app->pdo()->prepare($sql);
        $query->execute($operation === 'mfa_requirement' ? [$id] : [$id, $operation]);
        return $query->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private function as(string $id, string $method, string $uri): array
    {
        return $this->app->request($method, $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($id)] + $this->auth->env());
    }

    public static function operations(): iterable
    {
        yield ['disable_login', 'disable-login'];
        yield ['revoke_sessions', 'revoke-sessions'];
        yield ['reset_totp', 'mfa-reset'];
        yield ['mfa_requirement', 'mfa-requirement'];
    }

    #[DataProvider('operations')]
    public function testAlleVierArtenWerdenNachAusfallFaelligWiederholtUndDanachNichtErneutAusgefuehrt(string $operation, string $endpoint): void
    {
        $now = time();
        $this->pending($operation);
        $this->auth->script($endpoint, ['status' => 503]);
        $result = $this->work($now);
        $this->assertSame(0, $result['code'], $result['err']);
        $state = $this->state($operation);
        $this->assertSame(1, (int) $state['attempts']);
        $this->assertSame(0, (int) $state['paused']);
        $this->assertSame($now + 60, (int) $state['next_attempt']);
        $calls = count($this->auth->calls());
        $this->work($now + 59);
        $this->assertCount($calls, $this->auth->calls());
        $result = $this->work($now + 60);
        $this->assertSame(0, $result['code'], $result['err']);
        $this->assertNull($this->state($operation));
        $calls = count($this->auth->calls());
        $this->work($now + 61);
        $this->assertCount($calls, $this->auth->calls());
        $this->assertSame([], $this->auth->inviteCalls());
    }

    public function testFachlicheAblehnungPausiertUndManuellerVersuchHeiltOhneDieSicherheitssperreVorherAufzuheben(): void
    {
        $this->pending('revoke_sessions');
        $this->auth->script('revoke-sessions', ['status' => 404, 'body' => ['code' => 'user_not_found']]);
        $this->work(time());
        $this->assertSame(1, (int) $this->state('revoke_sessions')['paused']);
        $this->assertSame(401, $this->as(self::TARGET, 'GET', '/api/me')['status']);
        $calls = count($this->auth->calls());
        $this->work(time() + 7200);
        $this->assertCount($calls, $this->auth->calls());
        $oldToken = TestTokens::access(self::TARGET, ['iat' => time() - 60]);
        $result = $this->as(self::ADMIN, 'POST', '/api/operations/outbox/' . self::TARGET . '/revoke_sessions/retry');
        $this->assertSame(200, $result['status'], $result['body']);
        $this->assertNull($this->state('revoke_sessions'));
        $oldSession = $this->app->request('GET', '/api/me', ['HTTP_AUTHORIZATION' => 'Bearer ' . $oldToken] + $this->auth->env());
        $this->assertSame(401, $oldSession['status'], 'Auch vor Bestaetigung entstandene Tokens bleiben widerrufen.');
    }

    #[DataProvider('operations')]
    public function testJedeFachlichAbgelehnteArtBleibtSichtbarPausiertUndGezieltWiederholbar(string $operation, string $endpoint): void
    {
        $now = time();
        $this->pending($operation);
        $this->auth->script($endpoint, ['status' => 404, 'body' => ['code' => 'user_not_found']]);
        $this->work($now);
        $this->assertSame(1, (int) $this->state($operation)['paused']);
        $before = count($this->auth->calls());
        $this->work($now + 7200);
        $this->assertCount($before, $this->auth->calls(), 'Pausierung gilt auch nach Ablauf der Wartezeit.');
        $view = $this->as(self::ADMIN, 'GET', '/api/operations/outbox')['json']['outbox'];
        $this->assertTrue($view['events'][0]['paused']);
        $this->assertNull($view['events'][0]['next_attempt_at']);
        $retry = $this->as(self::ADMIN, 'POST', '/api/operations/outbox/' . self::TARGET . '/' . $operation . '/retry');
        $this->assertSame(200, $retry['status'], $retry['body']);
        $this->assertNull($this->state($operation));
        $this->assertSame([], $retry['json']['outbox']['events']);
    }

    public function testNeuereMfaEntscheidungUndReaktivierungWerdenNichtVonAltenAufrufenUeberschrieben(): void
    {
        $this->pending('mfa_requirement');
        $this->auth->script('mfa-requirement', ['status' => 503]);
        $this->work(time());
        $this->app->pdo()->exec("UPDATE accounts SET mfa_required = 0, mfa_sync_next_attempt_at = NULL WHERE public_user_id = '" . self::TARGET . "'");
        $this->work(time() + 1);
        $calls = $this->auth->mfaRequirementCalls();
        $this->assertFalse(end($calls)['body']['required']);
        $this->pending('disable_login');
        $this->auth->script('disable-login', ['status' => 503]);
        $this->work(time());
        $result = $this->as(self::ADMIN, 'POST', '/api/accounts/' . self::TARGET . '/reactivate');
        $this->assertSame(200, $result['status'], $result['body']);
        $calls = count($this->auth->disableLoginCalls());
        $this->work(time() + 3600);
        $this->assertCount($calls, $this->auth->disableLoginCalls());
        $this->assertSame('active', $this->app->pdo()->query("SELECT status FROM accounts WHERE public_user_id = '" . self::TARGET . "'")->fetchColumn());
    }

    public function testProzessabbruchNachRemoteErfolgVerliertWederAufrufNochSperre(): void
    {
        $this->pending('revoke_sessions');
        $result = $this->work(time(), ['TEST_OUTBOX_CRASH' => '1']);
        $this->assertSame(27, $result['code'], $result['err']);
        $this->assertNotNull($this->state('revoke_sessions'));
        $this->assertCount(1, $this->auth->revokeSessionsCalls());
        $result = $this->work(time());
        $this->assertSame(0, $result['code'], $result['err']);
        $this->assertNull($this->state('revoke_sessions'));
        $this->assertCount(2, $this->auth->revokeSessionsCalls());
    }

    public function testWorkerSperreVerhindertParalleleLaeufe(): void
    {
        $lockName = 'teacheros.outbox.' . substr(hash('sha256', $this->app->dbName), 0, 24);
        $pdo = $this->app->pdo();
        $pdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$lockName]);
        try {
            $this->pending('revoke_sessions');
            $result = $this->work(time());
            $this->assertSame(3, $result['code']);
            $this->assertSame([], $this->auth->calls());
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    public function testBetriebshinweiseBrauchenEigenesRechtUndErlaubenAlleinKeinenManuellenAbgleich(): void
    {
        $this->pending('revoke_sessions');
        $this->app->createAccount(self::OTHER, 'active', 'fiktiv.viewer@schule.test');
        $this->assertSame(403, $this->as(self::OTHER, 'GET', '/api/operations/outbox')['status']);
        $this->app->grantPermission(self::OTHER, 'operations.view');
        $result = $this->as(self::OTHER, 'GET', '/api/operations/outbox');
        $this->assertSame(200, $result['status'], $result['body']);
        $this->assertNull($result['json']['outbox']['events'][0]['account_name']);
        $this->assertFalse($result['json']['outbox']['events'][0]['retry_allowed']);
        $this->assertSame(403, $this->as(self::OTHER, 'POST', '/api/operations/outbox/' . self::TARGET . '/revoke_sessions/retry')['status']);
        $this->assertSame([], $this->auth->calls());
    }

    private function failedEvent(int $firstFailed, string $id = self::TARGET): void
    {
        $this->pending('revoke_sessions', $id);
        $this->app->pdo()->prepare("UPDATE account_open_calls SET paused = 1, rejection_code = 'user_not_found',
            first_failed_at = FROM_UNIXTIME(?) WHERE account_id = ?")->execute([$firstFailed, $id]);
    }

    private function mails(): array
    {
        return is_file($this->mailbox) ? array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->mailbox, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
    }

    public function testStuendlicheSammelmailEnthaeltAlleOffenenEreignisseUndNurAktuellBerechtigteEmpfaenger(): void
    {
        $now = time();
        $this->failedEvent($now);
        $this->app->createAccount(self::OTHER, 'active', 'delegiert@fiktiv.test');
        $this->app->grantPermission(self::OTHER, 'operations.view');
        $extra = '55555555-5555-4555-8555-555555555555';
        $this->app->createAccount($extra, 'active', 'nichtberechtigt@fiktiv.test');
        $this->failedEvent($now + 3550, $extra);
        $this->work($now + 3599);
        $this->assertSame([], $this->mails());
        $this->work($now + 3600);
        $this->assertCount(2, $this->mails());
        $this->assertSame(['admin@fiktiv.test', 'delegiert@fiktiv.test'], array_column($this->mails(), 'to'));
        $this->assertStringContainsString('Nicht behobene Ereignisse: 2', $this->mails()[0]['body']);
        $this->assertStringNotContainsString('fiktiv@schule.test', $this->mails()[0]['body']);
        $this->work($now + 7199);
        $this->assertCount(2, $this->mails());
        $this->work($now + 7200);
        $this->assertCount(4, $this->mails());
        $this->app->pdo()->prepare('DELETE FROM permission_user_overrides WHERE user_uuid = ?')->execute([self::OTHER]);
        $this->work($now + 10800);
        $this->assertCount(5, $this->mails());
        $this->app->pdo()->exec('DELETE FROM account_open_calls');
        $this->work($now + 10801);
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM outbox_digest_deliveries')->fetchColumn());
        $this->failedEvent($now + 10802);
        $this->work($now + 10803);
        $this->assertCount(5, $this->mails(), 'Eine neue Stoerung wartet wieder eine Stunde.');
    }

    public function testMailausfallBlockiertDenAbgleichNichtUndWirdSichtbarOhneMailschleife(): void
    {
        $now = time();
        $this->failedEvent($now - 3601);
        $this->app->createAccount(self::OTHER, 'active');
        $this->pending('revoke_sessions', self::OTHER);
        $result = $this->work($now, ['TEST_OUTBOX_MAIL_FAIL' => '1']);
        $this->assertSame(0, $result['code'], $result['err']);
        $this->assertNull($this->state('revoke_sessions', self::OTHER));
        $result = $this->as(self::ADMIN, 'GET', '/api/operations/outbox');
        $this->assertTrue($result['json']['outbox']['warning']);
        $this->assertTrue($result['json']['outbox']['mail_delivery_failed']);
        $this->work($now + 60);
        $this->assertSame([], $this->mails());
        $this->work($now + 3600);
        $this->assertCount(1, $this->mails());
    }

    public function testMigrationIstGefahrlosWiederholbarUndBelebtErledigteAufrufeNichtWieder(): void
    {
        $this->pending('disable_login');
        $result = $this->work(time());
        $this->assertSame(0, $result['code'], $result['err']);
        $this->app->rerunMigrations('0032_auth_outbox.php');
        $this->assertNull($this->state('disable_login'));
    }

    public function testEineLaufendeSammelwarnungEnthaeltAuchNeueNochJungeEreignisseBisAllesBehobenIst(): void
    {
        $now = time();
        $this->failedEvent($now - 3601);
        $this->work($now);
        $this->assertCount(1, $this->mails());
        $this->app->createAccount(self::OTHER, 'active');
        $this->failedEvent($now + 3550, self::OTHER);
        $this->app->pdo()->prepare('DELETE FROM account_open_calls WHERE account_id = ?')->execute([self::TARGET]);
        $this->work($now + 3600);
        $this->assertCount(2, $this->mails(), 'Die Stoerung ist noch nicht vollstaendig behoben, auch wenn nur ein junges Ereignis uebrig ist.');
        $this->assertStringContainsString('Nicht behobene Ereignisse: 1', $this->mails()[1]['body']);
    }

    #[DataProvider('racingChanges')]
    public function testDerWorkerPrueftDenZustandNachEinerGleichzeitigenAenderungUnterDerKontosperreNeu(string $operation): void
    {
        $this->pending($operation);
        $pdo = $this->app->pdo();
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM accounts WHERE public_user_id = ? FOR UPDATE')->execute([self::TARGET]);
        $env = array_merge(getenv(), $this->app->env(), $this->auth->env(), [
            'TEST_OUTBOX_NOW' => (string) time(), 'TEST_OUTBOX_MAILBOX' => $this->mailbox,
            'TEST_OUTBOX_CRASH' => '0', 'TEST_OUTBOX_MAIL_FAIL' => '0',
        ]);
        $root = dirname(__DIR__, 2);
        $process = proc_open([PHP_BINARY, $root . '/tests/Support/outbox-worker.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        $blocked = false;
        try {
            $probe = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE DB = ? AND ID <> CONNECTION_ID() AND INFO LIKE '%accounts%FOR UPDATE%'");
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $probe->execute([$this->app->dbName]);
                if ((int) $probe->fetchColumn() > 0) {
                    $blocked = true;
                    break;
                }
                usleep(30_000);
            }
            if ($operation === 'disable_login') {
                $pdo->prepare("UPDATE accounts SET status = 'active', inactive_reason = NULL WHERE public_user_id = ?")->execute([self::TARGET]);
                $pdo->prepare("DELETE FROM account_open_calls WHERE account_id = ? AND operation = 'disable_login'")->execute([self::TARGET]);
            } else {
                $pdo->prepare('UPDATE accounts SET mfa_required = 0 WHERE public_user_id = ?')->execute([self::TARGET]);
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $out . $err);
        $this->assertTrue($blocked, 'Der parallele Worker muss vor der Aenderung an der Kontosperre warten.');
        if ($operation === 'disable_login') {
            $this->assertSame([], $this->auth->disableLoginCalls());
        } else {
            $calls = $this->auth->mfaRequirementCalls();
            $this->assertCount(1, $calls);
            $this->assertFalse($calls[0]['body']['required']);
        }
    }

    public static function racingChanges(): iterable
    {
        yield ['disable_login'];
        yield ['mfa_requirement'];
    }

    public function testManuelleWiederholungBetrifftNurDenAusgewaehltenPausiertenAufruf(): void
    {
        $this->failedEvent(time() - 4000);
        $this->pending('reset_totp');
        $this->app->pdo()->exec("UPDATE account_open_calls SET paused = 1, rejection_code = 'user_not_found'");
        $result = $this->as(self::ADMIN, 'POST', '/api/operations/outbox/' . self::TARGET . '/revoke_sessions/retry');
        $this->assertSame(200, $result['status'], $result['body']);
        $this->assertNull($this->state('revoke_sessions'));
        $this->assertNotNull($this->state('reset_totp'));
        $this->assertSame(1, (int) $this->state('reset_totp')['paused']);
        $this->assertSame([], $this->auth->mfaResetCalls());
    }
}
