<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Liest die CSV-Datei zur Uebernahme vorhandener Exemplare (Ticket #88). Das Format ist einfach und dokumentiert (docs/workspace.md):
 * eine Kopfzeile mit den Spalten `Titel`, `ISBN` (optional) und `Strichcode`, danach je Exemplar eine Zeile. Der Aufbau der
 * Exportdatei des bisherigen Programms ist nicht bekannt; wer sie in dieses Format bringt, kann sie uebernehmen.
 *
 * Die Datei darf aus Excel kommen: Trennzeichen `;`, `,` oder Tabulator (erkannt an der Kopfzeile), Anfuehrungszeichen nach RFC 4180,
 * Zeichensatz UTF-8 mit oder ohne BOM, UTF-16 mit BOM oder, wenn die Datei kein gueltiges UTF-8 ist, Windows-1252. Leere Zeilen
 * zaehlen nicht. Die Zeilennummern in Meldungen sind die Zeilen der Datei (Kopfzeile = 1).
 */
final class CopyCsv
{
    public const MAX_BYTES = 1_000_000;
    public const MAX_ROWS = 5000;

    private const HEADERS = [
        'title' => ['titel', 'buchtitel', 'title', 'bezeichnung'],
        'isbn' => ['isbn'],
        'barcode' => ['strichcode', 'barcode', 'nummer', 'exemplarnummer', 'code'],
    ];

    /**
     * @return array{encoding:string,delimiter:string,rows:list<array{line:int,title:string,isbn:string,barcode:string}>}
     * @throws CodedException `invalid_request` (400), `import_file_too_large` (400), `import_header_invalid` (400)
     */
    public static function parse(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new CodedException('import_file_too_large', 400, 'Die Datei ist größer als ' . intdiv(self::MAX_BYTES, 1000) . ' kB. Bitte teilen Sie sie auf.');
        }
        [$text, $encoding] = self::decode($bytes);
        $first = strtok($text, "\n");
        $delimiter = self::delimiter($first === false ? '' : $first);

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $header = null;
        $rows = [];
        $line = 1;
        $position = 0;
        while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $startLine = $line;
            $end = (int) ftell($stream);
            $line += substr_count(substr($text, $position, $end - $position), "\n");
            $position = $end;
            if ($record === [null] || self::blank($record)) {
                continue;
            }
            if ($header === null) {
                $header = self::columns($record);
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new CodedException('import_file_too_large', 400, 'Die Datei hat mehr als ' . self::MAX_ROWS . ' Zeilen. Bitte teilen Sie sie auf.');
            }
            $cell = static fn (string $column): string => isset($header[$column]) ? trim((string) ($record[$header[$column]] ?? '')) : '';
            $rows[] = ['line' => $startLine, 'title' => $cell('title'), 'isbn' => $cell('isbn'), 'barcode' => $cell('barcode')];
        }
        fclose($stream);
        if ($header === null) {
            throw self::headerInvalid();
        }
        return ['encoding' => $encoding, 'delimiter' => $delimiter, 'rows' => $rows];
    }

    /** @return array{0:string,1:string} der Text als UTF-8 ohne BOM und der erkannte Zeichensatz */
    private static function decode(string $bytes): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
            return [self::utf8($bytes), 'UTF-8'];
        }
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            $from = str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            return [self::normalizeBreaks(mb_convert_encoding(substr($bytes, 2), 'UTF-8', $from)), 'UTF-16'];
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return [self::normalizeBreaks($bytes), 'UTF-8'];
        }
        return [self::normalizeBreaks(mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252')), 'Windows-1252'];
    }

    private static function utf8(string $bytes): string
    {
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            throw new CodedException('invalid_request', 400, 'Die Datei ist nicht als UTF-8 lesbar, obwohl sie mit einer UTF-8-Markierung beginnt.');
        }
        return self::normalizeBreaks($bytes);
    }

    private static function normalizeBreaks(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** Das Trennzeichen der Kopfzeile: das haeufigste von `;`, `,` und Tabulator ausserhalb von Anfuehrungszeichen (Vorgabe `;`). */
    private static function delimiter(string $headerLine): string
    {
        $counts = [';' => 0, ',' => 0, "\t" => 0];
        $quoted = false;
        foreach (str_split($headerLine) as $char) {
            if ($char === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && isset($counts[$char])) {
                $counts[$char]++;
            }
        }
        arsort($counts);
        return (int) current($counts) > 0 ? (string) key($counts) : ';';
    }

    /** @param list<string|null> $record */
    private static function blank(array $record): bool
    {
        foreach ($record as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string|null> $record
     * @return array<string,int> die Spalte (`title`, `isbn`, `barcode`) und ihr Index
     * @throws CodedException `import_header_invalid` (400)
     */
    private static function columns(array $record): array
    {
        $found = [];
        foreach ($record as $index => $name) {
            $name = mb_strtolower(trim((string) $name));
            foreach (self::HEADERS as $column => $aliases) {
                if (in_array($name, $aliases, true) && !isset($found[$column])) {
                    $found[$column] = $index;
                }
            }
        }
        if (!isset($found['title'], $found['barcode'])) {
            throw self::headerInvalid();
        }
        return $found;
    }

    private static function headerInvalid(): CodedException
    {
        return new CodedException('import_header_invalid', 400, 'Die erste Zeile der Datei muss die Spalten „Titel“ und „Strichcode“ nennen, optional auch „ISBN“.');
    }
}
