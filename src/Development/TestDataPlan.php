<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Random\Engine\Mt19937;
use Random\Randomizer;

/** Synthetische Fachwerte. UUIDs, Audit-Zeitpunkte und Einladungscodes vergeben die Domaenen-Services. */
final readonly class TestDataPlan
{
    public const STARTS_ON = '2026-09-14';
    public const ENDS_ON = '2027-07-29';
    public const SUBJECTS = ['M' => 'Mathematik (fiktiv)', 'D' => 'Deutsch (fiktiv)', 'AES' => 'Alltagskultur (fiktiv)'];

    /** @param list<array{name:string,students:list<array{first_name:string,last_name:string,birth_date:string}>}> $classes
     *  @param list<string> $teachers
     *  @param list<array{first_name:string,last_name:string}> $guardians
     *  @param list<array{first_name:string,last_name:string}> $teacherNames die Personen der Lehrkraft-Konten (Ticket #99), je wie $teachers
     */
    private function __construct(public array $classes, public array $teachers, public array $guardians, public array $teacherNames)
    {
    }

    public static function fromSeed(int $seed): self
    {
        $random = new Randomizer(new Mt19937($seed));
        $classes = [];
        $number = 0;
        foreach (['7a Fiktiv', '7b Fiktiv'] as $name) {
            $students = [];
            $count = $random->getInt(25, 30);
            for ($i = 0; $i < $count; $i++) {
                $students[] = [
                    'first_name' => sprintf('Fiktiv-%03d', ++$number),
                    'last_name' => 'Muster-' . $random->getInt(1000, 9999),
                    'birth_date' => sprintf('2013-%02d-%02d', $random->getInt(1, 12), $random->getInt(1, 28)),
                ];
            }
            $classes[] = ['name' => $name, 'students' => $students];
        }
        // Erst nach den Klassen gezogen: Klassen und Schueler/innen eines Seeds bleiben dieselben wie ohne Erziehungsberechtigte.
        $guardians = [];
        foreach (array_merge(...array_column($classes, 'students')) as $student) {
            for ($i = $random->getInt(1, 2); $i > 0; $i--) {
                $guardians[] = ['first_name' => sprintf('Fiktiv-Eltern-%03d', count($guardians) + 1), 'last_name' => $student['last_name']];
            }
        }
        $numbers = [1, 2, 3];
        return new self(
            $classes,
            array_map(static fn (int $i): string => "fiktiv.lehrkraft.$seed.$i", $numbers),
            $guardians,
            array_map(static fn (int $i): array => ['first_name' => "Fiktiv-Lehrkraft-$i", 'last_name' => "Muster-$seed"], $numbers),
        );
    }
}
