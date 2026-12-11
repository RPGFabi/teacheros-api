<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\SchoolYears\SchoolYear;
use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Security\AuthenticationMiddleware;

/**
 * Endpunkte des Schuelerimports (Ticket #21): Spalten lesen, Probelauf, Uebernahme. Modulpruefung und Rechte stehen an der Route
 * ({@see StudentImportRoutes}); Fehler mit Code uebersetzt der ApiRouter.
 */
final class StudentImportsController
{
    public function __construct(private readonly StudentImports $imports, private readonly Clock $clock)
    {
    }

    /** Die Spalten der Datei mit Vorschlag fuer die Zuordnung und den Schuljahren zur Auswahl (ohne `school_years.view`). */
    public function inspect(Request $request, Response $response): void
    {
        $table = CsvTable::parse($request->getBody('content'));
        $response->json([
            'columns' => $table->columns,
            'row_count' => count($table->rows),
            'suggested_mapping' => ColumnMapping::suggest($table->columns),
            'school_years' => array_map(static fn (SchoolYear $y): array => $y->toArray(), (new SchoolYears())->list()),
        ]);
    }

    public function preview(Request $request, Response $response): void
    {
        $result = $this->imports->preview(AuthenticationMiddleware::actor(), ImportRequest::fromInput($request->getBody(), $this->clock));
        $response->json([
            'import' => ['id' => $result['id'], 'already_imported' => $result['already_imported']],
            'rows' => array_map(static fn (PlannedRow $r): array => $r->toArray(), $result['rows']),
        ]);
    }

    public function commit(Request $request, Response $response): void
    {
        $id = (string) $request->getParam('id');
        $counts = $this->imports->commit(
            AuthenticationMiddleware::actor(),
            $id,
            ImportRequest::fromInput($request->getBody(), $this->clock),
            ImportDecisions::fromInput($request->getBody('decisions')),
        );
        $response->json(['import' => ['id' => $id, ...$counts]]);
    }
}
