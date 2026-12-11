<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\Students\Student;

/**
 * Das Ergebnis des Abgleichs einer Zeile mit dem Bestand, noch ohne Entscheidung der Verwaltung. `new` und `changed` werden ohne
 * Weiteres uebernommen, `unchanged` aendert nichts; `duplicate` (Dublettenverdacht) und `error` brauchen eine Entscheidung.
 */
final class PlannedRow
{
    public const NEW = 'new';
    public const CHANGED = 'changed';
    public const UNCHANGED = 'unchanged';
    public const DUPLICATE = 'duplicate';
    public const ERROR = 'error';

    /**
     * @param ?string $classId die Klasse aus der Datei
     * @param ?Student $match die eindeutig zugeordnete Schueler/in (`changed`, `unchanged`) ...
     * @param ?MatchSteps $steps ... und was sich an ihr aendert
     * @param list<array{student:Student,steps:MatchSteps}> $candidates moegliche Schueler/innen (`duplicate`)
     */
    public function __construct(
        public readonly ImportRow $row,
        public readonly string $status,
        public readonly ?string $message = null,
        public readonly ?string $classId = null,
        public readonly ?Student $match = null,
        public readonly ?MatchSteps $steps = null,
        public readonly array $candidates = [],
    ) {
    }

    /** Dieselbe Zeile, nachdem der Probelauf an ihr gescheitert ist. */
    public function failed(string $message): self
    {
        return new self($this->row, self::ERROR, $message, $this->classId, $this->match, $this->steps);
    }

    public function needsDecision(): bool
    {
        return $this->status === self::DUPLICATE || $this->status === self::ERROR;
    }

    /** @return array<string,mixed> die JSON-Form der API */
    public function toArray(): array
    {
        return [
            'line' => $this->row->line,
            'status' => $this->status,
            'first_name' => $this->row->firstName,
            'last_name' => $this->row->lastName,
            'birth_date' => $this->row->birthDate === '' ? null : $this->row->birthDate,
            'class_name' => $this->row->className === '' ? null : $this->row->className,
            'message' => $this->message,
            'student_id' => $this->match?->id,
            'changes' => $this->steps?->toArray() ?? [],
            'candidates' => array_map(static fn (array $c): array => $c['student']->toArray() + ['changes' => $c['steps']->toArray()], $this->candidates),
        ];
    }
}
