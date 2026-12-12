<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Accounts;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Wiederherstellung des Schuladmin-Zugangs (Ticket #98): CLI bin/restore-schuladmin.php als Unterprozess gegen die Test-DB und
 * den Auth-Stub. Beobachtet werden Exit-Code und Ausgabe, DB-Zustand, die Aufrufe am Stub und /api/me.
 */
final class RestoreSchuladminCliTest extends TestCase
{
    private const OLD = '11111111-1111-4111-8111-111111111111';
    private const EMAIL = 'admin@schule.test';

    private HttpTestApp $app;
    private AuthStub $stub;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->stub = AuthStub::start();
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    private function schuladmin(string $status = 'active', ?string $loginName = 'frau.admin'): void
    {
        $this->app->createAccount(self::OLD, $status, self::EMAIL, $loginName);
        $this->app->assignRole(self::OLD, 'schuladmin');
    }

    /** @return array{code:int, out:string, err:string} */
    private function restore(string ...$args): array
    {
        return $this->app->cli('bin/restore-schuladmin.php', $args, $this->stub->env());
    }

    private function me(string $sub): array
    {
        return $this->app->request('GET', '/api/me', ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub)] + $this->stub->env());
    }

    /** @return list<string> */
    private function schuladmins(): array
    {
        return $this->app->pdo()->query(
            "SELECT ur.`user_uuid` FROM `permission_user_roles` ur JOIN `permission_roles` r ON r.`id` = ur.`role_id` WHERE r.`role_key` = 'schuladmin'"
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testStelltDenZugangNeuAusUndDerAlteGiltNichtMehr(): void
    {
        $this->schuladmin();
        $this->assertSame(200, $this->me(self::OLD)['status']);

        $r = $this->restore();

        $this->assertSame(0, $r['code'], $r['out'] . $r['err']);
        $this->assertSame(['/internal/users/delete', '/internal/users/invite'], array_slice(array_column($this->stub->calls(), 'path'), 0, 2));
        $this->assertSame(self::OLD, $this->stub->callsTo('/internal/users/delete')[0]['body']['public_user_id']);
        $accounts = $this->app->accounts();
        $this->assertCount(1, $accounts);
        $this->assertSame(['invited', self::EMAIL, 'frau.admin'], [$accounts[0]['status'], $accounts[0]['email'], $accounts[0]['login_name']]);
        $new = $accounts[0]['public_user_id'];
        $this->assertNotSame(self::OLD, $new);
        $this->assertSame([$new], $this->schuladmins());
        $this->assertStringContainsString($new, $r['out']);

        $old = $this->me(self::OLD);
        $this->assertSame([401, 'unknown_account'], [$old['status'], $old['json']['code']]);
        $this->assertSame(200, $this->me($new)['status'], 'nach der Annahme ist der neue Zugang aktiv');
    }

    public function testSchreibtEinenAuditEintragMitDemErsetztenKonto(): void
    {
        $this->schuladmin();

        $this->assertSame(0, $this->restore()['code']);

        $this->assertSame(['role.revoked', 'account.access_restored', 'role.assigned'], array_column($this->app->auditLog(), 'action'));
        $entry = $this->app->auditLog()[1];
        $this->assertSame(
            ['cli', null, 'account', $this->app->accounts()[0]['public_user_id']],
            [$entry['actor_type'], $entry['actor_account_id'], $entry['object_type'], $entry['object_id']],
        );
        $this->assertSame(['replaces' => self::OLD], json_decode($entry['context'], true));
    }

    public function testDieMfaPflichtGiltAuchFuerDenNeuenZugang(): void
    {
        $this->schuladmin();

        $this->restore();

        $this->assertSame(1, (int) $this->app->accounts()[0]['mfa_required']);
    }

    public function testKannEmailUndAnmeldenamenAendern(): void
    {
        $this->schuladmin();

        $r = $this->restore('--email=neu@schule.test', '--login-name=herr.neu');

        $this->assertSame(0, $r['code'], $r['err']);
        $this->assertSame(['neu@schule.test', 'herr.neu'], [$this->app->accounts()[0]['email'], $this->app->accounts()[0]['login_name']]);
    }

    public function testOhneEigenenAnmeldenamenWirdNurDieEmailGesendet(): void
    {
        $this->schuladmin(loginName: null);

        $this->assertSame(0, $this->restore()['code']);

        $this->assertArrayNotHasKey('username', $this->stub->inviteCalls()[0]['body']);
        $this->assertSame(self::EMAIL, $this->app->accounts()[0]['login_name']);
    }

    public function testStelltAuchEinenDeaktiviertenOderNurEingeladenenSchuladminWiederHer(): void
    {
        foreach (['inactive', 'invited'] as $status) {
            $this->app->resetAccounts();
            $this->schuladmin($status);

            $this->assertSame(0, $this->restore()['code'], $status);
            $this->assertSame('invited', $this->app->accounts()[0]['status'], $status);
            $this->assertCount(1, $this->schuladmins(), $status);
        }
    }

    public function testOhneSchuladminVerweistDerBefehlAufDieErsteEinladung(): void
    {
        $r = $this->restore();

        $this->assertSame(3, $r['code']);
        $this->assertStringContainsString('admin_not_found', $r['err']);
        $this->assertStringContainsString('invite-first-admin.php', $r['err']);
        $this->assertSame([], $this->stub->calls());
    }

    public function testVergebeneKennungenLehntErAbBevorDerAlteZugangEndet(): void
    {
        $this->schuladmin();
        $this->app->createAccount('22222222-2222-4222-8222-222222222222', 'active', 'x@schule.test', 'meister');

        $this->assertStringContainsString('email_taken', $this->restore('--email=x@schule.test')['err']);
        $this->assertStringContainsString('username_taken', $this->restore('--login-name=meister')['err']);
        $this->assertSame([], $this->stub->calls());
        $this->assertSame(200, $this->me(self::OLD)['status']);
    }

    public function testFalscheAufrufeAendernNichts(): void
    {
        $this->schuladmin();

        foreach ([['--emial=neu@schule.test'], ['--email=keine-mail'], ['neu@schule.test'], ['--email=']] as $args) {
            $this->assertSame(2, $this->restore(...$args)['code'], json_encode($args));
        }
        $this->assertSame([], $this->stub->calls());
        $this->assertSame([self::OLD], $this->schuladmins());
    }

    public function testIstDerAnmeldedienstNichtErreichbarBleibtDerAlteZugang(): void
    {
        $this->schuladmin();
        $this->stub->script('delete', ['status' => 500, 'body' => ['error' => 'boom']]);

        $this->assertSame(4, $this->restore()['code']);

        $this->assertSame(200, $this->me(self::OLD)['status']);
        $this->assertSame([], $this->app->auditLog());
    }

    public function testScheitertDieNeueEinladungIstDerAlteZugangBeendetUndDieWiederholungFuehrtZuEnde(): void
    {
        $this->schuladmin();
        $this->stub->script('invite', ['status' => 500, 'body' => ['error' => 'boom']]);

        $this->assertSame(4, $this->restore()['code']);
        $this->assertSame(401, $this->me(self::OLD)['status']);
        $this->assertSame([self::OLD], $this->schuladmins(), 'der Tausch kommt zuletzt');

        $this->assertSame(0, $this->restore()['code']);
        $this->assertCount(1, $this->schuladmins());
        $this->assertNotSame([self::OLD], $this->schuladmins());
    }

    public function testEinFremdesAktivesKontoBeimAnmeldedienstWirdNichtSchuladmin(): void
    {
        $this->schuladmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => '44444444-4444-4444-8444-444444444444', 'created' => false, 'already_active' => true]]);

        $r = $this->restore();

        $this->assertSame(3, $r['code']);
        $this->assertStringContainsString('already_active', $r['err']);
        $this->assertSame([self::OLD], $this->schuladmins());
    }

    public function testGleichzeitigeAufrufeLassenGenauEinenSchuladmin(): void
    {
        $this->schuladmin();

        $results = $this->app->cliConcurrently(array_fill(0, 3, ['bin/restore-schuladmin.php', [], $this->stub->env()]));

        $this->assertSame([0, 0, 0], array_column($results, 'code'), json_encode($results));
        $this->assertCount(1, $this->schuladmins());
        $this->assertCount(1, $this->app->accounts());
    }
}
