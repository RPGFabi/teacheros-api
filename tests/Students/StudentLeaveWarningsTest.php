<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Students\StudentLeaveWarning;
use TeacherOS\Modules\Students\StudentLeaveWarnings;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Der Erweiterungspunkt der Hinweise vor dem Austritt (Ticket #89) als Instanz, ohne Datenbank und ohne HTTP. */
final class StudentLeaveWarningsTest extends TestCase
{
    /** @param array<string,list<array{code:string,message:string,count:int}>> $byStudent */
    private static function warning(array $byStudent): StudentLeaveWarning
    {
        return new class ($byStudent) implements StudentLeaveWarning {
            /** @param array<string,list<array{code:string,message:string,count:int}>> $byStudent */
            public function __construct(private readonly array $byStudent)
            {
            }

            public function warningsFor(string $studentId): array
            {
                return $this->byStudent[$studentId] ?? [];
            }
        };
    }

    public function testOhneAnmeldungGibtEsKeineHinweise(): void
    {
        $this->assertSame([], (new StudentLeaveWarnings())->warningsFor('s1'));
    }

    public function testDieHinweiseAllerModuleKommenInDerReihenfolgeDerAnmeldung(): void
    {
        $warnings = new StudentLeaveWarnings();
        $warnings->register(self::warning(['s1' => [['code' => 'open_loans', 'message' => '2 Bücher sind noch ausgeliehen.', 'count' => 2]]]));
        $warnings->register(self::warning(['s1' => [['code' => 'other', 'message' => 'Etwas anderes.', 'count' => 1], ['code' => 'third', 'message' => 'Und noch etwas.', 'count' => 3]]]));

        $this->assertSame(['open_loans', 'other', 'third'], array_column($warnings->warningsFor('s1'), 'code'));
        $this->assertSame(2, $warnings->warningsFor('s1')[0]['count']);
    }

    public function testNurDieHinweiseZurSchuelerinWerdenGenannt(): void
    {
        $warnings = new StudentLeaveWarnings();
        $warnings->register(self::warning(['s1' => [['code' => 'open_loans', 'message' => 'x', 'count' => 1]]]));

        $this->assertSame([], $warnings->warningsFor('s2'));
    }

    public function testEinHinweisBlockiertNichtsDieRegistryFragtNurUndAendertNichts(): void
    {
        $warnings = new StudentLeaveWarnings();
        $warnings->register(self::warning(['s1' => [['code' => 'open_loans', 'message' => 'x', 'count' => 1]]]));

        $this->assertSame($warnings->warningsFor('s1'), $warnings->warningsFor('s1'), 'wiederholbar und ohne Nebenwirkung');
    }

    public function testErweiterungspunkteSindProInstanz(): void
    {
        $one = new ExtensionPoints();
        $one->get(StudentLeaveWarnings::class)->register(self::warning(['s1' => [['code' => 'open_loans', 'message' => 'x', 'count' => 1]]]));

        $this->assertCount(1, $one->get(StudentLeaveWarnings::class)->warningsFor('s1'));
        $this->assertSame([], (new ExtensionPoints())->get(StudentLeaveWarnings::class)->warningsFor('s1'));
    }
}
