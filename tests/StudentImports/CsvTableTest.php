<?php

declare(strict_types=1);

namespace TeacherOS\Tests\StudentImports;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\StudentImports\ColumnMapping;
use TeacherOS\Modules\StudentImports\CsvTable;
use TeacherOS\Modules\StudentImports\ImportRow;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Exceptions\CodedException;

/** Lesen der CSV-Datei, Spaltenzuordnung und Pruefung einer Zeile (Ticket #21), ohne Datenbank. */
final class CsvTableTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function delimiters(): array
    {
        return ['Semikolon' => [';'], 'Komma' => [','], 'Tabulator' => ["\t"]];
    }

    #[DataProvider('delimiters')]
    public function testTrennzeichenWirdErkannt(string $d): void
    {
        $table = CsvTable::parse("Vorname{$d}Nachname\nAnna{$d}Muster\n");

        $this->assertSame(['Vorname', 'Nachname'], $table->columns);
        $this->assertSame([2 => ['Anna', 'Muster']], $table->rows);
    }

    public function testBomZeilenendenUndLeereZeilen(): void
    {
        $table = CsvTable::parse("\u{FEFF}Vorname;Nachname\r\nAnna;Muster\r\n\r\n;\r\nBen;Beispiel");

        $this->assertSame('Vorname', $table->columns[0]);
        // Zeilennummern wie im Tabellenprogramm: leere Zeilen zaehlen mit.
        $this->assertSame([2 => ['Anna', 'Muster'], 5 => ['Ben', 'Beispiel']], $table->rows);
    }

    public function testAnfuehrungszeichenSchuetzenTrennzeichen(): void
    {
        $table = CsvTable::parse("Vorname;\"Nachname, Titel\"\n\"An;na\";\"Mus\"\"ter\"\n");

        $this->assertSame(['Vorname', 'Nachname, Titel'], $table->columns);
        $this->assertSame([2 => ['An;na', 'Mus"ter']], $table->rows);
    }

    public function testKurzeZeilenWerdenAufgefuellt(): void
    {
        $this->assertSame([2 => ['Anna', 'Muster', '']], CsvTable::parse("Vorname;Nachname;Klasse\nAnna;Muster\n")->rows);
    }

    /** @return array<string,array{mixed,string}> */
    public static function invalidFiles(): array
    {
        return [
            'kein Text' => [null, 'invalid_request'],
            'kein UTF-8' => ["Vorname;Nachname\nJ\xF6rg;Muster", 'invalid_request'],
            'leer' => ['', 'import_file_invalid'],
            'nur eine Spalte' => ["Vorname\nAnna", 'import_file_invalid'],
            'nur Ueberschriften' => ["Vorname;Nachname\n", 'import_file_invalid'],
            'Anfuehrungszeichen offen' => ["Vorname;Nachname\n\"Anna;Muster\nBen;Beispiel", 'import_file_invalid'],
            'zu viele Zeilen' => ["Vorname;Nachname\n" . str_repeat("Anna;Muster\n", CsvTable::MAX_ROWS + 1), 'import_file_invalid'],
            'zu gross' => ['Vorname;Nachname' . str_repeat('x', CsvTable::MAX_BYTES), 'import_file_invalid'],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function testUnbrauchbareDateien(mixed $content, string $code): void
    {
        try {
            CsvTable::parse($content);
            $this->fail('Die Datei haette abgelehnt werden muessen.');
        } catch (CodedException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function testVorschlagAusDenUeberschriften(): void
    {
        $this->assertSame(
            ['first_name' => 2, 'last_name' => 1, 'birth_date' => 3, 'class' => 0],
            ColumnMapping::suggest(['KLASSE', 'Familienname', 'Vorname(n)', 'Geb.-Datum', 'Konfession']),
        );
        $this->assertSame(['first_name' => null, 'last_name' => null, 'birth_date' => null, 'class' => null], ColumnMapping::suggest(['A', 'B']));
    }

    /** @return array<string,array{mixed}> */
    public static function invalidMappings(): array
    {
        return [
            'fehlt' => [null],
            'ohne Nachname' => [['first_name' => 0]],
            'Spalte gibt es nicht' => [['first_name' => 0, 'last_name' => 3]],
            'keine Zahl' => [['first_name' => 0, 'last_name' => '1']],
            'doppelt' => [['first_name' => 0, 'last_name' => 1, 'class' => 1]],
            'Klasse ungueltig' => [['first_name' => 0, 'last_name' => 1, 'class' => -1]],
        ];
    }

    #[DataProvider('invalidMappings')]
    public function testUngueltigeZuordnung(mixed $mapping): void
    {
        $this->expectException(CodedException::class);
        ColumnMapping::fromInput($mapping, 3);
    }

    /** @return array<string,array{string,?string,bool}> Eingabe, gelesenes Datum, gueltig */
    public static function birthDates(): array
    {
        return [
            'deutsch' => ['03.02.2014', '2014-02-03', true],
            'deutsch ohne Nullen' => ['3.2.2014', '2014-02-03', true],
            'ISO' => ['2014-02-03', '2014-02-03', true],
            'leer' => ['', null, true],
            'zweistelliges Jahr' => ['03.02.14', null, false],
            'gibt es nicht' => ['31.02.2014', null, false],
            'Zukunft' => ['03.02.2031', null, false],
            'amerikanisch' => ['02/03/2014', null, false],
        ];
    }

    #[DataProvider('birthDates')]
    public function testGeburtsdatum(string $value, ?string $expected, bool $valid): void
    {
        $mapping = ColumnMapping::fromInput(['first_name' => 0, 'last_name' => 1, 'birth_date' => 2], 3);
        $row = ImportRow::read(2, ['Anna', 'Muster', $value], 3, $mapping, new FixedClock('2026-11-21'));

        $this->assertSame($valid, $row->input !== null);
        $this->assertSame($valid, $row->error === null);
        $this->assertSame($expected, $row->input?->birthDate);
    }

    public function testZuVieleSpaltenSindEinFehler(): void
    {
        $mapping = ColumnMapping::fromInput(['first_name' => 0, 'last_name' => 1], 2);

        $this->assertNotNull(ImportRow::read(2, ['Anna', 'Muster', 'x'], 2, $mapping, new FixedClock('2026-11-21'))->error);
        $this->assertNull(ImportRow::read(2, ['Anna', 'Muster', ''], 2, $mapping, new FixedClock('2026-11-21'))->error);
    }
}
