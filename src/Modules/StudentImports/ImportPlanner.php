<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\ClassMemberships\ClassMembershipKind;
use TeacherOS\Modules\ClassMemberships\ClassMembershipRepository;
use TeacherOS\Modules\Classes\ClassAttributes;
use TeacherOS\Modules\Classes\ClassRepository;
use TeacherOS\Modules\Students\Student;
use TeacherOS\Modules\Students\StudentLeaveRules;
use TeacherOS\Modules\Students\StudentName;
use TeacherOS\Modules\Students\StudentRepository;
use TeacherOS\Shared\Assignments\AssignmentRepository;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Clock\Clock;

/**
 * Gleicht die Zeilen einer Datei mit dem Bestand ab (GLOSSARY.md: Schuelerimport), ohne etwas zu schreiben. Eine stabile externe
 * Kennung gibt es nicht; automatisch zugeordnet wird deshalb nur, wer als Einzige/r denselben Namen (ohne Gross-/Kleinschreibung)
 * und dasselbe Geburtsdatum hat. Fehlt auf einer Seite das Geburtsdatum oder passen mehrere, ist es ein Dublettenverdacht.
 * Gleicher Name mit anderem Geburtsdatum ist eine andere Person. Wer in der Datei fehlt, kommt hier nicht vor und bleibt unberuehrt.
 *
 * Laeuft in einer Transaktion und sperrt zuerst alles, worauf sich der Abgleich stuetzt (Schueler/innen, dann die Klassen, dann
 * gemeinsam das Schuljahr, wie {@see \TeacherOS\Modules\ClassMemberships\ClassMemberships}); erst danach liest er nicht sperrend
 * (Snapshot-Isolation, Fehler 1020).
 */
final class ImportPlanner
{
    public function __construct(
        private readonly Clock $clock,
        private readonly StudentRepository $students = new StudentRepository(),
        private readonly ClassRepository $classes = new ClassRepository(),
        private readonly ClassMembershipRepository $memberships = new ClassMembershipRepository(),
    ) {
    }

    /** @return list<PlannedRow> in der Reihenfolge der Datei */
    public function plan(ImportRequest $request): array
    {
        $rows = [];
        $names = [];
        foreach ($request->table->rows as $line => $cells) {
            $row = ImportRow::read($line, $cells, count($request->table->columns), $request->mapping, $this->clock);
            $rows[] = $row;
            if ($row->input !== null) {
                $names[] = $row->input->name;
            }
        }
        $ids = $this->students->lockByNames($names);
        $classes = [];
        if ($request->year !== null) {
            foreach ($this->classes->lockInSchoolYear($request->year->id) as $class) {
                $classes[ClassAttributes::keyOf($class['name'])] = $class;
            }
            (new AssignmentRepository(ClassMembershipKind::get()))->lockSchoolYear($request->year->id, exclusive: false);
        }

        $existing = [];
        foreach ($this->students->findMany($ids, $this->clock->today()) as $student) {
            $existing[StudentName::fromInput($student->firstName, $student->lastName)->key()][] = $student;
        }
        $planned = [];
        $earlier = [];
        foreach ($rows as $row) {
            if ($row->input === null) {
                $planned[] = new PlannedRow($row, PlannedRow::ERROR, $row->error);
                continue;
            }
            $key = $row->input->name->key();
            $planned[] = $this->planRow($request, $row, $row->input->birthDate, $existing[$key] ?? [], $earlier[$key] ?? [], $classes);
            $earlier[$key][] = $row;
        }
        return $planned;
    }

