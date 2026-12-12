<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Accounts;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Konten im Web (Ticket #26): GET /api/accounts, POST /api/accounts/invitations und
 * POST /api/accounts/{id}/reinvite ueber HTTP (php-cgi + Test-DB) gegen den Auth-Stub.
 */
final class AccountsEndpointsTest extends TestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';

    private HttpTestApp $app;
    private AuthStub $stub;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->stub = AuthStub::start();
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    private function asAdmin(): void
    {
        $this->app->createAccount(self::ADMIN, 'active', 'admin@schule.test');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
    }

    private function call(string $method, string $uri, ?array $json = null, string $sub = self::ADMIN): array
    {
        return $this->app->request($method, $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub)] + $this->stub->env(), $json);
    }

    /** @var array<string,string> die Person je E-Mail bzw. Anmeldename, damit eine erneute Einladung dieselbe Person nennt */
    private array $personFor = [];

    private int $personNumber = 0;

    /**
     * Laedt ein. Ohne Angabe einer Person (Ticket #99) legt der Helfer eine neue mit eindeutigem Namen an; eine erneute Einladung
     * derselben E-Mail (sonst desselben Anmeldenamens) nennt die Person der ersten.
     */
    private function invite(array $body, string $sub = self::ADMIN): array
    {
        $identity = strtolower((string) ($body['email'] ?? $body['login_name'] ?? ''));
        if (!array_key_exists('person', $body) && !array_key_exists('person_id', $body)) {
            $body += isset($this->personFor[$identity])
                ? ['person_id' => $this->personFor[$identity]]
                : ['person' => ['first_name' => 'Test', 'last_name' => 'Person ' . ++$this->personNumber . ' ' . bin2hex(random_bytes(4))]];
        }
        $r = $this->call('POST', '/api/accounts/invitations', $body, $sub);
        if ($r['status'] < 300 && isset($r['json']['account']['person']['id'])) {
            $this->personFor[$identity] = $r['json']['account']['person']['id'];
        }
        return $r;
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_column($this->app->auditLog(), 'action');
    }

    public function testListeNurMitAccountsViewUndOhneRechtKommt403MitCode(): void
    {
        $this->app->createAccount(self::OTHER, 'active', 'x@schule.test');

        $r = $this->call('GET', '/api/accounts', null, self::OTHER);

        $this->assertSame(403, $r['status']);
        $this->assertSame('forbidden', $r['json']['code']);
        $this->assertArrayHasKey('error', $r['json']);
    }

    public function testListeZeigtKontenMitEmailAnmeldenameStatusUndEingeladenAm(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'neu@schule.test', 'neu');

        $r = $this->call('GET', '/api/accounts');

        $this->assertSame(200, $r['status']);
        $byId = array_column($r['json']['accounts'], null, 'id');
        $this->assertSame(
            ['id' => self::ADMIN, 'email' => 'admin@schule.test', 'login_name' => 'admin@schule.test', 'status' => 'active', 'invited_at' => null, 'inactive_since' => null, 'login_sync_pending' => false, 'password_reset_pending' => false, 'person' => null],
            $byId[self::ADMIN],
        );
        $this->assertSame('invited', $byId[self::OTHER]['status']);
        $this->assertSame('neu', $byId[self::OTHER]['login_name']);
    }

    public function testListeNurMitViewAberOhneInviteSiehtEinladenNichtErlaubt(): void
    {
        $this->app->createAccount(self::OTHER, 'active', 'x@schule.test');
        $this->app->grantPermission(self::OTHER, 'accounts.view');

        $this->assertSame(200, $this->call('GET', '/api/accounts', null, self::OTHER)['status']);
        $r = $this->invite(['email' => 'a@schule.test'], self::OTHER);
        $this->assertSame(403, $r['status']);
        $this->assertSame('forbidden', $r['json']['code']);
        $this->assertSame([], $this->stub->inviteCalls());
    }

    public function testEinladenPerEmailLegtKontoAnUndSchreibtAuditMitDemEinladendenKontoAlsAkteur(): void
    {
        $this->asAdmin();

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame('neu@schule.test', $r['json']['account']['email']);
        $this->assertSame('neu@schule.test', $r['json']['account']['login_name']);
        $this->assertSame('invited', $r['json']['account']['status']);
        $this->assertNotNull($r['json']['account']['invited_at']);
        $this->assertNull($r['json']['invite_code']);

        $calls = $this->stub->inviteCalls();
        $this->assertCount(1, $calls);
        $this->assertTrue($calls[0]['signature_valid']);
        $this->assertSame('neu@schule.test', $calls[0]['body']['email']);

        $local = array_column($this->app->accounts(), null, 'public_user_id');
        $this->assertSame('invited', $local[$r['json']['account']['id']]['status']);

        // Die Person entsteht mit dem Konto (Ticket #99); das Audit nennt nur Kennungen, keinen Namen.
        $audit = $this->app->auditLog();
        $this->assertSame(['person.created', 'account.invited'], array_column($audit, 'action'));
        $this->assertSame('account', $audit[1]['actor_type']);
        $this->assertSame(self::ADMIN, $audit[1]['actor_account_id']);
        $this->assertSame($r['json']['account']['id'], $audit[1]['object_id']);
        $this->assertSame(['person_id' => $r['json']['account']['person']['id']], json_decode($audit[1]['context'], true));
        $this->assertStringNotContainsString('neu@schule.test', json_encode($audit));
        $this->assertStringNotContainsString('Test', json_encode($audit));
    }

    public function testEinladenMitEigenemAnmeldenamenSendetIhnAnDenAnmeldedienstUndSpeichertIhn(): void
    {
        $this->asAdmin();

        $r = $this->invite(['email' => 'neu@schule.test', 'login_name' => 'max.muster']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame('max.muster', $r['json']['account']['login_name']);
        $this->assertSame('max.muster', $this->stub->inviteCalls()[0]['body']['username']);
    }

    public function testEinladungscodeAusDemAnmeldedienstWirdEinmaligDurchgereicht(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => true, 'already_active' => false, 'invite_code' => 'ABCD-EFGH-JKMN-PQRS']]);

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame('ABCD-EFGH-JKMN-PQRS', $r['json']['invite_code']);
        $this->assertStringNotContainsString('ABCD', json_encode($this->app->accounts()) . json_encode($this->app->auditLog()));
    }

    public function testEinladenOhneEmailUndOhneAnmeldenameOderMitUngueltigerEmailIstEinFehlerAufrufOhneAnmeldedienst(): void
    {
        $this->asAdmin();

        $none = $this->invite([]);
        $bad = $this->invite(['email' => 'keine-mail']);

        $this->assertSame([400, 'identifier_required'], [$none['status'], $none['json']['code']]);
        $this->assertSame([400, 'invalid_email'], [$bad['status'], $bad['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
        $this->assertCount(1, $this->app->accounts());
    }

    public function testEinladenNurMitAnmeldenameLegtKontoOhneEmailAnUndGibtDenCodeEinmaligZurueck(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => true, 'already_active' => false, 'username' => 'schueler.eins', 'invite_code' => 'ABCD-EFGH-JKMN-PQRS']]);

        $r = $this->invite(['login_name' => 'Schueler.Eins']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertNull($r['json']['account']['email']);
        $this->assertSame('schueler.eins', $r['json']['account']['login_name']);
        $this->assertSame('invited', $r['json']['account']['status']);
        $this->assertSame('ABCD-EFGH-JKMN-PQRS', $r['json']['invite_code']);

        $body = $this->stub->inviteCalls()[0]['body'];
        $this->assertArrayNotHasKey('email', $body);
        $this->assertSame('schueler.eins', $body['username']);

        $local = array_column($this->app->accounts(), null, 'public_user_id')[self::OTHER];
        $this->assertNull($local['email']);
        $this->assertSame('schueler.eins', $local['login_name']);
        $this->assertSame(['person.created', 'account.invited'], $this->auditActions());
        $this->assertStringNotContainsString('ABCD', json_encode([$this->app->accounts(), $this->app->auditLog()]), 'der Code wird nirgends gespeichert');
    }

    public function testErneutEinladenOhneEmailLiefertEinenNeuenCodeUndSendetNurDenAnmeldenamen(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', null, 'schueler.eins');
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => false, 'already_active' => false, 'username' => 'schueler.eins', 'invite_code' => 'WXYZ-2345-6789-ABCD']]);

        $r = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('WXYZ-2345-6789-ABCD', $r['json']['invite_code']);
        $this->assertNull($r['json']['account']['email']);
        $this->assertSame('schueler.eins', $r['json']['account']['login_name']);
        $body = $this->stub->inviteCalls()[0]['body'];
        $this->assertArrayNotHasKey('email', $body);
        $this->assertSame('schueler.eins', $body['username']);
        $this->assertSame(['account.reinvited'], $this->auditActions());
        $this->assertStringNotContainsString('WXYZ', json_encode([$this->app->accounts(), $this->app->auditLog()]));
    }

    public function testNochEinmalEinladenNurMitAnmeldenameIstEineErneuteEinladungDesselbenKontos(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', null, 'max');
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => false, 'already_active' => false, 'username' => 'max', 'invite_code' => 'ABCD-EFGH-JKMN-PQRS']]);

        $r = $this->invite(['login_name' => 'max']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame(self::OTHER, $r['json']['account']['id']);
    }

    public function testErneutesEinladenDerEmailEinesEingeladenenKontosIstGefahrlosUndErzeugtKeinZweitesKonto(): void
    {
        $this->asAdmin();
        $first = $this->invite(['email' => 'neu@schule.test']);

        $second = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame(201, $second['status']);
        $this->assertSame($first['json']['account']['id'], $second['json']['account']['id']);
        $this->assertCount(2, $this->app->accounts());
        $this->assertSame(['person.created', 'account.invited', 'account.reinvited'], $this->auditActions());
    }

    public function testVergebenerAnmeldenameUndEmailGeben409OhneAnmeldedienstAufruf(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'x@schule.test', 'max');

        $name = $this->invite(['email' => 'neu@schule.test', 'login_name' => 'max']);
        $mail = $this->invite(['email' => 'x@schule.test', 'login_name' => 'anders']);

        $this->assertSame([409, 'username_taken'], [$name['status'], $name['json']['code']]);
        $this->assertSame([409, 'email_taken'], [$mail['status'], $mail['json']['code']]);
        $this->assertArrayHasKey('error', $name['json']);
        $this->assertSame([], $this->stub->inviteCalls());
        $this->assertCount(2, $this->app->accounts());
    }

    public function testLokalAktivesKontoEinladenGibt409AlreadyActiveOhneAnmeldedienstAufruf(): void
    {
        $this->asAdmin();

        $r = $this->invite(['email' => 'admin@schule.test']);

        $this->assertSame([409, 'already_active'], [$r['status'], $r['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
    }

    public function testVergebenerAnmeldenameVomAnmeldedienstGibt409UndLegtNichtsAn(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['status' => 409, 'body' => ['error' => 'taken', 'code' => 'username_taken']]);

        $r = $this->invite(['email' => 'neu@schule.test', 'login_name' => 'max']);

        $this->assertSame([409, 'username_taken'], [$r['status'], $r['json']['code']]);
        $this->assertCount(1, $this->app->accounts());
        $this->assertSame([], $this->app->auditLog());
    }

    public function testUngueltigerAnmeldenameVomAnmeldedienstGibt400MitCode(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['status' => 400, 'body' => ['error' => 'bad', 'code' => 'invalid_username']]);

        $r = $this->invite(['email' => 'neu@schule.test', 'login_name' => 'A B']);

        $this->assertSame([400, 'invalid_username'], [$r['status'], $r['json']['code']]);
        $this->assertCount(1, $this->app->accounts());
    }

    /** @return array<string,array{array,int,string}> fachliche 4xx des Anmeldedienstes: Skript, erwarteter Status, Code */
    public static function fachlicheAblehnungen(): array
    {
        return [
            'Konto gesperrt' => [['status' => 409, 'body' => ['error' => 'Account is disabled.', 'code' => 'account_disabled']], 409, 'account_disabled'],
            'Anmeldename ohne Schalter' => [['status' => 400, 'body' => ['error' => 'needs switch', 'code' => 'username_login_disabled']], 400, 'username_login_disabled'],
            'unbekannter Code' => [['status' => 422, 'body' => ['error' => 'x', 'code' => 'etwas_neues']], 422, 'etwas_neues'],
            '400 ohne Code' => [['status' => 400, 'body' => ['error' => 'Webhook processing failed.']], 400, 'invalid_request'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fachlicheAblehnungen')]
    public function testFachlicheAblehnungDesAnmeldedienstesWirdMitStatusUndCodeDurchgereicht(array $scripted, int $status, string $code): void
    {
        $this->asAdmin();
        $this->stub->script('invite', $scripted);

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame([$status, $code], [$r['status'], $r['json']['code']]);
        $this->assertArrayHasKey('error', $r['json']);
        $this->assertCount(1, $this->app->accounts());
        $this->assertSame([], $this->app->auditLog());
    }

    public function testAnmeldedienstKenntDasKontoAlsAktivAberLokalGibtEsKeinsDannWirdEsAlsEingeladenAngelegt(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => false, 'already_active' => true]]);

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame(self::OTHER, $r['json']['account']['id']);
        $this->assertSame('invited', $r['json']['account']['status']);
        $this->assertSame('invited', array_column($this->app->accounts(), null, 'public_user_id')[self::OTHER]['status']);
        $this->assertSame(['person.created', 'account.invited'], $this->auditActions());
    }

    public function testAblaufdatumDerEinladungWirdDurchgereichtUndNirgendsGespeichert(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => true, 'already_active' => false, 'username' => 'schueler.eins', 'invite_code' => 'ABCD-EFGH-JKMN-PQRS', 'expires_at' => '2099-01-02T12:34:56Z']]);

        $r = $this->invite(['login_name' => 'schueler.eins']);

        $this->assertSame('2099-01-02T12:34:56Z', $r['json']['invite_expires_at']);
        $this->assertStringNotContainsString('2099-01-02T12:34', json_encode([$this->app->accounts(), $this->app->auditLog()]));
    }

    public function testOhneAblaufdatumDesAnmeldedienstesIstInviteExpiresAtNull(): void
    {
        $this->asAdmin();
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => true, 'already_active' => false]]);

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertArrayHasKey('invite_expires_at', $r['json']);
        $this->assertNull($r['json']['invite_expires_at']);
    }

    public function testErneutEinladenReichtDasAblaufdatumDurch(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', null, 'schueler.eins');
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => false, 'already_active' => false, 'invite_code' => 'WXYZ-2345-6789-ABCD', 'expires_at' => '2026-11-21T08:00:00Z']]);

        $r = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertSame('2026-11-21T08:00:00Z', $r['json']['invite_expires_at']);
    }

    public function testEmailUndAnmeldenameWerdenKleingeschriebenAnDenAnmeldedienstGeschickt(): void
    {
        $this->asAdmin();

        $this->invite(['email' => 'Neu@Schule.TEST', 'login_name' => 'Max.Muster']);

        $body = $this->stub->inviteCalls()[0]['body'];
        $this->assertSame(['neu@schule.test', 'max.muster'], [$body['email'], $body['username']]);
    }

    /** @return array<string,array{array}> */
    public static function ausfaelle(): array
    {
        return [
            '5xx' => [['status' => 500]],
            // Verzoegerung deutlich ueber dem API-Timeout (AuthStub::env: 0.5 s), damit der Abbruch sicher vor der Antwort kommt.
            'Timeout' => [['delay' => 2.0]],
            'Müll' => [['status' => 200, 'body' => ['nix' => 1]]],
            'kein JSON' => [['status' => 200, 'raw' => '<html>Bad Gateway</html>']],
            '4xx ohne Code' => [['status' => 401, 'body' => ['error' => 'Invalid webhook signature.']]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ausfaelle')]
    public function testAusfallDesAnmeldedienstesGibt502OhneHalbenZustandUndWiederholungFunktioniert(array $scripted): void
    {
        $this->asAdmin();
        $this->stub->script('invite', $scripted);

        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame([502, 'auth_unavailable'], [$r['status'], $r['json']['code']]);
        $this->assertCount(1, $this->app->accounts());
        $this->assertSame([], $this->app->auditLog());
        $this->assertSame([], $this->app->persons(), 'auch die neue Person entsteht nicht (Ticket #99)');

        $this->stub->calls(); // php -S bedient nacheinander: wartet, bis die verzoegerte Antwort ausgeliefert ist
        $retry = $this->invite(['email' => 'neu@schule.test', 'person' => ['first_name' => 'Nora', 'last_name' => 'Neu']]);
        $this->assertSame(201, $retry['status']);
        $this->assertCount(2, $this->app->accounts());
        $this->assertCount(1, $this->app->persons());
        $this->assertSame(['person.created', 'account.invited'], $this->auditActions());
    }

    public function testErneutEinladenErneuertDieEinladungUndSchreibtAuditMitAkteur(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'neu@schule.test', 'neu');
        $this->stub->script('invite', ['body' => ['ok' => true, 'public_user_id' => self::OTHER, 'created' => false, 'already_active' => false]]);

        $r = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(self::OTHER, $r['json']['account']['id']);
        $this->assertNotNull($r['json']['account']['invited_at']);

        $calls = $this->stub->inviteCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('neu@schule.test', $calls[0]['body']['email']);
        $this->assertSame('neu', $calls[0]['body']['username']);

        $audit = $this->app->auditLog();
        $this->assertSame(['account.reinvited'], array_column($audit, 'action'));
        $this->assertSame(['account', self::ADMIN, self::OTHER], [$audit[0]['actor_type'], $audit[0]['actor_account_id'], $audit[0]['object_id']]);
    }

    public function testErneutEinladenOhneEigenenAnmeldenamenSendetNurDieEmail(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'neu@schule.test');

        $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertArrayNotHasKey('username', $this->stub->inviteCalls()[0]['body']);
    }

    public function testErneutEinladenAktivesOderInaktivesKontoGibt409OhneAnmeldedienstAufruf(): void
    {
        $this->asAdmin();

        $active = $this->call('POST', '/api/accounts/' . self::ADMIN . '/reinvite');
        $this->app->createAccount(self::OTHER, 'inactive', 'x@schule.test');
        $inactive = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertSame([409, 'already_active'], [$active['status'], $active['json']['code']]);
        $this->assertSame([409, 'account_inactive'], [$inactive['status'], $inactive['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
        $this->assertSame([], $this->app->auditLog());
    }

    public function testErneutEinladenUnbekanntesKontoGibt404UndOhneRecht403(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'x@schule.test');
        $this->app->grantPermission(self::OTHER, 'accounts.view');

        $unknown = $this->call('POST', '/api/accounts/99999999-9999-4999-8999-999999999999/reinvite');
        $forbidden = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite', null, self::OTHER);

        $this->assertSame([404, 'account_not_found'], [$unknown['status'], $unknown['json']['code']]);
        $this->assertSame([403, 'forbidden'], [$forbidden['status'], $forbidden['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
    }

    public function testErneutEinladenBeiAusfallGibt502UndLaesstDasKontoUnveraendert(): void
    {
        $this->asAdmin();
        $this->app->createAccount(self::OTHER, 'invited', 'x@schule.test');
        $before = $this->app->accounts();
        $this->stub->script('invite', ['status' => 500]);

        $r = $this->call('POST', '/api/accounts/' . self::OTHER . '/reinvite');

        $this->assertSame([502, 'auth_unavailable'], [$r['status'], $r['json']['code']]);
        $this->assertSame($before, $this->app->accounts());
        $this->assertSame([], $this->app->auditLog());
    }
}
