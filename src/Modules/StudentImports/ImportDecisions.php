<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\Students\Student;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Entscheidungen der Verwaltung je Zeilennummer: `skip` (jede Zeile), `create` (Dublettenverdacht: trotzdem neu anlegen) oder
 * die Kennung einer vorgeschlagenen Schueler/in (Dublettenverdacht: das ist sie).
 */
final class ImportDecisions
{
    private const SKIP = 'skip';
    private const CREATE = 'create';

    /** @param array<int,string> $byLine */
    private function __construct(private readonly array $byLine)
    {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $input): self
    {
        $byLine = [];
        foreach (is_array($input) ? $input : ($input === null ? [] : ['']) as $line => $decision) {
            if (!is_int($line) || !is_string($decision) || $decision === '') {
                throw self::invalid('Bitte die Entscheidungen je Zeilennummer angeben (decisions).');
            }
            $byLine[$line] = $decision;
        }
        return new self($byLine);
    }

    /**
     * Passt jede Entscheidung zu ihrer Zeile, ist keine Zeile offen und keine Schueler/in zweimal zugeordnet?
     *
     * @param list<PlannedRow> $plan
     * @throws CodedException `invalid_request` (400), `import_unresolved` (409)
     */
    public function assertComplete(array $plan): void
    {
        $open = [];
        $lineOf = [];
        $unknown = $this->byLine;
        foreach ($plan as $row) {
            $line = $row->row->line;
            unset($unknown[$line]);
            $decision = $this->byLine[$line] ?? null;
            $student = $this->target($row)[0] ?? null;
            if ($decision === null && $row->needsDecision()) {
                $open[] = $line;
            }
            $fits = $decision === null || $decision === self::SKIP || ($row->status === PlannedRow::DUPLICATE && ($decision === self::CREATE || $student !== null));
            if (!$fits) {
                throw self::invalid("Die Entscheidung zu Zeile {$line} passt nicht zu dieser Zeile.");
            }
            if ($student !== null) {
                if (isset($lineOf[$student->id])) {
                    throw self::invalid("Die Zeilen {$lineOf[$student->id]} und {$line} sind derselben Schüler/in zugeordnet. Bitte eine davon überspringen.");
                }
                $lineOf[$student->id] = $line;
            }
        }
        if ($unknown !== []) {
            throw self::invalid('Es gibt eine Entscheidung zu einer Zeile, die die Datei nicht hat.');
        }
        if ($open !== []) {
            throw new CodedException('import_unresolved', 409, 'Bitte zuerst alle Zeilen mit Dublettenverdacht oder Fehler klären. Offen: Zeile ' . self::lines($open) . '.');
        }
    }

    public function decided(PlannedRow $row): bool
    {
        return isset($this->byLine[$row->row->line]);
    }

    public function skips(PlannedRow $row): bool
    {
        return ($this->byLine[$row->row->line] ?? null) === self::SKIP;
    }

    /**
     * Die vorhandene Schueler/in, zu der die Zeile gehoert, und was sich an ihr aendert; null, wenn die Zeile niemandem zugeordnet
     * ist (neu, uebersprungen oder offen).
     *
     * @return array{0:Student,1:MatchSteps}|null
     */
    public function target(PlannedRow $row): ?array
    {
        if ($this->skips($row)) {
            return null;
        }
        if ($row->match !== null && $row->steps !== null) {
            return [$row->match, $row->steps];
        }
        foreach ($row->candidates as $candidate) {
            if ($candidate['student']->id === ($this->byLine[$row->row->line] ?? null)) {
                return [$candidate['student'], $candidate['steps']];
            }
        }
        return null;
    }

    /** @param list<int> $lines */
    public static function lines(array $lines): string
    {
        return implode(', ', array_slice($lines, 0, 10)) . (count($lines) > 10 ? ' und ' . (count($lines) - 10) . ' weitere' : '');
    }

    private static function invalid(string $message): CodedException
    {
        return new CodedException('invalid_request', 400, $message);
    }
}
