<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Development;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Development\TestDataPlan;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

final class TestDataGeneratorCliTest extends TestCase
{
    private const PASSWORD = 'Synthetic-Test-Password-140!';
    private HttpTestApp $app;
    private AuthStub $auth;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->clearFixture();
        $this->auth = AuthStub::start(developmentAccounts: true);
    }

    protected function tearDown(): void
    {
        $this->auth->stop();
        $this->clearFixture();
    }

    private function clearFixture(): void
    {
        $this->app->resetInventory();
        $this->app->resetSchoolYears();
        $this->app->resetStudents();
        $this->app->resetSubjects();
        $this->app->resetSchoolSettings();
        $this->app->resetModules();
        $this->app->resetAccounts();
    }

    private function generate(array $arguments = ['--seed=22'], array $env = [], bool $setup = false): array
    {
        return $this->app->cli('tests/Support/test-data-command.php', $setup ? ['--mode=seed'] : $arguments,
            array_merge($this->auth->env(), ['TEST_DATA_GENERATOR_ENABLED' => 'true', 'TEST_DATA_PASSWORD' => self::PASSWORD], $env,
                ['TEST_DATA_COMMAND_ENTRY' => $setup ? 'setup/run.php' : 'bin/generate-test-data.php',
                    'TEST_DATA_COMMAND_ENV' => json_encode($env, JSON_THROW_ON_ERROR)]));
    }

    public function testSeedEinstiegErzeugtDieVollstaendigeEntwicklungsschuleUndLehntBestandOhneAenderungAb(): void
    {
        $result = $this->generate(setup: true);
        $this->assertSame(0, $result['code'], $result['out'] . $result['err']);
        $pdo = $this->app->pdo();
        $this->assertSame(array_map('array_values', TestDataPlan::YEARS), $pdo->query('SELECT starts_on, ends_on FROM school_years ORDER BY starts_on')->fetchAll(\PDO::FETCH_NUM));
        $classes = $pdo->query('SELECT c.id, c.grade_level, COUNT(m.id) AS members FROM classes c LEFT JOIN class_memberships m ON m.class_id=c.id GROUP BY c.id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(24, $classes);
        foreach ($classes as $class) {
            $this->assertGreaterThanOrEqual(20, (int) $class['members']);
            $this->assertLessThanOrEqual(30, (int) $class['members']);
        }
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM (SELECT school_year_id,grade_level,COUNT(*) n FROM classes GROUP BY school_year_id,grade_level HAVING n<>2) x')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM (SELECT c.id,COUNT(l.id) n FROM classes c LEFT JOIN class_leaders l ON l.class_id=c.id GROUP BY c.id HAVING n<1 OR n>2) x')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM (SELECT c.school_year_id,l.account_id,COUNT(*) n FROM class_leaders l JOIN classes c ON c.id=l.class_id GROUP BY c.school_year_id,l.account_id HAVING n>1) x')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE status<>'active' OR email IS NOT NULL")->fetchColumn());
        $this->assertSame(43, (int) $pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
        $this->assertSame(42, (int) $pdo->query('SELECT COUNT(DISTINCT person_id) FROM accounts')->fetchColumn());
        $roleCounts = $pdo->query('SELECT r.role_key,COUNT(*) n FROM permission_user_roles ur JOIN permission_roles r ON r.id=ur.role_id GROUP BY r.role_key')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(40, (int) $roleCounts['lehrkraft']);
        $this->assertSame(2, (int) $roleCounts['schulleitung']);
        $this->assertSame(2, (int) $roleCounts['sekretariat']);
        $this->assertSame(1, (int) $roleCounts['schuladmin']);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM accounts WHERE mfa_required<>1')->fetchColumn());
        $students = (int) $pdo->query('SELECT COUNT(*) FROM students')->fetchColumn();
        $this->assertSame(count(TestDataPlan::fromSeed(22)->students), $students);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM (SELECT student_id,COUNT(*) n FROM student_guardians GROUP BY student_id HAVING n<1 OR n>2) x')->fetchColumn());
        $this->assertSame($students, (int) $pdo->query('SELECT COUNT(DISTINCT student_id) FROM student_guardians')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM person_addresses WHERE postal_code<>'00000' OR city<>'Musterstadt (fiktiv)'")->fetchColumn());
        // Historie und Versetzung: dieselbe Person, naechste Stufe, keine doppelten Personen.
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM class_memberships a JOIN classes c ON c.id=a.class_id JOIN class_memberships b ON b.student_id=a.student_id AND b.id<>a.id JOIN classes d ON d.id=b.class_id JOIN school_years y ON y.id=c.school_year_id JOIN school_years z ON z.id=d.school_year_id WHERE y.starts_on<z.starts_on AND d.grade_level<>c.grade_level+1')->fetchColumn());
        $this->assertSame(count(array_filter(TestDataPlan::fromSeed(22)->students, static fn (array $s): bool => $s['leaves'])), (int) $pdo->query('SELECT COUNT(*) FROM student_leaves')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM student_leaves l JOIN class_memberships m ON m.student_id=l.student_id WHERE m.valid_from>l.last_day')->fetchColumn());
        // Genau ein Wahlpflichtfach je Person und Jahr; a und b werden gemeinsam unterrichtet.
        $electives = $pdo->query("SELECT c.school_year_id,m.student_id,COUNT(DISTINCT g.id) n FROM teaching_group_memberships m JOIN teaching_groups g ON g.id=m.teaching_group_id JOIN subjects s ON s.id=g.subject_id JOIN teaching_group_classes gc ON gc.teaching_group_id=g.id JOIN classes c ON c.id=gc.class_id WHERE s.code IN ('F','AES','T') GROUP BY c.school_year_id,m.student_id")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($electives);
        foreach ($electives as $elective) {
            $this->assertSame(1, (int) $elective['n']);
        }
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM (SELECT g.id,COUNT(gc.class_id) n FROM teaching_groups g JOIN subjects s ON s.id=g.subject_id LEFT JOIN teaching_group_classes gc ON gc.teaching_group_id=g.id WHERE s.code IN ('F','AES','T') GROUP BY g.id HAVING n<>2) x")->fetchColumn());
        $this->assertSame(count(TestDataPlan::SUBJECTS), (int) $pdo->query('SELECT COUNT(*) FROM subjects')->fetchColumn());
        $this->assertSame(5, (int) $pdo->query('SELECT COUNT(*) FROM inventory_areas')->fetchColumn());
        $this->assertSame(8, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks')->fetchColumn());
        $this->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity=0')->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity>0 AND quantity<minimum')->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity>=minimum')->fetchColumn());
        $this->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity=0')->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity>0 AND quantity<minimum')->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_stocks WHERE quantity>=minimum')->fetchColumn());
        $this->assertSame(120, (int) $pdo->query('SELECT COUNT(*) FROM inventory_copies')->fetchColumn());
        $this->assertSame(75, (int) $pdo->query('SELECT COUNT(*) FROM inventory_loans')->fetchColumn());
        $this->assertSame(57, (int) $pdo->query('SELECT COUNT(*) FROM inventory_loans WHERE ended_on IS NULL')->fetchColumn());
        $this->assertSame(15, (int) $pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE end_kind='returned'")->fetchColumn());
        $this->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE end_kind='lost'")->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_damages WHERE repaired_on IS NOT NULL')->fetchColumn());
        $this->assertSame(40, (int) $pdo->query('SELECT COUNT(DISTINCT account_id) FROM teacher_assignments')->fetchColumn());
        $this->assertSame(57, (int) $pdo->query('SELECT COUNT(*) FROM inventory_loans WHERE ended_on IS NULL')->fetchColumn());
        $this->assertSame(15, (int) $pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE end_kind='returned'")->fetchColumn());
        $this->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE end_kind='lost'")->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM inventory_damages WHERE repaired_on IS NOT NULL')->fetchColumn());
        $this->assertSame(40, (int) $pdo->query('SELECT COUNT(DISTINCT account_id) FROM teacher_assignments')->fetchColumn());
        $this->assertGreaterThan(0, (int) $pdo->query('SELECT COUNT(*) FROM inventory_damages')->fetchColumn());
        $this->assertSame(43, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='account.activated'")->fetchColumn());
        $calls = $this->auth->calls();
        $this->assertCount(43, $this->auth->inviteCalls());
        foreach ($this->auth->inviteCalls() as $call) {
            $this->assertTrue($call['signature_valid']);
            $this->assertArrayNotHasKey('email', $call['body']);
        }
        $this->assertCount(43, array_filter($calls, static fn (array $c): bool => $c['path']==='/acceptInvite'));
        $this->assertStringNotContainsString(self::PASSWORD, $result['out'] . $result['err']);
        $snapshot = $this->rawSnapshot();
        foreach ([['--seed=22'], ['--seed=23', '--reset']] as $arguments) {
            $again = $this->generate($arguments);
            $this->assertSame(3, $again['code']);
            $this->assertSame($snapshot, $this->rawSnapshot());
            $this->assertSame($calls, $this->auth->calls());
        }
    }

    public function testGleicherSeedNachLeerenDerApiDbVerwendetAktiveAuthKontenWeiter(): void
    {
        $first = $this->generate();
        $this->assertSame(0, $first['code'], $first['out'] . $first['err']);
        $snapshot = $this->semanticSnapshot();
        $this->clearFixture();
        $second = $this->generate();
        $this->assertSame(0, $second['code'], $second['out'] . $second['err']);
        $this->assertSame($snapshot, $this->semanticSnapshot());
        $this->assertCount(43, array_filter($this->auth->calls(), static fn (array $c): bool => $c['path']==='/acceptInvite'));
    }

    public function testFehlendesPasswortStopptBinUndSetupVorJedemSchreibzugriff(): void
    {
        $snapshot = $this->rawSnapshot();
        foreach ([false,true] as $setup) {
            $result = $this->generate(env: ['TEST_DATA_PASSWORD'=>''], setup: $setup);
            $this->assertSame(3, $result['code']);
            $this->assertStringContainsString('test_data_password_missing', $result['err']);
            $this->assertSame($snapshot, $this->rawSnapshot());
            $this->assertSame([], $this->auth->calls());
        }
    }

    #[DataProvider('existingData')]
    public function testSchonEinDatensatzVerhindertJedenSchreibzugriff(string $sql): void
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
        yield ["INSERT INTO subjects(id,code,code_key,name) VALUES('22222222-2222-4222-8222-222222222222','X','x','Fiktives Fach')"];
        yield ["INSERT INTO school_settings(setting_key,value) VALUES('max_class_leaders_per_class',1)"];
        yield ["INSERT INTO inventory_areas(id,name,name_key,kind,visibility,withdrawal) VALUES('22222222-2222-4222-8222-222222222222','Fiktiv','fiktiv','general','teachers','teachers')"];
    }

    public function testParallelerGeneratorWirdVorDemErstenSchreibzugriffAbgelehnt(): void
    {
        $pdo = $this->app->pdo();
        $name = 'teacheros.test_data.' . substr(hash('sha256', $this->app->dbName), 0, 24);
        $pdo->prepare('SELECT GET_LOCK(?,0)')->execute([$name]);
        try {
            $result = $this->generate();
            $this->assertSame(3,$result['code']);
            $this->assertStringContainsString('test_data_busy',$result['err']);
            $this->assertSame([], $this->auth->calls());
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    public function testAuthAusfallVorDerErstenEinladungLaesstDenBestandUnveraendert(): void
    {
        $this->auth->script('invite',['status'=>500]);
        $snapshot = $this->rawSnapshot();
        $result = $this->generate();
        $this->assertSame(4,$result['code'],$result['err']);
        $this->assertSame($snapshot,$this->rawSnapshot());
    }

    public function testFremdesTokenAktiviertKeinKontoUndVeraetKeineSicherheitswerte(): void
    {
        $this->auth->script('login',['body'=>['token'=>TestTokens::access('fremdes-konto')]]);
        $result = $this->generate();
        $this->assertSame(3,$result['code'],$result['err']);
        $this->assertStringContainsString('test_data_activation_failed',$result['err']);
        $this->assertSame(0,(int)$this->app->pdo()->query("SELECT COUNT(*) FROM accounts WHERE status='active'")->fetchColumn());
        $this->assertStringNotContainsString(self::PASSWORD,$result['out'].$result['err']);
    }

    #[DataProvider('invalidAuthTokens')]
    public function testAuchBeiPassenderKontokennungMussDasEchteAccessTokenGueltigSein(string $token): void
    {
        $id = '22222222-2222-4222-8222-222222222222';
        // Bereits aktives Konto im Auth-Dienst nach Leerung nur der API-DB: kein neuer Einladungscode.
        $this->auth->script('invite', ['body' => ['ok' => true, 'public_user_id' => $id, 'created' => false, 'already_active' => true]]);
        $this->auth->script('login', ['body' => ['token' => $token]]);
        $result = $this->generate();
        $this->assertSame(3, $result['code'], $result['err']);
        $this->assertStringContainsString('test_data_activation_failed', $result['err']);
        $this->assertSame(0, (int) $this->app->pdo()->query("SELECT COUNT(*) FROM accounts WHERE status='active'")->fetchColumn());
        $this->assertStringNotContainsString($token, $result['out'] . $result['err']);
        $this->assertStringNotContainsString(self::PASSWORD, $result['out'] . $result['err']);
    }

    public static function invalidAuthTokens(): iterable
    {
        $id = '22222222-2222-4222-8222-222222222222';
        yield 'Fremder Signaturschluessel' => [TestTokens::access($id, keyName: 'foreign')];
        yield 'Fremde Schule' => [TestTokens::access($id, ['iss' => 'https://fremde-schule.invalid'])];
        yield 'Falsche Tokenart' => [TestTokens::access($id, ['typ' => 'refresh'])];
        yield 'Abgelaufen' => [TestTokens::access($id, ['exp' => 1])];
    }

    private function semanticSnapshot(): array
    {
        return array_map(fn (string $sql): array => $this->app->pdo()->query($sql)->fetchAll(\PDO::FETCH_NUM), [
            'SELECT starts_on,ends_on FROM school_years ORDER BY starts_on',
            'SELECT first_name,last_name,birth_date FROM persons ORDER BY first_name,last_name',
            'SELECT login_name,status,mfa_required FROM accounts ORDER BY login_name',
            'SELECT y.starts_on,c.name,p.first_name,m.valid_from,m.valid_until FROM class_memberships m JOIN classes c ON c.id=m.class_id JOIN school_years y ON y.id=c.school_year_id JOIN persons p ON p.id=m.student_id ORDER BY y.starts_on,c.name,p.first_name',
            'SELECT y.starts_on,g.name,p.first_name FROM teaching_group_memberships m JOIN teaching_groups g ON g.id=m.teaching_group_id JOIN school_years y ON y.id=g.school_year_id JOIN persons p ON p.id=m.student_id ORDER BY y.starts_on,g.name,p.first_name',
            'SELECT y.starts_on,c.name,a.login_name FROM class_leaders l JOIN classes c ON c.id=l.class_id JOIN school_years y ON y.id=c.school_year_id JOIN accounts a ON a.public_user_id=l.account_id ORDER BY y.starts_on,c.name,a.login_name',
            'SELECT name,kind,visibility,withdrawal FROM inventory_areas ORDER BY name',
            'SELECT name,unit,quantity,minimum FROM inventory_stocks ORDER BY name',
            'SELECT i.number,t.title,i.discarded_on FROM inventory_copies c JOIN inventory_items i ON i.id=c.item_id JOIN inventory_book_titles t ON t.id=c.title_id ORDER BY i.number',
            'SELECT i.number,p.first_name,l.issued_on,l.ended_on,l.end_kind FROM inventory_loans l JOIN inventory_items i ON i.id=l.item_id JOIN persons p ON p.id=l.student_id ORDER BY i.number',
            'SELECT name,kind,visibility,withdrawal FROM inventory_areas ORDER BY name',
            'SELECT name,unit,quantity,minimum FROM inventory_stocks ORDER BY name',
            'SELECT i.number,t.title,i.discarded_on FROM inventory_copies c JOIN inventory_items i ON i.id=c.item_id JOIN inventory_book_titles t ON t.id=c.title_id ORDER BY i.number',
            'SELECT i.number,p.first_name,l.issued_on,l.ended_on,l.end_kind FROM inventory_loans l JOIN inventory_items i ON i.id=l.item_id JOIN persons p ON p.id=l.student_id ORDER BY i.number',
        ]);
    }

    private function rawSnapshot(): array
    {
        $snapshot=[];
        foreach (['accounts','persons','students','school_years','classes','subjects','teaching_groups','class_memberships',
            'class_leaders','teacher_assignments','teaching_group_memberships','student_leaves','school_settings','module_entitlements',
            'student_guardians','person_phones','person_addresses','permission_user_roles','permission_user_overrides','role_settings',
            'inventory_areas','inventory_items','inventory_stocks','inventory_copies','inventory_loans','inventory_damages','audit_log'] as $table) {
            $rows=$this->app->pdo()->query("SELECT * FROM $table")->fetchAll(\PDO::FETCH_ASSOC);
            sort($rows);
            $snapshot[$table]=$rows;
        }
        return $snapshot;
    }
}
