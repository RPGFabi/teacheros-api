<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Accounts;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Konto <-> Person (Ticket #99, ADR 0009) ueber HTTP gegen den Auth-Stub: Pflicht-Person beim Einladen, eine Person hoechstens ein
 * Konto (auch gleichzeitig), Dublettenhinweis, Personensuche, Umhaengen mit Sitzungsende und Audit, Namen in Liste, Detail und
 * Lehrkraft-Auswahl, Loeschschutz.
 */
final class AccountPersonTest extends TestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const TARGET = '22222222-2222-4222-8222-222222222222';
    private const LINKER = '33333333-3333-4333-8333-333333333333';
    private const INVITER = '44444444-4444-4444-8444-444444444444';
    private const PERSON_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const PERSON_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const PERSON_C = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private HttpTestApp $app;
    private AuthStub $stub;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->stub = AuthStub::start();
        $this->app->createAccount(self::ADMIN, 'active', 'admin@schule.test');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    /** @param array<string,mixed> $claims */
    private function call(string $method, string $uri, ?array $json = null, string $sub = self::ADMIN, array $claims = []): array
    {
        return $this->app->request($method, $uri, $this->env($sub, $claims), $json);
    }

    /** @param array<string,mixed> $claims */
    private function env(string $sub, array $claims = []): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub, $claims)] + $this->stub->env();
    }

    private function invite(array $body, string $sub = self::ADMIN): array
    {
        return $this->call('POST', '/api/accounts/invitations', $body, $sub);
    }

    private function changePerson(string $accountId, array $body, string $sub = self::ADMIN): array
    {
        return $this->call('POST', "/api/accounts/$accountId/person", $body, $sub);
    }

    /** Ein Konto mit `accounts.link_person` und `accounts.view`, ohne Wildcard. */
    private function linker(): void
    {
        $this->app->createAccount(self::LINKER, 'active', 'linker@schule.test');
        $this->app->grantPermission(self::LINKER, 'accounts.link_person');
        $this->app->grantPermission(self::LINKER, 'accounts.view');
    }

    private function personOf(string $accountId): ?string
    {
        return array_column($this->app->accounts(), 'person_id', 'public_user_id')[$accountId] ?? null;
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_column($this->app->auditLog(), 'action');
    }

    // --- Einladen ---

    public function testEinladungOhnePersonWirdAbgewiesenOhneDenAnmeldedienstZuFragen(): void
    {
        $r = $this->invite(['email' => 'neu@schule.test']);

        $this->assertSame([400, 'person_required'], [$r['status'], $r['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
        $this->assertCount(1, $this->app->accounts());
    }

    public function testEinladungMitVorhandenerPersonVerknuepftUndZeigtDenNamenInListeUndDetail(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');

        $r = $this->invite(['email' => 'anna@schule.test', 'person_id' => self::PERSON_A]);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame(['id' => self::PERSON_A, 'first_name' => 'Anna', 'last_name' => 'Alt'], $r['json']['account']['person']);
        $id = $r['json']['account']['id'];
        $this->assertSame(self::PERSON_A, $this->personOf($id));
        $this->assertSame(['account.invited'], $this->auditActions(), 'keine neue Person');

        $list = array_column($this->call('GET', '/api/accounts')['json']['accounts'], null, 'id');
        $this->assertSame('Alt', $list[$id]['person']['last_name']);
        $this->assertNull($list[self::ADMIN]['person'], 'der Schuladmin hat keine Person');

        $detail = $this->call('GET', "/api/accounts/$id/access")['json'];
        $this->assertSame('Anna', $detail['account']['person']['first_name']);
    }

    public function testEinladungMitNeuerPersonLegtPersonUndKontoAn(): void
    {
        $r = $this->invite(['login_name' => 'nora.neu', 'person' => ['first_name' => ' Nora ', 'last_name' => 'Neu']]);

        $this->assertSame(201, $r['status'], $r['body']);
        $persons = $this->app->persons();
        $this->assertCount(1, $persons);
        $this->assertSame(['Nora', 'Neu'], [$persons[0]['first_name'], $persons[0]['last_name']]);
        $this->assertSame($persons[0]['id'], $this->personOf($r['json']['account']['id']));
        $this->assertSame(['person.created', 'account.invited'], $this->auditActions());
    }

    public function testUnbekanntePersonGibt404(): void
    {
        $r = $this->invite(['email' => 'x@schule.test', 'person_id' => self::PERSON_A]);

        $this->assertSame([404, 'person_not_found'], [$r['status'], $r['json']['code']]);
        $this->assertSame([], $this->stub->inviteCalls());
    }

    public function testZweitesKontoFuerDieselbePersonWirdAbgewiesen(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->assertSame(201, $this->invite(['email' => 'eins@schule.test', 'person_id' => self::PERSON_A])['status']);

        $r = $this->invite(['email' => 'zwei@schule.test', 'person_id' => self::PERSON_A]);

        $this->assertSame([409, 'person_has_account'], [$r['status'], $r['json']['code']]);
        $this->assertCount(1, $this->stub->inviteCalls(), 'abgewiesen, bevor der Anmeldedienst gefragt wird');
        $this->assertCount(2, $this->app->accounts());
    }

    public function testGleichzeitigeEinladungenFuerDieselbePersonErgebenHoechstensEinKonto(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');

        $results = $this->app->requestConcurrently(array_map(
            fn (int $i): array => ['POST', '/api/accounts/invitations', $this->env(self::ADMIN), ['email' => "p$i@schule.test", 'person_id' => self::PERSON_A]],
            [1, 2, 3],
        ));

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409, 409], $statuses, json_encode($results));
        foreach ($results as $r) {
            if ($r['status'] === 409) {
                $this->assertSame('person_has_account', $r['json']['code']);
            }
        }
        $linked = array_filter(array_column($this->app->accounts(), 'person_id'), static fn (?string $p): bool => $p === self::PERSON_A);
        $this->assertCount(1, $linked);
    }

    public function testDieDatenbankErzwingtEinKontoJePerson(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createAccount(self::TARGET, 'invited', 'eins@schule.test');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_A);
        $this->app->createAccount(self::LINKER, 'invited', 'zwei@schule.test');

        $this->expectException(\PDOException::class);
        $this->app->linkAccountToPerson(self::LINKER, self::PERSON_A);
    }

    public function testErneuteEinladungMussDieselbePersonNennen(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createPerson(self::PERSON_B, 'Berta', 'Bunt');
        $this->invite(['email' => 'anna@schule.test', 'person_id' => self::PERSON_A]);

        $other = $this->invite(['email' => 'anna@schule.test', 'person_id' => self::PERSON_B]);
        $same = $this->invite(['email' => 'anna@schule.test', 'person_id' => self::PERSON_A]);

        $this->assertSame([409, 'account_has_other_person'], [$other['status'], $other['json']['code']]);
        $this->assertSame(201, $same['status'], $same['body']);
        $this->assertCount(2, $this->stub->inviteCalls());
    }

    public function testBeimEinladenGenuegtDasEinladungsrecht(): void
    {
        $this->app->createAccount(self::INVITER, 'active', 'inviter@schule.test');
        $this->app->grantPermission(self::INVITER, 'accounts.invite');

        $r = $this->invite(['email' => 'neu@schule.test', 'person' => ['first_name' => 'Nora', 'last_name' => 'Neu']], self::INVITER);

        $this->assertSame(201, $r['status'], $r['body']);
    }

    // --- Dublettenhinweis ---

    public function testGleicherNameGibtDenDublettenhinweisMitDenVorhandenenDaten(): void
    {
        $this->givenStudentInClass(self::PERSON_A, 'Anna', 'Alt', '2012-03-04', '7a');

        $r = $this->invite(['email' => 'neu@schule.test', 'person' => ['first_name' => 'ANNA', 'last_name' => 'alt']]);

        $this->assertSame([409, 'person_duplicate'], [$r['status'], $r['json']['code']]);
        $this->assertSame([[
            'id' => self::PERSON_A, 'first_name' => 'Anna', 'last_name' => 'Alt', 'has_account' => false, 'details_visible' => true,
            'is_student' => true, 'birth_date' => '2012-03-04', 'class_name' => '7a',
            // Kinder (Ticket #100): der Schuladmin darf Erziehungsberechtigte sehen; Anna hat keine.
            'children' => [],
        ]], $r['json']['candidates']);
        $this->assertSame([], $this->stub->inviteCalls());
        $this->assertCount(1, $this->app->persons(), 'nichts wird still zusammengefuehrt oder angelegt');
    }

    public function testVorhandenePersonNehmenOderTrotzdemNeuAnlegen(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');

        $taken = $this->invite(['email' => 'eins@schule.test', 'person_id' => self::PERSON_A]);
        $new = $this->invite(['email' => 'zwei@schule.test', 'person' => ['first_name' => 'Anna', 'last_name' => 'Alt'], 'allow_duplicate' => true]);

        $this->assertSame(self::PERSON_A, $taken['json']['account']['person']['id']);
        $this->assertSame(201, $new['status'], $new['body']);
        $this->assertNotSame(self::PERSON_A, $new['json']['account']['person']['id']);
        $this->assertCount(2, $this->app->persons());
    }

    public function testGeburtsdatumUndKlasseSiehtNurWerSchuelerInnenSehenDarf(): void
    {
        $this->givenStudentInClass(self::PERSON_A, 'Anna', 'Alt', '2012-03-04', '7a');
        $this->app->createAccount(self::INVITER, 'active', 'inviter@schule.test');
        $this->app->grantPermission(self::INVITER, 'accounts.invite');

        $r = $this->invite(['email' => 'neu@schule.test', 'person' => ['first_name' => 'Anna', 'last_name' => 'Alt']], self::INVITER);

        $this->assertSame('person_duplicate', $r['json']['code']);
        $this->assertSame([
            'id' => self::PERSON_A, 'first_name' => 'Anna', 'last_name' => 'Alt', 'has_account' => false, 'details_visible' => false,
            'is_student' => null, 'birth_date' => null, 'class_name' => null,
            // Ohne guardians.view keine Kinder (Ticket #100).
            'children' => null,
        ], $r['json']['candidates'][0]);
        $this->assertStringNotContainsString('2012-03-04', $r['body']);
    }

    // --- Personensuche ---

    public function testPersonensucheNurMitEinladungsOderVerknuepfungsrecht(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createPerson(self::PERSON_B, 'Berta', 'Bunt');
        $this->app->createAccount(self::TARGET, 'active', 'ziel@schule.test');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_B);
        $this->app->createAccount(self::INVITER, 'active', 'inviter@schule.test');

        $this->assertSame(403, $this->call('GET', '/api/persons?q=an', null, self::INVITER)['status']);
        $this->app->grantPermission(self::INVITER, 'accounts.invite');
        $r = $this->call('GET', '/api/persons?q=' . rawurlencode('an al'), null, self::INVITER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([self::PERSON_A], array_column($r['json']['persons'], 'id'));
        $all = array_column($this->call('GET', '/api/persons')['json']['persons'], 'has_account', 'id');
        $this->assertSame([self::PERSON_A => false, self::PERSON_B => true], $all);
    }

    // --- Schuladmin ---

    public function testSchuladminKontoLaesstSichNichtVerknuepfen(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');

        $r = $this->changePerson(self::ADMIN, ['person_id' => self::PERSON_A]);
        $detail = $this->call('GET', '/api/accounts/' . self::ADMIN . '/access')['json'];

        $this->assertSame([403, 'self_person_change'], [$r['status'], $r['json']['code']], 'der Schuladmin selbst darf sein Konto nicht umhaengen');
        $this->linker();
        $byLinker = $this->changePerson(self::ADMIN, ['person_id' => self::PERSON_A], self::LINKER);
        $this->assertSame([409, 'schuladmin_protected'], [$byLinker['status'], $byLinker['json']['code']]);
        $this->assertNull($this->personOf(self::ADMIN));
        $this->assertFalse($detail['person_action']['allowed']);
    }

    public function testKontoMitPersonKannNichtSchuladminWerden(): void
    {
        $this->app->resetAccounts();
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createAccount(self::TARGET, 'invited', 'anna@schule.test');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_A);

        $r = $this->app->cli('bin/invite-first-admin.php', ['--email=anna@schule.test'], $this->stub->env());

        $this->assertNotSame(0, $r['code']);
        $this->assertStringContainsString('account_has_person', $r['err']);
        $this->assertSame([], $this->stub->calls());
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `permission_user_roles`')->fetchColumn());
    }

    // --- Umhaengen ---

    public function testUmhaengenNurMitEigenemRecht(): void
    {
        $this->givenLinkedTarget();
        $this->app->createAccount(self::INVITER, 'active', 'inviter@schule.test');
        $this->app->grantPermission(self::INVITER, 'accounts.invite');
        $this->app->grantPermission(self::INVITER, 'accounts.view');

        $r = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_B], self::INVITER);

        $this->assertSame(403, $r['status']);
        $this->assertSame(self::PERSON_A, $this->personOf(self::TARGET));
    }

    public function testDasEigeneKontoDarfManNichtUmhaengen(): void
    {
        $this->linker();
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->linkAccountToPerson(self::LINKER, self::PERSON_A);
        $this->app->createPerson(self::PERSON_B, 'Berta', 'Bunt');

        $r = $this->changePerson(self::LINKER, ['person_id' => self::PERSON_B], self::LINKER);

        $this->assertSame([403, 'self_person_change'], [$r['status'], $r['json']['code']]);
        $this->assertSame(self::PERSON_A, $this->personOf(self::LINKER));
    }

    public function testAdminKontenHaengtNurDerSchuladminUm(): void
    {
        $this->givenLinkedTarget();
        $this->app->assignRole(self::TARGET, 'admin');
        $this->linker();

        $byLinker = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_B], self::LINKER);
        $bySchuladmin = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_B]);

        $this->assertSame([403, 'schuladmin_required'], [$byLinker['status'], $byLinker['json']['code']]);
        $this->assertSame(200, $bySchuladmin['status'], $bySchuladmin['body']);
        $this->assertSame(self::PERSON_B, $this->personOf(self::TARGET));
    }

    public function testUmhaengenBeendetSofortAlleSitzungenUndSchreibtAuditMitBeidenPersonen(): void
    {
        $this->givenLinkedTarget();
        $this->linker();
        $old = TestTokens::access(self::TARGET, ['iat' => time() - 30]);
        $me = fn () => $this->app->request('GET', '/api/me', ['HTTP_AUTHORIZATION' => 'Bearer ' . $old] + $this->stub->env());
        $this->assertSame(self::PERSON_A, $me()['json']['account']['person']['id']);

        $r = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_B], self::LINKER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(self::PERSON_B, $r['json']['account']['person']['id']);
        $this->assertSame([], $r['json']['account']['open_calls'], 'der Anmeldedienst hat das Sitzungsende bestaetigt');
        $this->assertSame([self::TARGET], $this->stub->revokeSessionsCalls()[0]['body']['public_user_ids']);
        $this->assertSame([401, 'session_revoked'], [$me()['status'], $me()['json']['code']]);

        $audit = $this->app->auditLog();
        $this->assertSame(['account.person_changed'], array_column($audit, 'action'));
        $this->assertSame([self::LINKER, 'account', self::TARGET], [$audit[0]['actor_account_id'], $audit[0]['object_type'], $audit[0]['object_id']]);
        $this->assertSame(['from_person_id' => self::PERSON_A, 'to_person_id' => self::PERSON_B], json_decode($audit[0]['context'], true));
    }

    public function testUmhaengenAufNeuePersonMitDublettenhinweis(): void
    {
        $this->givenLinkedTarget();

        $hint = $this->changePerson(self::TARGET, ['person' => ['first_name' => 'Berta', 'last_name' => 'Bunt']]);
        $new = $this->changePerson(self::TARGET, ['person' => ['first_name' => 'Berta', 'last_name' => 'Bunt'], 'allow_duplicate' => true]);

        $this->assertSame([409, 'person_duplicate'], [$hint['status'], $hint['json']['code']]);
        $this->assertSame([self::PERSON_B], array_column($hint['json']['candidates'], 'id'));
        $this->assertSame(200, $new['status'], $new['body']);
        $this->assertNotContains($this->personOf(self::TARGET), [self::PERSON_A, self::PERSON_B]);
        $this->assertSame(['person.created', 'account.person_changed'], $this->auditActions());
    }

    public function testUmhaengenAufEinePersonMitKontoOderDieselbePersonWirdAbgewiesen(): void
    {
        $this->givenLinkedTarget();
        $this->app->createAccount(self::INVITER, 'invited', 'b@schule.test');
        $this->app->linkAccountToPerson(self::INVITER, self::PERSON_B);

        $taken = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_B]);
        $same = $this->changePerson(self::TARGET, ['person_id' => self::PERSON_A]);
        $none = $this->changePerson(self::TARGET, []);

        $this->assertSame([409, 'person_has_account'], [$taken['status'], $taken['json']['code']]);
        $this->assertSame([409, 'same_person'], [$same['status'], $same['json']['code']]);
        $this->assertSame([400, 'person_required'], [$none['status'], $none['json']['code']], 'kein Loesen ohne neue Person');
        $this->assertSame(self::PERSON_A, $this->personOf(self::TARGET));
        $this->assertSame([], $this->stub->revokeSessionsCalls());
        $this->assertSame([], $this->app->auditLog());
    }

    public function testKontodetailMeldetObUmhaengenErlaubtIst(): void
    {
        $this->givenLinkedTarget();
        $this->linker();

        $byLinker = $this->call('GET', '/api/accounts/' . self::TARGET . '/access', null, self::LINKER);
        $own = $this->call('GET', '/api/accounts/' . self::LINKER . '/access', null, self::LINKER);

        $this->assertSame(200, $byLinker['status'], $byLinker['body']);
        $this->assertSame(['allowed' => true, 'code' => null, 'reason' => null], $byLinker['json']['person_action']);
        $this->assertSame('self_person_change', $own['json']['person_action']['code']);
    }

    // --- Rolle und Verknuepfung sind unabhaengig ---

    public function testZugriffAufDieEigenePersonBrauchtRechtUndVerknuepfung(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createPerson(self::PERSON_B, 'Berta', 'Bunt');
        $this->app->createAccount(self::TARGET, 'active', 'anna@schule.test');
        $allowed = fn (string $person): bool => $this->call('GET', "/api/test/person-access/$person?permission=students.view", null, self::TARGET)['json']['allowed'];

        $this->assertFalse($allowed(self::PERSON_A), 'weder Verknuepfung noch Recht');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_A);
        $this->assertFalse($allowed(self::PERSON_A), 'Verknuepfung allein gibt keinen Zugriff');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_B);
        $this->app->grantPermission(self::TARGET, 'students.view');
        $this->assertFalse($allowed(self::PERSON_A), 'Recht allein gibt keinen Zugriff auf eine fremde Person');
        $this->assertTrue($allowed(self::PERSON_B), 'Recht und Verknuepfung');
    }

    public function testVerknuepfungVergibtKeineRolle(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');

        $r = $this->invite(['email' => 'anna@schule.test', 'person_id' => self::PERSON_A]);

        $this->assertSame(['role_ids' => [], 'overrides' => []], [
            'role_ids' => $this->app->pdo()->query("SELECT role_id FROM permission_user_roles WHERE user_uuid = '{$r['json']['account']['id']}'")->fetchAll(\PDO::FETCH_COLUMN),
            'overrides' => $this->app->pdo()->query("SELECT permission FROM permission_user_overrides WHERE user_uuid = '{$r['json']['account']['id']}'")->fetchAll(\PDO::FETCH_COLUMN),
        ]);
    }

    // --- Namen in der Lehrkraft-Auswahl, Loeschschutz ---

    public function testLehrkraftAuswahlZeigtDenNamenDerPerson(): void
    {
        $this->givenLinkedTarget();
        $this->app->assignRole(self::TARGET, 'lehrkraft');

        $r = $this->call('GET', '/api/teacher-assignments/teachers');

        $this->assertSame(200, $r['status'], $r['body']);
        $teacher = array_column($r['json']['teachers'], null, 'id')[self::TARGET];
        $this->assertSame(['Anna', 'Alt'], [$teacher['first_name'], $teacher['last_name']]);
    }

    public function testSchuelerInMitKontoLaesstSichNichtLoeschen(): void
    {
        $this->givenStudentInClass(self::PERSON_A, 'Anna', 'Alt', '2012-03-04', null);
        $this->app->createAccount(self::TARGET, 'invited', 'anna@schule.test');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_A);

        $r = $this->call('POST', '/api/students/' . self::PERSON_A . '/delete');

        $this->assertSame([409, 'student_linked'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('Konto', $r['json']['error']);
        $this->assertCount(1, $this->app->persons());
    }

    private function givenLinkedTarget(): void
    {
        $this->app->createPerson(self::PERSON_A, 'Anna', 'Alt');
        $this->app->createPerson(self::PERSON_B, 'Berta', 'Bunt');
        $this->app->createAccount(self::TARGET, 'active', 'ziel@schule.test');
        $this->app->linkAccountToPerson(self::TARGET, self::PERSON_A);
    }

    /** Eine Schueler/in, mit $className heute Mitglied dieser Klasse (Schuljahr um heute herum). */
    private function givenStudentInClass(string $id, string $first, string $last, string $birthDate, ?string $className): void
    {
        $this->app->createPerson($id, $first, $last, $birthDate);
        $pdo = $this->app->pdo();
        $pdo->prepare('INSERT INTO `students` (`person_id`) VALUES (?)')->execute([$id]);
        if ($className === null) {
            return;
        }
        $this->app->resetClasses();
        $this->app->resetSchoolYears();
        $yearId = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $classId = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $pdo->prepare('INSERT INTO `school_years` (`id`, `starts_on`, `ends_on`) VALUES (?, ?, ?)')
            ->execute([$yearId, date('Y-m-d', strtotime('-60 days')), date('Y-m-d', strtotime('+200 days'))]);
        $pdo->prepare('INSERT INTO `classes` (`id`, `school_year_id`, `grade_level`, `name`, `name_key`) VALUES (?, ?, 7, ?, ?)')
            ->execute([$classId, $yearId, $className, mb_strtolower($className)]);
        $this->app->insertClassMembership('ffffffff-ffff-4fff-8fff-ffffffffffff', $classId, $id, date('Y-m-d', strtotime('-30 days')));
    }
}
