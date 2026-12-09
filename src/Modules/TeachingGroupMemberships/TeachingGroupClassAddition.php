<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

/**
 * Ergebnis des Sammelhinzufuegens aus einer Klasse (Ticket #74): der Stichtag, die neu angelegten Mitgliedschaften und die
 * uebersprungenen Schueler/innen, die der Fachgruppe ab dem Stichtag schon angehoerten.
 */
final class TeachingGroupClassAddition
{
    /**
     * @param list<TeachingGroupMembershipView> $added
     * @param list<array{id:string,first_name:string,last_name:string}> $skipped
     */
    public function __construct(
        public readonly string $on,
        public readonly array $added,
        public readonly array $skipped,
    ) {
    }

    /** @return array{on:string,added:list<array<string,mixed>>,skipped:list<array{student:array{id:string,first_name:string,last_name:string},reason:string}>} */
    public function toArray(): array
    {
        return [
            'on' => $this->on,
            'added' => array_map(static fn (TeachingGroupMembershipView $v): array => $v->toArray(), $this->added),
            'skipped' => array_map(static fn (array $student): array => ['student' => $student, 'reason' => 'already_member'], $this->skipped),
        ];
    }
}
