<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Eine CSV-Datei als Tabelle: Kopfzeile und Datenzeilen. Der Text kommt als UTF-8 an (das Web wandelt Windows-1252 aus Excel um).
 * Trennzeichen ist das in der Kopfzeile haeufigste aus Semikolon, Komma und Tabulator. Eine Zeile traegt ihre Nummer wie im
 * Tabellenprogramm (die Kopfzeile ist 1); leere Zeilen fallen weg, zaehlen aber mit.
 */
final class CsvTable
{
    public const MAX_BYTES = 1_048_576;
    public const MAX_ROWS = 2000;
    private const MAX_COLUMNS = 100;

    /**
     * @param list<string> $columns die Kopfzeile
     * @param array<int,list<string>> $rows Datenzeilen nach Zeilennummer, jede mindestens so breit wie die Kopfzeile
     */
    private function __construct(
        public readonly array $columns,
        public readonly array $rows,
    ) {
    }

    /** @throws CodedException `invalid_request` (400), `import_file_invalid` (422) */
    public static function parse(mixed $content): self
    {
        if (!is_string($content) || !mb_check_encoding($content, 'UTF-8')) {
            throw new CodedException('invalid_request', 400, 'Bitte den Inhalt der CSV-Datei als Text angeben (content).');
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw self::invalid('Die Datei ist zu groß. Erlaubt ist höchstens 1 MB.');
        }
        $text = str_replace(["\r\n", "\r"], "\n", str_starts_with($content, "\u{FEFF}") ? substr($content, 3) : $content);
        // Ein nicht geschlossenes Anfuehrungszeichen verschluckte sonst still alle folgenden Zeilen.
        if (substr_count($text, '"') % 2 !== 0) {
            throw self::invalid('In der Datei ist ein Anführungszeichen nicht geschlossen.');
        }
        $records = self::records($text);
        $columns = array_map(Text::clean(...), $records[1] ?? []);
        if (count($columns) < 2 || count($columns) > self::MAX_COLUMNS) {
            throw self::invalid('Die erste Zeile muss die Spaltenüberschriften enthalten, getrennt durch Semikolon, Komma oder Tabulator (mindestens Vorname und Nachname).');
        }
        unset($records[1]);
        $rows = array_map(
            static fn (array $cells): array => array_pad($cells, count($columns), ''),
            array_filter($records, static fn (array $cells): bool => Text::trimmed(implode('', $cells)) !== ''),
        );
        if ($rows === []) {
            throw self::invalid('Die Datei enthält außer den Spaltenüberschriften keine Zeilen.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw self::invalid('Die Datei hat zu viele Zeilen. Erlaubt sind höchstens ' . self::MAX_ROWS . '; bitte aufteilen.');
        }
        return new self($columns, $rows);
    }

    /** @return array<int,list<string>> alle Zeilen nach Nummer, ab 1 */
    private static function records(string $text): array
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('php://temp laesst sich nicht oeffnen.');
        }
        fwrite($stream, $text);
        rewind($stream);
        $delimiter = self::delimiter(explode("\n", $text, 2)[0]);
        $records = [];
        for ($line = 1; ($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false; $line++) {
            $records[$line] = array_map('strval', $cells);
        }
        fclose($stream);
        return $records;
    }

    private static function delimiter(string $header): string
    {
        $outsideQuotes = (string) preg_replace('/"[^"]*"/', '', $header);
        $counts = [];
        foreach ([';', ',', "\t"] as $candidate) {
            $counts[$candidate] = substr_count($outsideQuotes, $candidate);
        }
        arsort($counts);
        return (string) array_key_first($counts);
    }

    private static function invalid(string $message): CodedException
    {
        return new CodedException('import_file_invalid', 422, $message);
    }
}
