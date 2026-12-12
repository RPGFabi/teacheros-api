<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Welche Ausleihen ein Konto sehen darf (Ticket #89, Source of Truth 17.17 Nr. 9): alle (die Verantwortlichen der Buecherverwaltung)
 * oder die der Schueler/innen, die heute in einer der geleiteten Klassen sind (Klassenleitung). Ohne beides sieht das Konto keine
 * Ausleihe und erfaehrt auch nichts davon, gleich welche Rechte es sonst im Inventar hat.
 */
final class LoanScope
{
    /** @param list<string> $classIds die Klassen, die das Konto heute leitet */
    public function __construct(
        public readonly bool $all,
        public readonly array $classIds,
    ) {
    }

    public function isEmpty(): bool
    {
        return !$this->all && $this->classIds === [];
    }

    /** Darf das Konto die Ausleihen einer Schueler/in sehen, die heute in dieser Klasse ist (null: in keiner)? */
    public function sees(?string $classId): bool
    {
        return $this->all || ($classId !== null && in_array($classId, $this->classIds, true));
    }
}
