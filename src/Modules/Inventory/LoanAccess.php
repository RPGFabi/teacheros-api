<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Modules\Teaching\TeachingRepository;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;

/**
 * Sichtbarkeit der Buchausleihen (Ticket #89, Source of Truth 17.17 Nr. 9, ADR 0002 B6): strenger als die Sicht auf den Bereich. Wer
 * welches Buch hat, auch die Ausleihhistorie eines Exemplars, jeder Hinweis darauf und der Bezug eines Schadens zur Schueler/in
 * sehen nur
 * - die Verantwortlichen der Buecherverwaltung (Policy-Aktion {@see InventoryAccessPolicy::LOANS}, aufgebaut auf der Verantwortung
 *   und nicht auf der Verwaltungssicht) und
 * - die Klassenleitung fuer die Schueler/innen, die HEUTE in ihrer Klasse sind (Tag der Uhr). Zieht eine Schueler/in um, geht die
 *   Sicht mit; ohne Klasse heute sieht sie nur die Verantwortlichen.
 * `inventory.manage` allein und die gewoehnliche Sicht auf die Buecherverwaltung geben nichts davon.
 */
final class LoanAccess
{
    public function __construct(
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly BookAreas $bookAreas = new BookAreas(),
        private readonly TeachingRepository $teaching = new TeachingRepository(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    public function scope(string $accountId): LoanScope
    {
        $areaId = $this->bookAreas->id();
        $all = $areaId !== null && $this->access->can($accountId, InventoryAccessPolicy::LOANS, $areaId);
        return new LoanScope($all, $all ? [] : $this->teaching->ledClassIds($accountId, $this->clock->today()));
    }

    /**
     * Gibt es fuer das Konto etwas unter "Offene Buecher" (Source of Truth 17.17 Nr. 9)? Ja, wenn es eine Buecherverwaltung gibt und
     * das Konto Ausleihen sehen darf (Verantwortliche oder Klassenleitung). Das ist unabhaengig davon, ob es den Bereich selbst sieht:
     * eine Klassenleitung erreicht die offenen Buecher ihrer Klasse auch dann, wenn die Buecherverwaltung fuer sie unsichtbar ist.
     */
    public function hasOpenBooks(string $accountId): bool
    {
        return $this->bookAreas->id() !== null && !$this->scope($accountId)->isEmpty();
    }

    /**
     * Die Klasse heute je Schueler/in (ohne Eintrag: in keiner Klasse).
     *
     * @param list<string> $studentIds
     * @return array<string,array{id:string,name:string}>
     */
    public function classesOf(array $studentIds): array
    {
        return $this->teaching->classesOfStudentsOn(array_values(array_unique($studentIds)), $this->clock->today());
    }

    /**
     * Von den Ausleihen die, die das Konto sehen darf, in der Reihenfolge der Eingabe.
     *
     * @param list<Loan> $loans
     * @return list<Loan>
     */
    public function visible(LoanScope $scope, array $loans): array
    {
        if ($scope->isEmpty()) {
            return [];
        }
        if ($scope->all) {
            return $loans;
        }
        $classes = $this->classesOf(array_map(static fn (Loan $l): string => $l->studentId, $loans));
        return array_values(array_filter($loans, static fn (Loan $l): bool => $scope->sees($classes[$l->studentId]['id'] ?? null)));
    }

    public function today(): string
    {
        return $this->clock->today();
    }
}
