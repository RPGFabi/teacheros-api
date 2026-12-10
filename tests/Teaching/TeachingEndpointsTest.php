<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Teaching;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Unterrichtszugang (Ticket #20, ADR 0002 B6) ueber HTTP gegen php-cgi + Test-DB: GET /api/teaching, .../classes/:id/students,
 * .../teaching-groups/:id/students (`teaching.view`, dann die Policy). Das Schuljahr liegt 2090/91; "heute" setzt die Test-Uhr
 * (TEST_TODAY, gleiche Routen unter /api/test/dated-teaching). Zuordnungen und Mitgliedschaften stehen direkt in der Datenbank,
 * damit beliebige Zeitraeume (auch beendete und kuenftige) ohne die Regeln ihrer eigenen Endpunkte moeglich sind.
 */
final class TeachingEndpointsTest extends TestCase
{
    private const URI = '/api/test/dated-teaching';
    private const OBSERVE = '/api/test/observe-teaching';
    private const TODAY = '2090-11-21';
    private const PREFIX = '20202020-0000-4020-8020-';

    private HttpTestApp $app;
    private string $year;
    private string $class7a;
    private string $class7b;
    private string $groupMa;
    private string $groupEn;
    private string $anna;
    private string $ben;
    private string $carl;
    private string $admin;
    private string $teacher;
    private string $colleague;
    private string $withoutRight;
    private int $rows = 0;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->resetSubjects();
        $this->app->resetSchoolYears();
        [$this->admin, $this->teacher, $this->colleague, $this->withoutRight] = array_map(fn (int $n): string => self::PREFIX . '00000000000' . $n, [1, 2, 3, 4]);
        foreach ([$this->admin, $this->teacher, $this->colleague, $this->withoutRight] as $sub) {
            $this->app->createAccount($sub, 'active');
        }
        $this->app->assignRole($this->admin, 'schuladmin');
        $this->app->grantPermission($this->teacher, 'teaching.view');
        $this->app->grantPermission($this->colleague, 'teaching.view');

        $this->year = $this->ok($this->post('/api/school-years', ['starts_on' => '2090-09-01', 'ends_on' => '2091-07-31']))['school_year']['id'];
        $math = $this->ok($this->post('/api/subjects', ['code' => 'Ma', 'name' => 'Mathematik']))['subject']['id'];
        $english = $this->ok($this->post('/api/subjects', ['code' => 'E', 'name' => 'Englisch']))['subject']['id'];
        $this->class7a = $this->createClass('7a');
        $this->class7b = $this->createClass('7b');
        $this->groupMa = $this->createGroup($math, 'Ma 7ab', [$this->class7a, $this->class7b]);
        $this->groupEn = $this->createGroup($english, 'E 7b', [$this->class7b]);
        $this->anna = $this->createStudent('Anna', 'Zander');
        $this->ben = $this->createStudent('Ben', 'Albers');
        $this->carl = $this->createStudent('Carl', 'Meier');
        $this->app->insertClassMembership($this->id(), $this->class7a, $this->anna, '2090-09-01');
        $this->app->insertClassMembership($this->id(), $this->class7a, $this->ben, '2090-09-01');
        $this->app->insertClassMembership($this->id(), $this->class7b, $this->carl, '2090-09-01');
    }

    protected function tearDown(): void
    {
        $this->app->resetModules();
    }

    // --- Hilfen ---

    /** @return array{status:int, body:string, json:?array} */
    private function get(string $path, ?string $sub = null, string $today = self::TODAY, string $uri = self::URI): array
    {
        $env = ['TEST_TODAY' => $today] + ($sub === '' ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub ?? $this->teacher)]);
        return $this->app->request('GET', $uri . $path, $env);
    }

    /** @return array{status:int, body:string, json:?array} */
    private function post(string $uri, array $body): array
    {
        return $this->app->request('POST', $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($this->admin)], $body);
    }

    /** @param array{status:int, body:string, json:?array} $r */
    private function ok(array $r, int $status = 201): array
    {
        $this->assertSame($status, $r['status'], $r['body']);
        return $r['json'];
    }

    private function createClass(string $name): string
    {
        return $this->ok($this->post('/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => $name]))['class']['id'];
    }

    /** @param list<string> $classIds */
    private function createGroup(string $subject, string $name, array $classIds): string
    {
        return $this->ok($this->post('/api/teaching-groups', ['school_year_id' => $this->year, 'subject_id' => $subject, 'name' => $name, 'class_ids' => $classIds]))['teaching_group']['id'];
    }

    private function createStudent(string $first, string $last): string
    {
        return $this->ok($this->post('/api/students', ['first_name' => $first, 'last_name' => $last]))['student']['id'];
    }

    private function id(): string
    {
        return self::PREFIX . sprintf('%012d', 100 + $this->rows++);
    }

    /** Klassenleitung direkt; `$until` ist der erste Tag danach (exklusiv), null = bis Schuljahresende. */
    private function lead(string $account, string $class, string $from = '2090-09-01', ?string $until = null): void
    {
        $this->app->pdo()->prepare('INSERT INTO `class_leaders` (`id`, `class_id`, `account_id`, `valid_from`, `valid_until`) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->id(), $class, $account, $from, $until]);
    }

    /** Lehrkraft-Zuordnung direkt; `$until` exklusiv wie bei {@see lead()}. */
    private function teach(string $account, string $group, string $from = '2090-09-01', ?string $until = null): void
    {
        $this->app->pdo()->prepare('INSERT INTO `teacher_assignments` (`id`, `teaching_group_id`, `account_id`, `valid_from`, `valid_until`) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->id(), $group, $account, $from, $until]);
    }

    private function member(string $student, string $group, string $from = '2090-09-01', ?string $until = null): void
    {
        $this->app->pdo()->prepare('INSERT INTO `teaching_group_memberships` (`id`, `teaching_group_id`, `student_id`, `valid_from`, `valid_until`) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->id(), $group, $student, $from, $until]);
    }

    /** @param array{status:int, body:string, json:?array} $r */
    private function assertNotFound(array $r, string $code): void
    {
        $this->assertSame([404, $code], [$r['status'], $r['json']['code'] ?? null], $r['body']);
    }

    /** @param array{status:int, body:string, json:?array} $r @return list<string> */
    private function names(array $r): array
    {
        $this->assertSame(200, $r['status'], $r['body']);
        return array_map(static fn (array $s): string => $s['first_name'] . ' ' . $s['last_name'], $r['json']['students']);
    }

    // --- Uebersicht ---

    public function testUebersichtZeigtNurHeuteGueltigeZuordnungen(): void
    {
        $this->lead($this->teacher, $this->class7a);
        $this->lead($this->teacher, $this->class7b, '2090-09-01', '2090-11-21');
        $this->teach($this->teacher, $this->groupMa, '2090-09-01', '2091-02-01');
        $this->teach($this->teacher, $this->groupEn, '2090-12-01');
        $this->lead($this->colleague, $this->class7b);

        $r = $this->ok($this->get(''), 200);

        $yearRef = ['id' => $this->year, 'name' => $r['class_leaderships'][0]['class']['school_year']['name']];
        $this->assertSame([
            'on' => self::TODAY,
            'class_leaderships' => [
                ['class' => ['id' => $this->class7a, 'grade_level' => 7, 'name' => '7a', 'archived' => false, 'school_year' => $yearRef], 'starts_on' => '2090-09-01', 'ends_on' => null],
            ],
            'teaching_groups' => [
                [
                    'teaching_group' => [
                        'id' => $this->groupMa,
                        'name' => 'Ma 7ab',
                        'archived' => false,
                        'subject' => ['id' => $r['teaching_groups'][0]['teaching_group']['subject']['id'], 'code' => 'Ma', 'name' => 'Mathematik'],
                        'school_year' => $yearRef,
                        'classes' => [['id' => $this->class7a, 'name' => '7a'], ['id' => $this->class7b, 'name' => '7b']],
                    ],
                    'starts_on' => '2090-09-01',
                    'ends_on' => '2091-01-31',
                ],
            ],
        ], $r, 'beendete (7b) und kuenftige (E 7b) Zuordnungen fehlen, die der Kollegin auch');
        $this->assertSame('2090/91', $yearRef['name']);
    }

    public function testOhneZuordnungLeer(): void
    {
        $this->assertSame(['on' => self::TODAY, 'class_leaderships' => [], 'teaching_groups' => []], $this->ok($this->get(''), 200));
    }

    // --- Zeitpunkt ---

    public function testNachDemEndeIstDerZugriffSofortWeg(): void
    {
        $this->lead($this->teacher, $this->class7a, '2090-09-01', '2090-11-22');
        $this->teach($this->teacher, $this->groupMa, '2090-09-01', '2090-11-22');
        $this->member($this->anna, $this->groupMa);

        $this->assertSame(['Ben Albers', 'Anna Zander'], $this->names($this->get('/classes/' . $this->class7a . '/students')), 'am letzten Tag noch');
        $this->assertSame(['Anna Zander'], $this->names($this->get('/teaching-groups/' . $this->groupMa . '/students')));

        $next = '2090-11-22';
        $this->assertNotFound($this->get('/classes/' . $this->class7a . '/students', today: $next), 'class_not_found');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupMa . '/students', today: $next), 'teaching_group_not_found');
        $this->assertSame([[], []], array_values(array_intersect_key($this->ok($this->get('', today: $next), 200), ['class_leaderships' => 0, 'teaching_groups' => 0])));
    }

    public function testKuenftigeZuordnungGewaehrtNochKeinenZugriff(): void
    {
        $this->lead($this->teacher, $this->class7a, '2090-12-01');
        $this->teach($this->teacher, $this->groupMa, '2090-12-01');

        $this->assertNotFound($this->get('/classes/' . $this->class7a . '/students'), 'class_not_found');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupMa . '/students'), 'teaching_group_not_found');
        $this->assertSame(200, $this->get('/classes/' . $this->class7a . '/students', today: '2090-12-01')['status'], 'ab dem ersten Tag');
        $this->assertSame(200, $this->get('/teaching-groups/' . $this->groupMa . '/students', today: '2090-12-01')['status']);
    }

    public function testOffeneZuordnungEndetMitDemSchuljahr(): void
    {
        $this->lead($this->teacher, $this->class7a);

        $this->assertSame(200, $this->get('/classes/' . $this->class7a . '/students', today: '2091-07-31')['status']);
        $this->assertNotFound($this->get('/classes/' . $this->class7a . '/students', today: '2091-08-01'), 'class_not_found');
        $this->assertSame([], $this->ok($this->get('', today: '2091-08-01'), 200)['class_leaderships']);
    }

    // --- Was eine Zuordnung freigibt ---

    public function testKlasseZeigtIhreHeutigenMitglieder(): void
    {
        $this->lead($this->teacher, $this->class7a);
        $this->app->insertClassMembership($this->id(), $this->class7a, $this->carl, '2090-09-01', '2090-10-01');
        $later = $this->createStudent('Dora', 'Berg');
        $this->app->insertClassMembership($this->id(), $this->class7a, $later, '2090-12-01');

        $r = $this->ok($this->get('/classes/' . $this->class7a . '/students'), 200);

        $class = ['id' => $this->class7a, 'name' => '7a'];
        $this->assertSame([
            'on' => self::TODAY,
            'class' => $class,
            'students' => [
                ['id' => $this->ben, 'first_name' => 'Ben', 'last_name' => 'Albers', 'class' => $class],
                ['id' => $this->anna, 'first_name' => 'Anna', 'last_name' => 'Zander', 'class' => $class],
            ],
        ], $r, 'nur heute: ohne den frueheren (Carl) und den kuenftigen (Dora) Eintrag, ohne Geburtsdatum und Historie');
    }

    public function testFachgruppeZeigtIhreHeutigenMitgliederMitHeutigerKlasse(): void
    {
        $this->teach($this->teacher, $this->groupMa);
        $this->member($this->anna, $this->groupMa);
        $this->member($this->carl, $this->groupMa);
        $this->member($this->ben, $this->groupMa, '2090-09-01', '2090-11-01');
        $outside = $this->createStudent('Emil', 'Kurz');
        $this->member($outside, $this->groupMa);

        $r = $this->ok($this->get('/teaching-groups/' . $this->groupMa . '/students'), 200);

        $this->assertSame([
            'on' => self::TODAY,
            'teaching_group' => ['id' => $this->groupMa, 'name' => 'Ma 7ab'],
            'students' => [
                ['id' => $outside, 'first_name' => 'Emil', 'last_name' => 'Kurz', 'class' => null],
                ['id' => $this->carl, 'first_name' => 'Carl', 'last_name' => 'Meier', 'class' => ['id' => $this->class7b, 'name' => '7b']],
                ['id' => $this->anna, 'first_name' => 'Anna', 'last_name' => 'Zander', 'class' => ['id' => $this->class7a, 'name' => '7a']],
            ],
        ], $r);
    }

    public function testFachgruppeGibtNichtIhreKlassenFreiKlassenleitungNichtDieFachgruppen(): void
    {
        $this->teach($this->teacher, $this->groupMa);
        $this->lead($this->colleague, $this->class7b);

        $this->assertNotFound($this->get('/classes/' . $this->class7a . '/students'), 'class_not_found');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupEn . '/students', $this->colleague), 'teaching_group_not_found');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupMa . '/students', $this->colleague), 'teaching_group_not_found');
    }

    public function testFremdeUndUnbekannteSindGleichNichtGefunden(): void
    {
        $this->lead($this->colleague, $this->class7a);
        $this->teach($this->colleague, $this->groupMa);

        $foreign = $this->get('/classes/' . $this->class7a . '/students');
        $unknown = $this->get('/classes/' . self::PREFIX . '999999999999/students');
        $this->assertNotFound($foreign, 'class_not_found');
        $this->assertSame($unknown['json'], $foreign['json'], 'nicht erkennbar, ob es die Klasse gibt');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupMa . '/students'), 'teaching_group_not_found');
        $this->assertNotFound($this->get('/teaching-groups/nicht-da/students'), 'teaching_group_not_found');
    }

    public function testArchivierteKlasseUndFachgruppeBleibenSichtbarUndSindMarkiert(): void
    {
        $this->lead($this->teacher, $this->class7a);
        $this->teach($this->teacher, $this->groupMa);
        $this->app->pdo()->exec('UPDATE `classes` SET `archived_at` = CURRENT_TIMESTAMP(6)');
        $this->app->pdo()->exec('UPDATE `teaching_groups` SET `archived_at` = CURRENT_TIMESTAMP(6)');

        $r = $this->ok($this->get(''), 200);

        $this->assertTrue($r['class_leaderships'][0]['class']['archived']);
        $this->assertTrue($r['teaching_groups'][0]['teaching_group']['archived']);
        $this->assertSame(200, $this->get('/classes/' . $this->class7a . '/students')['status']);
    }

    // --- Rechte und Policy ---

    public function testWildcardUmgehtDiePolicyNicht(): void
    {
        $this->lead($this->teacher, $this->class7a);
        $this->teach($this->teacher, $this->groupMa);

        $this->assertSame(['on' => self::TODAY, 'class_leaderships' => [], 'teaching_groups' => []], $this->ok($this->get('', $this->admin), 200));
        $this->assertNotFound($this->get('/classes/' . $this->class7a . '/students', $this->admin), 'class_not_found');
        $this->assertNotFound($this->get('/teaching-groups/' . $this->groupMa . '/students', $this->admin), 'teaching_group_not_found');
    }

    public function testOhneRechtKeinZugriffTrotzZuordnung(): void
    {
        $this->lead($this->withoutRight, $this->class7a);
        $this->teach($this->withoutRight, $this->groupMa);

        foreach (['', '/classes/' . $this->class7a . '/students', '/teaching-groups/' . $this->groupMa . '/students'] as $path) {
            $r = $this->get($path, $this->withoutRight);
            $this->assertSame([403, 'forbidden'], [$r['status'], $r['json']['code']], $path);
            $this->assertSame(401, $this->get($path, '')['status'], $path);
        }
    }

    public function testModulfreigabeVorRecht(): void
    {
        $r = $this->get('', $this->withoutRight, uri: self::OBSERVE);
        $this->assertSame([403, 'module_disabled'], [$r['status'], $r['json']['code']]);
        $this->app->insertEntitlement('observe', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->assertSame('forbidden', $this->get('', $this->withoutRight, uri: self::OBSERVE)['json']['code']);
        $this->assertSame(200, $this->get('', uri: self::OBSERVE)['status']);
    }

    public function testDieRolleLehrkraftHatDasRechtAlsVorgabeEinmalig(): void
    {
        $pdo = $this->app->pdo();
        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` = 'teaching.view'");
        $this->app->rerunMigrations('0030_teaching_view_for_teachers.php');

        $roleHas = static fn (): array => $pdo->query("SELECT p.`permission` FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('teaching.view', $roleHas());
        $audit = array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === 'role.updated'));
        $this->assertCount(1, $audit);
        $this->assertSame(['role' => 'lehrkraft', 'name' => 'Lehrkraft', 'added' => 'teaching.view'], json_decode($audit[0]['context'], true));

        $this->app->assignRole($this->withoutRight, 'lehrkraft');
        $this->lead($this->withoutRight, $this->class7a);
        $this->assertSame(200, $this->get('/classes/' . $this->class7a . '/students', $this->withoutRight)['status'], 'Lehrkraft ohne eigenes Einzelrecht');

        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` = 'teaching.view'");
        $this->app->migrate();
        $this->assertNotContains('teaching.view', $roleHas(), 'entzogen bleibt entzogen');
        $pdo->exec("INSERT IGNORE INTO `permission_role_permissions` (`role_id`, `permission`) SELECT `id`, 'teaching.view' FROM `permission_roles` WHERE `role_key` = 'lehrkraft'");
    }
}
