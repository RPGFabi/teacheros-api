<?php

declare(strict_types=1);

namespace TeacherOS\Tests\TeachingGroupMemberships;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Fachgruppenmitgliedschaften und Sammelhinzufuegen (Ticket #74) ueber HTTP gegen php-cgi + Test-DB:
 * GET /api/teaching-group-memberships?teaching_group_id=&on= bzw. ?student_id= (`students.view`), POST /api/teaching-group-memberships,
 * .../from-class, .../:id/end, .../:id/delete (`students.manage`). Das Schuljahr liegt 2090/91, also in der Zukunft der echten Uhr;
 * fuer "heute"-abhaengige Faelle haengen dieselben Routen unter einer Test-Uhr mit festem Tag (TEST_TODAY,
 * /api/test/dated-teaching-group-memberships). Die Regeln des Gueltigkeitszeitraums selbst prueft `AssignmentRulesTest`.
 */
final class TeachingGroupMembershipsEndpointsTest extends TestCase
{
    private const URI = '/api/teaching-group-memberships';
    private const DATED = '/api/test/dated-teaching-group-memberships';
    private const OBSERVE = '/api/test/observe-teaching-group-memberships';
    private const TODAY = '2090-11-21';
    private const PREFIX = '74747474-0000-4574-8574-';

    private HttpTestApp $app;
    private string $year;
    private string $subject;
    private string $class7a;
    private string $class7b;
    private string $class7c;
    private string $group;
    private string $anna;
    private string $ben;
    private string $carl;
    private string $admin;
    private string $viewer;
    private string $manager;
    private string $nobody;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->resetSubjects();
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
        $this->subject = $this->ok($this->post('/api/subjects', ['code' => 'Ma', 'name' => 'Mathematik']))['subject']['id'];
        $this->class7a = $this->createClass($this->year, '7a');
        $this->class7b = $this->createClass($this->year, '7b');
        $this->class7c = $this->createClass($this->year, '7c');
        $this->group = $this->createGroup('Ma 7ab', [$this->class7a, $this->class7b]);
        $this->anna = $this->createStudent('Anna', 'Zander');
        $this->ben = $this->createStudent('Ben', 'Albers');
        $this->carl = $this->createStudent('Carl', 'Meier');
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

    /** @param array{status:int, body:string, json:?array} $r */
    private function ok(array $r, int $status = 201): array
    {
        $this->assertSame($status, $r['status'], $r['body']);
        return $r['json'];
    }

    private function createYear(string $starts, string $ends): string
    {
        return $this->ok($this->post('/api/school-years', ['starts_on' => $starts, 'ends_on' => $ends]))['school_year']['id'];
    }

    private function createClass(string $yearId, string $name): string
    {
        return $this->ok($this->post('/api/classes', ['school_year_id' => $yearId, 'grade_level' => 7, 'name' => $name]))['class']['id'];
    }

    /** @param list<string> $classIds */
    private function createGroup(string $name, array $classIds, ?string $yearId = null): string
    {
        return $this->ok($this->post('/api/teaching-groups', ['school_year_id' => $yearId ?? $this->year, 'subject_id' => $this->subject, 'name' => $name, 'class_ids' => $classIds]))['teaching_group']['id'];
    }

    private function createStudent(string $first, string $last): string
    {
        return $this->ok($this->post('/api/students', ['first_name' => $first, 'last_name' => $last]))['student']['id'];
    }

    /** Klassenmitgliedschaft ueber die API (rueckwirkend erlaubt). */
    private function inClass(string $student, string $class, ?string $from = null, ?string $until = null): string
    {
        $body = ['class_id' => $class, 'student_id' => $student] + ($from === null ? [] : ['starts_on' => $from]) + ($until === null ? [] : ['ends_on' => $until]);
        return $this->ok($this->post('/api/class-memberships', $body))['class_membership']['id'];
    }

    /** @return array{status:int, body:string, json:?array} */
    private function add(string $student, ?string $group = null, ?string $from = null, ?string $until = null, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        $body = ['teaching_group_id' => $group ?? $this->group, 'student_id' => $student] + ($from === null ? [] : ['starts_on' => $from]) + ($until === null ? [] : ['ends_on' => $until]);
        return $this->post($uri, $body, $sub, $today);
    }

    private function added(string $student, ?string $group = null, ?string $from = null, ?string $until = null, string $uri = self::URI, ?string $today = null): string
    {
        return $this->ok($this->add($student, $group, $from, $until, null, $uri, $today))['teaching_group_membership']['id'];
    }

    /** @return array{status:int, body:string, json:?array} */
    private function fromClass(string $class, ?string $on = null, ?string $group = null, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        return $this->post($uri . '/from-class', ['teaching_group_id' => $group ?? $this->group, 'class_id' => $class] + ($on === null ? [] : ['on' => $on]), $sub, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function members(?string $group = null, ?string $on = null, ?string $sub = null, string $uri = self::URI, ?string $today = null): array
    {
        return $this->request('GET', $uri . '?teaching_group_id=' . ($group ?? $this->group) . ($on === null ? '' : '&on=' . $on), null, $sub, $today);
    }

    /** @return list<string> Nachnamen der Mitglieder */
    private function names(array $r): array
    {
        return array_map(static fn (array $m): string => $m['student']['last_name'], $r['json']['teaching_group_memberships']);
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === $action));
    }

    /** @return array{status:int, body:string, json:?array} */
    private function updateGroupClasses(string $group, array $classIds, string $name = 'Ma 7ab'): array
    {
        return $this->post('/api/teaching-groups/' . $group . '/update', ['name' => $name, 'class_ids' => $classIds]);
    }

    // --- Rechte und Modul ---

    public function testOhneTokenKommt401(): void
    {
        $this->assertSame(401, $this->app->request('GET', self::URI . '?teaching_group_id=' . $this->group)['status']);
        foreach (['', '/from-class', '/x/end', '/x/delete'] as $suffix) {
            $this->assertSame(401, $this->app->request('POST', self::URI . $suffix, [], [])['status'], $suffix);
        }
    }

    public function testLesenBrauchtStudentsViewSchreibenStudentsManage(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $id = $this->added($this->anna, from: '2090-10-01');

        $this->assertSame(200, $this->members(sub: $this->viewer)['status']);
        $this->assertSame(200, $this->request('GET', self::URI . '?student_id=' . $this->anna, null, $this->viewer)['status']);
        $this->assertSame(403, $this->members(sub: $this->manager)['status'], 'manage allein reicht nicht zum Lesen');
        $this->assertSame(403, $this->members(sub: $this->nobody)['status']);

        foreach ([$this->viewer, $this->nobody] as $sub) {
            $this->assertSame(403, $this->add($this->ben, sub: $sub)['status']);
            $this->assertSame(403, $this->fromClass($this->class7a, '2090-10-01', sub: $sub)['status']);
            $this->assertSame(403, $this->post(self::URI . '/' . $id . '/end', [], $sub)['status']);
            $this->assertSame(403, $this->post(self::URI . '/' . $id . '/delete', [], $sub)['status']);
        }
        $this->assertSame(201, $this->add($this->ben, sub: $this->manager)['status']);
        $this->assertSame(200, $this->fromClass($this->class7a, '2090-10-01', sub: $this->manager)['status'], 'erlaubt; alle schon Mitglied, also nichts angelegt');
    }

    public function testModulpruefungLaeuftVorDerRechtepruefung(): void
    {
        $this->app->resetModules();

        $calls = [
            $this->members(sub: $this->admin, uri: self::OBSERVE),
            $this->members(sub: $this->nobody, uri: self::OBSERVE),
            $this->add($this->anna, sub: $this->nobody, uri: self::OBSERVE),
            $this->fromClass($this->class7a, sub: $this->nobody, uri: self::OBSERVE),
            $this->post(self::OBSERVE . '/x/end', [], $this->nobody),
            $this->post(self::OBSERVE . '/x/delete', [], $this->nobody),
        ];
        foreach ($calls as $i => $r) {
            $this->assertSame([403, 'module_disabled'], [$r['status'], $r['json']['code']], (string) $i);
        }
        $this->assertSame([], $this->app->teachingGroupMemberships());

        $this->app->insertEntitlement('observe', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->assertSame('forbidden', $this->members(sub: $this->nobody, uri: self::OBSERVE)['json']['code']);
        $this->assertSame(200, $this->members(sub: $this->admin, uri: self::OBSERVE)['status']);
    }

    // --- Anlegen ---

    public function testAnlegenOhneZeitraumGiltAbSchuljahresbeginnMitOffenemEnde(): void
    {
        $this->inClass($this->anna, $this->class7a);

        $m = $this->ok($this->add($this->anna))['teaching_group_membership'];

        $this->assertSame([$this->group, 'Ma 7ab', 'Ma', $this->year], [$m['teaching_group_id'], $m['teaching_group']['name'], $m['teaching_group']['subject']['code'], $m['teaching_group']['school_year']['id']]);
        $this->assertSame(['id' => $this->anna, 'first_name' => 'Anna', 'last_name' => 'Zander'], $m['student']);
        $this->assertSame(['2090-09-01', null, '2091-07-31', 'upcoming'], [$m['starts_on'], $m['ends_on'], $m['last_day'], $m['status']]);
        $row = $this->app->teachingGroupMemberships()[0];
        $this->assertSame(['2090-09-01', null, $this->anna, $this->group], [$row['valid_from'], $row['valid_until'], $row['student_id'], $row['teaching_group_id']]);
    }

    public function testRueckwirkendAnlegenIstErlaubtUndDasEndeIstEinschliesslich(): void
    {
        $this->inClass($this->anna, $this->class7a);

        $r = $this->add($this->anna, from: '2090-09-15', until: '2091-01-31', uri: self::DATED, today: self::TODAY);

        $this->assertSame('running', $this->ok($r)['teaching_group_membership']['status']);
        $this->assertSame('2091-02-01', $this->app->teachingGroupMemberships()[0]['valid_until']);
    }

    public function testZeitraumAusserhalbDesSchuljahresIst422(): void
    {
        $this->inClass($this->anna, $this->class7a);

        foreach ([['2090-08-31', null], ['2090-10-01', '2091-08-01'], ['2091-01-01', '2090-12-31']] as [$from, $until]) {
            $this->assertSame(422, $this->add($this->anna, from: $from, until: $until)['status']);
        }
        $this->assertSame([], $this->app->teachingGroupMemberships());
    }

    public function testUngueltigeEingabeIst400UnbekanntesIst404(): void
    {
        $this->assertSame(400, $this->post(self::URI, ['teaching_group_id' => $this->group])['status']);
        $this->assertSame(400, $this->post(self::URI, ['student_id' => $this->anna])['status']);
        $this->assertSame(400, $this->add($this->anna, from: '2090-13-01')['status']);
        $this->assertSame(400, $this->request('GET', self::URI)['status']);
        $this->assertSame(400, $this->members(on: 'gestern')['status']);
        $this->assertSame(400, $this->post(self::URI . '/from-class', ['teaching_group_id' => $this->group])['status']);
        $this->assertSame(400, $this->fromClass($this->class7a, 'morgen')['status']);

        $this->assertSame([404, 'teaching_group_not_found'], [$this->add($this->anna, 'nope')['status'], $this->add($this->anna, 'nope')['json']['code']]);
        $this->assertSame('student_not_found', $this->add('nope')['json']['code']);
        $this->assertSame('teaching_group_not_found', $this->members('nope')['json']['code']);
        $this->assertSame('teaching_group_not_found', $this->fromClass($this->class7a, group: 'nope')['json']['code']);
        $this->assertSame('student_not_found', $this->request('GET', self::URI . '?student_id=nope')['json']['code']);
    }

    public function testAmErstenTagMussDieSchuelerinEinerKlasseDerFachgruppeAngehoeren(): void
    {
        $this->inClass($this->anna, $this->class7a, '2090-09-01', '2090-12-31');
        $this->inClass($this->anna, $this->class7c, '2091-01-01');
        $this->inClass($this->ben, $this->class7c);

        $r = $this->add($this->ben);
        $this->assertSame([409, 'student_not_in_teaching_group_class'], [$r['status'], $r['json']['code']], 'Klasse gehoert nicht zur Fachgruppe');
        $this->assertSame('student_not_in_teaching_group_class', $this->add($this->carl)['json']['code'], 'ohne Klasse');
        $this->assertSame('student_not_in_teaching_group_class', $this->add($this->anna, from: '2091-01-01')['json']['code'], 'am ersten Tag schon in 7c');
        $this->assertSame([], $this->app->teachingGroupMemberships());

        $r = $this->add($this->anna, from: '2090-12-31');
        $this->assertSame(201, $r['status'], 'am ersten Tag in 7a; der spaetere Wechsel nach 7c beendet nichts');
        $this->assertNull($r['json']['teaching_group_membership']['ends_on']);
    }

    public function testEinKlassenwechselBeendetDieFachgruppenmitgliedschaftNicht(): void
    {
        $classMembership = $this->ok($this->post('/api/test/dated-class-memberships', ['class_id' => $this->class7a, 'student_id' => $this->anna], null, self::TODAY))['class_membership']['id'];
        $id = $this->added($this->anna);

        $this->ok($this->post('/api/test/dated-class-memberships/' . $classMembership . '/change', ['class_id' => $this->class7c, 'changes_on' => '2091-02-01'], null, self::TODAY));

        $this->assertNull($this->app->teachingGroupMemberships()[0]['valid_until']);
        $this->assertSame([$id], array_column($this->members(on: '2091-03-01')['json']['teaching_group_memberships'], 'id'));
    }

    public function testKlassenmitgliedschaftAnDerEineKuenftigeFachgruppenmitgliedschaftHaengtLaesstSichNichtVerkuerzen(): void
    {
        $dated = '/api/test/dated-class-memberships';
        $cm = $this->ok($this->post($dated, ['class_id' => $this->class7a, 'student_id' => $this->anna], null, self::TODAY))['class_membership']['id'];
        $this->added($this->anna, from: '2091-02-01', uri: self::DATED, today: self::TODAY);

        $r = $this->post($dated . '/' . $cm . '/change', ['class_id' => $this->class7c, 'changes_on' => '2091-01-15'], null, self::TODAY);
        $this->assertSame([409, 'class_membership_has_teaching_group_memberships'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('2091-02-01', $r['json']['error']);
        $r = $this->post($dated . '/' . $cm . '/end', ['ends_on' => '2091-01-31'], null, self::TODAY);
        $this->assertSame([409, 'class_membership_has_teaching_group_memberships'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertCount(1, $this->app->classMemberships(), 'nichts geschrieben');
        $this->assertNull($this->app->classMemberships()[0]['valid_until']);

        $this->ok($this->post($dated . '/' . $cm . '/end', ['ends_on' => '2091-02-01'], null, self::TODAY), 200);
    }

    public function testKlassenwechselInEineAndereKlasseDerFachgruppeIstErlaubt(): void
    {
        $dated = '/api/test/dated-class-memberships';
        $cm = $this->ok($this->post($dated, ['class_id' => $this->class7a, 'student_id' => $this->anna], null, self::TODAY))['class_membership']['id'];
        $this->added($this->anna, from: '2091-02-01', uri: self::DATED, today: self::TODAY);

        $this->ok($this->post($dated . '/' . $cm . '/change', ['class_id' => $this->class7b, 'changes_on' => '2091-01-15'], null, self::TODAY));
    }

    public function testKommendeKlassenmitgliedschaftMitFachgruppenmitgliedschaftLaesstSichNichtLoeschen(): void
    {
        $dated = '/api/test/dated-class-memberships';
        $cm = $this->ok($this->post($dated, ['class_id' => $this->class7a, 'student_id' => $this->ben, 'starts_on' => '2091-01-01'], null, self::TODAY))['class_membership']['id'];
        $tg = $this->added($this->ben, from: '2091-01-01', uri: self::DATED, today: self::TODAY);

        $r = $this->post($dated . '/' . $cm . '/delete', [], null, self::TODAY);
        $this->assertSame([409, 'class_membership_has_teaching_group_memberships'], [$r['status'], $r['json']['code']], $r['body']);

        $this->ok($this->post(self::DATED . '/' . $tg . '/delete', [], null, self::TODAY), 200);
        $this->ok($this->post($dated . '/' . $cm . '/delete', [], null, self::TODAY), 200);
    }

    public function testEinerArchiviertenFachgruppeWirdNiemandZugeordnetLaufendeBleiben(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $id = $this->added($this->anna, uri: self::DATED, today: self::TODAY);
        $this->ok($this->post('/api/teaching-groups/' . $this->group . '/archive'), 200);

        $r = $this->add($this->ben);
        $this->assertSame([409, 'teaching_group_archived'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame('teaching_group_archived', $this->fromClass($this->class7a)['json']['code']);
        $this->assertCount(1, $this->members(on: self::TODAY)['json']['teaching_group_memberships'], 'laeuft weiter');
        $this->ok($this->post(self::DATED . '/' . $id . '/end', ['ends_on' => '2090-12-18'], null, self::TODAY), 200);
    }

    public function testAnlegenSchreibtAuditNurMitKennungen(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $id = $this->added($this->anna, from: '2090-10-01');

        $entries = $this->audit('teaching_group_membership.created');
        $this->assertCount(1, $entries);
        $this->assertSame(['teaching_group_membership', $id], [$entries[0]['object_type'], $entries[0]['object_id']]);
        $this->assertSame(['teaching_group_id' => $this->group, 'student_id' => $this->anna, 'starts_on' => '2090-10-01', 'ends_on' => null], json_decode($entries[0]['context'], true));
        $this->assertStringNotContainsString('Anna', (string) $entries[0]['context']);
    }

    // --- Mehrere Fachgruppen, keine Ueberschneidung in derselben ---

    public function testMehrereFachgruppenAuchDesselbenFachsAberDieselbeNichtUeberschneidend(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $other = $this->createGroup('Ma 7a Foerder', [$this->class7a]);
        $this->added($this->anna, from: '2090-09-01', until: '2091-01-31');

        $this->assertSame(201, $this->add($this->anna, $other)['status'], 'andere Fachgruppe desselben Fachs');
        $r = $this->add($this->anna, from: '2091-01-31');
        $this->assertSame([409, 'teaching_group_membership_overlap'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame(201, $this->add($this->anna, from: '2091-02-01')['status'], 'nacheinander');
    }

    public function testGleichzeitigeAnfragenLegenNurEineMitgliedschaftAn(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($this->admin)];
        $body = ['teaching_group_id' => $this->group, 'student_id' => $this->anna];
        $calls = [
            ['POST', self::URI, $headers, $body],
            ['POST', self::URI, $headers, $body + ['starts_on' => '2091-03-01']],
            ['POST', self::URI . '/from-class', $headers, ['teaching_group_id' => $this->group, 'class_id' => $this->class7a, 'on' => '2090-10-01']],
        ];

        $responses = $this->app->requestConcurrently($calls);

        $this->assertCount(1, $this->app->teachingGroupMemberships());
        $created = array_filter($responses, static fn (array $r): bool => $r['status'] === 201 && (isset($r['json']['teaching_group_membership']) || $r['json']['added'] !== []));
        $this->assertCount(1, $created, implode("\n", array_column($responses, 'body')));
    }

    // --- Beenden und Loeschen ---

    public function testBeendenNieRueckwirkendFruehestensHeute(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $id = $this->added($this->anna, uri: self::DATED, today: self::TODAY);

        $r = $this->post(self::DATED . '/' . $id . '/end', ['ends_on' => '2090-11-20'], null, self::TODAY);
        $this->assertSame([409, 'assignment_applied'], [$r['status'], $r['json']['code']], $r['body']);

        $m = $this->ok($this->post(self::DATED . '/' . $id . '/end', [], null, self::TODAY), 200)['teaching_group_membership'];
        $this->assertSame(['2090-09-01', self::TODAY, 'running'], [$m['starts_on'], $m['ends_on'], $m['status']]);
        $this->assertSame('2090-11-22', $this->app->teachingGroupMemberships()[0]['valid_until']);

        $ended = $this->audit('teaching_group_membership.ended');
        $this->assertCount(1, $ended);
        $this->assertSame(['teaching_group_id' => $this->group, 'student_id' => $this->anna, 'starts_on' => '2090-09-01', 'ends_on' => self::TODAY], json_decode($ended[0]['context'], true));
    }

    public function testLoeschenNurSolangeNochNieGegolten(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $applied = $this->added($this->anna, from: self::TODAY, uri: self::DATED, today: self::TODAY);
        $future = $this->added($this->ben, from: '2090-11-22', uri: self::DATED, today: self::TODAY);

        $r = $this->post(self::DATED . '/' . $applied . '/delete', [], null, self::TODAY);
        $this->assertSame([409, 'assignment_applied'], [$r['status'], $r['json']['code']], 'heute begonnen zaehlt als gegolten');

        $this->ok($this->post(self::DATED . '/' . $future . '/delete', [], null, self::TODAY), 200);
        $this->assertCount(1, $this->app->teachingGroupMemberships());
        $this->assertCount(1, $this->audit('teaching_group_membership.deleted'));
        $this->assertSame('teaching_group_membership_not_found', $this->post(self::URI . '/nope/delete')['json']['code']);
        $this->assertSame('teaching_group_membership_not_found', $this->post(self::URI . '/nope/end')['json']['code']);
    }

    // --- Sammelhinzufuegen ---

    public function testSammelhinzufuegenNimmtAlleDerKlasseAmStichtagAufUndUeberspringtMitglieder(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a, '2090-09-01', '2090-12-31');
        $this->inClass($this->carl, $this->class7a, '2091-01-01');
        $this->inClass($this->carl, $this->class7b, '2090-09-01', '2090-12-31');
        $existing = $this->added($this->anna, from: '2090-09-01', until: '2090-11-30');
        $this->added($this->anna, from: '2091-03-01');

        $result = $this->ok($this->fromClass($this->class7a, '2090-12-01'));

        $this->assertSame('2090-12-01', $result['on']);
        $this->assertSame([['Albers', '2090-12-01', null]], array_map(static fn (array $m): array => [$m['student']['last_name'], $m['starts_on'], $m['ends_on']], $result['added']), 'Carl ist am Stichtag noch in 7b');
        $this->assertSame([['student' => ['id' => $this->anna, 'first_name' => 'Anna', 'last_name' => 'Zander'], 'reason' => 'already_member']], $result['skipped'], 'kuenftige Mitgliedschaft ab Maerz ueberschneidet sich');
        $this->assertCount(3, $this->app->teachingGroupMemberships());

        $created = $this->audit('teaching_group_membership.created');
        $this->assertCount(3, $created);
        $bulk = json_decode(end($created)['context'], true);
        $this->assertSame(['teaching_group_id' => $this->group, 'student_id' => $this->ben, 'starts_on' => '2090-12-01', 'ends_on' => null, 'from_class_id' => $this->class7a], $bulk);
        $this->assertNotSame($existing, end($created)['object_id']);
    }

    public function testSammelhinzufuegenOhneStichtagAbHeuteJederEinEigenerAuditEintrag(): void
    {
        $this->inClass($this->anna, $this->class7b);
        $this->inClass($this->ben, $this->class7b);

        $result = $this->ok($this->fromClass($this->class7b, uri: self::DATED, today: self::TODAY));

        $this->assertSame(self::TODAY, $result['on']);
        $this->assertSame([['Albers', self::TODAY, 'running'], ['Zander', self::TODAY, 'running']], array_map(static fn (array $m): array => [$m['student']['last_name'], $m['starts_on'], $m['status']], $result['added']));
        $this->assertSame([], $result['skipped']);
        $this->assertEqualsCanonicalizing(array_column($result['added'], 'id'), array_column($this->audit('teaching_group_membership.created'), 'object_id'));
    }

    public function testSammelhinzufuegenNurAusKlassenDerFachgruppeUndImSchuljahr(): void
    {
        $this->inClass($this->anna, $this->class7c);

        $r = $this->fromClass($this->class7c, '2090-10-01');
        $this->assertSame([422, 'class_not_in_teaching_group'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame('validity_outside_school_year', $this->fromClass($this->class7a, '2091-08-01')['json']['code']);
        $this->assertSame([], $this->ok($this->fromClass($this->class7a, '2090-10-01'), 200)['added'], 'leere Klasse: nichts angelegt, also 200');
        $this->assertSame([], $this->app->teachingGroupMemberships());
    }

    // --- Lesen ---

    public function testMitgliederlisteZuEinemDatumNachNachname(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7b);
        $this->added($this->anna, from: '2090-09-01', until: '2090-12-31');
        $this->added($this->ben, from: '2090-10-01');

        $this->assertSame(['Zander'], $this->names($this->members(on: '2090-09-15')));
        $this->assertSame(['Albers', 'Zander'], $this->names($this->members(on: '2090-12-31')));
        $this->assertSame(['Albers'], $this->names($this->members(on: '2091-07-31')), 'offenes Ende bis Schuljahresende');
        $this->assertSame([], $this->names($this->members(on: '2091-08-01')));

        $r = $this->members(uri: self::DATED, today: '2090-12-31');
        $this->assertSame('2090-12-31', $r['json']['on'], 'ohne Datum heute');
        $this->assertSame(['Albers', 'Zander'], $this->names($r));
    }

    public function testMitgliederlisteNenntDieErstSpaeterBeginnendenGetrennt(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7b);
        $this->added($this->anna, from: '2090-09-01');
        $later = $this->added($this->ben, from: '2091-01-01');

        $r = $this->members(on: '2090-12-01');
        $this->assertSame(['Zander'], $this->names($r), $r['body']);
        $this->assertSame([$later], array_column($r['json']['upcoming'], 'id'));
        $this->assertSame([], $this->ok($this->members(on: '2091-01-01'), 200)['upcoming']);
    }

    public function testFachgruppeUndSchuelerinZugleichSind400(): void
    {
        $r = $this->request('GET', self::URI . '?teaching_group_id=' . $this->group . '&student_id=' . $this->anna);
        $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], $r['body']);
        $r = $this->request('GET', self::URI . '?student_id=');
        $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], $r['body']);
    }

    public function testSammelhinzufuegenOhneNeueMitgliedschaftIst200(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->added($this->anna, from: '2090-09-01');

        $result = $this->ok($this->fromClass($this->class7a, '2090-10-01'), 200);
        $this->assertSame([], $result['added']);
        $this->assertSame([$this->anna], array_column(array_column($result['skipped'], 'student'), 'id'));
    }

    public function testFachgruppenDerSchuelerinDieNeuesteZuerst(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $other = $this->createGroup('Ma 7a Foerder', [$this->class7a]);
        $this->added($this->anna, from: '2090-09-01', until: '2090-12-31');
        $this->added($this->anna, $other, '2091-01-01');

        $list = $this->request('GET', self::DATED . '?student_id=' . $this->anna, null, $this->viewer, self::TODAY)['json']['teaching_group_memberships'];

        $this->assertSame([['Ma 7a Foerder', '2091-01-01', 'upcoming'], ['Ma 7ab', '2090-09-01', 'running']], array_map(static fn (array $m): array => [$m['teaching_group']['name'], $m['starts_on'], $m['status']], $list));
        $this->assertSame([], $this->request('GET', self::URI . '?student_id=' . $this->ben)['json']['teaching_group_memberships']);
    }

    // --- Guards ---

    public function testKlasseMitAktuellenOderKuenftigenMitgliedernLaesstSichNichtAusDerFachgruppeEntfernen(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7b, '2090-09-01', '2090-12-31');
        $this->inClass($this->ben, $this->class7a, '2091-01-01');
        $this->added($this->anna);
        $this->added($this->ben, from: '2090-10-01');

        $r = $this->updateGroupClasses($this->group, [$this->class7b]);
        $this->assertSame([409, 'teaching_group_class_has_members'], [$r['status'], $r['json']['code']], $r['body']);
        $r = $this->updateGroupClasses($this->group, [$this->class7a]);
        $this->assertSame('teaching_group_class_has_members', $r['json']['code'], 'Ben kam am ersten Tag aus 7b, auch wenn er spaeter wechselt');
        $this->assertSame(200, $this->updateGroupClasses($this->group, [$this->class7a, $this->class7b, $this->class7c])['status'], 'Hinzufuegen geht');
        $this->assertSame(200, $this->updateGroupClasses($this->group, [$this->class7a, $this->class7b])['status'], '7c ohne Mitglieder');
    }

    public function testBeendeteMitgliedschaftenHindernDasEntfernenNicht(): void
    {
        // Ein vergangenes Schuljahr: nach der echten Uhr ist alles darin beendet.
        $past = $this->createYear('2020-08-01', '2021-07-31');
        $a = $this->createClass($past, '5a');
        $b = $this->createClass($past, '5b');
        $group = $this->createGroup('Ma 5ab', [$a, $b], $past);
        $this->inClass($this->anna, $a);
        $this->added($this->anna, $group);

        $this->assertSame(200, $this->updateGroupClasses($group, [$b], 'Ma 5ab')['status']);
    }

    public function testFachgruppeMitMitgliedschaftGiltAlsVerknuepft(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $id = $this->added($this->anna, from: '2090-10-01');

        $r = $this->post('/api/teaching-groups/' . $this->group . '/delete');
        $this->assertSame([409, 'teaching_group_linked'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('Fachgruppenmitgliedschaft', $r['json']['error']);
        $this->assertSame(200, $this->post('/api/teaching-groups/' . $this->group . '/archive')['status'], 'nur archivieren');

        $this->ok($this->post(self::URI . '/' . $id . '/delete'), 200);
        $this->ok($this->post('/api/teaching-groups/' . $this->group . '/delete'), 200);
    }

    public function testSchuelerinMitFachgruppenmitgliedschaftLaesstSichNichtLoeschen(): void
    {
        $this->inClass($this->anna, $this->class7a, '2090-10-01');
        $id = $this->added($this->anna, from: '2090-10-01');
        // Nur die Fachgruppenmitgliedschaft soll die Schueler/in halten: die Klassenmitgliedschaft direkt entfernen (ueber die API
        // verhindert das jetzt der Einwand der Fachgruppenmitgliedschaften).
        $this->app->pdo()->exec('DELETE FROM `class_memberships`');

        $r = $this->post('/api/students/' . $this->anna . '/delete');
        $this->assertSame([409, 'student_linked'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertStringContainsString('Fachgruppenmitgliedschaft', $r['json']['error']);
        $this->ok($this->post(self::URI . '/' . $id . '/delete'), 200);
        $this->ok($this->post('/api/students/' . $this->anna . '/delete'), 200);
    }

    public function testSchuljahrAendernDasMitgliedschaftenHerausfallenLiesseIst409(): void
    {
        // Die Klassenmitgliedschaft ist offen und folgt dem Schuljahresende; nur die Fachgruppenmitgliedschaft fiele heraus.
        $this->inClass($this->anna, $this->class7a);
        $this->added($this->anna, from: '2090-09-01', until: '2091-03-31');

        $r = $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-09-01', 'ends_on' => '2091-03-30']);
        $this->assertSame([409, 'school_year_has_teaching_group_memberships'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame(200, $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-09-01', 'ends_on' => '2091-03-31'])['status']);
    }

    public function testSchuljahresendeDasGegolteneTageOffenerMitgliedschaftenKuerzteIstAbgelehnt(): void
    {
        $this->inClass($this->anna, $this->class7a, '2090-09-01', '2091-07-31');
        $this->added($this->anna, from: '2090-10-01');
        $this->app->pdo()->exec('DELETE FROM `class_memberships`'); // direkt: ueber die API verhindert das der Einwand der Fachgruppenmitgliedschaften

        $r = $this->post('/api/school-years/' . $this->year . '/update', ['starts_on' => '2090-09-01', 'ends_on' => '2091-03-31'], null, '2091-06-15');
        $this->assertSame([409, 'school_year_has_teaching_group_memberships'], [$r['status'], $r['json']['code']], $r['body']);
    }

    public function testSchuljahrMitMitgliedschaftenLaesstSichNichtLoeschen(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->added($this->anna, from: '2090-10-01');

        $this->assertSame(409, $this->post('/api/school-years/' . $this->year . '/delete')['status']);
    }

    // --- Austritt (Ticket #75) ---

    /** @return array{status:int, body:string, json:?array} */
    private function leave(string $student, string $lastDay, string $today = self::TODAY): array
    {
        return $this->post('/api/test/dated-students/' . $student . '/leave', ['last_day' => $lastDay], null, $today);
    }

    public function testNachGeplantemAustrittNichtUeberDenStichtagHinaus(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->ok($this->leave($this->anna, '2091-01-31'), 200);

        $r = $this->add($this->anna, uri: self::DATED, today: self::TODAY);
        $this->assertSame([422, 'membership_after_leave'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame(201, $this->add($this->anna, until: '2091-01-31', uri: self::DATED, today: self::TODAY)['status']);
    }

    public function testAusgetretenKeineNeueMitgliedschaft(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->ok($this->leave($this->anna, self::TODAY), 200);

        $r = $this->add($this->anna, from: '2090-12-01', uri: self::DATED, today: '2090-12-01');
        $this->assertSame([409, 'student_inactive'], [$r['status'], $r['json']['code']], $r['body']);
        $this->assertSame(201, $this->add($this->anna, from: '2090-09-01', until: '2090-09-30', uri: self::DATED, today: '2090-12-01')['status'], 'rueckwirkend vor dem Austritt');
    }

    public function testSammelhinzufuegenBeiGeplantemAustrittBisZumStichtag(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $this->ok($this->leave($this->anna, '2091-01-31'), 200);

        $result = $this->ok($this->fromClass($this->class7a, uri: self::DATED, today: self::TODAY));

        $ends = [];
        foreach ($result['added'] as $m) {
            $ends[$m['student']['last_name']] = $m['ends_on'];
        }
        $this->assertSame(['Albers' => null, 'Zander' => '2091-01-31'], $ends);
        $this->assertSame([], $result['skipped']);
    }

    /** Nach einem wirksamen Austritt gehoert die Schueler/in der Klasse nicht mehr an (ihre Mitgliedschaft endete am Stichtag). */
    public function testSammelhinzufuegenNachWirksamemAustrittOhneAusgetretene(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $this->ok($this->leave($this->anna, self::TODAY), 200);

        $result = $this->ok($this->fromClass($this->class7a, on: '2090-12-01', uri: self::DATED, today: '2090-12-01'));

        $this->assertSame(['Albers'], array_map(static fn (array $m): string => $m['student']['last_name'], $result['added']));
        $this->assertSame([], $result['skipped']);
    }

    public function testAustrittBeendetLaufendeUndLoeschtSpaetereFachgruppenmitgliedschaften(): void
    {
        $other = $this->createGroup('Ma 7a Foerder', [$this->class7a]);
        $this->inClass($this->anna, $this->class7a);
        $running = $this->added($this->anna, uri: self::DATED, today: self::TODAY);
        $later = $this->added($this->anna, $other, '2091-03-01', uri: self::DATED, today: self::TODAY);

        $this->ok($this->leave($this->anna, '2091-01-31'), 200);

        $rows = $this->app->teachingGroupMemberships();
        $this->assertSame([[$running, '2091-02-01']], array_map(static fn (array $r): array => [$r['id'], $r['valid_until']], $rows), 'endet am Stichtag, die spaetere ist geloescht');
        $ended = $this->audit('teaching_group_membership.ended');
        $this->assertSame([$running], array_column($ended, 'object_id'));
        $this->assertSame(['teaching_group_id' => $this->group, 'student_id' => $this->anna, 'cause' => 'student.left', 'starts_on' => '2090-09-01', 'ends_on' => '2091-01-31'], json_decode($ended[0]['context'], true));
        $this->assertSame([$later], array_column($this->audit('teaching_group_membership.deleted'), 'object_id'));
    }

    public function testGleichzeitigAustretenUndSammelhinzufuegen(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->inClass($this->ben, $this->class7a);
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($this->admin), 'TEST_TODAY' => self::TODAY];

        $responses = $this->app->requestConcurrently([
            ['POST', self::DATED . '/from-class', $env, ['teaching_group_id' => $this->group, 'class_id' => $this->class7a]],
            ['POST', '/api/test/dated-students/' . $this->anna . '/leave', $env, ['last_day' => '2091-01-31']],
        ]);

        $this->assertSame([201, 200], array_column($responses, 'status'), implode("
", array_column($responses, 'body')));
        foreach ($this->app->teachingGroupMemberships() as $row) {
            if ($row['student_id'] === $this->anna) {
                $this->assertSame('2091-02-01', $row['valid_until'], 'nie ueber den Stichtag hinaus');
            }
        }
    }

    public function testDieMigrationIstWiederholbar(): void
    {
        $this->inClass($this->anna, $this->class7a);
        $this->added($this->anna);

        $this->app->rerunMigrations('0028_teaching_group_memberships.php');

        $this->assertCount(1, $this->app->teachingGroupMemberships());
    }
}
