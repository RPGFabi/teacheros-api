<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Spaltenzuordnung: welche Spalte der Datei (Index ab 0) welches Feld liefert. Vor- und Nachname sind Pflicht, Geburtsdatum und
 * Klasse optional. Ein Vorschlag kommt aus den Ueberschriften ({@see self::suggest()}); verbindlich ist nur, was die Verwaltung
 * bestaetigt. Nicht zugeordnete Spalten werden nie ausgewertet.
 */
final class ColumnMapping
{
    private const OPTIONAL = ['birth_date', 'class'];

    /** Je Feld die erkannten Ueberschriften, nur Buchstaben und klein geschrieben. */
    private const HEADERS = [
        'first_name' => ['vorname', 'vornamen', 'firstname', 'givenname'],
        'last_name' => ['nachname', 'familienname', 'name', 'lastname', 'surname'],
        'birth_date' => ['geburtsdatum', 'geburtstag', 'gebdatum', 'geboren', 'geborenam', 'birthdate', 'dateofbirth'],
        'class' => ['klasse', 'klassenbezeichnung', 'class'],
    ];

    /** @param array<string,?int> $indexes je Feld der Index der Spalte */
    private function __construct(private readonly array $indexes)
    {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromInput(mixed $input, int $columnCount): self
    {
        $indexes = [];
        foreach (array_keys(self::HEADERS) as $field) {
            $index = is_array($input) ? ($input[$field] ?? null) : null;
            $valid = is_int($index) && $index >= 0 && $index < $columnCount;
            if (!$valid && !($index === null && in_array($field, self::OPTIONAL, true))) {
                throw new CodedException('invalid_request', 400, 'Bitte Vorname und Nachname je einer Spalte der Datei zuordnen; Geburtsdatum und Klasse sind optional (mapping).');
            }
            $indexes[$field] = $index;
        }
        $used = array_filter($indexes, is_int(...));
        if (count(array_unique($used)) !== count($used)) {
            throw new CodedException('invalid_request', 400, 'Jede Spalte lässt sich nur einem Feld zuordnen.');
        }
        return new self($indexes);
    }

    /**
     * @param list<string> $columns
     * @return array<string,?int> je Feld der Index der ersten Spalte mit passender Ueberschrift oder null
     */
    public static function suggest(array $columns): array
    {
        $normalized = array_map(static fn (string $c): string => (string) preg_replace('/[^\p{L}]/u', '', mb_strtolower($c)), $columns);
        return array_map(static function (array $headers) use ($normalized): ?int {
            foreach ($headers as $header) {
                $index = array_search($header, $normalized, true);
                if ($index !== false) {
                    return (int) $index;
                }
            }
            return null;
        }, self::HEADERS);
    }

    public function hasClass(): bool
    {
        return $this->indexes['class'] !== null;
    }

    /**
     * @param list<string> $cells
     * @return array<string,string> die rohen Werte einer Zeile je Feld, "" ohne Spalte
     */
    public function pick(array $cells): array
    {
        return array_map(static fn (?int $index): string => $index === null ? '' : $cells[$index], $this->indexes);
    }
}
