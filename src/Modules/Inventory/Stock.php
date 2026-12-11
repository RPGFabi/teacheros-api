<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Ein Bestand (GLOSSARY.md: Bestand): ein Vorrat gleicher Dinge oder eines Stoffs mit Menge in einer frei gewaehlten Einheit und
 * optionalem Mindestbestand. Die Menge aendert nur das Buchungsjournal ({@see StockJournal}).
 */
final class Stock
{
    public function __construct(
        public readonly string $id,
        public readonly string $areaId,
        public readonly string $name,
        public readonly string $unit,
        public readonly Quantity $quantity,
        public readonly ?Quantity $minimum,
        public readonly ?string $description,
        public readonly ?string $locationId,
    ) {
    }

    /** Liegt der Bestand unter seinem Mindestbestand (GLOSSARY.md: Bestand)? Ohne Mindestbestand nie. */
    public function isBelowMinimum(): bool
    {
        return $this->minimum !== null && $this->quantity->isLessThan($this->minimum);
    }
}
