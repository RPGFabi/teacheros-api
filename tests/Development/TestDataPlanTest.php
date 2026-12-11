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

    public function testJedeKlasseHat25Bis30ErkennbarFiktivePersonen(): void
    {
        foreach ([0, 1, 22, 2026, 2147483647] as $seed) {
            $plan = TestDataPlan::fromSeed($seed);
            $this->assertCount(2, $plan->classes);
            $names = [];
            foreach ($plan->classes as $class) {
                $this->assertStringContainsString('Fiktiv', $class['name']);
                $this->assertGreaterThanOrEqual(25, count($class['students']));
                $this->assertLessThanOrEqual(30, count($class['students']));
                foreach ($class['students'] as $student) {
                    $this->assertStringStartsWith('Fiktiv-', $student['first_name']);
                    $this->assertStringStartsWith('Muster-', $student['last_name']);
                    $this->assertSame($student['birth_date'], (new \DateTimeImmutable($student['birth_date']))->format('Y-m-d'));
                    $names[] = $student['first_name'];
                }
            }
            $this->assertSame($names, array_values(array_unique($names)));
            $guardians = array_column($plan->guardians, 'first_name');
            $this->assertGreaterThanOrEqual(count($names), count($guardians));
            $this->assertLessThanOrEqual(2 * count($names), count($guardians));
            foreach ($guardians as $guardian) {
                $this->assertStringStartsWith('Fiktiv-Eltern-', $guardian);
            }
            $this->assertSame($guardians, array_values(array_unique($guardians)));
            $this->assertCount(3, $plan->teachers);
            foreach ($plan->teachers as $login) {
                $this->assertStringStartsWith('fiktiv.lehrkraft.', $login);
                $this->assertStringNotContainsString('@', $login);
            }
        }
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
