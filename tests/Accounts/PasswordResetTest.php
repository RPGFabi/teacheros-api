<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Accounts;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Verwalteter Passwort-Reset per Einmal-Code (Ticket #30): POST /api/accounts/{id}/password-reset. Rechte und Zustaendigkeit
 * (schulweit, eigene Schueler/innen der Klassenleitung), Sperre aller Tokens bis zum bestaetigten Abschluss, Ausfaelle vor und nach dem
 * remote erfolgten Reset, verlorene Antworten, Fortsetzen, keine automatische Neuausstellung und datensparsames Audit.
 * Ueber HTTP (php-cgi + MariaDB) gegen den Auth-Stub.
 */
final class PasswordResetTest extends TestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const RESETTER = '22222222-2222-4222-8222-222222222222';
    private const TARGET = '33333333-3333-4333-8333-333333333333';
    private const TEACHER = '44444444-4444-4444-8444-444444444444';
    private const STUDENT_FOREIGN = '55555555-5555-4555-8555-555555555555';
    private const CODE_PATTERN = '/^[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}$/';

    private HttpTestApp $app;
    private AuthStub $stub;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->stub = AuthStub::start();
        $this->app->createAccount(self::ADMIN, 'active');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
        $this->app->createAccount(self::TARGET, 'active', null, 'schueler.eins');
        $this->app->createAccount(self::RESETTER, 'active');
        $this->app->grantPermission(self::RESETTER, 'accounts.reset_password');
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    /** @param array<string,mixed> $claims */
    private function as(string $sub, string $method, string $uri, array $claims = []): array
    {
        return $this->app->request($method, $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub, $claims)] + $this->stub->env());
    }

    private function reset(string $target = self::TARGET, string $actor = self::RESETTER): array
    {
        return $this->as($actor, 'POST', "/api/accounts/$target/password-reset");
    }

    /** Ein Token, das nach der Sitzungsgrenze ausgestellt wurde, wie nach einem neuen Login. */
    private function meWithNewToken(string $sub = self::TARGET): array
    {
        return $this->as($sub, 'GET', '/api/me', ['iat' => time() + 5]);
    }

    private function scriptUnavailable(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->stub->script('password-reset-code', ['status' => 503, 'body' => []]);
        }
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_column($this->app->auditLog(), 'action');
    }

    // ---- Erfolg -----------------------------------------------------------------------------

    public function testDerResetLiefertDieKarteEinmaligUndSchliesstDenAufrufAb(): void
    {
        $r = $this->reset();

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(self::TARGET, $r['json']['account']['id']);
        $this->assertSame('schueler.eins', $r['json']['account']['login_name']);
        $this->assertMatchesRegularExpression(self::CODE_PATTERN, $r['json']['reset_code']);
        $this->assertEqualsWithDelta(72 * 3600, strtotime($r['json']['reset_expires_at']) - time(), 120);
        $calls = $this->stub->passwordResetCodeCalls();
        $this->assertCount(1, $calls);
        $this->assertTrue($calls[0]['signature_valid']);
        $this->assertSame(['event' => 'user.password_reset_code', 'public_user_id' => self::TARGET], $calls[0]['body']);
        $this->assertSame([], $this->app->openCalls(self::TARGET));
    }

    public function testDasAuditNenntHandelndesUndBetroffenesKontoAberWederCodeNochPasswort(): void
    {
        $code = $this->reset()['json']['reset_code'];

        $audit = $this->app->auditLog();
        $this->assertSame(['account.password_reset', 'account.password_reset_code_issued'], array_column($audit, 'action'));
        foreach ($audit as $entry) {
            $this->assertSame([self::RESETTER, 'account', self::TARGET], [$entry['actor_account_id'], $entry['object_type'], $entry['object_id']]);
            $this->assertNotNull($entry['occurred_at']);
        }
        $this->assertSame(['continued' => false], json_decode((string) $audit[0]['context'], true));
        $dump = json_encode($this->app->pdo()->query('SELECT * FROM audit_log')->fetchAll()) . json_encode($this->app->pdo()->query('SELECT * FROM account_open_calls')->fetchAll());
        $this->assertStringNotContainsString($code, $dump);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $dump);
    }

    public function testAlteTokensSindNachDemResetUngueltigNeueGelten(): void
    {
        $old = TestTokens::access(self::TARGET, ['iat' => time() - 30]);
        $me = fn () => $this->app->request('GET', '/api/me', ['HTTP_AUTHORIZATION' => 'Bearer ' . $old] + $this->stub->env());
        $this->assertSame(200, $me()['status']);

        $this->reset();

        $this->assertSame([401, 'session_revoked'], [$me()['status'], $me()['json']['code']]);
        $this->assertSame(200, $this->meWithNewToken()['status'], 'die Anmeldung mit dem neuen Passwort gelingt');
    }

    public function testEinErneuterResetStelltBewusstEinenNeuenCodeAus(): void
    {
        $first = $this->reset()['json']['reset_code'];
        $second = $this->reset()['json']['reset_code'];

        $this->assertNotSame($first, $second);
        $this->assertCount(2, $this->stub->passwordResetCodeCalls());
    }

    // ---- Ausfaelle --------------------------------------------------------------------------

    public function testAusfallVorDemRemoteResetLaesstDenZugangGesperrtUndZeigtResetUnvollstaendig(): void
    {
        $this->scriptUnavailable();

        $r = $this->reset();

        $this->assertSame([502, 'password_reset_incomplete'], [$r['status'], $r['json']['code']]);
        $this->assertArrayNotHasKey('reset_code', $r['json']);
        $this->assertSame(['reset_password' => null], $this->app->openCalls(self::TARGET));
        $this->assertSame(['account.password_reset'], $this->auditActions());
        $view = $this->as(self::ADMIN, 'GET', '/api/accounts/' . self::TARGET . '/access')['json'];
        $this->assertTrue($view['account']['password_reset_pending']);
        $this->assertSame(['operation' => 'reset_password', 'rejection_code' => null], $view['account']['open_calls'][0]);
        $list = $this->as(self::ADMIN, 'GET', '/api/accounts')['json']['accounts'];
        $this->assertTrue(array_column($list, 'password_reset_pending', 'id')[self::TARGET]);
    }

    public function testWaehrendDesUnvollstaendigenResetsWerdenAuchNeuAusgestellteTokensAbgewiesenOhneNachholen(): void
    {
        $this->scriptUnavailable();
        $this->reset();

        $r = $this->meWithNewToken();

        $this->assertSame([401, 'session_revoked'], [$r['status'], $r['json']['code']]);
        $this->assertCount(1, $this->stub->passwordResetCodeCalls(), 'die Authentifizierung stellt keinen Code aus');
        $this->assertSame(['reset_password' => null], $this->app->openCalls(self::TARGET));
    }

    public function testEineVerloreneAntwortGibtDenZugangNichtFreiUndFortsetzenStelltEinenNeuenCodeAus(): void
    {
        // Der Dienst fuehrt den Reset aus, die Antwort kommt aber zu spaet (API-Timeout im Test: 0,5 s).
        $this->stub->script('password-reset-code', ['delay' => 1.5, 'body' => ['ok' => true, 'public_user_id' => self::TARGET, 'reset_code' => 'AAAA-BBBB-CCCC', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]]);

        $lost = $this->reset();

        $this->assertSame([502, 'password_reset_incomplete'], [$lost['status'], $lost['json']['code']]);
        $this->assertSame(401, $this->meWithNewToken()['status']);
        // Der Stub (`php -S`) bedient nur eine Anfrage zugleich: erst warten, bis er die verspaetete Antwort abgeschlossen hat
        // (der Aufruf blockiert so lange), sonst laeuft auch das Fortsetzen in den Timeout. Der Dienst hat den Reset ausgefuehrt.
        $this->assertNotEmpty($this->stub->passwordResetCodeCalls());

        $continued = $this->reset();

        $this->assertSame(200, $continued['status'], $continued['body']);
        $this->assertNotSame('AAAA-BBBB-CCCC', $continued['json']['reset_code']);
        $this->assertSame([], $this->app->openCalls(self::TARGET));
        $this->assertSame(['continued' => true], json_decode((string) $this->app->auditLog()[1]['context'], true));
        $this->assertSame(401, $this->as(self::TARGET, 'GET', '/api/me', ['iat' => time() - 1])['status'], 'Token aus der Zwischenzeit bleibt ungueltig');
        $this->assertSame(200, $this->meWithNewToken()['status']);
    }

    public function testEineFachlicheAblehnungBleibtOffenMitCode(): void
    {
        $this->stub->script('password-reset-code', ['status' => 409, 'body' => ['error' => 'x', 'code' => 'account_has_email']]);

        $r = $this->reset();

        $this->assertSame([409, 'password_reset_incomplete', 'account_has_email'], [$r['status'], $r['json']['code'], $r['json']['rejection_code']]);
        $this->assertSame(['reset_password' => 'account_has_email'], $this->app->openCalls(self::TARGET));
        $this->assertSame(401, $this->meWithNewToken()['status']);
    }

    public function testAbgleichWiederholenUndOutboxStellenKeinenCodeAus(): void
    {
        $this->scriptUnavailable();
        $this->reset();

        $view = $this->as(self::ADMIN, 'GET', '/api/accounts/' . self::TARGET . '/access')['json'];
        $this->assertNotContains('resync_login', array_column($view['account_actions'], 'action'));
        $resync = $this->as(self::ADMIN, 'POST', '/api/accounts/' . self::TARGET . '/resync-login');
        $this->assertSame([409, 'sync_not_pending'], [$resync['status'], $resync['json']['code']]);

        $mailbox = tempnam(sys_get_temp_dir(), 'mbx');
        $worker = $this->app->cli('tests/Support/outbox-worker.php', [], array_merge($this->stub->env(), [
            'TEST_OUTBOX_NOW' => (string) (time() + 86400), 'TEST_OUTBOX_MAILBOX' => (string) $mailbox, 'TEST_OUTBOX_MAIL_FAIL' => '0', 'TEST_OUTBOX_CRASH' => '0',
        ]));
        @unlink((string) $mailbox);

        $this->assertSame(0, $worker['code'], $worker['err']);
        $this->assertCount(1, $this->stub->passwordResetCodeCalls(), 'keine automatische Neuausstellung');
        $this->assertSame(['reset_password' => null], $this->app->openCalls(self::TARGET));
    }

    // ---- Regeln -----------------------------------------------------------------------------

    public function testOhneRechtWirdAbgelehnt(): void
    {
        $this->app->createAccount(self::TEACHER, 'active');
        $this->app->grantPermission(self::TEACHER, 'accounts.view');

        $r = $this->reset(actor: self::TEACHER);

        $this->assertSame([403, 'forbidden'], [$r['status'], $r['json']['code']]);
        $this->assertSame([], $this->stub->passwordResetCodeCalls());
    }

    public function testDasEigeneKontoWirdNichtUeberDieVerwaltungZurueckgesetzt(): void
    {
        $r = $this->reset(self::RESETTER, self::RESETTER);

        $this->assertSame([409, 'self_password_reset'], [$r['status'], $r['json']['code']]);
    }

    public function testKontenMitEmailUndNichtAktiveKontenWerdenAbgelehnt(): void
    {
        $this->app->createAccount(self::TEACHER, 'active', 'lehrer@schule.test');
        $this->app->createAccount(self::STUDENT_FOREIGN, 'invited', null, 'neu.eingeladen');

        $this->assertSame('account_has_email', $this->reset(self::TEACHER)['json']['code']);
        $this->assertSame('account_not_active', $this->reset(self::STUDENT_FOREIGN)['json']['code']);
        $this->assertSame([], $this->stub->passwordResetCodeCalls());
        $this->assertSame([], $this->app->openCalls(self::TEACHER));
    }

    public function testSchuladminUndAdminsSindGeschuetzt(): void
    {
        $this->app->createAccount(self::TEACHER, 'active', null, 'admin.ohne.mail');
        $this->app->assignRole(self::TEACHER, 'admin');

        $this->assertSame([409, 'schuladmin_protected'], [$this->reset(self::ADMIN)['status'], $this->reset(self::ADMIN)['json']['code']]);
        $this->assertSame('schuladmin_required', $this->reset(self::TEACHER)['json']['code']);
        $this->assertSame(200, $this->reset(self::TEACHER, self::ADMIN)['status'], 'Admins setzt der Schuladmin zurueck');
    }

    public function testRechteausweitungWirdAbgewiesen(): void
    {
        $this->app->grantPermission(self::TARGET, 'roles.manage');

        $r = $this->reset();

        $this->assertSame([403, 'permission_not_held'], [$r['status'], $r['json']['code']]);
    }

    public function testDieKontodetailsNennenDieAktion(): void
    {
        $this->app->grantPermission(self::RESETTER, 'accounts.view');

        $view = $this->as(self::RESETTER, 'GET', '/api/accounts/' . self::TARGET . '/access')['json'];

        $this->assertSame(['allowed' => true, 'code' => null, 'reason' => null], $view['password_reset_action']);
        $this->assertFalse($view['account']['password_reset_pending']);
        $own = $this->as(self::RESETTER, 'GET', '/api/accounts/' . self::RESETTER . '/access')['json'];
        $this->assertSame('self_password_reset', $own['password_reset_action']['code']);
    }

    // ---- Klassenleitung ---------------------------------------------------------------------

    /** Schuljahr um heute, Klassen 7a (geleitet von TEACHER) und 7b, je ein Schueler mit Konto. @return array{string,string} [7a, 7b] */
    private function classesWithStudents(?string $leadUntil = null): array
    {
        $this->app->resetStudents();
        $this->app->resetSchoolYears();
        $this->app->createAccount(self::TEACHER, 'active');
        $this->app->grantPermission(self::TEACHER, 'accounts.reset_password_own_students');
        $this->app->grantPermission(self::TEACHER, 'teaching.view');
        $admin = fn (string $uri, array $body) => $this->app->request('POST', $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access(self::ADMIN)], $body)['json'];
        $from = date('Y-m-d', strtotime('-60 days'));
        $year = $admin('/api/school-years', ['starts_on' => $from, 'ends_on' => date('Y-m-d', strtotime('+200 days'))])['school_year']['id'];
        $classes = [];
        foreach (['7a', '7b'] as $name) {
            $classes[] = $admin('/api/classes', ['school_year_id' => $year, 'grade_level' => 7, 'name' => $name])['class']['id'];
        }
        foreach ([[self::TARGET, 'Anna', $classes[0]], [self::STUDENT_FOREIGN, 'Carl', $classes[1]]] as [$account, $first, $class]) {
            $student = $admin('/api/students', ['first_name' => $first, 'last_name' => 'Muster'])['student']['id'];
            if ($account === self::STUDENT_FOREIGN) {
                $this->app->createAccount($account, 'active', null, 'carl.muster');
            }
            $this->app->linkAccountToPerson($account, $student);
            $this->app->insertClassMembership(self::uuid(), $class, $student, $from);
        }
        $this->app->pdo()->prepare('INSERT INTO `class_leaders` (`id`, `class_id`, `account_id`, `valid_from`, `valid_until`) VALUES (?, ?, ?, ?, ?)')
            ->execute([self::uuid(), $classes[0], self::TEACHER, $from, $leadUntil]);
        return $classes;
    }

    private static function uuid(): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    }

    public function testDieKlassenleitungSetztNurSchuelerInnenIhrerHeutigenKlassenZurueck(): void
    {
        $this->classesWithStudents();

        $this->assertSame(200, $this->reset(self::TARGET, self::TEACHER)['status']);
        $foreign = $this->reset(self::STUDENT_FOREIGN, self::TEACHER);
        $this->assertSame([403, 'not_own_student'], [$foreign['status'], $foreign['json']['code']]);
        $this->assertSame('not_own_student', $this->reset(self::RESETTER, self::TEACHER)['json']['code'], 'kein Schueler');
    }

    public function testEineBeendeteKlassenleitungGibtNichtsMehrFrei(): void
    {
        $this->classesWithStudents(date('Y-m-d'));

        $this->assertSame('not_own_student', $this->reset(self::TARGET, self::TEACHER)['json']['code']);
    }

    public function testDieKlassenlisteNenntDasKontoUndDieAktion(): void
    {
        [$class7a] = $this->classesWithStudents();

        $r = $this->as(self::TEACHER, 'GET', "/api/teaching/classes/$class7a/students");

        $this->assertSame(200, $r['status'], $r['body']);
        $account = $r['json']['students'][0]['account'];
        $this->assertSame([self::TARGET, 'schueler.eins', false, false, true], [$account['id'], $account['login_name'], $account['has_email'], $account['password_reset_pending'], $account['password_reset_action']['allowed']]);
    }

    public function testDieMigrationGibtLehrkraeftenDasRechtFuerEigeneSchuelerInnen(): void
    {
        // Die gemeinsame Test-DB kann durch andere Tests andere Rechte der Lehrkraft enthalten: die Migration hier selbst ausfuehren.
        $pdo = $this->app->pdo();
        $roleHas = static fn (): array => $pdo->query("SELECT p.`permission` FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft'")->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` LIKE 'accounts.reset_password%'");

        $this->app->rerunMigrations('0060_password_reset_for_class_leaders.php');

        $this->assertContains('accounts.reset_password_own_students', $roleHas());
        $this->assertNotContains('accounts.reset_password', $roleHas(), 'das schulweite Recht bekommt die Lehrkraft nicht');

        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` = 'accounts.reset_password_own_students'");
        $this->app->migrate();
        $this->assertNotContains('accounts.reset_password_own_students', $roleHas(), 'entzogen bleibt entzogen');
        $pdo->exec("INSERT IGNORE INTO `permission_role_permissions` (`role_id`, `permission`) SELECT `id`, 'accounts.reset_password_own_students' FROM `permission_roles` WHERE `role_key` = 'lehrkraft'");
    }
}
