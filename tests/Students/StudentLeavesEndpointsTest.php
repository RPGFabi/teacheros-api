<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Austritt, Ruecknahme und Rueckkehr (Ticket #75) ueber HTTP gegen php-cgi + Test-DB: POST /api/students/:id/leave, .../withdraw-leave,
 * .../return (`students.manage`), Status und Filter in Liste und Detail. Das Schuljahr liegt 2090/91; "heute" gibt der Test je Request
 * in TEST_TODAY mit (Routen /api/test/dated-students und /api/test/dated-class-memberships). Die Regeln selbst prueft
 * `StudentLeaveRulesTest`.
 */
final class StudentLeavesEndpointsTest extends TestCase
{
    private const URI = '/api/students';
    private const DATED = '/api/test/dated-students';
    private const MEMBERSHIPS = '/api/test/dated-class-memberships';
    private const OBSERVE = '/api/test/observe-students';
    private const TODAY = '2090-11-21';
    private const PREFIX = '75757575-0000-4575-8575-';

    private HttpTestApp $app;
    private string $year;
    private string $class7a;
    private string $class7b;
    private string $anna;
    private string $ben;
    private string $admin;
    private string $viewer;
    private string $manager;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->resetSchoolYears();
        [$this->admin, $this->viewer, $this->manager] = array_map(fn (int $n): string => self::PREFIX . '00000000000' . $n, [1, 2, 3]);
        foreach ([$this->admin => null, $this->viewer => 'students.view', $this->manager => 'students.manage'] as $sub => $permission) {
            $this->app->createAccount($sub, 'active');
            if ($permission !== null) {
                $this->app->grantPermission($sub, $permission);
            }
        }
        $this->app->assignRole($this->admin, 'schuladmin');
        $this->year = $this->ok('POST', '/api/school-years', ['starts_on' => '2090-09-01', 'ends_on' => '2091-07-31'], 201)['school_year']['id'];
        $this->class7a = $this->ok('POST', '/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => '7a'], 201)['class']['id'];
        $this->class7b = $this->ok('POST', '/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => '7b'], 201)['class']['id'];
        $this->anna = $this->ok('POST', self::URI, ['first_name' => 'Anna', 'last_name' => 'Zander'], 201)['student']['id'];
        $this->ben = $this->ok('POST', self::URI, ['first_name' => 'Ben', 'last_name' => 'Albers'], 201)['student']['id'];
    }

    protected function tearDown(): void
    {
        $this->app->resetModules();
    }

    // --- Hilfen ---

    /** @return array{status:int, body:string, json:?array} */
    private function request(string $method, string $uri, ?array $body = null, ?string $sub = null, ?string $today = self::TODAY): array
    {
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub ?? $this->admin)] + ($today === null ? [] : ['TEST_TODAY' => $today]);
        return $this->app->request($method, $uri, $env, $body);
    }

    /** @return array<string,mixed> die JSON-Antwort, nach Pruefung des Status */
    private function ok(string $method, string $uri, ?array $body = null, int $status = 200, ?string $today = self::TODAY): array
    {
        $r = $this->request($method, $uri, $body, null, $today);
        $this->assertSame($status, $r['status'], $r['body']);
        return $r['json'];
    }

    /** @return array{status:int, body:string, json:?array} */
    private function leave(string $student, mixed $lastDay, string $today = self::TODAY, ?string $sub = null): array
    {
        return $this->request('POST', self::DATED . '/' . $student . '/leave', ['last_day' => $lastDay], $sub, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function withdraw(string $student, string $today = self::TODAY): array
    {
        return $this->request('POST', self::DATED . '/' . $student . '/withdraw-leave', [], null, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function return(string $student, mixed $returnsOn, string $today = self::TODAY): array
    {
        return $this->request('POST', self::DATED . '/' . $student . '/return', ['returns_on' => $returnsOn], null, $today);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function addMembership(string $student, string $class, ?string $from = null, ?string $until = null, string $today = self::TODAY): array
    {
        $body = ['class_id' => $class, 'student_id' => $student];
        if ($from !== null) {
            $body['starts_on'] = $from;
        }
        if ($until !== null) {
            $body['ends_on'] = $until;
        }
        return $this->request('POST', self::MEMBERSHIPS, $body, null, $today);
    }

    private function statusOn(string $student, string $today): string
    {
        return $this->ok('GET', self::DATED . '/' . $student, null, 200, $today)['student']['status'];
    }

    private function assertCode(int $status, string $code, array $r): void
    {
        $this->assertSame([$status, $code], [$r['status'], $r['json']['code'] ?? null], $r['body']);
    }

    /** @return array<string,array<string,mixed>> Mitgliedschaften nach Kennung */
    private function memberships(): array
    {
        return array_column($this->app->classMemberships(), null, 'id');
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === $action));
    }

    // --- Rechte und Modul ---

    public function testOhneTokenKommt401OhneManage403(): void
    {
        foreach (['leave', 'withdraw-leave', 'return'] as $action) {
            $this->assertSame(401, $this->app->request('POST', self::URI . '/' . $this->anna . '/' . $action, [], [])['status'], $action);
            $this->assertSame(403, $this->request('POST', self::URI . '/' . $this->anna . '/' . $action, ['last_day' => '2091-01-31'], $this->viewer, null)['status'], $action);
        }
        $this->assertSame(200, $this->request('POST', self::URI . '/' . $this->anna . '/leave', ['last_day' => '2999-01-31'], $this->manager, null)['status']);
        $this->assertSame([], $this->audit('student.returned'));
    }

    public function testModulpruefungLaeuftVorDerRechtepruefung(): void
    {
        $this->app->resetModules();
        foreach (['leave', 'withdraw-leave', 'return'] as $action) {
            $r = $this->request('POST', self::OBSERVE . '/' . $this->anna . '/' . $action, [], $this->viewer, null);
            $this->assertSame([403, 'module_disabled'], [$r['status'], $r['json']['code']], $action);
        }
        $this->assertSame([], $this->app->studentLeaves());
    }

    // --- Austritt ---

    public function testAustrittBeendetLaufendeAmStichtagUndLoeschtSpaeterBeginnende(): void
    {
        $past = self::PREFIX . 'aaaaaaaaaaa1';
        $this->app->insertClassMembership($past, $this->class7b, $this->anna, '2090-09-01', '2090-10-01');
        $running = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna, 'starts_on' => '2090-10-01', 'ends_on' => '2091-02-28'], 201)['class_membership']['id'];
        $future = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7b, 'student_id' => $this->anna, 'starts_on' => '2091-03-01'], 201)['class_membership']['id'];
        $bens = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->ben], 201)['class_membership']['id'];

        $r = $this->leave($this->anna, '2091-01-31');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('active', $r['json']['student']['status'], 'bis zum Stichtag aktiv');
        $this->assertCount(1, $r['json']['leaves']);
        $this->assertSame(['last_day' => '2091-01-31', 'returns_on' => null], array_diff_key($r['json']['leaves'][0], ['id' => 1]));
        $rows = $this->memberships();
        $this->assertSame('2090-10-01', $rows[$past]['valid_until'], 'beendete bleiben');
        $this->assertSame('2091-02-01', $rows[$running]['valid_until'], 'laufende enden am Stichtag');
        $this->assertArrayNotHasKey($future, $rows, 'spaeter beginnende werden geloescht');
        $this->assertNull($rows[$bens]['valid_until'], 'andere Schueler/innen bleiben unberuehrt');

        $this->assertSame('active', $this->statusOn($this->anna, '2091-01-31'));
        $this->assertSame('left', $this->statusOn($this->anna, '2091-02-01'), 'ab dem Folgetag ausgetreten, ohne Job');
    }

    public function testOffeneMitgliedschaftEndetAmStichtagOderAmSchuljahresende(): void
    {
        $open = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna], 201)['class_membership']['id'];
        $openBen = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->ben], 201)['class_membership']['id'];

        $this->assertSame(200, $this->leave($this->anna, self::TODAY)['status'], 'Stichtag heute ist erlaubt');
        $this->assertSame(200, $this->leave($this->ben, '2091-08-15')['status'], 'Stichtag nach dem Schuljahr (Sommerferien)');

        $rows = $this->memberships();
        $this->assertSame('2090-11-22', $rows[$open]['valid_until']);
        $this->assertSame('2091-08-01', $rows[$openBen]['valid_until'], 'festes Ende am Schuljahresende, waechst nicht mit');
    }

    public function testAustrittSchreibtAuditNurMitKennungen(): void
    {
        $running = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna, 'ends_on' => '2091-02-28'], 201)['class_membership']['id'];
        $future = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7b, 'student_id' => $this->anna, 'starts_on' => '2091-03-01'], 201)['class_membership']['id'];

        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        [$left] = $this->audit('student.left');
        $this->assertSame(['student', $this->anna], [$left['object_type'], $left['object_id']]);
        $context = json_decode((string) $left['context'], true);
        $this->assertSame(['leave_id', 'last_day'], array_keys($context));
        $this->assertSame('2091-01-31', $context['last_day']);
        $this->assertStringNotContainsString('Anna', (string) $left['context']);
        $ended = array_values(array_filter($this->audit('class_membership.ended'), static fn (array $e): bool => $e['object_id'] === $running));
        $this->assertCount(1, $ended);
        $this->assertSame('student.left', json_decode((string) $ended[0]['context'], true)['cause']);
        $this->assertSame($future, $this->audit('class_membership.deleted')[0]['object_id']);
    }

    public function testStichtagInDerVergangenheitUngueltigOderUnbekannt(): void
    {
        $this->assertCode(422, 'leave_date_in_past', $this->leave($this->anna, '2090-11-20'));
        $this->assertCode(400, 'invalid_request', $this->leave($this->anna, '31.01.2091'));
        $this->assertCode(400, 'invalid_request', $this->leave($this->anna, null));
        $this->assertCode(404, 'student_not_found', $this->leave(self::PREFIX . 'ffffffffffff', '2091-01-31'));
        $this->assertSame([], $this->app->studentLeaves());
    }

    public function testKeinZweiterAustrittSolangeEinerGeplantOderWirksamIst(): void
    {
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $this->assertCode(409, 'student_leave_planned', $this->leave($this->anna, '2091-03-31'));
        $this->assertCode(409, 'student_already_left', $this->leave($this->anna, '2091-03-31', '2091-02-10'));
        $this->assertCount(1, $this->app->studentLeaves());
    }

    // --- Ruecknahme ---

    public function testRuecknahmeBisZumStichtagMitgliedschaftenBleibenBeendet(): void
    {
        $running = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna], 201)['class_membership']['id'];
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $r = $this->withdraw($this->anna, '2091-01-31');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([], $r['json']['leaves']);
        $this->assertSame('active', $this->statusOn($this->anna, '2091-02-01'));
        $this->assertSame('2091-02-01', $this->memberships()[$running]['valid_until'], 'beendete Mitgliedschaften bleiben beendet');
        [$entry] = $this->audit('student.leave_withdrawn');
        $this->assertSame($this->anna, $entry['object_id']);
        $this->assertSame('2091-01-31', json_decode((string) $entry['context'], true)['last_day']);
    }

    public function testRuecknahmeNachDemStichtagOderOhneAustrittIst409(): void
    {
        $this->assertCode(409, 'student_no_planned_leave', $this->withdraw($this->anna));
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);
        $this->assertCode(409, 'student_already_left', $this->withdraw($this->anna, '2091-02-01'));
        $this->assertCount(1, $this->app->studentLeaves());
    }

    // --- Rueckkehr ---

    public function testRueckkehrMachtAbDemErstenTagWiederAktivOhneMitgliedschaftenWiederzubeleben(): void
    {
        $running = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna], 201)['class_membership']['id'];
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $r = $this->return($this->anna, '2091-02-15', '2091-02-10');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('left', $r['json']['student']['status'], 'bis zum Vortag der Rueckkehr ausgetreten');
        $this->assertSame('2091-02-15', $r['json']['leaves'][0]['returns_on']);
        $this->assertSame('active', $this->statusOn($this->anna, '2091-02-15'));
        $this->assertSame('2091-02-01', $this->memberships()[$running]['valid_until'], 'nicht wiederbelebt');
        [$entry] = $this->audit('student.returned');
        $this->assertSame(['leave_id', 'returns_on'], array_keys(json_decode((string) $entry['context'], true)));
    }

    public function testRueckkehrNurNachWirksamemAustrittUndFruehestensHeute(): void
    {
        $this->assertCode(409, 'student_not_left', $this->return($this->anna, '2091-02-15'));
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);
        $this->assertCode(409, 'student_leave_planned', $this->return($this->anna, '2091-02-15'));
        $this->assertCode(422, 'return_date_in_past', $this->return($this->anna, '2091-02-09', '2091-02-10'));
        $this->assertCode(400, 'invalid_request', $this->return($this->anna, 'morgen', '2091-02-10'));
        $this->assertSame(200, $this->return($this->anna, '2091-02-10', '2091-02-10')['status'], 'heute ist erlaubt');
        $this->assertCode(409, 'student_not_left', $this->return($this->anna, '2091-02-11', '2091-02-10'));
    }

    public function testMehrereAustritteUndRueckkehrenBleibenAlsHistorie(): void
    {
        $this->assertSame(200, $this->leave($this->anna, '2090-12-31')['status']);
        $this->assertSame(200, $this->return($this->anna, '2091-02-01', '2091-01-15')['status']);
        $this->assertCode(422, 'leave_before_return', $this->leave($this->anna, '2091-01-20', '2091-01-15'));
        $this->assertSame(200, $this->leave($this->anna, '2091-05-31', '2091-01-15')['status']);

        $leaves = $this->ok('GET', self::DATED . '/' . $this->anna, null, 200, '2091-06-01')['leaves'];
        $this->assertSame([['2090-12-31', '2091-02-01'], ['2091-05-31', null]], array_map(static fn (array $l): array => [$l['last_day'], $l['returns_on']], $leaves));
        $this->assertSame('left', $this->statusOn($this->anna, '2091-01-15'));
        $this->assertSame('active', $this->statusOn($this->anna, '2091-03-01'));
        $this->assertSame('left', $this->statusOn($this->anna, '2091-06-01'));
    }

    // --- Neue Mitgliedschaften nur an aktiven Tagen ---

    public function testNachGeplantemAustrittNichtUeberDenStichtagHinaus(): void
    {
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $this->assertCode(422, 'membership_after_leave', $this->addMembership($this->anna, $this->class7a));
        $this->assertCode(422, 'membership_after_leave', $this->addMembership($this->anna, $this->class7a, '2091-02-01', '2091-02-28'));
        $this->assertSame(201, $this->addMembership($this->anna, $this->class7a, null, '2091-01-31')['status']);
    }

    public function testAusgetretenNurFuerTageVorDemAustrittUndAbDerRueckkehr(): void
    {
        $this->assertSame(200, $this->leave($this->anna, self::TODAY)['status']);
        $later = '2090-12-01';

        $this->assertCode(409, 'student_inactive', $this->addMembership($this->anna, $this->class7a, null, null, $later));
        $this->assertSame(201, $this->addMembership($this->anna, $this->class7a, '2090-09-01', '2090-09-30', $later)['status'], 'rueckwirkend vor dem Austritt');

        $this->assertSame(200, $this->return($this->anna, '2090-12-10', $later)['status']);
        $this->assertCode(409, 'student_inactive', $this->addMembership($this->anna, $this->class7a, '2090-12-09', null, $later));
        $this->assertSame(201, $this->addMembership($this->anna, $this->class7a, '2090-12-10', null, $later)['status']);
    }

    public function testKlassenwechselNachGeplantemAustrittBleibtImStichtag(): void
    {
        $id = $this->ok('POST', self::MEMBERSHIPS, ['class_id' => $this->class7a, 'student_id' => $this->anna], 201)['class_membership']['id'];
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $r = $this->request('POST', self::MEMBERSHIPS . '/' . $id . '/change', ['class_id' => $this->class7b, 'changes_on' => '2091-01-10']);

        $this->assertSame(201, $r['status'], $r['body']);
        $rows = array_values(array_filter($this->memberships(), fn (array $m): bool => $m['class_id'] === $this->class7b));
        $this->assertSame(['2091-01-10', '2091-02-01'], [$rows[0]['valid_from'], $rows[0]['valid_until']]);
    }

    public function testGleichzeitigAnlegenUndAustretenBleibtImStichtag(): void
    {
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($this->admin), 'TEST_TODAY' => self::TODAY];
        $this->app->requestConcurrently([
            ['POST', self::MEMBERSHIPS, $env, ['class_id' => $this->class7a, 'student_id' => $this->anna]],
            ['POST', self::DATED . '/' . $this->anna . '/leave', $env, ['last_day' => '2091-01-31']],
        ]);

        $this->assertCount(1, $this->app->studentLeaves());
        foreach ($this->app->classMemberships() as $m) {
            $this->assertNotNull($m['valid_until']);
            $this->assertLessThanOrEqual('2091-02-01', $m['valid_until']);
        }
    }

    // --- Liste und Detail ---

    public function testListeFiltertNachStatusStandardAktiv(): void
    {
        $this->assertSame(200, $this->leave($this->anna, self::TODAY)['status']);
        $names = fn (array $json): array => array_map(static fn (array $s): string => $s['first_name'] . ':' . $s['status'], $json['students']);

        $this->assertSame(['Ben:active', 'Anna:active'], $names($this->ok('GET', self::DATED)), 'am Stichtag noch aktiv');
        $tomorrow = '2090-11-22';
        $this->assertSame(['Ben:active'], $names($this->ok('GET', self::DATED, null, 200, $tomorrow)));
        $this->assertSame(['Anna:left'], $names($this->ok('GET', self::DATED . '?status=left', null, 200, $tomorrow)));
        $this->assertSame(1, $this->ok('GET', self::DATED . '?status=left&q=zan', null, 200, $tomorrow)['total']);
        $this->assertSame(['Ben:active', 'Anna:left'], $names($this->ok('GET', self::DATED . '?status=all', null, 200, $tomorrow)));
        $this->assertCode(400, 'invalid_request', $this->request('GET', self::DATED . '?status=gone'));
    }

    public function testSchuelerinMitAustrittAberOhneMitgliedschaftLaesstSichLoeschen(): void
    {
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);

        $this->assertSame(200, $this->request('POST', self::URI . '/' . $this->anna . '/delete', [], null, null)['status']);
        $this->assertSame([], $this->app->studentLeaves());
    }

    public function testDieMigrationIstWiederholbar(): void
    {
        $this->assertSame(200, $this->leave($this->anna, '2091-01-31')['status']);
        $this->app->rerunMigrations('0029_student_leaves.php');
        $this->assertCount(1, $this->app->studentLeaves());
    }
}
