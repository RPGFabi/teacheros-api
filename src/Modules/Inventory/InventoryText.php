<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/** Gemeinsame Eingaberegeln des Inventars: Namen und freie Texte, getrimmt und NFC wie bei den Stammdaten ({@see Text}). */
final class InventoryText
{
    /**
     * Ein Pflichttext von 1 bis $max Zeichen.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function required(mixed $value, int $max, string $what): string
    {
        $text = is_string($value) ? Text::clean($value) : '';
        $length = mb_strlen($text);
        if ($length < 1 || $length > $max) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} mit 1 bis {$max} Zeichen angeben.");
        }
        return $text;
    }

    /**
     * Ein freier Text bis $max Zeichen; leer oder fehlend ist null.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function optional(mixed $value, int $max, string $what): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} als Text angeben.");
        }
        $text = Text::clean($value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} mit höchstens {$max} Zeichen angeben.");
        }
        return $text;
    }

    /** Schluessel der Eindeutigkeit eines Namens: ohne Ruecksicht auf Gross-/Kleinschreibung. */
    public static function key(string $name): string
    {
        return Text::normalized(mb_strtolower($name));
    }

    /**
     * Ein Kalendertag `JJJJ-MM-TT`, der existiert und nicht nach $today liegt; fehlt er, gilt $today.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function day(mixed $value, string $today): string
    {
        if ($value === null) {
            return $today;
        }
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new CodedException('invalid_request', 400, 'Bitte das Datum als JJJJ-MM-TT angeben.');
        }
        if ($value > $today) {
            throw new CodedException('invalid_request', 400, 'Das Datum darf nicht in der Zukunft liegen.');
        }
        return $value;
    }
}
