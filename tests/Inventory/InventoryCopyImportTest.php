<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

/**
 * CSV-Uebernahme vorhandener Exemplare (Ticket #88, Source of Truth 17.17 Nr. 8) ueber HTTP: POST /api/inventory/books/import.
 * Format: Kopfzeile `Titel;ISBN;Strichcode`, je Exemplar eine Zeile. Die Vorschau aendert nichts; die Uebernahme ist atomar.
 */
final class InventoryCopyImportTest extends BooksTestCase
{
    private const FILE = "Titel;ISBN;Strichcode\nMathe 7;978-3-16-148410-0;MB-0001\nMathe 7;;MB-0002\nDeutsch 5;;DE-0001\n";

    /** @return array{status:int,body:string,json:?array} */
    private function import(string $csv, bool $commit = false, string $sub = self::RESP): array
    {
        return $this->post('/books/import', ['file' => base64_encode($csv), 'commit' => $commit], $sub);
    }

    private function rows(string $table): int
    {
        return (int) $this->app->pdo()->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }

    // --- Vorschau ---

    public function testDieVorschauNenntJedeZeileUndAendertNichts(): void
    {
        $this->booksArea();

        $r = $this->import(self::FILE);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertFalse($r['json']['committed']);
        $this->assertSame(['lines' => 3, 'ok' => 3, 'errors' => 0, 'copies' => 3, 'new_titles' => 2], $r['json']['summary']);
        $this->assertSame([2, 3, 4], array_column($r['json']['lines'], 'line'));
        $this->assertSame(['MB-0001', 'MB-0002', 'DE-0001'], array_column($r['json']['lines'], 'barcode'));
        $this->assertSame('9783161484100', $r['json']['lines'][0]['isbn']);
        $this->assertSame([';', 'UTF-8'], [$r['json']['delimiter'], $r['json']['encoding']]);
        foreach (['inventory_book_titles', 'inventory_items', 'inventory_copies', 'inventory_numbers'] as $table) {
            $this->assertSame(0, $this->rows($table), $table);
        }
        $this->assertSame([], array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === 'inventory_copies.imported'));
    }

    // --- Uebernahme ---

    public function testDieUebernahmeLegtBuchtitelUndExemplareMitDenVorhandenenNummernAn(): void
    {
        $this->booksArea();
        $this->title('mathe 7');

        $r = $this->import(self::FILE, true);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertTrue($r['json']['committed']);
        $this->assertSame(['lines' => 3, 'ok' => 3, 'errors' => 0, 'copies' => 3, 'new_titles' => 1], $r['json']['summary'], 'Mathe 7 gab es schon (ohne Gross-/Kleinschreibung)');
        $this->assertSame(2, $this->rows('inventory_book_titles'));
        $this->assertSame(3, $this->rows('inventory_copies'));
        $copies = $this->get('/books/copies?status=all', self::TEACHER)['json']['copies'];
        $this->assertSame(['DE-0001', 'MB-0001', 'MB-0002'], array_column($copies, 'number'));
        $this->assertSame(['imported'], array_values(array_unique(array_column($copies, 'origin'))));
        $this->assertSame('mathe 7', $copies[1]['title']['title'], 'ein vorhandener Buchtitel behaelt seinen Namen');
        $this->assertSame('mathe 7', $this->get('/lookup?number=MB-0002', self::TEACHER)['json']['copy']['title']['title']);
        $deutsch = $this->get('/books/titles?q=Deutsch', self::TEACHER)['json']['titles'][0];
        $this->assertSame(['total' => 1, 'present' => 1, 'discarded' => 0], $deutsch['copies']);
        $mathe = $this->get('/books/titles?q=mathe', self::TEACHER)['json']['titles'][0];
        $this->assertNull($mathe['isbn'], 'ein vorhandener Buchtitel wird nicht veraendert');
        $audit = array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === 'inventory_copies.imported'));
        $this->assertCount(1, $audit);
        $this->assertSame(['copies' => 3, 'new_titles' => 1], array_intersect_key(json_decode((string) $audit[0]['context'], true), ['copies' => 1, 'new_titles' => 1]));
    }

    public function testNeueNummernUeberspringenUebernommeneStrichcodes(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $this->import("Titel;Strichcode\nMathe 7;10000007\n", true);

        $copies = $this->copies($title, 1);

        $this->assertSame('10000014', $copies[0]['number']);
    }

    public function testEineZweiteUebernahmeDerselbenDateiLegtNichtsDoppeltAn(): void
    {
        $this->booksArea();
        $this->import(self::FILE, true);

        $again = $this->import(self::FILE, true);

        $this->assertSame([409, 'import_has_errors'], [$again['status'], $again['json']['code']]);
        $this->assertSame(['number_taken', 'number_taken', 'number_taken'], array_column($again['json']['lines'], 'code'));
        $this->assertSame(3, $this->rows('inventory_copies'));
    }

    // --- Fehler je Zeile ---

    public function testFehlerWerdenJeZeileGenanntUndEineUebernahmeLaeuftDannGarNicht(): void
    {
        $this->booksArea();
        $chemie = $this->area('Chemie');
        $taken = $this->item($chemie)['number'];
        $csv = "Titel;ISBN;Strichcode\n"
            . "Mathe 7;;MB-0001\n"                       // 2 gut
            . "Mathe 7;;978-3-16-148410-0\n"             // 3 ISBN als Nummer
            . "Mathe 7;;MB-0001\n"                       // 4 doppelt in der Datei
            . "Mathe 8;;{$taken}\n"                      // 5 vergeben
            . "Mathe 9;1234;MB-0009\n"                   // 6 ungueltige ISBN
            . ";;MB-0010\n"                              // 7 Titel fehlt
            . "Mathe 10;;\n"                             // 8 Strichcode fehlt
            . 'Mathe 11;;' . str_repeat('9', 65) . "\n" // 9 zu lang
            . "Mathe 7;9780306406157;MB-0011\n"          // 10 ISBN gehoert zu Mathe 7? nein, Mathe 7 hat keine ISBN in der Datei: gut
            . "Mathe 7;9783161484100;MB-0012\n"          // 11 weicht von der ISBN in Zeile 10 ab
            . "Mathe 12;9780306406157;MB-0013\n";        // 12 ISBN gehoert in der Datei zu Mathe 7

        $preview = $this->import($csv);
        $commit = $this->import($csv, true);

        $this->assertSame(200, $preview['status'], $preview['body']);
        $byLine = array_column($preview['json']['lines'], null, 'line');
        $this->assertSame(
            [2 => null, 3 => 'isbn_not_copy_number', 4 => 'duplicate_in_file', 5 => 'number_taken', 6 => 'isbn_invalid', 7 => 'title_missing', 8 => 'barcode_missing', 9 => 'barcode_too_long', 10 => null, 11 => 'isbn_conflict', 12 => 'isbn_taken'],
            array_map(static fn (array $l): ?string => $l['code'], $byLine),
        );
        $this->assertStringContainsString('Zeile 2', $byLine[4]['message']);
        $this->assertSame('Diese Nummer ist bereits vergeben.', $byLine[5]['message'], 'ohne Hinweis, wem die Nummer gehoert');
        $this->assertSame(9, $preview['json']['summary']['errors']);
        $this->assertSame([409, 'import_has_errors', false], [$commit['status'], $commit['json']['code'], $commit['json']['committed']]);
        $this->assertSame($preview['json']['lines'], $commit['json']['lines']);
        $this->assertSame(0, $this->rows('inventory_copies'));
        $this->assertSame(0, $this->rows('inventory_book_titles'));
        $this->assertSame(1, $this->rows('inventory_numbers'), 'nur die Nummer des Einzelstuecks aus Chemie');
    }

    public function testEineIsbnAlsStrichcodeIstFuerJedeFormEinFehler(): void
    {
        $this->booksArea();
        $csv = "Titel;Strichcode\nA;9783161484100\nB;978-3-16-148410-0\nC;0-306-40615-2\nD;0-8044-2957-X\nE;9791034337590\nF;9783161484101\n";

        $r = $this->import($csv);

        $this->assertSame(
            ['isbn_not_copy_number', 'isbn_not_copy_number', 'isbn_not_copy_number', 'isbn_not_copy_number', 'isbn_not_copy_number', null],
            array_column($r['json']['lines'], 'code'),
        );
    }

    public function testEinTitelAusZiffernMitIsbnGehtAuchMitMehrerenExemplaren(): void
    {
        $this->booksArea();

        $r = $this->import("Titel;ISBN;Strichcode\n1984;9783161484100;MB-1\n1984;9783161484100;MB-2\n");

        $this->assertSame([null, null], array_column($r['json']['lines'], 'code'));
        $this->assertSame(1, $r['json']['summary']['new_titles']);
    }

    // --- Dateiformate ---

    public function testKommaAlsTrennzeichenAnfuehrungszeichenUndLeereZeilen(): void
    {
        $this->booksArea();
        $csv = "Titel,ISBN,Strichcode\r\n\"Mathe, Band 7\",,\"MB;1\"\r\n\r\n\"Das \"\"große\"\" Buch\",,MB-2\r\n";

        $r = $this->import($csv);

        $this->assertSame(',', $r['json']['delimiter']);
        $this->assertSame(['Mathe, Band 7', 'Das "große" Buch'], array_column($r['json']['lines'], 'title'));
        $this->assertSame(['MB;1', 'MB-2'], array_column($r['json']['lines'], 'barcode'));
        $this->assertSame([2, 4], array_column($r['json']['lines'], 'line'), 'Zeilennummern der Datei, leere Zeilen zaehlen mit');
    }

    public function testTabulatorUndReihenfolgeDerSpaltenUndAndereUeberschriften(): void
    {
        $this->booksArea();
        $csv = "Barcode\tFach\tBuchtitel\nMB-1\tx\tMathe 7\n";

        $r = $this->import($csv);

        $this->assertSame("\t", $r['json']['delimiter']);
        $this->assertSame([['Mathe 7', 'MB-1']], array_map(static fn (array $l): array => [$l['title'], $l['barcode']], $r['json']['lines']));
    }

    public function testUtf8MitBomUndWindows1252(): void
    {
        $this->booksArea();
        $utf8 = "\xEF\xBB\xBFTitel;Strichcode\nGeschichte für Gymnasien;G-1\n";
        $cp1252 = mb_convert_encoding("Titel;Strichcode\nGeschichte für Gymnasien;G-2\nDeutsch – Förderung;G-3\n", 'Windows-1252', 'UTF-8');

        $a = $this->import($utf8);
        $b = $this->import($cp1252, true);

        $this->assertSame(['UTF-8', 'Geschichte für Gymnasien'], [$a['json']['encoding'], $a['json']['lines'][0]['title']]);
        $this->assertSame('Windows-1252', $b['json']['encoding']);
        $this->assertSame(['Geschichte für Gymnasien', 'Deutsch – Förderung'], array_column($b['json']['lines'], 'title'));
        $this->assertSame(['Deutsch – Förderung', 'Geschichte für Gymnasien'], array_column($this->get('/books/titles', self::TEACHER)['json']['titles'], 'title'));
    }

    public function testUtf16MitBomWirdGelesen(): void
    {
        $this->booksArea();
        $csv = "\xFF\xFE" . mb_convert_encoding("Titel;Strichcode\nMathe 7;MB-1\n", 'UTF-16LE', 'UTF-8');

        $r = $this->import($csv);

        $this->assertSame(['UTF-16', 'Mathe 7', 'MB-1'], [$r['json']['encoding'], $r['json']['lines'][0]['title'], $r['json']['lines'][0]['barcode']]);
    }

    public function testFalscheDateienWerdenAbgelehnt(): void
    {
        $this->booksArea();

        foreach (["Name;Wert\nA;B\n", "Titel;ISBN\nMathe 7;\n", ''] as $csv) {
            $r = $csv === '' ? $this->post('/books/import', ['file' => ''], self::RESP) : $this->import($csv);
            $this->assertSame(400, $r['status'], $csv);
        }
        $this->assertSame('import_header_invalid', $this->import("Name;Wert\nA;B\n")['json']['code']);
        $this->assertSame('invalid_request', $this->import("Titel;Strichcode\n")['json']['code'], 'ohne Zeilen');
        $this->assertSame('invalid_request', $this->post('/books/import', ['file' => '%%%'], self::RESP)['json']['code'], 'kein base64');
        $this->assertSame('invalid_request', $this->post('/books/import', ['file' => base64_encode(self::FILE), 'commit' => 'ja'], self::RESP)['json']['code']);
        $tooBig = $this->import("Titel;Strichcode\n" . str_repeat("A;B\n", 300_000));
        $this->assertSame('import_file_too_large', $tooBig['json']['code']);
    }

    public function testEineDateiMitVielenZeilenWirdAufEinmalUebernommen(): void
    {
        $this->booksArea();
        $csv = "Titel;ISBN;Strichcode\n";
        for ($i = 1; $i <= 600; $i++) {
            $csv .= 'Buch ' . ($i % 7) . ';;BC-' . $i . "\n";
        }

        $r = $this->import($csv, true);

        $this->assertSame(201, $r['status'], substr($r['body'], 0, 300));
        $this->assertSame([600, 7], [$this->rows('inventory_copies'), $this->rows('inventory_book_titles')]);
    }

    // --- Rechte ---

    public function testNurVerantwortlicheSehenVorschauUndUebernehmen(): void
    {
        $this->booksArea();

        foreach ([false, true] as $commit) {
            $r = $this->import(self::FILE, $commit, self::TEACHER);
            $this->assertSame([403, 'forbidden'], [$r['status'], $r['json']['code']]);
        }
        $this->assertSame(0, $this->rows('inventory_copies'));
    }

    public function testOhneBuecherverwaltungOderOhneSichtIst404(): void
    {
        $this->assertSame(404, $this->import(self::FILE)['status']);
        $this->booksArea(['visibility' => 'managers', 'withdrawal' => 'managers']);

        $this->assertSame([404, 'books_area_not_found'], [$this->import(self::FILE, true, self::TEACHER)['status'], $this->import(self::FILE, true, self::TEACHER)['json']['code']]);
    }
}
