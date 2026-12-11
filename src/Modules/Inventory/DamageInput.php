<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Geprueftes Melden eines Schadens (Ticket #87): Text von 1 bis 500 Zeichen und der Tag der Meldung (Vorgabe heute, nie in der
 * Zukunft). Auch fuer die Meldung bei der Rueckgabe eines Exemplars (Ticket #89) gedacht.
 */
final class DamageInput
{
    public const MAX_DESCRIPTION_LENGTH = 500;

    private function __construct(
        public readonly string $description,
        public readonly string $day,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $description, mixed $day, string $today): self
    {
        return new self(
            InventoryText::required($description, self::MAX_DESCRIPTION_LENGTH, 'eine Beschreibung des Schadens'),
            InventoryText::day($day, $today),
        );
    }
}
