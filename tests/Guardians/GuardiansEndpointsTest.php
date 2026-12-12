<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Guardians;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Erziehungsberechtigte mit Kindzuordnung, Kontaktdaten und weiteren Notfallkontakten (Ticket #100) ueber HTTP gegen php-cgi + Test-DB.
 * "Heute" gibt der Test je Request in TEST_TODAY mit (Routen unter /api/test/dated/...); die serverseitige Pruefung der Einsicht laeuft
 * ueber /api/test/guardian-access/:id.
 */
final class GuardiansEndpointsTest extends TestCase
{
    private const DATED = '/api/test/dated';
    private const TODAY = '2090-11-21';
    private const TOMORROW = '2090-11-22';
    private const PREFIX = '10010010-0000-4100-8100-';

    private HttpTestApp $app;
    private string $admin;
    private string $viewer;
    private string $manager;
    private string $nobody;
    private string $kid1;
    private string $kid2;
    private string $kid3;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        [$this->admin, $this->viewer, $this->manager, $this->nobody] = array_map(fn (int $n): string => self::PREFIX . '00000000000' . $n, [1, 2, 3, 4]);
        foreach ([$this->admin => null, $this->viewer => 'guardians.view', $this->manager => 'guardians.manage', $this->nobody => 'students.view'] as $sub => $permission) {
            $this->app->createAccount($sub, 'active');
            if ($permission !== null) {
                $this->app->grantPermission($sub, $permission);
            }
        }
        $this->app->assignRole($this->admin, 'admin');
        $this->kid1 = $this->ok('POST', '/api/students', ['first_name' => 'Kim', 'last_name' => 'Eins'], 201)['student']['id'];
        $this->kid2 = $this->ok('POST', '/api/students', ['first_name' => 'Kai', 'last_name' => 'Zwei'], 201)['student']['id'];
        $this->kid3 = $this->ok('POST', '/api/students', ['first_name' => 'Kay', 'last_name' => 'Drei'], 201)['student']['id'];
    }

    // --- Hilfen ---

    /** @return array{status:int, body:string, json:?array} */
    private function request(string $method, string $uri, ?array $body = null, ?string $sub = null, string $today = self::TODAY): array
    {
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub ?? $this->admin), 'TEST_TODAY' => $today];
        return $this->app->request($method, $uri, $env, $body);
    }

    /** @return array<string,mixed> */
    private function ok(string $method, string $uri, ?array $body = null, int $status = 200, ?string $sub = null, string $today = self::TODAY): array
    {
        $r = $this->request($method, $uri, $body, $sub, $today);
        $this->assertSame($status, $r['status'], $r['body']);
        return $r['json'];
    }

    private function assertCode(int $status, string $code, array $r): void
    {
        $this->assertSame([$status, $code], [$r['status'], $r['json']['code'] ?? null], $r['body']);
    }

    /** Ordnet eine neue Person zu und liefert [Zuordnung, Person]. @return array{0:string,1:string} */
    private function addNew(string $kid, string $first, string $last, array $extra = [], string $today = self::TODAY): array
    {
        $json = $this->ok('POST', self::DATED . "/students/{$kid}/guardians", $extra + ['person' => ['first_name' => $first, 'last_name' => $last], 'allow_duplicate' => true, 'relationship' => 'mother'], 201, null, $today);
        $link = $this->linkById($json['guardians'], $json['id']);
        return [$link['id'], $link['person']['id']];
    }

    private function addExisting(string $kid, string $person, array $extra = [], ?string $sub = null, string $today = self::TODAY): array
    {
        return $this->request('POST', self::DATED . "/students/{$kid}/guardians", $extra + ['person_id' => $person, 'relationship' => 'father'], $sub, $today);
    }

    /** @param list<array<string,mixed>> $guardians */
    private function linkById(array $guardians, string $id): array
    {
        foreach ($guardians as $g) {
            if ($g['id'] === $id) {
                return $g;
            }
        }
        $this->fail("Zuordnung {$id} fehlt");
    }

    private function mayView(string $person, string $kid, string $today = self::TODAY): bool
    {
        return $this->ok('GET', "/api/test/guardian-access/{$kid}?person={$person}", null, 200, null, $today)['view'];
    }

    private function mayContact(string $person, string $kid, string $today = self::TODAY): bool
    {
        return $this->ok('GET', "/api/test/guardian-access/{$kid}?person={$person}", null, 200, null, $today)['contact'];
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $prefix): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => str_starts_with($e['action'], $prefix)));
    }

    // --- Tests ---

    public function testBeispielABCMitDreiKindernIstAbbildbarUndAenderungenBeruehrenKeineAndereZuordnung(): void
    {
        [$a1, $a] = $this->addNew($this->kid1, 'Anke', 'Arnold');
        $a2 = $this->ok('POST', self::DATED . "/students/{$this->kid2}/guardians", ['person_id' => $a, 'relationship' => 'mother'], 201)['id'];
        [$b2, $b] = $this->addNew($this->kid2, 'Bernd', 'Berg', ['relationship' => 'father']);
        $b3 = $this->ok('POST', self::DATED . "/students/{$this->kid3}/guardians", ['person_id' => $b, 'relationship' => 'father'], 201)['id'];
        [, $c] = $this->addNew($this->kid3, 'Cara', 'Cole', ['relationship' => 'legal_guardian']);

        $this->assertCount(2, $this->ok('GET', self::DATED . "/students/{$this->kid2}/guardians")['guardians']);
        // Gleicher Beginn: in der Reihenfolge der Anlage.
        $this->assertSame([$b, $c], array_column(array_column($this->ok('GET', self::DATED . "/students/{$this->kid3}/guardians")['guardians'], 'person'), 'id'));

        // Einsicht von A zu Kind 2 aus: nur diese eine Zuordnung aendert sich.
        $before = $this->app->guardianLinks();
        $json = $this->ok('POST', self::DATED . "/guardian-links/{$a2}/update", ['can_view' => false]);
        $this->assertFalse($this->linkById($json['guardians'], $a2)['can_view']);
        $this->assertTrue($this->linkById($json['guardians'], $a2)['can_contact'], 'Kontakt bleibt unabhaengig');
        $after = array_column($this->app->guardianLinks(), null, 'id');
        foreach ($before as $row) {
            if ($row['id'] !== $a2) {
                $this->assertSame($row, $after[$row['id']]);
            }
        }
        $this->assertTrue($this->mayView($a, $this->kid1));
        $this->assertFalse($this->mayView($a, $this->kid2));
        $this->assertTrue($this->mayView($b, $this->kid2));
        $this->assertTrue($this->mayView($b, $this->kid3));
        $this->assertFalse($this->mayView($b, $this->kid1));
        $this->assertTrue($this->mayView($c, $this->kid3));
        $this->assertNotSame($a1, $b2);
        $this->assertNotSame($b2, $b3);
    }

    public function testEinsichtUndKontaktSindUnabhaengigUndStehenAnfangsAufJa(): void
    {
        [$link, $person] = $this->addNew($this->kid1, 'Ulla', 'Unab');
        $this->assertTrue($this->mayView($person, $this->kid1));
        $this->assertTrue($this->mayContact($person, $this->kid1));
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['can_contact' => false]);
        $this->assertTrue($this->mayView($person, $this->kid1));
        $this->assertFalse($this->mayContact($person, $this->kid1));
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false, 'can_contact' => true]);
        $this->assertFalse($this->mayView($person, $this->kid1));
        $this->assertTrue($this->mayContact($person, $this->kid1));
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => 'ja']));
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/guardian-links/{$link}/update", ['relationship' => 'sorgeberechtigt']));
    }

    public function testEinsichtFolgtZeitraumUndWirktOhneNeueAnmeldung(): void
    {
        // Ein Konto mit Person: dasselbe Token vor und nach der Aenderung.
        $parentAccount = self::PREFIX . '000000000009';
        $this->app->createAccount($parentAccount, 'active');
        [$link, $person] = $this->addNew($this->kid1, 'Petra', 'Plan', ['starts_on' => '2090-11-25']);
        $this->app->linkAccountToPerson($parentAccount, $person);
        $access = fn (string $today): bool => $this->ok('GET', "/api/test/guardian-access/{$this->kid1}", null, 200, $parentAccount, $today)['view'];

        $this->assertFalse($access('2090-11-24'), 'vor dem Beginn keine Einsicht');
        $this->assertTrue($access('2090-11-25'));
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false], 200, null, '2090-11-25');
        $this->assertFalse($access('2090-11-25'), 'sofort, ohne neue Anmeldung');
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => true], 200, null, '2090-11-25');
        $this->assertTrue($access('2090-11-25'));

        // Enddatum wirkt ab dem Folgetag.
        $json = $this->ok('POST', self::DATED . "/guardian-links/{$link}/end", ['ends_on' => '2090-11-30'], 200, null, '2090-11-26');
        $this->assertSame('2090-11-30', $this->linkById($json['guardians'], $link)['ends_on']);
        $this->assertTrue($access('2090-11-30'));
        $this->assertFalse($access('2090-12-01'));

        // Ein deaktiviertes Konto sieht nichts, die Person selbst schon.
        $this->app->setAccountStatus($parentAccount, 'inactive');
        $this->assertTrue($this->mayView($person, $this->kid1, '2090-11-28'));
    }

    public function testNachDemAustrittKeineEinsichtAbDemFolgetagUndNachDerRueckkehrWieder(): void
    {
        [, $person] = $this->addNew($this->kid1, 'Rita', 'Rueck', ['starts_on' => '2090-09-01']);
        $this->app->insertStudentLeave(self::PREFIX . '0000000000a1', $this->kid1, '2090-12-10', '2091-01-15');
        $this->assertTrue($this->mayView($person, $this->kid1, '2090-12-10'), 'Stichtag ist der letzte Tag an der Schule');
        $this->assertFalse($this->mayView($person, $this->kid1, '2090-12-11'));
        $this->assertFalse($this->mayView($person, $this->kid1, '2091-01-14'));
        $this->assertTrue($this->mayView($person, $this->kid1, '2091-01-15'), 'nach der Rueckkehr gilt die Zuordnung wieder');
        $this->assertCount(1, $this->app->guardianLinks(), 'die Zuordnung bleibt gespeichert');
        $this->assertTrue($this->mayContact($person, $this->kid1, '2090-12-20'), 'Kontakt haengt nur am Zeitraum');
    }

    public function testKeineUeberschneidungUndNiemandIstSeinEigenesElternteil(): void
    {
        [$link, $person] = $this->addNew($this->kid1, 'Otto', 'Over', ['starts_on' => '2090-11-21', 'ends_on' => '2090-12-31']);
        $this->assertCode(409, 'guardian_link_overlap', $this->addExisting($this->kid1, $person, ['starts_on' => '2090-12-31']));
        $this->assertCode(409, 'guardian_link_overlap', $this->addExisting($this->kid1, $person));
        // Nacheinander ist erlaubt.
        $next = $this->addExisting($this->kid1, $person, ['starts_on' => '2091-01-01']);
        $this->assertSame(201, $next['status'], $next['body']);
        // Ein spaeteres Ende der ersten Zuordnung darf die zweite nicht ueberlappen.
        $this->assertCode(409, 'guardian_link_overlap', $this->request('POST', self::DATED . "/guardian-links/{$link}/end", ['ends_on' => '2091-01-05']));
        // Andere Kinder sind unabhaengig.
        $this->assertSame(201, $this->addExisting($this->kid2, $person)['status']);
        $this->assertCode(422, 'self_guardian', $this->addExisting($this->kid1, $this->kid1));
        $this->assertCode(404, 'person_not_found', $this->addExisting($this->kid1, self::PREFIX . '0000000000ff'));
        $this->assertCode(404, 'student_not_found', $this->addExisting(self::PREFIX . '0000000000fe', $person));
        $this->assertCode(422, 'invalid_validity', $this->addExisting($this->kid3, $person, ['starts_on' => '2090-12-01', 'ends_on' => '2090-11-30']));
    }

    public function testLoeschenNurAmTagDerAnlageDanachBeenden(): void
    {
        [$link] = $this->addNew($this->kid1, 'Tina', 'Tipp');
        [$older] = $this->addNew($this->kid2, 'Tom', 'Tipp');
        $this->assertTrue($this->linkById($this->ok('GET', self::DATED . "/students/{$this->kid1}/guardians")['guardians'], $link)['deletable']);
        $this->assertFalse($this->linkById($this->ok('GET', self::DATED . "/students/{$this->kid2}/guardians", null, 200, null, self::TOMORROW)['guardians'], $older)['deletable']);

        $this->assertCode(409, 'guardian_link_not_deletable', $this->request('POST', self::DATED . "/guardian-links/{$older}/delete", [], null, self::TOMORROW));
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/delete");
        $this->assertCode(404, 'guardian_link_not_found', $this->request('POST', self::DATED . "/guardian-links/{$link}/delete"));

        // Beenden: ohne Angabe heute, nie rueckwirkend; danach unveraenderlich.
        $this->assertCode(409, 'guardian_link_applied', $this->request('POST', self::DATED . "/guardian-links/{$older}/end", ['ends_on' => self::TODAY], null, self::TOMORROW));
        $json = $this->ok('POST', self::DATED . "/guardian-links/{$older}/end", [], 200, null, self::TOMORROW);
        $this->assertSame(self::TOMORROW, $this->linkById($json['guardians'], $older)['ends_on']);
        $this->assertSame('ended', $this->linkById($this->ok('GET', self::DATED . "/students/{$this->kid2}/guardians", null, 200, null, '2090-11-23')['guardians'], $older)['status']);
        $this->assertCode(409, 'guardian_link_ended', $this->request('POST', self::DATED . "/guardian-links/{$older}/update", ['can_view' => false], null, '2090-11-23'));
        $this->assertCode(409, 'guardian_link_ended', $this->request('POST', self::DATED . "/guardian-links/{$older}/end", [], null, '2090-11-23'));
        $this->assertCount(1, $this->audit('guardian_link.deleted'));
        $this->assertCount(1, $this->audit('guardian_link.ended'));
    }

    public function testPersonMitGespeicherterZuordnungIstNichtLoeschbar(): void
    {
        // Kind 2 ist selbst Elternteil von Kind 1 (etwa eine volljaehrige Schueler/in); beide haengen an einer Zuordnung.
        $this->ok('POST', self::DATED . "/students/{$this->kid1}/guardians", ['person_id' => $this->kid2, 'relationship' => 'other'], 201);
        $this->assertCode(409, 'student_linked', $this->request('POST', "/api/students/{$this->kid1}/delete", []));
        $this->assertCode(409, 'student_linked', $this->request('POST', "/api/students/{$this->kid2}/delete", []));
        // Ein Notfallkontakt allein haelt die Schueler/in ebenfalls fest.
        $this->ok('POST', self::DATED . "/students/{$this->kid3}/emergency-contacts", ['name' => 'Oma Erna', 'relationship' => 'Großmutter', 'phone' => '030 23125 900'], 201);
        $this->assertCode(409, 'student_linked', $this->request('POST', "/api/students/{$this->kid3}/delete", []));
    }

    public function testFehlendeRechteWerdenAbgewiesen(): void
    {
        [$link, $person] = $this->addNew($this->kid1, 'Rolf', 'Recht');
        $this->assertCode(403, 'forbidden', $this->request('GET', self::DATED . "/students/{$this->kid1}/guardians", null, $this->nobody));
        $this->assertSame(200, $this->request('GET', self::DATED . "/students/{$this->kid1}/guardians", null, $this->viewer)['status']);
        $this->assertSame(200, $this->request('GET', self::DATED . "/students/{$this->kid1}/guardians", null, $this->manager)['status']);
        foreach ([
            ['POST', self::DATED . "/students/{$this->kid1}/guardians", ['person_id' => $person, 'relationship' => 'mother']],
            ['POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false]],
            ['POST', self::DATED . "/guardian-links/{$link}/end", []],
            ['POST', self::DATED . "/guardian-links/{$link}/delete", []],
            ['POST', self::DATED . "/persons/{$person}/contact-details", ['phones' => []]],
            ['POST', self::DATED . "/students/{$this->kid1}/emergency-contacts", ['name' => 'X', 'relationship' => 'Y', 'phone' => '123']],
        ] as [$method, $uri, $body]) {
            $this->assertCode(403, 'forbidden', $this->request($method, $uri, $body, $this->viewer));
            $this->assertCode(403, 'forbidden', $this->request($method, $uri, $body, $this->nobody));
        }
        $this->assertSame(200, $this->request('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false], $this->manager)['status']);
        // Modulpruefung vor den Rechten: unter `observe` ohne Freigabe.
        $this->assertSame(403, $this->request('GET', "/api/test/observe/students/{$this->kid1}/guardians")['status']);
        // Die Personensuche steht auch mit guardians.manage offen.
        $this->assertSame(200, $this->request('GET', '/api/persons?q=Recht', null, $this->manager)['status']);
        $this->assertCode(403, 'forbidden', $this->request('GET', '/api/persons?q=Recht', null, $this->viewer));
    }

    public function testNiemandAendertZuordnungenInDenenErSelbstDasElternteilIst(): void
    {
        [$link, $person] = $this->addNew($this->kid1, 'Selma', 'Selbst');
        $this->app->linkAccountToPerson($this->admin, $person);
        foreach ([
            ['POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false]],
            ['POST', self::DATED . "/guardian-links/{$link}/end", []],
            ['POST', self::DATED . "/guardian-links/{$link}/delete", []],
            ['POST', self::DATED . "/students/{$this->kid2}/guardians", ['person_id' => $person, 'relationship' => 'mother']],
        ] as [$method, $uri, $body]) {
            $this->assertCode(403, 'own_guardian_link', $this->request($method, $uri, $body));
        }
        $overview = $this->ok('GET', self::DATED . "/students/{$this->kid1}/guardians");
        $this->assertTrue($overview['guardians'][0]['person']['is_self']);
        $this->assertFalse($this->ok('GET', self::DATED . "/students/{$this->kid1}/guardians", null, 200, $this->manager)['guardians'][0]['person']['is_self']);
        // Eine andere Verwalterin darf es.
        $this->assertSame(200, $this->request('POST', self::DATED . "/guardian-links/{$link}/update", ['can_view' => false], $this->manager)['status']);
    }

    public function testDublettenhinweisNenntDieKinderNurMitRecht(): void
    {
        [, $person] = $this->addNew($this->kid1, 'Doris', 'Doppel');
        $r = $this->request('POST', self::DATED . "/students/{$this->kid2}/guardians", ['person' => ['first_name' => 'doris', 'last_name' => 'DOPPEL'], 'relationship' => 'mother']);
        $this->assertCode(409, 'person_duplicate', $r);
        $this->assertSame($person, $r['json']['candidates'][0]['id']);
        $this->assertSame([['id' => $this->kid1, 'first_name' => 'Kim', 'last_name' => 'Eins']], $r['json']['candidates'][0]['children']);
        $this->assertCount(1, $this->app->guardianLinks(), 'nichts wird still angelegt');

        // Ohne guardians.view/manage keine Kinder in der Personensuche.
        $inviter = self::PREFIX . '00000000000a';
        $this->app->createAccount($inviter, 'active');
        $this->app->grantPermission($inviter, 'accounts.invite');
        $found = $this->ok('GET', '/api/persons?q=Doppel', null, 200, $inviter)['persons'];
        $this->assertNull($found[0]['children']);
        $this->assertCount(1, $this->ok('GET', '/api/persons?q=Doppel', null, 200, $this->manager)['persons'][0]['children']);
    }

    public function testKontaktdatenHaengenAnDerPersonUndGelangenNichtInsAudit(): void
    {
        [, $person] = $this->addNew($this->kid1, 'Karl', 'Kontakt');
        $this->ok('POST', self::DATED . "/students/{$this->kid2}/guardians", ['person_id' => $person, 'relationship' => 'father'], 201);
        $details = ['phones' => [['label' => 'mobile', 'number' => '+49 30 23125-111'], ['label' => 'work', 'number' => '030 23125 112']], 'address' => ['street' => 'Fiktivweg 7', 'postal_code' => '00000', 'city' => 'Musterstadt']];
        $saved = $this->ok('POST', self::DATED . "/persons/{$person}/contact-details", $details);
        $this->assertSame($details['phones'], $saved['phones']);
        foreach ([$this->kid1, $this->kid2] as $kid) {
            $p = $this->ok('GET', self::DATED . "/students/{$kid}/guardians")['guardians'][0]['person'];
            $this->assertSame($details['phones'], $p['phones'], 'einmal gepflegt, bei beiden Kindern sichtbar');
            $this->assertSame($details['address'], $p['address']);
        }
        $this->assertSame([], $this->ok('POST', self::DATED . "/persons/{$person}/contact-details", ['phones' => [], 'address' => null])['phones']);
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/persons/{$person}/contact-details", ['phones' => [['label' => 'fax', 'number' => '123']]]));
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/persons/{$person}/contact-details", ['phones' => [['label' => 'home', 'number' => 'abc']]]));
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/persons/{$person}/contact-details", ['address' => ['street' => 'X']]));
        // Nur fuer Erziehungsberechtigte.
        $this->assertCode(409, 'person_not_guardian', $this->request('POST', self::DATED . "/persons/{$this->kid3}/contact-details", ['phones' => []]));

        $audit = $this->audit('person.contact_updated');
        $this->assertCount(2, $audit);
        $this->assertSame(['phones' => 2, 'has_address' => true], json_decode((string) $audit[0]['context'], true));
        $all = json_encode($this->app->auditLog(), JSON_UNESCAPED_UNICODE);
        foreach (['23125', 'Fiktivweg', 'Musterstadt', 'Karl', 'Kontakt'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function testWeitereNotfallkontakteGeltenNurFuerDiesesKind(): void
    {
        $created = $this->ok('POST', self::DATED . "/students/{$this->kid1}/emergency-contacts", ['name' => 'Oma Erna', 'relationship' => 'Großmutter', 'phone' => '030 23125 901'], 201)['emergency_contact'];
        $this->assertSame(['Oma Erna', 'Großmutter', '030 23125 901'], [$created['name'], $created['relationship'], $created['phone']]);
        $this->assertCount(1, $this->ok('GET', self::DATED . "/students/{$this->kid1}/guardians")['emergency_contacts']);
        $this->assertSame([], $this->ok('GET', self::DATED . "/students/{$this->kid2}/guardians")['emergency_contacts']);
        $this->ok('POST', self::DATED . "/emergency-contacts/{$created['id']}/update", ['name' => 'Oma Erna B.', 'relationship' => 'Großmutter', 'phone' => '030 23125 902']);
        $this->assertSame('030 23125 902', $this->ok('GET', self::DATED . "/students/{$this->kid1}/guardians")['emergency_contacts'][0]['phone']);
        $this->assertCode(400, 'invalid_request', $this->request('POST', self::DATED . "/students/{$this->kid1}/emergency-contacts", ['name' => '', 'relationship' => 'X', 'phone' => '123']));
        $this->ok('POST', self::DATED . "/emergency-contacts/{$created['id']}/delete", []);
        $this->assertCode(404, 'emergency_contact_not_found', $this->request('POST', self::DATED . "/emergency-contacts/{$created['id']}/delete", []));
        $this->assertSame(['emergency_contact.created', 'emergency_contact.updated', 'emergency_contact.deleted'], array_column($this->audit('emergency_contact.'), 'action'));
        $all = json_encode($this->audit('emergency_contact.'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Erna', $all);
        $this->assertStringNotContainsString('23125', $all);
    }

    public function testAuditJeAenderungMitKennungen(): void
    {
        [$link, $person] = $this->addNew($this->kid1, 'Anna', 'Audit', ['relationship' => 'foster_parent', 'can_contact' => false, 'ends_on' => '2091-07-31']);
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['relationship' => 'legal_guardian']);
        // Ohne Aenderung kein Eintrag.
        $this->ok('POST', self::DATED . "/guardian-links/{$link}/update", ['relationship' => 'legal_guardian']);
        $entries = $this->audit('guardian_link.');
        $this->assertSame(['guardian_link.created', 'guardian_link.updated'], array_column($entries, 'action'));
        $this->assertSame([
            'student_id' => $this->kid1, 'guardian_id' => $person, 'relationship' => 'foster_parent', 'can_view' => true, 'can_contact' => false,
            'starts_on' => self::TODAY, 'ends_on' => '2091-07-31',
        ], json_decode((string) $entries[0]['context'], true));
        $this->assertSame($link, $entries[0]['object_id']);
        $this->assertSame(['old_relationship' => 'foster_parent', 'relationship' => 'legal_guardian'], array_intersect_key(json_decode((string) $entries[1]['context'], true), ['old_relationship' => 1, 'relationship' => 1]));
        $this->assertCount(1, $this->audit('person.created'), 'die neue Person');
    }
}
