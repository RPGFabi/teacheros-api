<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\ClassMemberships\ClassMemberships;
use TeacherOS\Modules\Students\Students;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Uuid;

/**
 * Schuelerimport aus CSV (Ticket #21, CORE-04, GLOSSARY.md: Schuelerimport): Probelauf, dann Uebernahme. Beide gleichen die Datei
 * mit dem Bestand ab ({@see ImportPlanner}) und fuehren die Zeilen ueber die Dienste der Schueler/innen und der
 * Klassenmitgliedschaften aus, der Probelauf in einer Transaktion, die er danach zuruecknimmt. So gelten in der Vorschau genau die
 * Regeln der Uebernahme.
 *
 * Der Server behaelt vom Probelauf nur Pruefsummen. Die Uebernahme bekommt die Datei noch einmal, gleicht neu ab und lehnt ab,
 * wenn der Abgleich nicht mehr dem gezeigten entspricht. Sie ist alles oder nichts; ein wiederholter Aufruf aendert nichts mehr.
 * Geloescht, deaktiviert oder umbenannt wird nie.
 */
final class StudentImports
{
    private const LOCK = 'teacheros.student_imports';
    private const LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly ImportPlanner $planner,
        private readonly Students $students,
        private readonly ClassMemberships $classMemberships,
        private readonly StudentImportRepository $repository = new StudentImportRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /**
     * Probelauf: die Zeilen mit ihrem Status; am Bestand aendert er nichts.
     *
     * @return array{id:string,already_imported:bool,rows:list<PlannedRow>}
     * @throws CodedException `student_imports_busy` (503)
     */
    public function preview(Actor $actor, ImportRequest $request): array
    {
        try {
            $this->exclusively(function () use ($actor, $request): never {
                $plan = $this->planner->plan($request);
                $errors = $this->execute($actor, $request, $plan, ImportDecisions::fromInput(null))['errors'];
                $rows = array_map(static fn (PlannedRow $r): PlannedRow => isset($errors[$r->row->line]) ? $r->failed($errors[$r->row->line]) : $r, $plan);
                throw new DryRunFinished($rows, self::planHash($request, $plan));
            });
        } catch (DryRunFinished $result) {
            $id = Uuid::v4();
            $alreadyImported = $this->repository->wasCommitted($request->fileHash);
            $this->repository->insert($id, $request->fileHash, $result->planHash);
            return ['id' => $id, 'already_imported' => $alreadyImported, 'rows' => $result->rows];
        }
    }

    /**
     * Uebernimmt einen Probelauf in einer Transaktion. Ist er schon uebernommen, kommt nur sein Ergebnis zurueck.
     *
     * @return array{created:int,changed:int,unchanged:int,skipped:int}
     * @throws CodedException `student_import_not_found` (404), `import_file_changed` (409), `import_outdated` (409),
     *     `import_unresolved` (409), `import_rows_failed` (409), `invalid_request` (400), `student_imports_busy` (503)
     */
    public function commit(Actor $actor, string $id, ImportRequest $request, ImportDecisions $decisions): array
    {
        return $this->exclusively(function () use ($actor, $id, $request, $decisions): array {
            $import = $this->repository->lock($id) ?? throw new CodedException('student_import_not_found', 404, 'Diesen Probelauf gibt es nicht. Bitte die Datei neu prüfen.');
            if ($import['file_hash'] !== $request->fileHash) {
                throw new CodedException('import_file_changed', 409, 'Das ist nicht die geprüfte Datei. Bitte neu prüfen.');
            }
            if ($import['committed_at'] !== null) {
                return [
                    'created' => (int) $import['created_count'],
                    'changed' => (int) $import['changed_count'],
                    'unchanged' => (int) $import['unchanged_count'],
                    'skipped' => (int) $import['skipped_count'],
                ];
            }
            $plan = $this->planner->plan($request);
            if (!hash_equals($import['plan_hash'], self::planHash($request, $plan))) {
                throw new CodedException('import_outdated', 409, 'Seit dem Probelauf haben sich Daten oder Angaben geändert. Bitte die Datei neu prüfen; es wurde nichts übernommen.');
            }
            $decisions->assertComplete($plan);
            ['counts' => $counts, 'errors' => $errors] = $this->execute($actor, $request, $plan, $decisions);
            if ($errors !== []) {
                $lines = array_keys($errors);
                throw new CodedException('import_rows_failed', 409, "Zeile {$lines[0]}: {$errors[$lines[0]]} Es wurde nichts übernommen."
                    . (count($lines) > 1 ? ' Ebenfalls betroffen: Zeile ' . ImportDecisions::lines(array_slice($lines, 1)) . '.' : ''));
            }
            $this->repository->commit($id, $counts);
            $this->audit->record($actor, AuditLog::STUDENT_IMPORT_COMMITTED, 'student_import', $id, ['school_year_id' => $request->year?->id, ...$counts]);
            return $counts;
        });
    }

