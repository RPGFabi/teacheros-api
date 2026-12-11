<?php

declare(strict_types=1);

namespace TeacherOS\Tests\StudentImports;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Schuelerimport aus CSV (Ticket #21) ueber HTTP gegen php-cgi + Test-DB: POST /api/students/imports/inspect, /preview und
 * /:id/commit (`students.view` und `students.manage`). "Heute" ist ein fester Tag im Schuljahr 2090/91 (TEST_TODAY, dieselben
 * Routen unter /api/test/dated-student-imports). Alle Namen sind erfunden.
 */
final class StudentImportsEndpointsTest extends TestCase
{
    private const URI = '/api/students/imports';
    private const DATED = '/api/test/dated-student-imports';
    private const TODAY = '2090-11-21';
    private const ADMIN = '21212121-0000-4212-8212-000000000001';
    private const VIEWER = '21212121-0000-4212-8212-000000000002';
    private const MANAGER = '21212121-0000-4212-8212-000000000003';
    private const CLERK = '21212121-0000-4212-8212-000000000004';
    private const MAPPING = ['first_name' => 0, 'last_name' => 1, 'birth_date' => 2, 'class' => 3];
    private const HEADER = "Vorname;Nachname;Geburtsdatum;Klasse\n";

    private HttpTestApp $app;
    private string $year;
    private string $class7a;
    private string $class7b;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->resetSchoolYears();
        foreach ([self::ADMIN => [], self::VIEWER => ['students.view'], self::MANAGER => ['students.manage'], self::CLERK => ['students.view', 'students.manage']] as $sub => $permissions) {
            $this->app->createAccount($sub, 'active');
            foreach ($permissions as $permission) {
                $this->app->grantPermission($sub, $permission);
            }
        }
        $this->app->assignRole(self::ADMIN, 'schuladmin');
        $this->year = $this->ok($this->post('/api/school-years', ['starts_on' => '2090-09-01', 'ends_on' => '2091-07-31']), 201)['school_year']['id'];
        $this->class7a = $this->createClass('7a');
        $this->class7b = $this->createClass('7b');
    }

    protected function tearDown(): void
    {
        $this->app->resetModules();
    }

    // --- Hilfen ---

    /** @return array{status:int, body:string, json:?array} */
    private function post(string $uri, array $body = [], string $sub = self::ADMIN): array
    {
        return $this->app->request('POST', $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub), 'TEST_TODAY' => self::TODAY], $body);
    }

    /** @param array{status:int, body:string, json:?array} $r */
    private function ok(array $r, int $status = 200): array
    {
        $this->assertSame($status, $r['status'], $r['body']);
        return $r['json'];
    }

    private function refused(int $status, string $code, array $r): void
    {
        $this->assertSame([$status, $code], [$r['status'], $r['json']['code'] ?? null], $r['body']);
    }

    private function createClass(string $name): string
    {
        return $this->ok($this->post('/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => $name]), 201)['class']['id'];
    }

    private function createStudent(string $first, string $last, ?string $birthDate = null): string
    {
        $body = ['first_name' => $first, 'last_name' => $last] + ($birthDate === null ? [] : ['birth_date' => $birthDate]);
        return $this->ok($this->post('/api/test/dated-students', $body), 201)['student']['id'];
    }

    private function body(string $rows, array $extra = []): array
    {
        return $extra + ['content' => self::HEADER . $rows, 'mapping' => self::MAPPING, 'school_year_id' => $this->year];
    }

    private function preview(array $body): array
    {
        return $this->ok($this->post(self::DATED . '/preview', $body));
    }

    private function commit(string $id, array $body, array $decisions = []): array
    {
        return $this->post(self::DATED . '/' . $id . '/commit', $body + ($decisions === [] ? [] : ['decisions' => $decisions]));
    }

    /** Probelauf und Uebernahme; gibt die Anzahlen zurueck. */
    private function import(string $rows, array $decisions = [], array $extra = []): array
    {
        $body = $this->body($rows, $extra);
        $result = $this->ok($this->commit($this->preview($body)['import']['id'], $body, $decisions))['import'];
        unset($result['id']);
        return $result;
    }

    /** @return list<string> */
    private function statuses(array $preview): array
    {
        return array_column($preview['rows'], 'status');
    }

    /** @return list<array{string,string,string,?string}> Nachname, Klasse, erster Tag, Obergrenze */
    private function memberships(): array
    {
        $names = array_column($this->app->persons(), 'last_name', 'id');
        $classes = [$this->class7a => '7a', $this->class7b => '7b'];
        $rows = array_map(static fn (array $m): array => [$names[$m['student_id']], $classes[$m['class_id']], $m['valid_from'], $m['valid_until']], $this->app->classMemberships());
        sort($rows);
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === $action));
    }

    // --- Rechte und Modul ---

    public function testBrauchtAnmeldungUndBeideRechte(): void
    {
        $body = $this->body("Anna;Muster;;7a\n");
        foreach (['/inspect', '/preview', '/x/commit'] as $path) {
            $this->assertSame(401, $this->app->request('POST', self::URI . $path, [], $body)['status']);
            $this->refused(403, 'forbidden', $this->post(self::URI . $path, $body, self::VIEWER));
            $this->refused(403, 'forbidden', $this->post(self::URI . $path, $body, self::MANAGER));
        }
        $this->ok($this->post(self::URI . '/preview', $body, self::CLERK));
    }

    public function testModulpruefungKommtVorDenRechten(): void
    {
        $this->refused(403, 'module_disabled', $this->post('/api/test/observe-student-imports/preview', [], self::VIEWER));
    }

    // --- Spalten ---

    public function testInspectNenntSpaltenVorschlagUndSchuljahre(): void
    {
        $r = $this->ok($this->post(self::URI . '/inspect', ['content' => self::HEADER . "Anna;Muster;;7a\n"], self::CLERK));

        $this->assertSame(['Vorname', 'Nachname', 'Geburtsdatum', 'Klasse'], $r['columns']);
        $this->assertSame(1, $r['row_count']);
        $this->assertSame(self::MAPPING, $r['suggested_mapping']);
        $this->assertSame([$this->year], array_column($r['school_years'], 'id'));
    }

    // --- Probelauf ---

    public function testProbelaufZeigtJedenStatusUndAendertNichts(): void
    {
        $this->createStudent('Anna', 'Gleich', '2078-01-02');
        $wechsel = $this->createStudent('Ben', 'Wechsel', '2078-01-03');
        $this->app->insertClassMembership('21000000-0000-4000-8000-000000000001', $this->class7a, $wechsel, '2090-09-01');
        $verdacht = $this->createStudent('Cem', 'Verdacht');
        $before = [$this->app->persons(), $this->app->classMemberships(), count($this->app->auditLog())];

        $r = $this->preview($this->body(implode("\n", [
            'Dora;Neu;04.01.2078;7a',
            'ben;WECHSEL;03.01.2078;7B',
            'Anna;Gleich;02.01.2078;',
            'Cem;Verdacht;05.01.2078;',
            'Emil;Fehler;31.02.2078;',
            'Fina;Fehler;;9z',
        ])));

        $this->assertSame(['new', 'changed', 'unchanged', 'duplicate', 'error', 'error'], $this->statuses($r));
        $this->assertSame([2, 3, 4, 5, 6, 7], array_column($r['rows'], 'line'));
        $this->assertFalse($r['import']['already_imported']);
        $this->assertSame([['type' => 'class_changed', 'from' => '7a', 'to' => '7b', 'on' => self::TODAY]], $r['rows'][1]['changes']);
        $this->assertSame($wechsel, $r['rows'][1]['student_id']);
        $this->assertSame([$verdacht], array_column($r['rows'][3]['candidates'], 'id'));
        $this->assertSame([['type' => 'birth_date_added', 'to' => '2078-01-05']], $r['rows'][3]['candidates'][0]['changes']);
        $this->assertStringContainsString('9z', $r['rows'][5]['message']);
        $this->assertSame($before, [$this->app->persons(), $this->app->classMemberships(), count($this->app->auditLog())]);
    }

    public function testProbelaufPrueftDieRegelnDerMitgliedschaft(): void
    {
        $anna = $this->createStudent('Anna', 'Ausgetreten', '2078-01-02');
        $this->app->insertStudentLeave('21000000-0000-4000-8000-000000000002', $anna, '2090-10-01');

        $r = $this->preview($this->body("Anna;Ausgetreten;02.01.2078;7a\nBen;Neu;;7a\n"));

        $this->assertSame(['error', 'new'], $this->statuses($r));
        $this->assertNotNull($r['rows'][0]['message']);
    }

    public function testProbelaufSpeichertKeineInhalte(): void
    {
        $this->preview($this->body("Anna;Muster;02.01.2078;7a\n"));

        $row = $this->app->pdo()->query('SELECT * FROM `student_imports`')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['id', 'file_hash', 'plan_hash', 'created_at', 'committed_at', 'created_count', 'changed_count', 'unchanged_count', 'skipped_count'], array_keys($row));
        $this->assertStringNotContainsString('Muster', implode(' ', array_map('strval', $row)));
    }

    public function testUngueltigeAngaben(): void
    {
        $row = "Anna;Muster;;7a\n";
        $this->refused(400, 'invalid_request', $this->post(self::DATED . '/preview', []));
        $this->refused(400, 'invalid_request', $this->post(self::DATED . '/preview', ['mapping' => null] + $this->body($row)));
        $this->refused(400, 'invalid_request', $this->post(self::DATED . '/preview', ['school_year_id' => null] + $this->body($row)));
        $this->refused(404, 'school_year_not_found', $this->post(self::DATED . '/preview', ['school_year_id' => 'x'] + $this->body($row)));
        $this->refused(422, 'validity_outside_school_year', $this->post(self::DATED . '/preview', $this->body($row, ['starts_on' => '2090-01-01'])));
        $this->refused(422, 'change_date_in_past', $this->post(self::DATED . '/preview', $this->body($row, ['changes_on' => '2090-11-20'])));
    }

    // --- Uebernahme ---

    public function testUebernahmeLegtAnWechseltUndLaesstFehlendeInRuhe(): void
    {
        $ben = $this->createStudent('Ben', 'Wechsel', '2078-01-03');
        $this->app->insertClassMembership('21000000-0000-4000-8000-000000000001', $this->class7a, $ben, '2090-09-01');
        $fehlt = $this->createStudent('Gina', 'Fehlt', '2078-01-06');
        $this->app->insertClassMembership('21000000-0000-4000-8000-000000000003', $this->class7a, $fehlt, '2090-09-01');

        $counts = $this->import("Dora;Neu;04.01.2078;7a\nBen;Wechsel;03.01.2078;7b\nEmil;Ohneklasse;;\n");

        $this->assertSame(['created' => 2, 'changed' => 1, 'unchanged' => 0, 'skipped' => 0], $counts);
        $this->assertSame([
            ['Fehlt', '7a', '2090-09-01', null],
            ['Neu', '7a', '2090-09-01', null],
            ['Wechsel', '7a', '2090-09-01', self::TODAY],
            ['Wechsel', '7b', self::TODAY, null],
        ], $this->memberships());
        $this->assertCount(4, $this->app->persons());
        $this->assertSame([], $this->app->studentLeaves());
    }

    public function testErneuterImportDerselbenDateiErzeugtKeineDuplikate(): void
    {
        $rows = "Dora;Neu;04.01.2078;7a\nEmil;Neu;05.01.2078;7b\n";
        $this->import($rows);
        $before = [$this->app->persons(), $this->app->classMemberships()];

        $again = $this->preview($this->body($rows));

        $this->assertTrue($again['import']['already_imported']);
        $this->assertSame(['unchanged', 'unchanged'], $this->statuses($again));
        $this->assertSame(['created' => 0, 'changed' => 0, 'unchanged' => 2, 'skipped' => 0], $this->import($rows));
        $this->assertSame($before, [$this->app->persons(), $this->app->classMemberships()]);
    }

    public function testErneuterImportOhneGeburtsdatumBrauchtEineEntscheidung(): void
    {
        $this->import("Dora;Neu;;7a\n");
        $body = $this->body("Dora;Neu;;7a\n");
        $again = $this->preview($body);

        $this->assertSame(['duplicate'], $this->statuses($again));
        $this->refused(409, 'import_unresolved', $this->commit($again['import']['id'], $body));
        $this->assertCount(1, $this->app->persons());
    }

    public function testDieselbeUebernahmeZweimalAendertNichtsMehr(): void
    {
        $body = $this->body("Dora;Neu;;7a\n");
        $id = $this->preview($body)['import']['id'];
        $first = $this->ok($this->commit($id, $body));

        $this->assertSame($first, $this->ok($this->commit($id, $body)));
        $this->assertCount(1, $this->app->persons());
        $this->assertCount(1, $this->audit('student_import.committed'));
    }

    public function testGleichzeitigeUebernahmenLegenNurEinmalAn(): void
    {
        $body = $this->body("Dora;Neu;04.01.2078;7a\nEmil;Neu;05.01.2078;7a\n");
        $ids = [$this->preview($body)['import']['id'], $this->preview($body)['import']['id']];
        $env = ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access(self::ADMIN), 'TEST_TODAY' => self::TODAY];

        $responses = $this->app->requestConcurrently(array_map(static fn (string $id): array => ['POST', self::DATED . '/' . $id . '/commit', $env, $body], $ids));

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses, implode("\n", array_column($responses, 'body')));
        $this->assertCount(2, $this->app->persons());
    }

    public function testEntscheidungenBeiDublettenverdacht(): void
    {
        $cem = $this->createStudent('Cem', 'Verdacht');
        $rows = "Cem;Verdacht;05.01.2078;7a\nDora;Doppelt;04.01.2078;\nDora;Doppelt;04.01.2078;\nEmil;Fehler;gestern;\n";
        $body = $this->body($rows);
        $preview = $this->preview($body);
        $this->assertSame(['duplicate', 'new', 'duplicate', 'error'], $this->statuses($preview));
        $id = $preview['import']['id'];

        $this->refused(409, 'import_unresolved', $this->commit($id, $body, [2 => $cem, 4 => 'create']));
        foreach ([[2 => 'x'], [3 => 'create'], [5 => 'create'], [99 => 'skip']] as $wrong) {
            $this->refused(400, 'invalid_request', $this->commit($id, $body, $wrong + [2 => $cem, 4 => 'skip', 5 => 'skip']));
        }
        $this->assertCount(1, $this->app->persons());

        $counts = $this->ok($this->commit($id, $body, [2 => $cem, 4 => 'create', 5 => 'skip']))['import'];
        $this->assertSame([2, 1, 0, 1], [$counts['created'], $counts['changed'], $counts['unchanged'], $counts['skipped']]);
        $persons = array_column($this->app->persons(), null, 'id');
        $this->assertCount(3, $persons);
        $this->assertSame('2078-01-05', $persons[$cem]['birth_date']);
        $this->assertSame([['Verdacht', '7a', '2090-09-01', null]], $this->memberships());
        // Das nachgetragene Geburtsdatum macht die Zuordnung beim naechsten Mal eindeutig.
        $this->assertSame('unchanged', $this->preview($body)['rows'][0]['status']);
    }

    public function testZweiZeilenFuerDieselbeSchuelerInWerdenAbgelehnt(): void
    {
        $cem = $this->createStudent('Cem', 'Verdacht');
        $body = $this->body("Cem;Verdacht;;7a\nCem;Verdacht;;7b\n");
        $id = $this->preview($body)['import']['id'];

        $this->refused(400, 'invalid_request', $this->commit($id, $body, [2 => $cem, 3 => $cem]));
        $this->assertSame([], $this->memberships());
    }

    public function testGleicherNameMitAnderemGeburtsdatumIstEineAnderePerson(): void
    {
        $first = $this->createStudent('Anna', 'Muster', '2078-01-02');

        $this->assertSame(1, $this->import("Anna;Muster;03.01.2078;\n")['created']);
        $ids = array_column($this->app->persons(), 'id');
        $this->assertCount(2, $ids);
        $this->assertContains($first, $ids);
    }

    public function testEineScheiterndeZeileVerhindertDenGanzenImport(): void
    {
        $anna = $this->createStudent('Anna', 'Ausgetreten', '2078-01-02');
        $this->app->insertStudentLeave('21000000-0000-4000-8000-000000000002', $anna, '2090-10-01');
        $body = $this->body("Ben;Neu;04.01.2078;7a\nAnna;Ausgetreten;02.01.2078;7a\n");
        $id = $this->preview($body)['import']['id'];
        $audits = count($this->app->auditLog());

        $r = $this->commit($id, $body);

        $this->refused(409, 'import_rows_failed', $r);
        $this->assertStringContainsString('Zeile 3', $r['json']['error']);
        $this->assertCount(1, $this->app->persons());
        $this->assertSame([], $this->app->classMemberships());
        $this->assertCount($audits, $this->app->auditLog());
        // Ohne die Zeile geht es mit demselben Probelauf.
        $this->assertSame(1, $this->ok($this->commit($id, $body, [3 => 'skip']))['import']['created']);
    }

    public function testGeaenderterBestandOderAndereAngabenVerlangenEinenNeuenProbelauf(): void
    {
        $body = $this->body("Dora;Neu;04.01.2078;7a\n");
        $id = $this->preview($body)['import']['id'];

        $this->refused(409, 'import_outdated', $this->commit($id, ['starts_on' => '2090-10-01'] + $body));
        $this->refused(409, 'import_file_changed', $this->commit($id, $this->body("Dora;Anders;04.01.2078;7a\n")));
        $this->refused(404, 'student_import_not_found', $this->commit('21000000-0000-4000-8000-000000000009', $body));
        $this->createStudent('Dora', 'Neu', '2078-01-04');
        $this->refused(409, 'import_outdated', $this->commit($id, $body));
        $this->assertCount(1, $this->app->persons());
    }

    public function testOhneKlassenspalteOhneSchuljahr(): void
    {
        $body = ['content' => "Name,Vorname\nMuster,Anna\n", 'mapping' => ['first_name' => 1, 'last_name' => 0]];

        $counts = $this->ok($this->commit($this->preview($body)['import']['id'], $body))['import'];

        $this->assertSame(1, $counts['created']);
        $this->assertSame(['Anna', 'Muster', null], array_values(array_intersect_key($this->app->persons()[0], array_flip(['first_name', 'last_name', 'birth_date']))));
    }

    public function testBeginnUndStichtagKommenAusDerEingabe(): void
    {
        $ben = $this->createStudent('Ben', 'Wechsel', '2078-01-03');
        $this->app->insertClassMembership('21000000-0000-4000-8000-000000000001', $this->class7a, $ben, '2090-09-01');

        $this->import("Dora;Neu;;7a\nBen;Wechsel;03.01.2078;7b\n", [], ['starts_on' => '2090-11-01', 'changes_on' => '2090-12-01']);

        $this->assertSame([
            ['Neu', '7a', '2090-11-01', null],
            ['Wechsel', '7a', '2090-09-01', '2090-12-01'],
            ['Wechsel', '7b', '2090-12-01', null],
        ], $this->memberships());
    }

    public function testArchivierteKlasseIstEinFehler(): void
    {
        $this->ok($this->post('/api/classes/' . $this->class7b . '/archive'));

        $this->assertSame(['error'], $this->statuses($this->preview($this->body("Dora;Neu;;7b\n"))));
    }

    public function testAuditHatEinenEintragJeImportOhneInhalte(): void
    {
        $this->import("Dora;Neuling;04.01.2078;7a\nEmil;Neuling;;\n");

        $entries = $this->audit('student_import.committed');
        $this->assertCount(1, $entries);
        $this->assertSame('student_import', $entries[0]['object_type']);
        $this->assertSame(self::ADMIN, $entries[0]['actor_account_id']);
        $this->assertSame(
            ['school_year_id' => $this->year, 'created' => 2, 'changed' => 0, 'unchanged' => 0, 'skipped' => 0],
            json_decode($entries[0]['context'], true),
        );
        $this->assertCount(2, $this->audit('student.created'));
        $all = json_encode($this->app->auditLog(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Neuling', $all);
        $this->assertStringNotContainsString('2078-01-04', $all);
    }
}
