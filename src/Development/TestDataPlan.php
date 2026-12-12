<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Random\Engine\Mt19937;
use Random\Randomizer;

/** Reproduzierbare Entwicklungsschule; technische Kennungen und Sicherheitswerte vergeben die Services. */
final readonly class TestDataPlan
{
    public const STARTS_ON = '2026-09-14';
    public const ENDS_ON = '2027-07-29';
    public const YEARS = [
        ['starts_on' => '2025-09-15', 'ends_on' => '2026-07-29'],
        ['starts_on' => self::STARTS_ON, 'ends_on' => self::ENDS_ON],
    ];
    public const POSTAL_CODE = '00000';
    public const CITY = 'Musterstadt (fiktiv)';
    /** Fachangebot GMS BW; synthetische Verteilung, keine verbindliche Stundenplanung. */
    public const SUBJECTS = [
        'D' => 'Deutsch', 'E' => 'Englisch', 'M' => 'Mathematik', 'GEO' => 'Geographie',
        'BIO' => 'Biologie', 'IM' => 'Informatik und Medienbildung', 'MUS' => 'Musik',
        'BK' => 'Bildende Kunst', 'SPO' => 'Sport', 'REL' => 'Religionslehre', 'ETH' => 'Ethik',
        'G' => 'Geschichte', 'PH' => 'Physik', 'CH' => 'Chemie', 'GK' => 'Gemeinschaftskunde',
        'WBS' => 'Wirtschaft / Berufs- und Studienorientierung', 'F' => 'Französisch',
        'AES' => 'Alltagskultur, Ernährung, Soziales', 'T' => 'Technik', 'NWT' => 'Naturwissenschaft und Technik',
    ];

    private function __construct(
        public array $classes,
        public array $students,
        public array $teachers,
        public array $guardians,
        public array $teacherNames,
    ) {}

    public static function fromSeed(int $seed): self
    {
        $random = new Randomizer(new Mt19937($seed));
        $classes = $students = $cohorts = [];
        $leader = 0;
        foreach (self::YEARS as $year => $span) {
            foreach (range(5, 10) as $grade) {
                foreach (['a', 'b'] as $letter) {
                    $key = ($year === 0 ? $grade : $grade - 1) . $letter;
                    if ($year === 0 || $grade === 5) {
                        $members = [];
                        for ($i = 0, $count = $random->getInt(20, 30); $i < $count; $i++) {
                            $index = count($students);
                            $members[] = $index;
                            $students[] = [
                                'first_name' => sprintf('Fiktiv-%03d', $index + 1),
                                'last_name' => 'Muster-' . $random->getInt(1000, 9999),
                                'birth_date' => sprintf('%d-%02d-%02d', 2025 + $year - $grade - 5, $random->getInt(1, 12), $random->getInt(1, 28)),
                                'entry_year' => $year, 'leaves' => $year === 0 && $grade === 10,
                                'elective' => ['F', 'AES', 'T'][$i % 3],
                            ];
                        }
                        if ($year === 0) {
                            $cohorts[$key] = $members;
                        }
                    } else {
                        $members = $cohorts[$key];
                    }
                    $leaders = [$leader++];
                    if ($letter === 'b') {
                        $leaders[] = $leader++;
                    }
                    $classes[] = ['year' => $year, 'grade' => $grade, 'name' => "$grade$letter Fiktiv", 'students' => $members, 'leaders' => $leaders];
                }
            }
        }
        $guardians = [];
        foreach ($students as $index => $student) {
            for ($i = 0, $count = $random->getInt(1, 2); $i < $count; $i++) {
                $number = count($guardians) + 1;
                $guardians[] = [
                    'first_name' => sprintf('Fiktiv-Eltern-%03d', $number), 'last_name' => $student['last_name'],
                    'student' => $index, 'relationship' => $i === 0 ? 'mother' : 'father',
                    'phone' => sprintf('030 23125 %03d', $number % 1000), 'street' => sprintf('Fiktivweg %d', $index + 1),
                ];
            }
        }
        return new self(
            $classes, $students,
            array_map(static fn (int $i): string => "fiktiv.lehrkraft.$seed.$i", range(1, 40)),
            $guardians,
            array_map(static fn (int $i): array => ['first_name' => "Fiktiv-Lehrkraft-$i", 'last_name' => "Muster-$seed"], range(1, 40)),
        );
    }

    /** @return list<string> */
    public static function subjectsForGrade(int $grade): array
    {
        return array_values(array_filter(array_keys(self::SUBJECTS), static fn (string $code): bool => match ($code) {
            'G', 'F', 'AES', 'T' => $grade >= 6,
            'PH' => $grade >= 7,
            'CH', 'GK', 'WBS', 'NWT' => $grade >= 8,
            default => true,
        }));
    }
}
