<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;
use TeacherOS\Shared\Uuid;

/**
 * Vorhandene Exemplare aus einer CSV-Datei uebernehmen (Ticket #88, Source of Truth 17.17 Nr. 8; Format: {@see CopyCsv}). Zwei
 * Schritte mit derselben Pruefung: die Vorschau (`commit` = false) aendert nichts und nennt je Zeile, ob sie uebernommen werden
 * kann oder warum nicht; die Uebernahme laeuft nur, wenn keine Zeile einen Fehler hat, und dann ganz oder gar nicht in einer
 * Transaktion. Laufende Ausleihen gibt es in der Datei nicht und werden nicht uebernommen.
 *
 * Je Zeile gilt der erste Fehler: Titel fehlt oder ist zu lang, Strichcode fehlt oder ist zu lang, der Strichcode ist eine ISBN
 * (`isbn_not_copy_number`), die ISBN-Spalte ist keine gueltige ISBN, ISBN passt nicht zum Buchtitel (`isbn_conflict`, `isbn_taken`),
 * der Strichcode steht schon weiter oben in der Datei (`duplicate_in_file`) oder ist schon vergeben (`number_taken`, ohne Hinweis,
 * wem). Ein Buchtitel wird ueber seinen Namen (ohne Gross-/Kleinschreibung) gefunden und, wenn es ihn nicht gibt, mit angelegt;
 * bestehende Buchtitel aendern sich nie.
 *
 * Sperren: die Uebernahme sperrt den Bereich `FOR UPDATE` (alle anderen Schreiber des Bereichs warten), dann die vorhandenen
 * Buchtitel der Datei, und prueft erst danach ungesperrt noch einmal; die Vorschau liest nur und sperrt nichts.
 */
