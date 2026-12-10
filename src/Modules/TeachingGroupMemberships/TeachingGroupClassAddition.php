<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

/**
 * Ergebnis des Sammelhinzufuegens aus einer Klasse (Ticket #74): der Stichtag, die neu angelegten Mitgliedschaften und die
 * uebersprungenen Schueler/innen mit Grund: schon Mitglied ab dem Stichtag, oder nicht an allen Tagen aktiv (Austritt, Ticket #75).
 */
final class TeachingGroupClassAddition
{
    /**
     * @param list<TeachingGroupMembershipView> $added
     * @param list<array{student:array{id:string,first_name:string,last_name:string},reason:string}> $skipped Grund `already_member` oder der Code der Aktivitaetspruefung (`student_inactive`, `membership_after_leave`)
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
            'skipped' => $this->skipped,
        ];
    }
}
