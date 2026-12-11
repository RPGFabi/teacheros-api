<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Modules\Persons\PersonName;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Geprueftes Anlegen einer Schueler/in (GLOSSARY.md: Schueler/in): Name ({@see PersonName}) und optionales Geburtsdatum als
 * Kalendertag `JJJJ-MM-TT`, nicht vor 1900 und nicht nach heute (Uhr der Schule).
 */
final class StudentInput
{
    public const EARLIEST_BIRTH_DATE = '1900-01-01';

    private function __construct(
        public readonly PersonName $name,
        public readonly ?string $birthDate,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $firstName, mixed $lastName, mixed $birthDate, Clock $clock): self
    {
        $name = PersonName::fromInput($firstName, $lastName);
        return new self($name, $birthDate === null ? null : self::birthDate($birthDate, $clock->today()));
    }

    private static function birthDate(mixed $value, string $today): string
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new CodedException('invalid_request', 400, 'Bitte das Geburtsdatum als Kalendertag im Format JJJJ-MM-TT angeben oder weglassen.');
        }
        if ($value < self::EARLIEST_BIRTH_DATE || $value > $today) {
            throw new CodedException('invalid_request', 400, 'Das Geburtsdatum darf nicht vor 1900 liegen und nicht in der Zukunft.');
        }
        return $value;
    }
}
