<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

/** Was der Import an einer vorhandenen Schueler/in aendert: Geburtsdatum nachtragen, in eine Klasse aufnehmen oder die Klasse wechseln. */
final class MatchSteps
{
    /**
     * @param ?string $addBirthDate das fehlende Geburtsdatum
     * @param array{class_id:string,class_name:string,starts_on:?string}|null $join neue Klassenmitgliedschaft (ohne Beginn ab Schuljahresbeginn)
     * @param array{membership_id:string,from_name:string,class_id:string,class_name:string,changes_on:string}|null $change Klassenwechsel
     */
    public function __construct(
        public readonly ?string $addBirthDate = null,
        public readonly ?array $join = null,
        public readonly ?array $change = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->addBirthDate === null && $this->join === null && $this->change === null;
    }

    /** @return list<array<string,?string>> fuer die Vorschau */
    public function toArray(): array
    {
        $changes = [];
        if ($this->addBirthDate !== null) {
            $changes[] = ['type' => 'birth_date_added', 'to' => $this->addBirthDate];
        }
        if ($this->join !== null) {
            $changes[] = ['type' => 'class_joined', 'to' => $this->join['class_name'], 'on' => $this->join['starts_on']];
        }
        if ($this->change !== null) {
            $changes[] = ['type' => 'class_changed', 'from' => $this->change['from_name'], 'to' => $this->change['class_name'], 'on' => $this->change['changes_on']];
        }
        return $changes;
    }
}