final class CopyImports
{
    public function __construct(
        private readonly CopyRepository $repository = new CopyRepository(),
        private readonly ItemRepository $items = new ItemRepository(),
        private readonly BookTitleRepository $titles = new BookTitleRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly BookAreas $bookAreas = new BookAreas(),
        private readonly NumberAllocator $numbers = new NumberAllocator(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * @param mixed $file der Inhalt der Datei, base64-kodiert (damit der Zeichensatz erst hier erkannt wird)
     * @return array<string,mixed> `committed`, `encoding`, `delimiter`, `summary`, `lines`; bei Fehlern in der Datei mit `commit` ohne Uebernahme
     * @throws CodedException `books_area_not_found` (404), `forbidden` (403), `invalid_request` (400), `import_file_too_large` (400), `import_header_invalid` (400), `number_taken` (409), `import_has_errors` (409, mit `committed`, `summary` und `lines` der Pruefung als Details)
     */
    public function run(string $accountId, mixed $file, bool $commit): array
    {
        $areaId = $this->bookAreas->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT);
        $bytes = is_string($file) ? base64_decode($file, true) : false;
        if ($bytes === false || $bytes === '') {
            throw new CodedException('invalid_request', 400, 'Bitte die Datei als base64-Text angeben (file).');
        }
        $csv = CopyCsv::parse($bytes);
        if ($csv['rows'] === []) {
            throw new CodedException('invalid_request', 400, 'Die Datei enthält keine Zeilen mit Exemplaren.');
        }
        if (!$commit) {
            return $this->result($this->analyze($areaId, $csv['rows'], LockMode::None), $csv, false);
        }
        $analysis = null;
        $committed = false;
        Transactions::run(function () use ($accountId, $areaId, $csv, &$analysis, &$committed): void {
            $committed = false;
            $this->areas->find($areaId, LockMode::Update) ?? throw BookAreas::notFound();
            $analysis = $this->analyze($areaId, $csv['rows'], LockMode::Update);
            if ($analysis['errors'] > 0) {
                return;
            }
            $this->apply($accountId, $areaId, $analysis);
            $committed = true;
        });
        $result = $this->result($analysis, $csv, $committed);
        if (!$committed) {
            // Die Zeilen der Pruefung gehen als Details der Ausnahme an den Client (zentraler Weg: ApiRouter), dieselben wie in der Vorschau.
            throw new CodedException('import_has_errors', 409, 'In der Datei gibt es Fehler. Es wurde nichts übernommen.', $result);
        }
        return $result;
    }

    /**
     * Prueft alle Zeilen. Mit Sperre werden die vorhandenen Buchtitel der Datei gesperrt gelesen, bevor irgendetwas ungesperrt gelesen wird.
     *
     * @param list<array{line:int,title:string,isbn:string,barcode:string}> $rows
     * @return array{lines:list<array<string,mixed>>,errors:int,titles:array<string,array{id:?string,title:string,isbn:?string}>}
     */
    private function analyze(string $areaId, array $rows, LockMode $lock): array
    {
        $existing = $this->titles->byNames($areaId, array_map(static fn (array $r): string => Text::clean($r['title']), $rows), $lock);
        $isbnOwners = $this->titles->byIsbns(array_values(array_filter(array_map(static fn (array $r): ?string => Isbn::normalize($r['isbn']), $rows))));
        $taken = $this->repository->takenNumbers(array_values(array_filter(array_map(static fn (array $r): string => Text::clean($r['barcode']), $rows), static fn (string $b): bool => $b !== '')));

        $lines = [];
        $titles = [];
        $firstLine = [];
        $isbnOfFileTitle = [];
        $errors = 0;
        foreach ($rows as $row) {
            $title = Text::clean($row['title']);
            $barcode = Text::clean($row['barcode']);
            $key = InventoryText::key($title);
            $isbn = $row['isbn'] === '' ? null : Isbn::normalize($row['isbn']);
            [$code, $message] = $this->problem($row, $title, $barcode, $isbn, $existing[$key] ?? null, $isbnOwners, $isbnOfFileTitle, $firstLine, $taken);
            if ($barcode !== '') {
                $firstLine[$barcode] ??= $row['line'];
            }
            if ($code === null) {
                $titles[$key] ??= ['id' => ($existing[$key] ?? null)?->id, 'title' => ($existing[$key] ?? null)?->title ?? $title, 'isbn' => ($existing[$key] ?? null) !== null ? $existing[$key]->isbn : $isbn];
                if ($isbn !== null) {
                    $isbnOfFileTitle[$key] ??= $isbn;
                    if ($titles[$key]['isbn'] === null && !isset($existing[$key])) {
                        $titles[$key]['isbn'] = $isbn;
                    }
                }
            } else {
                $errors++;
            }
            $lines[] = [
                'line' => $row['line'],
                'title' => $title,
                'isbn' => $isbn,
                'barcode' => $barcode,
                'status' => $code === null ? 'ok' : 'error',
                'code' => $code,
                'message' => $message,
                'new_title' => $code === null && !isset($existing[$key]),
            ];
        }
        return ['lines' => $lines, 'errors' => $errors, 'titles' => $titles];
    }

    /**
     * Der erste Fehler einer Zeile als [Code, Meldung] oder [null, null].
     *
     * @param array{line:int,title:string,isbn:string,barcode:string} $row
     * @param array<string,BookTitle> $isbnOwners vorhandene Buchtitel nach ISBN
     * @param array<string,string> $isbnOfFileTitle die ISBN, die die Datei einem Titelschluessel bisher gab
     * @param array<string,int> $firstLine erste Zeile je Strichcode
     * @param array<string,true> $taken schon vergebene Nummern
     * @return array{0:?string,1:?string}
     */
    private function problem(array $row, string $title, string $barcode, ?string $isbn, ?BookTitle $existing, array $isbnOwners, array $isbnOfFileTitle, array $firstLine, array $taken): array
    {
        if ($title === '') {
            return ['title_missing', 'Der Buchtitel fehlt.'];
        }
        if (mb_strlen($title) > BookTitleInput::MAX_TITLE_LENGTH) {
            return ['title_too_long', 'Der Buchtitel hat mehr als ' . BookTitleInput::MAX_TITLE_LENGTH . ' Zeichen.'];
        }
        if ($barcode === '') {
            return ['barcode_missing', 'Der Strichcode fehlt.'];
        }
        if (mb_strlen($barcode) > NumberAllocator::MAX_LENGTH) {
            return ['barcode_too_long', 'Der Strichcode hat mehr als ' . NumberAllocator::MAX_LENGTH . ' Zeichen.'];
        }
        if (Isbn::isBarcode($barcode)) {
            return ['isbn_not_copy_number', 'Der Strichcode ist eine ISBN. Eine ISBN gehört in die Spalte „ISBN“ und ist keine Nummer eines Exemplars.'];
        }
        if ($row['isbn'] !== '' && $isbn === null) {
            return ['isbn_invalid', 'Die ISBN ist ungültig.'];
        }
        $key = InventoryText::key($title);
        if ($isbn !== null) {
            $known = $existing !== null ? $existing->isbn : ($isbnOfFileTitle[$key] ?? null);
            if ($known !== null && $known !== $isbn) {
                return ['isbn_conflict', 'Die ISBN weicht von der ISBN ab, die zu diesem Buchtitel gehört.'];
            }
            $owner = $isbnOwners[$isbn] ?? null;
            if ($owner !== null && InventoryText::key($owner->title) !== $key) {
                return ['isbn_taken', 'Diese ISBN gehört schon zu einem anderen Buchtitel.'];
            }
            // Ein Titel aus Ziffern ("1984") wird als Arrayschluessel zur Zahl, deshalb der Vergleich als Text.
            foreach ($isbnOfFileTitle as $otherKey => $otherIsbn) {
                if ($otherIsbn === $isbn && (string) $otherKey !== $key) {
                    return ['isbn_taken', 'Diese ISBN gehört in der Datei schon zu einem anderen Buchtitel.'];
                }
            }
        }
        if (isset($firstLine[$barcode])) {
            return ['duplicate_in_file', 'Der Strichcode steht schon in Zeile ' . $firstLine[$barcode] . ' der Datei.'];
        }
        if (isset($taken[$barcode])) {
            return ['number_taken', 'Diese Nummer ist bereits vergeben.'];
        }
        return [null, null];
    }

    /** Schreibt die Buchtitel und Exemplare einer fehlerfreien Pruefung. @param array{lines:list<array<string,mixed>>,errors:int,titles:array<string,array{id:?string,title:string,isbn:?string}>} $analysis */
    private function apply(string $accountId, string $areaId, array &$analysis): void
    {
        $newTitles = 0;
        $ids = [];
        foreach ($analysis['titles'] as $key => $title) {
            if ($title['id'] === null) {
                $id = Uuid::v4();
                $this->titles->insert($id, $areaId, $title['title'], $title['isbn']);
                $title['id'] = $id;
                $newTitles++;
            }
            $ids[$key] = $title['id'];
        }
        $today = $this->clock->today();
        foreach ($analysis['lines'] as $line) {
            $itemId = Uuid::v4();
            $titleId = $ids[InventoryText::key($line['title'])];
            $number = $this->numbers->reserve($line['barcode'], Copies::KIND, $itemId);
            $this->items->insert($itemId, $areaId, $number, ItemInput::fromInput($analysis['titles'][InventoryText::key($line['title'])]['title'], null, null));
            $this->items->addEvent($itemId, 'created', $today, null, $accountId);
            $this->repository->insert($itemId, $titleId, 'imported', null);
        }
        $analysis['new_titles'] = $newTitles;
        $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_COPIES_IMPORTED, 'inventory_area', $areaId, ['area_id' => $areaId, 'copies' => count($analysis['lines']), 'new_titles' => $newTitles]);
    }

    /**
     * @param array{lines:list<array<string,mixed>>,errors:int,titles:array<string,array{id:?string,title:string,isbn:?string}>,new_titles?:int} $analysis
     * @param array{encoding:string,delimiter:string,rows:list<mixed>} $csv
     * @return array<string,mixed>
     */
    private function result(array $analysis, array $csv, bool $committed): array
    {
        $newTitles = $analysis['new_titles'] ?? count(array_filter($analysis['titles'], static fn (array $t): bool => $t['id'] === null));
        return [
            'committed' => $committed,
            'encoding' => $csv['encoding'],
            'delimiter' => $csv['delimiter'],
            'summary' => [
                'lines' => count($analysis['lines']),
                'ok' => count($analysis['lines']) - $analysis['errors'],
                'errors' => $analysis['errors'],
                'copies' => count($analysis['lines']) - $analysis['errors'],
                'new_titles' => $newTitles,
            ],
            'lines' => $analysis['lines'],
        ];
    }
}
