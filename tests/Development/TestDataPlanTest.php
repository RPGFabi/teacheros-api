<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Development;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Development\TestDataOptions;
use TeacherOS\Development\TestDataPlan;

final class TestDataPlanTest extends TestCase
{
    public function testGleicherSeedIstUnabhaengigVonAnderenGeneratorlaeufen(): void
    {
        $first = TestDataPlan::fromSeed(22);
        TestDataPlan::fromSeed(37);
        $this->assertEquals($first, TestDataPlan::fromSeed(22));
        $this->assertNotEquals($first, TestDataPlan::fromSeed(23));
    }

    public function testZweiJahreMitAllenStufenVersetzungUndNeueintritt(): void
    {
        foreach ([0, 1, 22, 2026, 2147483647] as $seed) {
            $plan = TestDataPlan::fromSeed($seed);
            $this->assertCount(24, $plan->classes);
            $byYear = [];
            $leaderIds = [];
            foreach ($plan->classes as $class) {
                $this->assertGreaterThanOrEqual(20, count($class['students']));
                $this->assertLessThanOrEqual(30, count($class['students']));
                $this->assertGreaterThanOrEqual(1, count($class['leaders']));
                $this->assertLessThanOrEqual(2, count($class['leaders']));
                array_push($leaderIds, ...$class['leaders']);
                $byYear[$class['year']][$class['name']] = $class;
            }
            $this->assertCount(12, $byYear[0]);
            $this->assertCount(12, $byYear[1]);
            $this->assertCount(count($leaderIds), array_unique($leaderIds));
            foreach (range(5, 9) as $grade) {
                foreach (['a', 'b'] as $letter) {
                    $this->assertSame($byYear[0]["$grade$letter Fiktiv"]['students'], $byYear[1][($grade + 1) . "$letter Fiktiv"]['students']);
                }
            }
            foreach ($plan->students as $student) {
                $this->assertStringStartsWith('Fiktiv-', $student['first_name']);
                $this->assertStringStartsWith('Muster-', $student['last_name']);
                $this->assertSame($student['birth_date'], (new \DateTimeImmutable($student['birth_date']))->format('Y-m-d'));
                $this->assertContains($student['elective'], ['F', 'AES', 'T']);
            }
            $this->assertCount(count($plan->students), array_unique(array_column($plan->students, 'first_name')));
            $parents = array_count_values(array_column($plan->guardians, 'student'));
            $this->assertCount(count($plan->students), $parents);
            foreach ($parents as $count) {
                $this->assertContains($count, [1, 2]);
            }
            $this->assertCount(40, $plan->teachers);
            foreach ($plan->teachers as $login) {
                $this->assertStringStartsWith('fiktiv.lehrkraft.', $login);
                $this->assertStringNotContainsString('@', $login);
            }
        }
        $this->assertNotContains('F', TestDataPlan::subjectsForGrade(5));
        $this->assertContains('F', TestDataPlan::subjectsForGrade(6));
        $this->assertContains('PH', TestDataPlan::subjectsForGrade(7));
        $this->assertContains('CH', TestDataPlan::subjectsForGrade(8));
    }

    public function testSeedNullUndBeideCliSchreibweisenWerdenUnterstuetzt(): void
    {
        $this->assertSame(0, TestDataOptions::parse(['--seed=0'])->seed);
        $options = TestDataOptions::parse(['--reset', '--seed', '2147483647']);
        $this->assertSame(2147483647, $options->seed);
        $this->assertTrue($options->reset);
        $this->assertFalse(TestDataOptions::parse(['--seed=22'])->reset);
    }

    #[DataProvider('invalidArguments')]
    public function testFehlerhafterAufrufWirdAbgelehnt(array $arguments): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TestDataOptions::parse($arguments);
    }

    public static function invalidArguments(): iterable
    {
        foreach ([
            [], ['--reset'], ['--seed'], ['--seed='], ['--seed=-1'], ['--seed=1.5'],
            ['--seed=abc'], ['--seed=2147483648'], ['--seed=9999999999999999999'],
            ['--seed=22', '--seed=23'], ['--seed=22', '--reset', '--reset'],
            ['--seed=22', '--reset=true'], ['--seed=22', '--unknown'], ['--seed=22', 'extra'],
        ] as $arguments) {
            yield [ $arguments ];
        }
    }
}
