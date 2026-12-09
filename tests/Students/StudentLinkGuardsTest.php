<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Students\StudentLinkGuard;
use TeacherOS\Modules\Students\StudentLinkGuards;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Der Erweiterungspunkt der Schueler/innen (Ticket #72) als Instanz, ohne Datenbank und ohne HTTP: hier melden sich die Mitgliedschafts-Tickets an. */
final class StudentLinkGuardsTest extends TestCase
{
    /** @param list<string> $linkedIds */
    private static function guard(string $label, array $linkedIds): StudentLinkGuard
    {
        return new class ($label, $linkedIds) implements StudentLinkGuard {
            /** @param list<string> $linked */
            public function __construct(private readonly string $label, private readonly array $linked)
            {
            }

            public function label(): string
            {
                return $this->label;
            }

            public function isLinked(string $studentId): bool
            {
                return in_array($studentId, $this->linked, true);
            }
        };
    }

    public function testOhneAnmeldungIstEineSchuelerinUnverknuepft(): void
    {
        $guards = new StudentLinkGuards();

        $this->assertSame([], $guards->linksOf('s1'));
        $guards->assertDeletable('s1');
        $this->addToAssertionCount(1);
    }

    public function testEineVerknuepfteSchuelerinLaesstSichNichtLoeschenDieMeldungNenntDieVerknuepfungen(): void
    {
        $guards = new StudentLinkGuards();
        $guards->register(self::guard('Klassenmitgliedschaft', ['s1']));
        $guards->register(self::guard('Fachgruppenmitgliedschaft', ['s1']));

        try {
            $guards->assertDeletable('s1');
            $this->fail('student_linked erwartet');
        } catch (CodedException $e) {
            $this->assertSame('student_linked', $e->errorCode);
            $this->assertSame(409, $e->getHttpCode());
            $this->assertStringContainsString('Die Schüler/in', $e->getMessage());
            $this->assertStringContainsString('Klassenmitgliedschaft, Fachgruppenmitgliedschaft', $e->getMessage());
            $this->assertStringNotContainsString('archivieren', $e->getMessage());
        }
        $guards->assertDeletable('s9');
        $this->addToAssertionCount(1);
    }

    public function testErweiterungspunkteSindProInstanz(): void
    {
        $one = new ExtensionPoints();
        $one->get(StudentLinkGuards::class)->register(self::guard('Klassenmitgliedschaft', ['s1']));

        $this->assertSame(['Klassenmitgliedschaft'], $one->get(StudentLinkGuards::class)->linksOf('s1'));
        $this->assertSame([], (new ExtensionPoints())->get(StudentLinkGuards::class)->linksOf('s1'));
    }
}