    /**
     * Fuehrt die Zeilen aus. Scheitert eine, ist nur ihre Arbeit zurueckgenommen (Savepoint) und ihre Meldung steht in `errors`;
     * offene Zeilen bleiben liegen.
     *
     * @param list<PlannedRow> $plan
     * @return array{counts:array{created:int,changed:int,unchanged:int,skipped:int},errors:array<int,string>}
     */
    private function execute(Actor $actor, ImportRequest $request, array $plan, ImportDecisions $decisions): array
    {
        $counts = ['created' => 0, 'changed' => 0, 'unchanged' => 0, 'skipped' => 0];
        $errors = [];
        foreach ($plan as $row) {
            if ($decisions->skips($row)) {
                $counts['skipped']++;
                continue;
            }
            if ($row->needsDecision() && !$decisions->decided($row)) {
                continue;
            }
            try {
                $counts[Transactions::run(fn (): string => $this->executeRow($actor, $request, $row, $decisions))]++;
            } catch (CodedException $e) {
                $errors[$row->row->line] = $e->getMessage();
            }
        }
        return ['counts' => $counts, 'errors' => $errors];
    }

    /** @return 'created'|'changed'|'unchanged' */
    private function executeRow(Actor $actor, ImportRequest $request, PlannedRow $row, ImportDecisions $decisions): string
    {
        $target = $decisions->target($row);
        if ($target === null) {
            $input = $row->row->input ?? throw new \LogicException('Eine Zeile mit Fehler laesst sich nicht anlegen.');
            $student = $this->students->create($actor, $input);
            if ($row->classId !== null) {
                $this->classMemberships->create($actor, $row->classId, $student->id, $request->startsOn, null);
            }
            return 'created';
        }
        [$student, $steps] = $target;
        if ($steps->addBirthDate !== null) {
            $this->students->addBirthDate($actor, $student->id, $steps->addBirthDate);
        }
        if ($steps->join !== null) {
            $this->classMemberships->create($actor, $steps->join['class_id'], $student->id, $steps->join['starts_on'], null);
        }
        if ($steps->change !== null) {
            $this->classMemberships->change($actor, $steps->change['membership_id'], $steps->change['class_id'], $steps->change['changes_on']);
        }
        return $steps->isEmpty() ? 'unchanged' : 'changed';
    }

    /**
     * Pruefsumme ueber alles, was die Verwaltung im Probelauf gesehen und bestaetigt hat: Angaben und Abgleich jeder Zeile.
     *
     * @param list<PlannedRow> $plan
     */
    private static function planHash(ImportRequest $request, array $plan): string
    {
        return hash('sha256', json_encode([
            $request->year?->id,
            $request->startsOn,
            $request->changesOn,
            array_map(static fn (PlannedRow $r): array => [$r->classId, $r->toArray()], $plan),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Probelaeufe und Uebernahmen laufen nacheinander: Beide sperren viele Zeilen.
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     */
    private function exclusively(\Closure $work): mixed
    {
        return Transactions::underLock(
            self::LOCK,
            self::LOCK_WAIT_SECONDS,
            static fn (): CodedException => new CodedException('student_imports_busy', 503, 'Gerade läuft ein anderer Schülerimport. Bitte gleich noch einmal versuchen.'),
            $work,
        );
    }
}
