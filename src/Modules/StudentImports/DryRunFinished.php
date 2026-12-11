<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

/** Beendet die Transaktion des Probelaufs mit einem Rollback und traegt sein Ergebnis nach aussen. */
final class DryRunFinished extends \Exception
{
    /** @param list<PlannedRow> $rows */
    public function __construct(public readonly array $rows, public readonly string $planHash)
    {
        parent::__construct('Probelauf beendet');
    }
}