    /**
     * @param list<Student> $sameName Schueler/innen gleichen Namens
     * @param list<ImportRow> $earlier fruehere gueltige Zeilen gleichen Namens
     * @param array<array-key,array{id:string,school_year_id:string,grade_level:int,name:string,archived:bool}> $classes Klassen des Schuljahres nach Schluessel der Bezeichnung
     */
    private function planRow(ImportRequest $request, ImportRow $row, ?string $birthDate, array $sameName, array $earlier, array $classes): PlannedRow
    {
        $class = $row->className === '' ? null : ($classes[ClassAttributes::keyOf($row->className)] ?? null);
        if ($row->className !== '' && $class === null) {
            return new PlannedRow($row, PlannedRow::ERROR, 'Die Klasse „' . $row->className . '“ gibt es im Schuljahr ' . $request->year?->name . ' nicht.');
        }
        if ($class !== null && $class['archived']) {
            return new PlannedRow($row, PlannedRow::ERROR, 'Die Klasse „' . $class['name'] . '“ ist archiviert; ihr lässt sich niemand neu zuordnen.');
        }
        $classId = $class['id'] ?? null;
        $possible = array_values(array_filter($sameName, static fn (Student $s): bool => self::mayBeSame($s->birthDate, $birthDate)));
        $exact = array_values(array_filter($possible, static fn (Student $s): bool => $birthDate !== null && $s->birthDate === $birthDate));
        $suspect = fn (string $message): PlannedRow => new PlannedRow($row, PlannedRow::DUPLICATE, $message, $classId, candidates: array_map(
            fn (Student $s): array => ['student' => $s, 'steps' => $this->steps($request, $s, $birthDate, $class)],
            $possible,
        ));

        foreach ($earlier as $other) {
            if (self::mayBeSame($other->input?->birthDate, $birthDate)) {
                return $suspect('Dieselbe Person könnte schon in Zeile ' . $other->line . ' der Datei stehen.');
            }
        }
        if (count($exact) === 1) {
            $steps = $this->steps($request, $exact[0], $birthDate, $class);
            $left = $exact[0]->status === StudentLeaveRules::STATUS_LEFT ? 'Die Schüler/in ist ausgetreten.' : null;
            return new PlannedRow($row, $steps->isEmpty() ? PlannedRow::UNCHANGED : PlannedRow::CHANGED, $left, $classId, $exact[0], $steps);
        }
        if ($possible !== []) {
            return $suspect($exact !== []
                ? 'Mehrere Schüler/innen haben diesen Namen und dieses Geburtsdatum.'
                : 'Den Namen gibt es schon, aber das Geburtsdatum fehlt in der Datei oder im Bestand.');
        }
        return new PlannedRow($row, PlannedRow::NEW, $sameName === [] ? null : 'Den Namen gibt es schon, mit einem anderen Geburtsdatum.', $classId);
    }

    /** Koennten zwei Personen gleichen Namens dieselbe sein? Nur zwei verschiedene bekannte Geburtsdaten schliessen das aus. */
    private static function mayBeSame(?string $a, ?string $b): bool
    {
        return $a === null || $b === null || $a === $b;
    }

    /**
     * Massgeblich ist die Klasse am Stichtag. Gehoert die Schueler/in dann (oder ab einem spaeteren Tag) schon der Klasse aus der
     * Datei an, bleibt alles; gehoert sie einer anderen an, ist es ein Klassenwechsel; sonst kommt eine Mitgliedschaft hinzu.
     *
     * @param array{id:string,name:string}|null $class
     */
    private function steps(ImportRequest $request, Student $student, ?string $birthDate, ?array $class): MatchSteps
    {
        $addBirthDate = $student->birthDate === null ? $birthDate : null;
        $year = $request->year;
        if ($class === null || $year === null) {
            return new MatchSteps($addBirthDate);
        }
        $day = $request->referenceDay();
        $inYear = array_filter($this->memberships->ofStudent($student->id), static fn (array $m): bool => $m['school_year_id'] === $year->id);
        foreach ($inYear as $m) {
            if ((new Validity($m['valid_from'], $m['valid_until']))->coversDay($day, $year)) {
                return $m['class_id'] === $class['id'] ? new MatchSteps($addBirthDate) : new MatchSteps($addBirthDate, change: [
                    'membership_id' => $m['id'],
                    'from_name' => $m['class_name'],
                    'class_id' => $class['id'],
                    'class_name' => $class['name'],
                    'changes_on' => $day,
                ]);
            }
        }
        foreach ($inYear as $m) {
            if ($m['class_id'] === $class['id'] && $m['valid_from'] > $day) {
                return new MatchSteps($addBirthDate);
            }
        }
        return new MatchSteps($addBirthDate, join: ['class_id' => $class['id'], 'class_name' => $class['name'], 'starts_on' => $inYear === [] ? $request->startsOn : $day]);
    }
}
