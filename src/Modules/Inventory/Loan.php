<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Eine Buchausleihe (Ticket #89, GLOSSARY.md: Buchausleihe): ein Exemplar ({@see self::$itemId}, das Einzelstueck) bei einer
 * Schueler/in (die Person, nie eine Mitgliedschaft). Offen ist sie, bis sie durch Rueckgabe oder Verlust endet; nichts anderes
 * beendet sie.
 */
final class Loan
{
    public const RETURNED = 'returned';
    public const LOST = 'lost';

    public function __construct(
        public readonly string $id,
        public readonly string $itemId,
        public readonly string $studentId,
        public readonly string $areaId,
        public readonly string $issuedOn,
        public readonly string $issuedBy,
        public readonly ?string $endedOn,
        public readonly ?string $endKind,
        public readonly ?string $endedBy,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->endedOn === null;
    }
}
