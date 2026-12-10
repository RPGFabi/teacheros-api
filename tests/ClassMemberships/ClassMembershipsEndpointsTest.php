<?php

declare(strict_types=1);

namespace TeacherOS\Tests\ClassMemberships;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Klassenmitgliedschaften und Klassenwechsel (Ticket #73) ueber HTTP gegen php-cgi + Test-DB:
 * GET /api/class-memberships?class_id=&on= bzw. ?student_id= (`students.view`), POST /api/class-memberships, POST .../:id/end,
 * .../:id/delete, .../:id/change (`students.manage`). Das Schuljahr liegt 2090/91, also in der Zukunft der echten Uhr; fuer
 * "heute"-abhaengige Faelle haengen dieselben Routen unter einer Test-Uhr mit festem Tag (TEST_TODAY, /api/test/dated-class-memberships).
 * Die Regeln des Gueltigkeitszeitraums selbst prueft `AssignmentRulesTest`.
 */
final class ClassMembershipsEndpointsTest extends TestCase
{
    private const URI = '/api/class-memberships';
    private const DATED = '/api/test/dated-class-memberships';
    private const OBSERVE = '/api/test/observe-class-memberships';
    private const TODAY = '2090-11-21';
    private const PREFIX = '73737373-0000-4573-8573-';

    private HttpTestApp $app;
    private string $year;
    private string $class7a;
    private string $class7b;
    private string $anna;
    private string $ben;
    private string $admin;
    private string $viewer;
    private string $manager;
    private string $nobody;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->resetSchoolYears();
        [$this->admin, $this->viewer, $this->manager, $this->nobody] = array_map(fn (int $n): string => self::PREFIX . '00000000000' . $n, [1, 2, 3, 4]);
        foreach ([$this->admin => null, $this->viewer => 'students.view', $this->manager => 'students.manage', $this->nobody => null] as $sub => $permission) {
            $this->app->createAccount($sub, 'active');
            if ($permission !== null) {
                $this->app->grantPermission($sub, $permission);
            }
        }
        $this->app->assignRole($this->admin, 'schuladmin');
        $this->year = $this->createYear('2090-09-01', '2091-07-31');
        $this->class7a = $this->createClass($this->year, '7a');
        $this->class7b = $this->createClass($this->year, '7b');
        $this->anna = $this->createStudent('Anna', 'Zander');
        $this->ben = $this->createStudent('Ben', 'Albers');
    }

    protected function tearDown(): void
    {
        $this->app->resetModules();
    }

    // --- Hilfen ---

    /** @return array{status:int, body:string, json:?array} */
    private function request(string $method, string $uri, ?array $body = null, ?string $sub = null, ?string $today = null): array
    {
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub ?? $this->admin)] + ($today === null ? [] : ['TEST_TODAY' => $today]);
        return $this->app->request($method, $uri, $env, $body);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function post(string $uri, array $body = [], ?string $sub = null, ?string $today = null): array
    {
        return $this->request('POST', $uri, $body, $sub, $today);
    }

    private function createYear(string $starts, string $ends): string
    {
        $r = $this->post('/api/school-years', ['starts_on' => $starts, 'ends_on' => $ends]);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['school_year']['id'];
    }

    private function createClass(string $yearId, string $name): string
    {
        $r = $this->post('/api/classes', ['school_year_id' => $yearId, 'grade_level' => 7, 'name' => $name]);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['class']['id'];
    }

    private function createStudent(string $first, string $last): string
    {
        $r = $this->post('/api/students', ['first_name' => $first, 'last_name' => $last]);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['student']['id'];
    }

    /** @return array{status:int, body:string, json:?array} */
    private function add(string $student, ?string $class = null, ?string $from = null, ?string $until = null, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        $body = ['class_id' => $class ?? $this->class7a, 'student_id' => $student];
        if ($from !== null) {
            $body['starts_on'] = $from;
        }
        if ($until !== null) {
            $body['ends_on'] = $until;
        }
        return $this->post($uri, $body, $sub, $today);
    }

    private function added(string $student, ?string $class = null, ?string $from = null, ?string $until = null, string $uri = self::URI, ?string $today = null): string
    {
        $r = $this->add($student, $class, $from, $until, null, $uri, $today);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['class_membership']['id'];
    }

    /** @return array{status:int, body:string, json:?array} */
    private function members(?string $class = null, ?string $on = null, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        return $this->request('GET', $uri . '?class_id=' . ($class ?? $this->class7a) . ($on === null ? '' : '&on=' . $on), null, $sub, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function history(string $student, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        return $this->request('GET', $uri . '?student_id=' . $student, null, $sub, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function change(string $id, string $class, mixed $on, ?string $sub = null, string $uri = self::DATED, ?string $today = self::TODAY): array
    {
        return $this->post($uri . '/' . $id . '/change', ['class_id' => $class, 'changes_on' => $on], $sub, $today);
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === $action));
    }

    // --- Rechte und Modul ---

    public function testOhneTokenKommt401(): void
    {
        $this->assertSame(401, $this->app->request('GET', self::URI . '?class_id=' . $this->class7a)['status']);
        foreach (['', '/x/end', '/x/delete', '/x/change'] as $suffix) {
            $this->assertSame(401, $this->app->request('POST', self::URI . $suffix, [], [])['status'], $suffix);
        }
    }

    public function testLesenBrauchtStudentsViewSchreibenStudentsManage(): void
    {
        $id = $this->added($this->anna, from: '2090-10-01');

        $this->assertSame(200, $this->members(sub: $this->viewer)['status']);
        $this->assertSame(200, $this->history($this->anna, $this->viewer)['status']);
        $this->assertSame(403, $this->members(sub: $this->manager)['status'], 'manage allein reicht nicht zum Lesen');
        $this->assertSame(403, $this->members(sub: $this->nobody)['status']);

        foreach ([$this->viewer, $this->nobody] as $sub) {
            $this->assertSame(403, $this->add($this->ben, sub: $sub)['status']);
            $this->assertSame(403, $this->post(self::URI . '/' . $id . '/end', [], $sub)['status']);
            $this->assertSame(403, $this->post(self::URI . '/' . $id . '/delete', [], $sub)['status']);
            $this->assertSame(403, $this->post(self::URI . '/' . $id . '/change', ['class_id' => $this->class7b, 'changes_on' => '2091-01-01'], $sub)['status']);
        }
        $this->assertSame(201, $this->add($this->ben, sub: $this->manager)['status']);
    }

    public function testModulpruefungLaeuftVorDerRechtepruefung(): void
    {
        $this->app->resetModules();

        foreach ([$this->members(sub: $this->admin, uri: self::OBSERVE), $this->members(sub: $this->nobody, uri: self::OBSERVE), $this->add($this->anna, sub: $this->nobody, uri: self::OBSERVE), $this->post(self::OBSERVE . '/x/end', [], $this->nobody), $this->post(self::OBSERVE . '/x/delete', [], $this->nobody), $this->post(self::OBSERVE . '/x/change', [], $this->nobody)] as $i => $r) {
            $this->assertSame([403, 'module_disabled'], [$r['status'], $r['json']['code']], (string) $i);
        }
        $this->assertSame([], $this->app->classMemberships());

        $this->app->insertEntitlement('observe', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->assertSame('forbidden', $this->members(sub: $this->nobody, uri: self::OBSERVE)['json']['code']);
        $this->assertSame(200, $this->members(sub: $this->admin, uri: self::OBSERVE)['status']);
    }

    // --- Anlegen ---

    public function testAnlegenOhneZeitraumGiltAbSchuljahresbeginnMitOffenemEnde(): void
    {
        $r = $this->add($this->anna);

        $this->assertSame(201, $r['status'], $r['body']);
        $m = $r['json']['class_membership'];
        $this->assertSame([$this->class7a, '7a', $this->year], [$m['class_id'], $m['class']['name'], $m['class']['school_year']['id']]);
        $this->assertSame(['id' => $this->anna, 'first_name' => 'Anna', 'last_name' => 'Zander'], $m['student']);
        $this->assertSame(['2090-09-01', null, '2091-07-31', 'upcoming'], [$m['starts_on'], $m['ends_on'], $m['last_day'], $m['status']]);
        $row = $this->app->classMemberships()[0];
        $this->assertSame(['2090-09-01', null, $this->anna], [$row['valid_from'], $row['valid_until'], $row['student_id']]);
    }

    public function testRueckwirkendAnlegenIstErlaubt(): void
    {
        $r = $this->add($this->anna, from: '2090-09-15', uri: self::DATED, today: self::TODAY);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame('running', $r['json']['class_membership']['status']);
    }

    public function testDasEndeIstEinschliesslich(): void
    {
        $this->added($this->anna, from: '2090-10-01', until: '2091-01-31');

        $this->assertSame('2091-02-01', $this->app->classMemberships()[0]['valid_until']);
    }

    public function testZeitraumAusserhalbDesSchuljahresIst422(): void
    {
        foreach ([['2090-08-31', null], ['2090-10-01', '2091-08-01'], ['2091-01-01', '2090-12-31']] as [$from, $until]) {
            $r = $this->add($this->anna, from: $from, until: $until);
            $this->assertSame(422, $r['status'], $r['body']);
        }
        $this->assertSame([], $this->app->classMemberships());
    }

    public function testUngueltigeEingabeIst400UnbekanntesIst404(): void
    {
        $this->assertSame(400, $this->post(self::URI, ['class_id' => $this->class7a])['status']);
        $this->assertSame(400, $this->post(self::URI, ['student_id' => $this->anna])['status']);
        $this->assertSame(400, $this->add($this->anna, from: '2090-13-01')['status']);
        $this->assertSame(400, $this->request('GET', self::URI)['status']);
        $this->assertSame(400, $this->members(on: 'gestern')['status']);

        $this->assertSame([404, 'class_not_found'], [$this->add($this->anna, 'nope')['status'], $this->add($this->anna, 'nope')['json']['code']]);
        $this->assertSame('student_not_found', $this->add('nope')['json']['code']);
        $this->assertSame('class_not_found', $this->members('nope')['json']['code']);
        $this->assertSame('student_not_found', $this->history('nope')['json']['code']);
    }

    public function testEinerArchiviertenKlasseWirdNiemandZugeordnetLaufendeBleiben(): void
    {
        $id = $this->added($this->anna, from: '2090-09-01', uri: self::DATED, today: self::TODAY);
        $this->assertSame(200, $this->post('/api/classes/' . $this->class7a . '/archive')['status']);

        $r = $this->add($this->ben);
        $this->assertSame([409, 'class_archived'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertCount(1, $this->members(on: self::TODAY)['json']['class_memberships'], 'laeuft weiter');
        $this->assertSame(200, $this->post(self::DATED . '/' . $id . '/end', ['ends_on' => '2090-12-18'], null, self::TODAY)['status']);
    }

    public function testAnlegenSchreibtAuditNurMitKennungen(): void
    {
        $id = $this->added($this->anna, from: '2090-10-01');

        $entries = $this->audit('class_membership.created');
        $this->assertCount(1, $entries);
        $this->assertSame(['class_membership', $id], [$entries[0]['object_type'], $entries[0]['object_id']]);
        $this->assertSame(['class_id' => $this->class7a, 'student_id' => $this->anna, 'starts_on' => '2090-10-01', 'ends_on' => null], json_decode($entries[0]['context'], true));
        $this->assertStringNotContainsString('Anna', (string) $entries[0]['context']);
    }

    // --- Eine Klasse je Tag ---

    public function testAnKeinemTagZweiKlassenNacheinanderSchon(): void
    {
        $this->added($this->anna, $this->class7a, '2090-09-01', '2091-01-31');

        $r = $this->add($this->anna, $this->class7b, '2091-01-31');
        $this->assertSame([409, 'class_membership_overlap'], [$r['status'], $r['json']['code']], $r['body']);
        $r = $this->add($this->anna, $this->class7a, '2090-12-01', '2090-12-31');
        $this->assertSame('class_membership_overlap', $r['json']['code'], 'auch dieselbe Klasse');

        $this->assertSame(201, $this->add($this->anna, $this->class7b, '2091-02-01')['status'], 'nacheinander');
        $this->assertSame(201, $this->add($this->ben, $this->class7b, '2090-09-01')['status'], 'andere Schueler/in');
    }

    public function testEineMitgliedschaftInEinemAnderenSchuljahrIstKeineUeberschneidung(): void
    {
        $next = $this->createYear('2091-08-01', '2092-07-31');
        $this->added($this->anna, $this->class7a);

        $this->assertSame(201, $this->add($this->anna, $this->createClass($next, '8a'))['status']);
    }

    public function testGleichzeitigeAnfragenLegenNurEineMitgliedschaftAn(): void
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($this->admin)];
        $calls = [
            ['POST', self::URI, $headers, ['class_id' => $this->class7a, 'student_id' => $this->anna]],
            ['POST', self::URI, $headers, ['class_id' => $this->class7b, 'student_id' => $this->anna]],
            ['POST', self::URI, $headers, ['class_id' => $this->class7a, 'student_id' => $this->anna, 'starts_on' => '2091-03-01']],
        ];

        $statuses = array_column($this->app->requestConcurrently($calls), 'status');
        sort($statuses);

        $this->assertSame([201, 409, 409], $statuses);
        $this->assertCount(1, $this->app->classMemberships());
    }

    // --- Beenden und Loeschen ---

    public function testBeendenNieRueckwirkendFruehestensHeute(): void
    {
        $id = $this->added($this->anna, from: '2090-09-01', uri: self::DATED, today: self::TODAY);

        $r = $this->post(self::DATED . '/' . $id . '/end', ['ends_on' => '2090-11-20'], null, self::TODAY);
        $this->assertSame([409, 'assignment_applied'], [$r['status'], $r['json']['code']], $r['body']);

        $r = $this->post(self::DATED . '/' . $id . '/end', [], null, self::TODAY);
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['2090-09-01', self::TODAY, 'running'], [$r['json']['class_membership']['starts_on'], $r['json']['class_membership']['ends_on'], $r['json']['class_membership']['status']]);
        $this->assertSame('2090-11-22', $this->app->classMemberships()[0]['valid_until']);

        $ended = $this->audit('class_membership.ended');
        $this->assertCount(1, $ended);
        $this->assertSame(['class_id' => $this->class7a, 'student_id' => $this->anna, 'starts_on' => '2090-09-01', 'ends_on' => self::TODAY], json_decode($ended[0]['context'], true));
    }

    public function testLoeschenNurSolangeNochNieGegolten(): void
    {
        $applied = $this->added($this->anna, from: '2090-11-21', uri: self::DATED, today: self::TODAY);
        $future = $this->added($this->ben, from: '2090-11-22', uri: self::DATED, today: self::TODAY);

        $r = $this->post(self::DATED . '/' . $applied . '/delete', [], null, self::TODAY);
        $this->assertSame([409, 'assignment_applied'], [$r['status'], $r['json']['code']], 'heute begonnen zaehlt als gegolten');

        $this->assertSame(200, $this->post(self::DATED . '/' . $future . '/delete', [], null, self::TODAY)['status']);
        $this->assertCount(1, $this->app->classMemberships());
        $this->assertCount(1, $this->audit('class_membership.deleted'));
        $this->assertSame('class_membership_not_found', $this->post(self::URI . '/nope/delete')['json']['code']);
        $this->assertSame('class_membership_not_found', $this->post(self::URI . '/nope/end')['json']['code']);
    }

    // --- Klassenwechsel ---

    public function testKlassenwechselBeendetAmVortagUndBeginntAmStichtag(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01', uri: self::DATED, today: self::TODAY);

        $r = $this->change($id, $this->class7b, '2091-02-01');

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame([$this->class7a, '2090-09-01', '2091-01-31'], [$r['json']['ended']['class_id'], $r['json']['ended']['starts_on'], $r['json']['ended']['ends_on']]);
        $new = $r['json']['class_membership'];
        $this->assertSame([$this->class7b, '2091-02-01', null, 'upcoming'], [$new['class_id'], $new['starts_on'], $new['ends_on'], $new['status']]);

        $entries = $this->audit('class_membership.changed');
        $this->assertCount(1, $entries, 'ein Eintrag fuer die ganze Handlung');
        $this->assertSame($new['id'], $entries[0]['object_id']);
        $this->assertSame(['student_id' => $this->anna, 'from_membership_id' => $id, 'from_class_id' => $this->class7a, 'to_class_id' => $this->class7b, 'changes_on' => '2091-02-01'], json_decode($entries[0]['context'], true));
        $this->assertSame([$id], array_column($this->audit('class_membership.created'), 'object_id'), 'nur das erste Anlegen, kein eigener Eintrag fuer die neue');
        $this->assertSame([], $this->audit('class_membership.ended'), 'kein eigener Eintrag fuers Beenden');
    }

    public function testStichtagHeuteBeendetGesternStichtagInDerVergangenheitIstAbgelehnt(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01', uri: self::DATED, today: self::TODAY);

        $r = $this->change($id, $this->class7b, '2090-11-20');
        $this->assertSame([422, 'change_date_in_past'], [$r['status'], $r['json']['code']], $r['body']);

        $r = $this->change($id, $this->class7b, self::TODAY);
        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame(['2090-11-20', 'ended'], [$r['json']['ended']['ends_on'], $r['json']['ended']['status']]);
        $this->assertSame('running', $r['json']['class_membership']['status']);
    }

    public function testFesteEndeWirdUebernommen(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01', '2091-03-31', uri: self::DATED, today: self::TODAY);

        $r = $this->change($id, $this->class7b, '2091-01-01');

        $this->assertSame(['2091-01-01', '2091-03-31'], [$r['json']['class_membership']['starts_on'], $r['json']['class_membership']['ends_on']]);
    }

    public function testZielklasseImSelbenSchuljahrNichtArchiviertNichtDieselbe(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01', uri: self::DATED, today: self::TODAY);
        $other = $this->createClass($this->createYear('2091-08-01', '2092-07-31'), '8a');
        $archived = $this->createClass($this->year, '7c');
        $this->assertSame(200, $this->post('/api/classes/' . $archived . '/archive')['status']);

        $this->assertSame([422, 'class_change_other_school_year'], [$this->change($id, $other, '2091-01-01')['status'], $this->change($id, $other, '2091-01-01')['json']['code']]);
        $this->assertSame('class_archived', $this->change($id, $archived, '2091-01-01')['json']['code']);
        $this->assertSame('class_change_same_class', $this->change($id, $this->class7a, '2091-01-01')['json']['code']);
        $this->assertSame('class_not_found', $this->change($id, 'nope', '2091-01-01')['json']['code']);
        $this->assertSame('class_membership_not_found', $this->change('nope', $this->class7b, '2091-01-01')['json']['code']);
        $this->assertSame(400, $this->change($id, $this->class7b, null)['status']);
        $this->assertCount(1, $this->app->classMemberships(), 'nichts geaendert');
        $this->assertNull($this->app->classMemberships()[0]['valid_until']);
    }

    public function testStichtagMussImZeitraumUndNachDemBeginnLiegen(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-12-01', '2091-01-31', uri: self::DATED, today: self::TODAY);

        $this->assertSame('invalid_validity', $this->change($id, $this->class7b, '2091-02-01')['json']['code'], 'nach dem Ende');
        $this->assertSame('invalid_validity', $this->change($id, $this->class7b, '2090-12-01')['json']['code'], 'am Beginn');
        $this->assertSame(201, $this->change($id, $this->class7b, '2091-01-31')['status'], 'am letzten Tag');
    }

    // --- Lesen ---

    public function testMitgliederlisteZuEinemDatumNachNachname(): void
    {
        $this->added($this->anna, $this->class7a, '2090-09-01', '2090-12-31');
        $this->added($this->ben, $this->class7a, '2090-10-01');
        $this->added($this->anna, $this->class7b, '2091-01-01');

        $names = static fn (array $r): array => array_map(static fn (array $m): string => $m['student']['last_name'], $r['json']['class_memberships']);

        $this->assertSame(['Zander'], $names($this->members(on: '2090-09-15')));
        $this->assertSame(['Albers', 'Zander'], $names($this->members(on: '2090-12-31')));
        $this->assertSame(['Albers'], $names($this->members(on: '2091-01-01')));
        $this->assertSame(['Albers'], $names($this->members(on: '2091-07-31')), 'offenes Ende bis Schuljahresende');
        $this->assertSame([], $names($this->members(on: '2091-08-01')));

        $r = $this->members(uri: self::DATED, today: '2090-12-31');
        $this->assertSame('2090-12-31', $r['json']['on'], 'ohne Datum heute');
        $this->assertSame(['Albers', 'Zander'], $names($r));
    }

    public function testKlasseUndSchuelerinZugleichSind400(): void
    {
        $r = $this->request('GET', self::URI . '?class_id=' . $this->class7a . '&student_id=' . $this->anna);
        $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], $r['body']);
        $r = $this->request('GET', self::URI . '?student_id=');
        $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], $r['body']);
    }

    public function testMitgliederlisteNenntDieErstSpaeterBeginnendenGetrennt(): void
    {
        $this->added($this->anna, $this->class7a, '2090-09-01');
        $this->added($this->ben, $this->class7a, '2091-02-01');
        $this->added($this->createStudent('Cem', 'Berg'), $this->class7a, '2090-12-01');

        $r = $this->members(on: '2090-10-01', sub: $this->viewer);

        $this->assertSame(['Zander'], array_map(static fn (array $m): string => $m['student']['last_name'], $r['json']['class_memberships']));
        $this->assertSame([['Berg', '2090-12-01', 'upcoming'], ['Albers', '2091-02-01', 'upcoming']], array_map(static fn (array $m): array => [$m['student']['last_name'], $m['starts_on'], $m['status']], $r['json']['upcoming']), 'nach Beginn');
        $this->assertSame([], $this->members(on: '2091-02-01')['json']['upcoming'], 'wer am Tag beginnt, steht in der Liste zum Tag');
    }

    public function testZielklassenDesWechselsBrauchenNurStudentsManage(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01');
        $class7c = $this->createClass($this->year, '7c');
        $this->assertSame(200, $this->post('/api/classes/' . $class7c . '/archive')['status']);
        $this->createClass($this->createYear('2091-08-01', '2092-07-31'), '8a');

        $r = $this->request('GET', self::URI . '/' . $id . '/change-targets', null, $this->manager);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([$this->class7b], array_column($r['json']['classes'], 'id'), 'nur nicht archivierte andere Klassen desselben Schuljahres');
        $this->assertSame(403, $this->request('GET', '/api/classes/selectable', null, $this->manager)['status'], 'ohne classes.view');
        $this->assertSame(403, $this->request('GET', self::URI . '/' . $id . '/change-targets', null, $this->viewer)['status']);
        $this->assertSame([404, 'class_membership_not_found'], [$this->request('GET', self::URI . '/nope/change-targets')['status'], $this->request('GET', self::URI . '/nope/change-targets')['json']['code']]);
    }

    public function testHistorieDerSchuelerinDieNeuesteZuerst(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-09-01', uri: self::DATED, today: self::TODAY);
        $this->change($id, $this->class7b, '2091-02-01');

        $list = $this->history($this->anna, $this->viewer, self::DATED, self::TODAY)['json']['class_memberships'];

        $this->assertSame([['7b', '2091-02-01', 'upcoming'], ['7a', '2090-09-01', 'running']], array_map(static fn (array $m): array => [$m['class']['name'], $m['starts_on'], $m['status']], $list));
        $this->assertSame([], $this->history($this->ben)['json']['class_memberships']);
    }

    // --- Verknuepfungen und Schuljahr ---

    public function testKlasseMitMitgliedschaftGiltAlsVerknuepft(): void
    {
        $id = $this->added($this->anna, $this->class7a, '2090-10-01');

        $r = $this->post('/api/classes/' . $this->class7a . '/delete');
        $this->assertSame([409, 'class_linked'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('Klassenmitgliedschaft', $r['json']['error']);

        $this->assertSame(200, $this->post(self::URI . '/' . $id . '/delete')['status']);
        $this->assertSame(200, $this->post('/api/classes/' . $this->class7a . '/delete')['status']);
    }

    public function testSchuelerinMitMitgliedschaftLaesstSichNichtLoeschen(): void
    {
        $this->added($this->anna, $this->class7a, '2090-10-01');

        $r = $this->post('/api/students/' . $this->anna . '/delete');
        $this->assertSame([409, 'student_linked'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('Klassenmitgliedschaft', $r['json']['error']);
        $this->assertSame(200, $this->post('/api/students/' . $this->ben . '/delete')['status']);
    }

    public function testSchuljahrMitMitgliedschaftenLaesstSichNichtLoeschen(): void
    {
        $this->added($this->anna, $this->class7a, '2090-10-01');

        $this->assertSame(409, $this->post('/api/school-years/' . $this->year . '/delete')['status']);
    }

    public function testSchuljahrAendernDasMitgliedschaftenHerausfallenLiesseIst409(): void
    {
        $this->added($this->anna, $this->class7a, '2090-10-01', '2091-03-31');

        $r = $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-10-02', 'ends_on' => '2091-07-31']);
        $this->assertSame([409, 'school_year_has_class_memberships'], [$r['status'], $r['json']['code']], $r['body']);
    }

    public function testSchuljahresendeDasGegolteneTageOffenerMitgliedschaftenKuerzteIstAbgelehnt(): void
    {
        $this->added($this->anna, $this->class7a, '2090-10-01');

        $r = $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-09-01', 'ends_on' => '2091-03-31'], null, '2091-06-15');
        $this->assertSame([409, 'school_year_has_class_memberships'], [$r['status'], $r['json']['code']], $r['body']);

        $this->assertSame(200, $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-09-01', 'ends_on' => '2091-06-15'], null, '2091-06-15')['status'], 'ab heute bleibt alles Gegoltene');
    }

    public function testDieMigrationIstWiederholbar(): void
    {
        $this->added($this->anna);

        $this->app->rerunMigrations('0027_class_memberships.php');

        $this->assertCount(1, $this->app->classMemberships());
    }
}
