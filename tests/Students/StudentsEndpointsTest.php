<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Schueler/innen anlegen, auflisten, umbenennen und loeschen (Ticket #72) ueber HTTP gegen php-cgi + Test-DB:
 * GET /api/students, GET /api/students/:id (`students.view`), POST /api/students, /:id/update, /:id/delete (`students.manage`).
 */
final class StudentsEndpointsTest extends TestCase
{
    private const ADMIN = '72727272-0000-4727-8727-000000000001';
    private const VIEWER = '72727272-0000-4727-8727-000000000002';
    private const MANAGER = '72727272-0000-4727-8727-000000000003';
    private const NOBODY = '72727272-0000-4727-8727-000000000004';
    private const URI = '/api/students';

    private HttpTestApp $app;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetStudents();
        $this->app->createAccount(self::ADMIN, 'active');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
        $this->app->createAccount(self::VIEWER, 'active');
        $this->app->grantPermission(self::VIEWER, 'students.view');
        $this->app->createAccount(self::MANAGER, 'active');
        $this->app->grantPermission(self::MANAGER, 'students.manage');
        $this->app->createAccount(self::NOBODY, 'active');
    }

    private function headers(string $sub): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub)];
    }

    private function list(string $query = '', string $sub = self::ADMIN, string $uri = self::URI): array
    {
        return $this->app->request('GET', $uri . $query, $this->headers($sub));
    }

    private function create(array $body, string $sub = self::ADMIN, string $uri = self::URI): array
    {
        return $this->app->request('POST', $uri, $this->headers($sub), $body);
    }

    private function post(string $id, string $action, array $body = [], string $sub = self::ADMIN): array
    {
        return $this->app->request('POST', self::URI . '/' . $id . '/' . $action, $this->headers($sub), $body);
    }

    /** Legt eine Schueler/in an und gibt ihre Kennung zurueck. */
    private function make(string $first, string $last, ?string $birthDate = null): string
    {
        $body = ['first_name' => $first, 'last_name' => $last];
        if ($birthDate !== null) {
            $body['birth_date'] = $birthDate;
        }
        $r = $this->create($body);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['student']['id'];
    }

    /** @return list<string> */
    private function names(array $response): array
    {
        return array_map(static fn (array $s): string => $s['last_name'] . ', ' . $s['first_name'], $response['json']['students']);
    }

    /** @return list<array<string,mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === $action));
    }

    // --- Rechte und Modul ---

    public function testKatalogFuehrtBeideRechteInDerGruppeStammdaten(): void
    {
        $r = $this->app->request('GET', '/api/permissions', $this->headers(self::ADMIN));

        $byKey = array_column($r['json']['permissions'], null, 'key');
        $this->assertSame(['key' => 'students.view', 'name' => 'Schüler/innen ansehen', 'group' => 'Stammdaten'], $byKey['students.view']);
        $this->assertSame(['key' => 'students.manage', 'name' => 'Schüler/innen verwalten', 'group' => 'Stammdaten'], $byKey['students.manage']);
    }

    public function testKeineStandardrolleAusserSchuladminHatEinSchuelerRecht(): void
    {
        $roles = $this->app->request('GET', '/api/roles', $this->headers(self::ADMIN))['json']['roles'];

        foreach ($roles as $role) {
            if (in_array($role['key'], ['schuladmin', 'admin'], true)) {
                $this->assertContains('students.view', $role['permissions']);
                $this->assertContains('students.manage', $role['permissions']);
                continue;
            }
            $this->assertNotContains('students.view', $role['permissions'], $role['key']);
            $this->assertNotContains('students.manage', $role['permissions'], $role['key']);
        }
    }

    public function testOhneTokenKommt401(): void
    {
        $this->assertSame(401, $this->app->request('GET', self::URI)['status']);
        $this->assertSame(401, $this->app->request('GET', self::URI . '/x')['status']);
        $this->assertSame(401, $this->app->request('POST', self::URI, [], ['first_name' => 'Anna', 'last_name' => 'Müller'])['status']);
    }

    public function testLesenBrauchtStudentsViewSonst403(): void
    {
        $id = $this->make('Anna', 'Müller');
        foreach ([self::NOBODY, self::MANAGER] as $sub) {
            foreach ([$this->list('', $sub), $this->app->request('GET', self::URI . '/' . $id, $this->headers($sub))] as $r) {
                $this->assertSame(403, $r['status'], $sub);
                $this->assertSame('forbidden', $r['json']['code'], $sub);
            }
        }
        $this->assertSame(200, $this->list('', self::VIEWER)['status']);
        $this->assertSame(200, $this->app->request('GET', self::URI . '/' . $id, $this->headers(self::VIEWER))['status']);
    }

    public function testSchreibenBrauchtStudentsManageSonst403UndNichtsAendertSich(): void
    {
        $id = $this->make('Anna', 'Müller');
        $before = $this->app->persons();
        foreach ([self::NOBODY, self::VIEWER] as $sub) {
            $responses = [
                $this->create(['first_name' => 'Ben', 'last_name' => 'Klein'], $sub),
                $this->post($id, 'update', ['first_name' => 'Ben', 'last_name' => 'Klein'], $sub),
                $this->post($id, 'delete', [], $sub),
            ];
            foreach ($responses as $r) {
                $this->assertSame(403, $r['status'], $sub);
                $this->assertSame('forbidden', $r['json']['code']);
            }
        }
        $this->assertSame($before, $this->app->persons());
        $this->assertSame(201, $this->create(['first_name' => 'Ben', 'last_name' => 'Klein'], self::MANAGER)['status']);
    }

    public function testModulpruefungLaeuftVorDerRechtepruefung(): void
    {
        $this->app->resetModules();
        $probe = '/api/test/observe-students';

        $admin = $this->list('', self::ADMIN, $probe);
        $this->assertSame(403, $admin['status']);
        $this->assertSame('module_disabled', $admin['json']['code']);

        $nobody = $this->create(['first_name' => 'Anna', 'last_name' => 'Müller'], self::NOBODY, $probe);
        $this->assertSame('module_disabled', $nobody['json']['code'], 'der Grund ist das Modul, nicht das fehlende Recht');
        $this->assertSame([], $this->app->persons());

        $this->app->insertEntitlement('observe', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->assertSame('forbidden', $this->list('', self::NOBODY, $probe)['json']['code'], 'eine Freigabe gewaehrt kein Recht');
        $this->assertSame(200, $this->list('', self::ADMIN, $probe)['status']);
    }

    public function testRoutenUnterCoreBrauchenKeineModulfreigabe(): void
    {
        $this->app->resetModules();

        $this->assertSame(200, $this->list()['status']);
    }

    // --- Anlegen ---

    public function testAnlegenLiefert201MitDerSchuelerinUndLegtPersonUndSchuelerschaftAn(): void
    {
        $r = $this->create(['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-05-17']);

        $this->assertSame(201, $r['status'], $r['body']);
        $student = $r['json']['student'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $student['id']);
        $this->assertSame(['id' => $student['id'], 'first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-05-17', 'status' => 'active'], $student);
        $this->assertSame([], $r['json']['possible_duplicates']);
        $this->assertSame([$student['id']], array_column($this->app->persons(), 'id'));
        $this->assertSame([$student['id']], array_column($this->app->studentships(), 'person_id'), 'die Schuelerschaft haengt 1:1 an der Person');
    }

    public function testDasGeburtsdatumIstOptionalUndErscheintDannAlsNull(): void
    {
        $r = $this->create(['first_name' => 'Anna', 'last_name' => 'Müller']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertNull($r['json']['student']['birth_date']);
        $this->assertNull($this->create(['first_name' => 'Ben', 'last_name' => 'Klein', 'birth_date' => null])['json']['student']['birth_date']);
    }

    public function testAnlegenTrimmtUndNormalisiertNamen(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl fehlt');
        }
        $r = $this->create(['first_name' => "\u{00A0}Jo\u{0308}rg ", 'last_name' => "\tMu\u{0308}ller\n"]);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame("J\u{00F6}rg", $r['json']['student']['first_name']);
        $this->assertSame("M\u{00FC}ller", $r['json']['student']['last_name']);
    }

    public function testUngueltigeEingabeIst400UndLegtNichtsAn(): void
    {
        foreach ([
            ['last_name' => 'Müller'],
            ['first_name' => 'Anna'],
            ['first_name' => '  ', 'last_name' => 'Müller'],
            ['first_name' => 'Anna', 'last_name' => str_repeat('x', 61)],
            ['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2999-01-01'],
            ['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-02-30'],
            ['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '17.05.2012'],
        ] as $body) {
            $r = $this->create($body);
            $this->assertSame(400, $r['status'], json_encode($body));
            $this->assertSame('invalid_request', $r['json']['code']);
        }
        $this->assertSame([], $this->app->persons());
        $this->assertSame([], $this->audit('student.created'));
    }

    public function testAnlegenSchreibtAuditEintragNurMitKennung(): void
    {
        $r = $this->create(['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-05-17']);

        $entries = $this->audit('student.created');
        $this->assertCount(1, $entries);
        $this->assertSame('student', $entries[0]['object_type']);
        $this->assertSame($r['json']['student']['id'], $entries[0]['object_id']);
        $this->assertSame(self::ADMIN, $entries[0]['actor_account_id']);
        $this->assertNull($entries[0]['context']);
        $this->assertStringNotContainsString('Anna', json_encode($entries[0], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('2012', json_encode($entries[0], JSON_THROW_ON_ERROR));
    }

    // --- Dublettenhinweis ---

    public function testGleicherNameUndGleichesGeburtsdatumErgebenEinenHinweisKeineAblehnung(): void
    {
        $first = $this->make('Anna', 'Müller', '2012-05-17');

        $r = $this->create(['first_name' => 'ANNA', 'last_name' => 'müller', 'birth_date' => '2012-05-17']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame([$first], $r['json']['possible_duplicates']);
        $this->assertCount(2, $this->app->persons());
    }

    public function testKeinHinweisBeiAnderemGeburtsdatumAnderemNamenOderOhneGeburtsdatum(): void
    {
        $this->make('Anna', 'Müller', '2012-05-17');

        foreach ([
            ['first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-05-18'],
            ['first_name' => 'Anna', 'last_name' => 'Mueller', 'birth_date' => '2012-05-17'],
            ['first_name' => 'Anna', 'last_name' => 'Müller'],
        ] as $body) {
            $r = $this->create($body);
            $this->assertSame(201, $r['status'], $r['body']);
            $this->assertSame([], $r['json']['possible_duplicates'], json_encode($body));
        }
    }

    // --- Liste und Detail ---

    public function testListeIstNachNachnameDannVornameSortiert(): void
    {
        $this->make('Zoe', 'Albers');
        $this->make('Ben', 'Müller');
        $this->make('Anna', 'Müller');
        $this->make('Cem', 'Ärztle');
        $this->make('Dora', 'Zander');

        $r = $this->list();

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['Albers, Zoe', 'Ärztle, Cem', 'Müller, Anna', 'Müller, Ben', 'Zander, Dora'], $this->names($r));
        $this->assertSame(['id', 'first_name', 'last_name', 'birth_date', 'status'], array_keys($r['json']['students'][0]));
    }

    public function testListeIstPaginiert(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $last) {
            $this->make('Max', $last);
        }

        $page1 = $this->list('?per_page=2');
        $page3 = $this->list('?per_page=2&page=3');
        $page4 = $this->list('?per_page=2&page=4');

        $this->assertSame(['A, Max', 'B, Max'], $this->names($page1));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 5], array_intersect_key($page1['json'], array_flip(['page', 'per_page', 'total'])));
        $this->assertSame(['E, Max'], $this->names($page3));
        $this->assertSame(3, $page3['json']['page']);
        $this->assertSame([], $this->names($page4));
        $this->assertSame(5, $page4['json']['total']);
        $this->assertSame(50, $this->list()['json']['per_page'], 'Standard: 50 je Seite');
    }

    public function testUngueltigePaginierungIst400(): void
    {
        foreach (['?page=0', '?page=x', '?per_page=0', '?per_page=201', '?per_page=-1', '?page[]=1'] as $query) {
            $r = $this->list($query);
            $this->assertSame(400, $r['status'], $query);
            $this->assertSame('invalid_request', $r['json']['code'], $query);
        }
    }

    public function testNamenssucheFindetTeileVonVorUndNachnameOhneGrossKleinschreibung(): void
    {
        $this->make('Anna', 'Müller');
        $this->make('Annabelle', 'Schmidt');
        $this->make('Ben', 'Annaberg');
        $this->make('Cem', 'Klein');

        $this->assertSame(['Annaberg, Ben', 'Müller, Anna', 'Schmidt, Annabelle'], $this->names($this->list('?q=ANNA')));
        $this->assertSame(['Müller, Anna'], $this->names($this->list('?q=' . rawurlencode('anna müller'))), 'mehrere Begriffe muessen alle passen');
        $this->assertSame(['Müller, Anna'], $this->names($this->list('?q=' . rawurlencode('Müller Anna'))), 'in beliebiger Reihenfolge');
        $this->assertSame([], $this->names($this->list('?q=nichtda')));
        $this->assertCount(4, $this->list('?q=')['json']['students'], 'eine leere Suche filtert nicht');
    }

    public function testNamenssucheBehandeltJokerzeichenWoertlichUndZaehltTreffer(): void
    {
        $this->make('Anna', 'Müller');
        $this->make('Ben', 'Klein');

        $this->assertSame([], $this->names($this->list('?q=' . rawurlencode('%'))));
        $this->assertSame([], $this->names($this->list('?q=' . rawurlencode('_nna'))));
        $this->assertSame(1, $this->list('?q=ben')['json']['total'], 'total zaehlt die Treffer der Suche');
    }

    public function testDetailZeigtDieSchuelerinUndDenDublettenhinweis(): void
    {
        $a = $this->make('Anna', 'Müller', '2012-05-17');
        $b = $this->make('Anna', 'Müller', '2012-05-17');

        $r = $this->app->request('GET', self::URI . '/' . $a, $this->headers(self::VIEWER));

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['id' => $a, 'first_name' => 'Anna', 'last_name' => 'Müller', 'birth_date' => '2012-05-17', 'status' => 'active'], $r['json']['student']);
        $this->assertSame([$b], $r['json']['possible_duplicates']);
    }

    public function testUnbekannteSchuelerinIst404(): void
    {
        $unknown = '00000000-0000-4000-8000-000000000000';
        foreach ([
            $this->app->request('GET', self::URI . '/' . $unknown, $this->headers(self::ADMIN)),
            $this->post($unknown, 'update', ['first_name' => 'Ben', 'last_name' => 'Klein']),
            $this->post($unknown, 'delete'),
        ] as $r) {
            $this->assertSame(404, $r['status'], $r['body']);
            $this->assertSame('student_not_found', $r['json']['code']);
        }
    }

    // --- Umbenennen ---

    public function testUmbenennenUeberschreibtDenNamenUndBehaeltIdUndGeburtsdatum(): void
    {
        $id = $this->make('Anna', 'Müller', '2012-05-17');

        $r = $this->post($id, 'update', ['first_name' => ' Anna-Lena ', 'last_name' => 'Meier'], self::MANAGER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['id' => $id, 'first_name' => 'Anna-Lena', 'last_name' => 'Meier', 'birth_date' => '2012-05-17', 'status' => 'active'], $r['json']['student']);
        $persons = $this->app->persons();
        $this->assertCount(1, $persons);
        $this->assertSame([$id, 'Anna-Lena', 'Meier'], [$persons[0]['id'], $persons[0]['first_name'], $persons[0]['last_name']]);
        $this->assertSame([$id], array_column($this->app->studentships(), 'person_id'));
    }

    public function testUmbenennenAendertDasGeburtsdatumNichtAuchWennEsImBodySteht(): void
    {
        $id = $this->make('Anna', 'Müller', '2012-05-17');

        $this->post($id, 'update', ['first_name' => 'Anna', 'last_name' => 'Meier', 'birth_date' => '2000-01-01']);

        $this->assertSame('2012-05-17', $this->app->persons()[0]['birth_date']);
    }

    public function testUmbenennenPrueftDenNamenWieBeimAnlegenUndMeldetDubletten(): void
    {
        $id = $this->make('Anna', 'Meier', '2012-05-17');
        $other = $this->make('Anna', 'Müller', '2012-05-17');

        $bad = $this->post($id, 'update', ['first_name' => '', 'last_name' => 'Meier']);
        $this->assertSame(400, $bad['status']);
        $this->assertSame('invalid_request', $bad['json']['code']);
        $this->assertSame(['Meier', 'Müller'], array_column($this->app->persons(), 'last_name'));

        $r = $this->post($id, 'update', ['first_name' => 'Anna', 'last_name' => 'Müller']);
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([$other], $r['json']['possible_duplicates']);
    }

    public function testUmbenennenSchreibtAuditEintragOhneAltenOderNeuenNamen(): void
    {
        $id = $this->make('Anna', 'Müller', '2012-05-17');

        $this->post($id, 'update', ['first_name' => 'Anna', 'last_name' => 'Meier']);

        $entries = $this->audit('student.renamed');
        $this->assertCount(1, $entries);
        $this->assertSame([$id, 'student', self::ADMIN, null], [$entries[0]['object_id'], $entries[0]['object_type'], $entries[0]['actor_account_id'], $entries[0]['context']]);
        $json = json_encode($entries[0], JSON_THROW_ON_ERROR);
        foreach (['Anna', 'Müller', 'Meier', '2012'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    // --- Loeschen ---

    public function testLoeschenEntferntPersonUndSchuelerschaftUndSchreibtAuditEintragNurMitKennung(): void
    {
        $id = $this->make('Anna', 'Müller', '2012-05-17');
        $keep = $this->make('Ben', 'Klein');

        $r = $this->post($id, 'delete', [], self::MANAGER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['deleted' => true, 'id' => $id], $r['json']);
        $this->assertSame([$keep], array_column($this->app->persons(), 'id'));
        $this->assertSame([$keep], array_column($this->app->studentships(), 'person_id'));
        $entries = $this->audit('student.deleted');
        $this->assertCount(1, $entries);
        $this->assertSame([$id, 'student', null], [$entries[0]['object_id'], $entries[0]['object_type'], $entries[0]['context']]);
        $this->assertSame(404, $this->app->request('GET', self::URI . '/' . $id, $this->headers(self::ADMIN))['status']);
    }

    public function testEineVerknuepfteSchuelerinLaesstSichNichtLoeschenUndNichtsAendertSich(): void
    {
        $id = $this->make('Anna', 'Müller');
        $this->app->linkStudent($id);
        $auditBefore = count($this->app->auditLog());

        $r = $this->post($id, 'delete');

        $this->assertSame(409, $r['status'], $r['body']);
        $this->assertSame('student_linked', $r['json']['code']);
        $this->assertStringContainsString('Testverknüpfung', $r['json']['error']);
        $this->assertSame([$id], array_column($this->app->persons(), 'id'));
        $this->assertSame([$id], array_column($this->app->studentships(), 'person_id'));
        $this->assertSame($auditBefore, count($this->app->auditLog()));
    }
}
