<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use TeacherOS\Tests\Support\TestTokens;

/**
 * Gemeinsamer Aufbau der Tests der Buchausleihe (Ticket #89): Buecherverwaltung mit Verantwortlichen (RESP), Schuljahr 2090/91 mit zwei
 * Klassen und Schueler/innen, Klassenleitungen (LEADER_A fuer 7a, LEADER_B fuer 7b). "Heute" ist {@see self::TODAY}; die Ausleihe-Routen
 * laufen unter `/api/test/dated-inventory` mit dieser Uhr, alles andere (Buchtitel, Exemplare) ueber die echten Routen.
 */
abstract class LoansTestCase extends BooksTestCase
{
    protected const LEADER_A = '89898989-0000-4589-8589-000000000011';
    protected const LEADER_B = '89898989-0000-4589-8589-000000000012';
    protected const TODAY = '2090-11-21';
    protected const DATED = '/api/test/dated-inventory';
    protected const DATED_STUDENTS = '/api/test/dated-students';

    protected string $year;
    protected string $class7a;
    protected string $class7b;
    protected string $anna;
    protected string $ben;
    protected string $carl;
    protected string $booksArea;
    protected string $title;
    /** @var list<array<string,mixed>> */
    protected array $copies;
    private int $rows = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->resetStudents();
        $this->app->resetSchoolYears();
        foreach ([self::LEADER_A, self::LEADER_B] as $n => $sub) {
            $this->app->createAccount($sub, 'active', null, 'leitung' . $n);
            $this->app->assignRole($sub, 'lehrkraft');
            $this->app->grantPermission($sub, 'inventory.view');
        }
        $this->year = $this->adminPost('/api/school-years', ['starts_on' => '2090-09-01', 'ends_on' => '2091-07-31'])['school_year']['id'];
        $this->class7a = $this->adminPost('/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => '7a'])['class']['id'];
        $this->class7b = $this->adminPost('/api/classes', ['school_year_id' => $this->year, 'grade_level' => 7, 'name' => '7b'])['class']['id'];
        $this->anna = $this->adminPost('/api/students', ['first_name' => 'Anna', 'last_name' => 'Zander'])['student']['id'];
        $this->ben = $this->adminPost('/api/students', ['first_name' => 'Ben', 'last_name' => 'Albers'])['student']['id'];
        $this->carl = $this->adminPost('/api/students', ['first_name' => 'Carl', 'last_name' => 'Meier'])['student']['id'];
        $this->member($this->anna, $this->class7a);
        $this->member($this->ben, $this->class7a);
        $this->member($this->carl, $this->class7b);
        $this->lead(self::LEADER_A, $this->class7a);
        $this->lead(self::LEADER_B, $this->class7b);
        $this->booksArea = $this->booksArea();
        $this->title = $this->title('Mathe 7');
        $this->copies = $this->copies($this->title, 3);
    }

    protected function tearDown(): void
    {
        $this->app->resetLoans();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    protected function adminPost(string $uri, array $body): array
    {
        $r = $this->app->request('POST', $uri, $this->headers(self::ADMIN), $body);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json'];
    }

    protected function member(string $student, string $class, string $from = '2090-09-01', ?string $until = null): void
    {
        $this->app->insertClassMembership(sprintf('89898989-0000-4589-8589-%012d', 100 + $this->rows++), $class, $student, $from, $until);
    }

    protected function lead(string $account, string $class): void
    {
        $this->app->pdo()->prepare('INSERT INTO `class_leaders` (`id`, `class_id`, `account_id`, `valid_from`, `valid_until`) VALUES (?, ?, ?, ?, NULL)')
            ->execute([sprintf('89898989-0000-4589-8589-%012d', 100 + $this->rows++), $class, $account, '2090-09-01']);
    }

    /** Wechselt die Klasse einer Schueler/in zum Tag $day (die alte Mitgliedschaft endet an diesem Tag). */
    protected function moveToClass(string $student, string $from, string $to, string $day = '2090-10-01'): void
    {
        $this->app->pdo()->prepare('UPDATE `class_memberships` SET `valid_until` = ? WHERE `student_id` = ? AND `class_id` = ?')->execute([$day, $student, $from]);
        $this->member($student, $to, $day);
    }

    /** @return array{status:int,body:string,json:?array} */
    protected function lget(string $path, string $sub = self::RESP, string $today = self::TODAY): array
    {
        return $this->app->request('GET', self::DATED . $path, $this->headers($sub) + ['TEST_TODAY' => $today]);
    }

    /** @return array{status:int,body:string,json:?array} */
    protected function lpost(string $path, array $body, string $sub = self::RESP, string $today = self::TODAY): array
    {
        return $this->app->request('POST', self::DATED . $path, $this->headers($sub) + ['TEST_TODAY' => $today], $body);
    }

    /** Gibt das Exemplar $index an die Schueler/in aus (als RESP) und erwartet Erfolg. @return array<string,mixed> die Ausleihe */
    protected function issue(string $student, int $index = 0, string $sub = self::RESP): array
    {
        $r = $this->lpost('/books/loans', ['student_id' => $student, 'number' => $this->copies[$index]['number']], $sub);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['loan'];
    }

    protected function number(int $index = 0): string
    {
        return $this->copies[$index]['number'];
    }

    protected function openLoans(): int
    {
        return (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_loans` WHERE `ended_on` IS NULL')->fetchColumn();
    }
}
