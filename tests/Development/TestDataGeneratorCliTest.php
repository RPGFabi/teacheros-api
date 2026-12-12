<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Development;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Development\TestDataPlan;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;

final class TestDataGeneratorCliTest extends TestCase
{
    private HttpTestApp $app;
    private AuthStub $auth;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->clearFixture();
        $this->auth = AuthStub::start();
    }

    protected function tearDown(): void
    {
        $this->auth->stop();
        $this->clearFixture();
    }

    private function clearFixture(): void
    {
        // Ausschliesslich Testaufbau einer automatisch angelegten teacheros_test_<zufall>-Datenbank.
        $this->app->resetSchoolYears();
        $this->app->resetStudents();
        $this->app->resetSubjects();
        $this->app->resetSchoolSettings();
        $this->app->resetModules();
        $this->app->resetAccounts();
    }

    /** @return array{code:int,out:string,err:string} */
    private function generate(array $arguments = ['--seed=22'], array $env = []): array
    {
        return $this->app->cli('bin/generate-test-data.php', $arguments, array_merge(
            $this->auth->env(), ['TEST_DATA_GENERATOR_ENABLED' => 'true'], $env,
        ));
    }

    public function testErzeugtSchuljahrKlassenMitgliedschaftenLeitungenUndMehrereFachgruppenUeberServices(): void
    {
        $result = $this->generate();
        $this->assertSame(0, $result['code'], $result['out'] . $result['err']);
        $this->assertStringContainsString('Seed 22', $result['out']);
        $this->assertStringContainsString('Erziehungsberechtigte sind Personen ohne Konto, dem Kind zugeordnet', $result['out']);
        $pdo = $this->app->pdo();
        $this->assertSame([[TestDataPlan::STARTS_ON, TestDataPlan::ENDS_ON]], $pdo->query('SELECT starts_on, ends_on FROM school_years')->fetchAll(\PDO::FETCH_NUM));
        $counts = $pdo->query('SELECT c.id, COUNT(m.id) AS members FROM classes c LEFT JOIN class_memberships m ON m.class_id = c.id GROUP BY c.id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $counts);
        foreach ($counts as $class) {
            $this->assertGreaterThanOrEqual(25, (int) $class['members']);
            $this->assertLessThanOrEqual(30, (int) $class['members']);
        }
        $this->assertCount(3, $this->app->subjects());
        $this->assertCount(6, $this->app->teachingGroups());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM class_leaders')->fetchColumn());
        $this->assertSame(6, (int) $pdo->query('SELECT COUNT(*) FROM teacher_assignments')->fetchColumn());
        $students = (int) $pdo->query('SELECT COUNT(*) FROM students')->fetchColumn();
        $this->assertSame($students * 3, (int) $pdo->query('SELECT COUNT(*) FROM teaching_group_memberships')->fetchColumn());

        // Lehrkraefte: jedes Konto gehoert zu einer eigenen Person (#99).
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM accounts WHERE person_id IS NULL')->fetchColumn());
        $this->assertSame(3, (int) $pdo->query('SELECT COUNT(DISTINCT person_id) FROM accounts')->fetchColumn());

        // Erziehungsberechtigte: Personen ohne Schuelerschaft und ohne Konto, je Schueler/in eine oder zwei mit demselben Nachnamen.
        $guardians = $pdo->query('SELECT p.first_name, p.last_name FROM persons p LEFT JOIN students s ON s.person_id = p.id LEFT JOIN accounts a ON a.person_id = p.id WHERE s.person_id IS NULL AND a.id IS NULL')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertGreaterThanOrEqual($students, count($guardians));
        $this->assertLessThanOrEqual($students * 2, count($guardians));
        $studentNames = $pdo->query('SELECT p.last_name FROM persons p JOIN students s ON s.person_id = p.id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertEqualsCanonicalizing(array_unique($studentNames), array_unique(array_column($guardians, 'last_name')));
        $this->assertStringContainsString(count($guardians) . ' Erziehungsberechtigte', $result['out']);
        // Ticket #100: jede erziehungsberechtigte Person ist genau einem Kind zugeordnet, jedes Kind hat eine oder zwei, alle mit
        // erkennbar fiktiven Kontaktdaten.
        $this->assertSame(count($guardians), (int) $pdo->query('SELECT COUNT(*) FROM student_guardians WHERE can_view = 1 AND can_contact = 1 AND valid_until IS NULL')->fetchColumn());
        $this->assertSame(count($guardians), (int) $pdo->query('SELECT COUNT(DISTINCT guardian_id) FROM student_guardians')->fetchColumn());
        $this->assertSame($students, (int) $pdo->query('SELECT COUNT(DISTINCT student_id) FROM student_guardians')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM person_phones WHERE `number` NOT LIKE '030 23125 %'")->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM person_addresses WHERE postal_code <> '00000' OR city <> 'Musterstadt (fiktiv)' OR street NOT LIKE 'Fiktivweg %'")->fetchColumn());
        $this->assertSame(count($guardians), (int) $pdo->query('SELECT COUNT(*) FROM person_addresses')->fetchColumn());

        // Die ueblichen Service-Audits belegen auch Rollenvergabe und saemtliche Zuordnungen.
        $expectedAudit = [
            'account.invited' => 3, 'role.assigned' => 3, 'school_year.created' => 1,
            'person.created' => count($guardians) + 3, 'class.created' => 2, 'subject.created' => 3, 'student.created' => $students,
            'class_membership.created' => $students, 'class_leader.created' => 2,
            'teaching_group.created' => 6, 'teacher_assignment.created' => 6,
            'teaching_group_membership.created' => $students * 3,
            'guardian_link.created' => count($guardians), 'person.contact_updated' => count($guardians),
        ];
        $actual = array_count_values(array_column($this->app->auditLog(), 'action'));
        ksort($expectedAudit);
        ksort($actual);
        $this->assertSame($expectedAudit, $actual);
        foreach ($this->app->auditLog() as $entry) {
            $this->assertSame('cli', $entry['actor_type']);
        }
        $roles = $pdo->query("SELECT r.role_key FROM permission_user_roles ur JOIN permission_roles r ON r.id = ur.role_id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['lehrkraft', 'lehrkraft', 'lehrkraft'], $roles);
        foreach ($pdo->query('SELECT first_name, last_name FROM persons')->fetchAll(\PDO::FETCH_ASSOC) as $person) {
            $this->assertStringStartsWith('Fiktiv-', $person['first_name']);
            $this->assertStringStartsWith('Muster-', $person['last_name']);
        }

        // Der echte HTTP-Client spricht mit dem Stub: Signatur, Code-Einladungen, keine Mail-Adresse.
        $this->assertCount(3, $this->auth->inviteCalls());
        foreach ($this->auth->inviteCalls() as $call) {
            $this->assertTrue($call['signature_valid']);
            $this->assertEmpty($call['body']['email'] ?? null);
            $this->assertStringStartsWith('fiktiv.lehrkraft.', $call['body']['username']);
        }
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM accounts WHERE email IS NOT NULL')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE status <> 'invited' OR mfa_required <> 1")->fetchColumn());
    }

    public function testGleicherSeedErgibtGleichenGespeichertenFachbestandAufLeerenDatenbanken(): void
    {
        $first = $this->generate();
        $this->assertSame(0, $first['code'], $first['err']);
        $snapshot = $this->semanticSnapshot();
        $this->clearFixture();
        $second = $this->generate();
        $this->assertSame(0, $second['code'], $second['err']);
        $this->assertSame($snapshot, $this->semanticSnapshot());
        $this->clearFixture();
        $third = $this->generate(['--seed=23', '--reset']);
        $this->assertSame(0, $third['code'], $third['err']);
        $this->assertNotSame($snapshot, $this->semanticSnapshot());
    }

    public function testWiederholungUndNichtZulaessigerResetVeraendernAuchHistorieUndEinladungenNicht(): void
    {
        $first = $this->generate();
        $this->assertSame(0, $first['code'], $first['err']);
        $snapshot = $this->rawSnapshot();
        foreach ([false, true] as $reset) {
            $result = $this->generate(['--seed=23', ...($reset ? ['--reset'] : [])]);
            $this->assertSame(3, $result['code'], $result['err']);
            $this->assertStringContainsString($reset ? 'test_data_reset_unavailable' : 'test_data_exists', $result['err']);
            $this->assertSame($snapshot, $this->rawSnapshot());
        }
        $this->assertCount(3, $this->auth->inviteCalls(), 'Kein erneutes Einladen bei abgelehntem Lauf.');
    }

    #[DataProvider('existingData')]
    public function testSchonEinEinzelnerDatensatzVerhindertJedenSchreibzugriff(string $sql): void
    {
        $this->app->pdo()->exec($sql);
        $snapshot = $this->rawSnapshot();
        $result = $this->generate();
        $this->assertSame(3, $result['code'], $result['err']);
        $this->assertStringContainsString('test_data_exists', $result['err']);
        $this->assertSame($snapshot, $this->rawSnapshot());
        $this->assertSame([], $this->auth->calls());
    }

    public static function existingData(): iterable
    {
        yield 'Archiviertes Fach' => ["INSERT INTO subjects (id, code, code_key, name, archived_at) VALUES ('22222222-2222-4222-8222-222222222222', 'X', 'x', 'Fiktives Fach', NOW())"];
        yield 'Person ohne Schuelerschaft' => ["INSERT INTO persons (id, first_name, last_name, name_key) VALUES ('22222222-2222-4222-8222-222222222222', 'Fiktiv', 'Muster', 'fiktiv muster')"];
        yield 'Schuleinstellung' => ["INSERT INTO school_settings (setting_key, value) VALUES ('max_teachers_per_teaching_group', 1)"];
        yield 'Modulfreigabe' => ["INSERT INTO module_entitlements (module_id, enabled, valid_from) VALUES ('observe', 1, NOW())"];
        yield 'Eingeladenes Konto' => ["INSERT INTO accounts (public_user_id, status, login_name) VALUES ('22222222-2222-4222-8222-222222222222', 'invited', 'fiktiv.bereits.vorhanden')"];
    }

    public function testParallelerGeneratorWirdVorDemErstenSchreibzugriffAbgelehnt(): void
    {
        $pdo = $this->app->pdo();
        $name = 'teacheros.test_data.' . substr(hash('sha256', $this->app->dbName), 0, 24);
        $pdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$name]);
        try {
            $result = $this->generate();
            $this->assertSame(3, $result['code']);
            $this->assertStringContainsString('test_data_busy', $result['err']);
            $this->assertSame([], $this->auth->calls());
            $this->assertSame([], $this->app->schoolYears());
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    public function testAuthAusfallVorErsterEinladungLaesstDenBestandLeerUndWiederholungIstMoeglich(): void
    {
        $this->auth->script('invite', ['status' => 500]);
        $snapshot = $this->rawSnapshot();
        $result = $this->generate();
        $this->assertSame(4, $result['code'], $result['err']);
        $this->assertStringContainsString('auth_unavailable', $result['err']);
        $this->assertSame($snapshot, $this->rawSnapshot());
        $retry = $this->generate();
        $this->assertSame(0, $retry['code'], $retry['err']);
    }

    public function testFehlerNachErsterEinladungLaesstTeilbestandStehenUndSperrtWiederholung(): void
    {
        $this->auth->script('invite', ['body' => [
            'ok' => true, 'public_user_id' => '22222222-2222-4222-8222-222222222222',
            'created' => true, 'already_active' => false,
        ]]);
        $this->auth->script('invite', ['status' => 500]);
        $result = $this->generate();
        $this->assertSame(4, $result['code'], $result['err']);
        $this->assertStringContainsString('Bereits erzeugte Daten bleiben erhalten', $result['err']);
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
        $this->assertSame([], $this->app->schoolYears());
        $snapshot = $this->rawSnapshot();
        $retry = $this->generate();
        $this->assertSame(3, $retry['code']);
        $this->assertStringContainsString('test_data_exists', $retry['err']);
        $this->assertSame($snapshot, $this->rawSnapshot());
        $this->assertCount(2, $this->auth->inviteCalls());
    }

    /** UUIDs, Zeitpunkte und Sicherheitswerte sind bewusst nicht Teil der Seed-Reproduzierbarkeit. */
    private function semanticSnapshot(): array
    {
        $queries = [
            'SELECT starts_on, ends_on FROM school_years ORDER BY starts_on',
            'SELECT grade_level, name FROM classes ORDER BY name',
            'SELECT code, name FROM subjects ORDER BY code',
            'SELECT first_name, last_name, birth_date FROM persons ORDER BY first_name',
            'SELECT login_name, email, status, mfa_required FROM accounts ORDER BY login_name',
            'SELECT c.name, p.first_name, p.last_name, m.valid_from, m.valid_until FROM class_memberships m JOIN classes c ON c.id = m.class_id JOIN persons p ON p.id = m.student_id ORDER BY c.name, p.first_name',
            'SELECT g.name, s.code, c.name FROM teaching_groups g JOIN subjects s ON s.id = g.subject_id JOIN teaching_group_classes gc ON gc.teaching_group_id = g.id JOIN classes c ON c.id = gc.class_id ORDER BY g.name, c.name',
            'SELECT g.name, p.first_name, m.valid_from, m.valid_until FROM teaching_group_memberships m JOIN teaching_groups g ON g.id = m.teaching_group_id JOIN persons p ON p.id = m.student_id ORDER BY g.name, p.first_name',
            'SELECT c.name, a.login_name, l.valid_from, l.valid_until FROM class_leaders l JOIN classes c ON c.id = l.class_id JOIN accounts a ON a.public_user_id = l.account_id ORDER BY c.name, a.login_name',
            'SELECT g.name, a.login_name, t.valid_from, t.valid_until FROM teacher_assignments t JOIN teaching_groups g ON g.id = t.teaching_group_id JOIN accounts a ON a.public_user_id = t.account_id ORDER BY g.name, a.login_name',
            'SELECT s.first_name, p.first_name, g.relationship, g.can_view, g.can_contact, g.valid_from, g.valid_until FROM student_guardians g JOIN persons s ON s.id = g.student_id JOIN persons p ON p.id = g.guardian_id ORDER BY p.first_name',
            'SELECT p.first_name, f.label, f.number, a.street, a.postal_code, a.city FROM persons p JOIN person_phones f ON f.person_id = p.id JOIN person_addresses a ON a.person_id = p.id ORDER BY p.first_name',
        ];
        return array_map(fn (string $sql): array => $this->app->pdo()->query($sql)->fetchAll(\PDO::FETCH_NUM), $queries);
    }

    private function rawSnapshot(): array
    {
        $snapshot = [];
        foreach (['accounts', 'persons', 'students', 'school_years', 'classes', 'subjects', 'teaching_groups',
            'teaching_group_classes', 'class_memberships', 'teaching_group_memberships', 'class_leaders', 'teacher_assignments',
            'school_settings', 'module_entitlements', 'student_guardians', 'person_phones', 'person_addresses', 'permission_user_roles', 'permission_user_overrides', 'audit_log'] as $table) {
            $rows = $this->app->pdo()->query("SELECT * FROM $table")->fetchAll(\PDO::FETCH_ASSOC);
            sort($rows);
            $snapshot[$table] = $rows;
        }
        return $snapshot;
    }
}
