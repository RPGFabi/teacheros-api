<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/** Geprueftes Anlegen und Bearbeiten eines Buchtitels (Ticket #88): Name 1 bis 120 Zeichen, ISBN optional und gueltig (wird als ISBN-13 gespeichert). */
final class BookTitleInput
{
    public const MAX_TITLE_LENGTH = 120;

    private function __construct(
        public readonly string $title,
        public readonly ?string $isbn,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $title, mixed $isbn): self
    {
        return new self(InventoryText::required($title, self::MAX_TITLE_LENGTH, 'den Titel'), self::isbn($isbn));
    }

    /**
     * Die ISBN als ISBN-13 ohne Trennzeichen; leer oder fehlend ist null.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function isbn(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $isbn = is_string($value) ? Isbn::normalize($value) : null;
        return $isbn ?? throw new CodedException('invalid_request', 400, 'Bitte eine gültige ISBN-13 oder ISBN-10 angeben (isbn).');
    }
}
