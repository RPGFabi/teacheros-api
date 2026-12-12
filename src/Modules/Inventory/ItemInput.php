<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/** Geprueftes Anlegen und Bearbeiten eines Einzelstuecks (Ticket #86): Name 1 bis 120 Zeichen, Beschreibung bis 500, Lagerort optional. */
final class ItemInput
{
    public const MAX_NAME_LENGTH = 120;
    public const MAX_DESCRIPTION_LENGTH = 500;
    public const MAX_REASON_LENGTH = 200;

    private function __construct(
        public readonly string $name,
        public readonly ?string $description,
        public readonly ?string $locationId,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $name, mixed $description, mixed $locationId): self
    {
        if ($locationId !== null && (!is_string($locationId) || strlen($locationId) !== 36)) {
            throw new CodedException('invalid_request', 400, 'Bitte einen gültigen Lagerort angeben (location_id).');
        }
        return new self(
            InventoryText::required($name, self::MAX_NAME_LENGTH, 'eine Bezeichnung'),
            InventoryText::optional($description, self::MAX_DESCRIPTION_LENGTH, 'die Beschreibung'),
            $locationId,
        );
    }
}
