<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/** Geprueftes Anlegen und Bearbeiten eines Bestands (Ticket #86): Name 1 bis 120, Einheit 1 bis 20 Zeichen (frei gewaehlt), optional Mindestbestand, Beschreibung, Lagerort. */
final class StockInput
{
    public const MAX_NAME_LENGTH = 120;
    public const MAX_UNIT_LENGTH = 20;

    private function __construct(
        public readonly string $name,
        public readonly string $unit,
        public readonly ?Quantity $minimum,
        public readonly ?string $description,
        public readonly ?string $locationId,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $name, mixed $unit, mixed $minimum, mixed $description, mixed $locationId): self
    {
        if ($locationId !== null && (!is_string($locationId) || strlen($locationId) !== 36)) {
            throw new CodedException('invalid_request', 400, 'Bitte einen gültigen Lagerort angeben (location_id).');
        }
        return new self(
            InventoryText::required($name, self::MAX_NAME_LENGTH, 'eine Bezeichnung'),
            InventoryText::required($unit, self::MAX_UNIT_LENGTH, 'eine Einheit'),
            $minimum === null || $minimum === '' ? null : Quantity::fromInput($minimum, 'den Mindestbestand (minimum)'),
            InventoryText::optional($description, ItemInput::MAX_DESCRIPTION_LENGTH, 'die Beschreibung'),
            $locationId,
        );
    }
}
