<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Vor- und Nachname einer Person (GLOSSARY.md: Person), auch einer Schueler/in, beim Anlegen wie beim Umbenennen gleich: je 1 bis
 * 60 Zeichen nach dem Trimmen. Wie bei Klassenbezeichnungen ({@see \TeacherOS\Modules\Classes\ClassAttributes}) wird
 * Unicode-bewusst getrimmt und, mit ext-intl, nach NFC normalisiert. Namen muessen nicht eindeutig sein; der Schluessel
 * ({@see self::key()}) dient nur dem Dublettenhinweis.
 */
final class PersonName
{
    public const MAX_LENGTH = 60;

    private function __construct(
        public readonly string $firstName,
        public readonly string $lastName,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $firstName, mixed $lastName): self
    {
        return new self(self::part($firstName, 'den Vornamen'), self::part($lastName, 'den Nachnamen'));
    }

    /**
     * Vergleichsschluessel fuer den Dublettenhinweis: beide Namen ohne Ruecksicht auf Gross-/Kleinschreibung, getrennt durch ein
     * Zeichen, das in Namen nicht vorkommt. Einfache Kleinschreibung (ein Zeichen bleibt ein Zeichen), damit der Schluessel nie
     * laenger als 2 * MAX_LENGTH + 1 wird und in `persons.name_key` passt; `mb_strtolower` macht etwa aus "İ" zwei Zeichen.
     */
    public function key(): string
    {
        return mb_convert_case($this->firstName, MB_CASE_LOWER_SIMPLE) . "\n" . mb_convert_case($this->lastName, MB_CASE_LOWER_SIMPLE);
    }

    private static function part(mixed $value, string $what): string
    {
        $clean = is_string($value) ? Text::clean($value) : '';
        $length = mb_strlen($clean);
        if ($length < 1 || $length > self::MAX_LENGTH) {
            throw new CodedException('invalid_request', 400, 'Bitte ' . $what . ' mit 1 bis ' . self::MAX_LENGTH . ' Zeichen angeben.');
        }
        return $clean;
    }
}
