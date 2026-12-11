<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Shared\Assignments\AssignmentRules;
use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Was Probelauf und Uebernahme gemeinsam brauchen: die Datei, die Spaltenzuordnung und, mit Klassenspalte, das Schuljahr, der
 * Beginn neuer Klassenmitgliedschaften (ohne Angabe der erste Tag des Schuljahres) und der Stichtag fuer Klassenwechsel (ohne
 * Angabe heute). Die Datei kommt bei der Uebernahme noch einmal mit, weil der Server ihren Inhalt nicht aufbewahrt.
 */
final class ImportRequest
{
    private function __construct(
        public readonly CsvTable $table,
        public readonly ColumnMapping $mapping,
        public readonly string $fileHash,
        public readonly ?SchoolYear $year,
        public readonly ?string $startsOn,
        public readonly string $changesOn,
    ) {
    }

    /**
     * @param array<string,mixed> $body
     * @throws CodedException `invalid_request` (400), `import_file_invalid` (422), `school_year_not_found` (404),
     *     `validity_outside_school_year` (422), `change_date_in_past` (422)
     */
    public static function fromInput(array $body, Clock $clock, SchoolYears $schoolYears = new SchoolYears()): self
    {
        $table = CsvTable::parse($body['content'] ?? null);
        $mapping = ColumnMapping::fromInput($body['mapping'] ?? null, count($table->columns));
        $fileHash = hash('sha256', $body['content']);
        $today = $clock->today();
        if (!$mapping->hasClass()) {
            return new self($table, $mapping, $fileHash, null, null, $today);
        }
        $yearId = $body['school_year_id'] ?? null;
        if (!is_string($yearId) || $yearId === '') {
            throw new CodedException('invalid_request', 400, 'Bitte das Schuljahr der Klassen angeben (school_year_id).');
        }
        $year = $schoolYears->get($yearId);
        $startsOn = $body['starts_on'] ?? null;
        (new AssignmentRules($clock))->validity($year, $startsOn, null);
        $changesOn = isset($body['changes_on']) ? Validity::day($body['changes_on'], 'den Stichtag für Klassenwechsel') : $today;
        if ($changesOn < $today) {
            throw new CodedException('change_date_in_past', 422, 'Der Stichtag für Klassenwechsel liegt in der Vergangenheit. Er kann frühestens heute sein.');
        }
        return new self($table, $mapping, $fileHash, $year, $startsOn, $changesOn);
    }

    /** Der Stichtag, in das Schuljahr gelegt: vor dessen Beginn der erste, nach dessen Ende der letzte Tag. */
    public function referenceDay(): string
    {
        return $this->year === null ? $this->changesOn : min(max($this->changesOn, $this->year->startsOn), $this->year->endsOn);
    }
}
