<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Modules\Students\StudentInput;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Eine gelesene Datenzeile: die angezeigten Werte und, wenn sie gueltig ist, die geprueften Angaben der Schueler/in (dieselben
 * Regeln wie beim Anlegen, {@see StudentInput}); sonst die Fehlermeldung.
 */
final class ImportRow
{
    private const SHOWN_LENGTH = 100;

    private function __construct(
        public readonly int $line,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $birthDate,
        public readonly string $className,
        public readonly ?StudentInput $input,
        public readonly ?string $error,
    ) {
    }

    /** @param list<string> $cells */
    public static function read(int $line, array $cells, int $columnCount, ColumnMapping $mapping, Clock $clock): self
    {
        $raw = array_map(Text::clean(...), $mapping->pick($cells));
        $input = null;
        $error = null;
        try {
            if (Text::trimmed(implode('', array_slice($cells, $columnCount))) !== '') {
                throw new CodedException('invalid_request', 400, 'Die Zeile hat mehr Spalten als die Überschrift.');
            }
            $input = StudentInput::fromInput($raw['first_name'], $raw['last_name'], self::birthDate($raw['birth_date']), $clock);
        } catch (CodedException $e) {
            $error = $e->getMessage();
        }
        $shown = static fn (string $value): string => mb_substr($value, 0, self::SHOWN_LENGTH);
        return new self(
            $line,
            $shown($raw['first_name']),
            $shown($raw['last_name']),
            $shown($input?->birthDate ?? $raw['birth_date']),
            $shown($raw['class']),
            $input,
            $error,
        );
    }

    /** `T.M.JJJJ` (wie aus Excel) wird zu `JJJJ-MM-TT`; den erlaubten Zeitraum prueft {@see StudentInput}. Leer ist kein Geburtsdatum. */
    private static function birthDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $m) === 1) {
            [$year, $month, $day] = [$m[3], $m[2], $m[1]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1) {
            [$year, $month, $day] = [$m[1], $m[2], $m[3]];
        } else {
            throw new CodedException('invalid_request', 400, 'Das Geburtsdatum ist nicht lesbar. Erlaubt sind TT.MM.JJJJ und JJJJ-MM-TT.');
        }
        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            throw new CodedException('invalid_request', 400, 'Diesen Tag gibt es nicht. Bitte das Geburtsdatum berichtigen.');
        }
        return sprintf('%s-%02d-%02d', $year, (int) $month, (int) $day);
    }
}
