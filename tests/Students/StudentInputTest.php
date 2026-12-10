<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Students\StudentInput;
use TeacherOS\Modules\Students\StudentName;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Eingabe einer Schueler/in (Ticket #72): Vor- und Nachname werden wie Klassenbezeichnungen Unicode-bewusst getrimmt und nach
 * NFC normalisiert, haben 1 bis 60 Zeichen; das Geburtsdatum ist optional, ein gueltiger Kalendertag und nicht in der Zukunft.
 */
final class StudentInputTest extends TestCase
{
    private const TODAY = '2026-11-22';

    private static function clock(): FixedClock
    {
        return new FixedClock(self::TODAY);
    }

    public function testNamenWerdenUnicodeBewusstGetrimmt(): void
    {
        $name = StudentName::fromInput("\u{00A0} Anna \t", "\u{3000}Müller\r\n");

        $this->assertSame('Anna', $name->firstName);
        $this->assertSame('Müller', $name->lastName);
    }

    public function testNamenWerdenNachNfcNormalisiert(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl fehlt');
        }
        $name = StudentName::fromInput("Jo\u{0308}rg", "Mu\u{0308}ller");

        $this->assertSame("J\u{00F6}rg", $name->firstName);
        $this->assertSame("M\u{00FC}ller", $name->lastName);
    }

    /** @return iterable<string,array{mixed,mixed}> */
    public static function ungueltigeNamen(): iterable
    {
        yield 'Vorname leer' => ['', 'Müller'];
        yield 'Vorname nur Leerraum' => ["\u{00A0}  ", 'Müller'];
        yield 'Vorname fehlt' => [null, 'Müller'];
        yield 'Vorname keine Zeichenkette' => [7, 'Müller'];
        yield 'Nachname leer' => ['Anna', ''];
        yield 'Nachname nur unsichtbar' => ['Anna', "\u{200B}\u{FEFF}"];
        yield 'Nachname fehlt' => ['Anna', null];
        yield 'Vorname zu lang' => [str_repeat('a', 61), 'Müller'];
        yield 'Nachname zu lang' => ['Anna', str_repeat('ä', 61)];
        yield 'ungueltiges UTF-8' => ["An\xFFna", 'Müller'];
    }

    #[DataProvider('ungueltigeNamen')]
    public function testUngueltigeNamenSind400(mixed $first, mixed $last): void
    {
        try {
            StudentName::fromInput($first, $last);
            $this->fail('invalid_request erwartet');
        } catch (CodedException $e) {
            $this->assertSame('invalid_request', $e->errorCode);
            $this->assertSame(400, $e->getHttpCode());
        }
    }

    public function testGrenzenSindEinschliesslich(): void
    {
        $name = StudentName::fromInput(str_repeat('ä', 60), 'x');

        $this->assertSame(60, mb_strlen($name->firstName));
    }

    public function testDasGeburtsdatumIstOptional(): void
    {
        $this->assertNull(StudentInput::fromInput('Anna', 'Müller', null, self::clock())->birthDate);
        $this->assertSame('2012-05-17', StudentInput::fromInput('Anna', 'Müller', '2012-05-17', self::clock())->birthDate);
    }

    public function testHeuteIstAlsGeburtsdatumErlaubt(): void
    {
        $this->assertSame(self::TODAY, StudentInput::fromInput('Anna', 'Müller', self::TODAY, self::clock())->birthDate);
    }

    /** @return iterable<string,array{mixed}> */
    public static function ungueltigeGeburtsdaten(): iterable
    {
        yield 'morgen' => ['2026-11-23'];
        yield 'weit in der Zukunft' => ['2999-01-01'];
        yield 'kein Kalendertag' => ['2012-02-30'];
        yield 'falsches Format' => ['17.05.2012'];
        yield 'mit Uhrzeit' => ['2012-05-17T00:00:00'];
        yield 'leere Zeichenkette' => [''];
        yield 'keine Zeichenkette' => [20120517];
        yield 'Jahr 0000' => ['0000-01-01'];
        yield 'vor 1900' => ['1899-12-31'];
    }

    #[DataProvider('ungueltigeGeburtsdaten')]
    public function testUngueltigesGeburtsdatumIst400(mixed $birthDate): void
    {
        try {
            StudentInput::fromInput('Anna', 'Müller', $birthDate, self::clock());
            $this->fail('invalid_request erwartet');
        } catch (CodedException $e) {
            $this->assertSame('invalid_request', $e->errorCode);
            $this->assertSame(400, $e->getHttpCode());
        }
    }

    public function testDerNameSchluesselIgnoriertGrossUndKleinschreibung(): void
    {
        $this->assertSame(StudentName::fromInput('ANNA', 'müller')->key(), StudentName::fromInput('Anna', 'Müller')->key());
        $this->assertNotSame(StudentName::fromInput('Anna', 'Müller')->key(), StudentName::fromInput('Anna', 'Mueller')->key());
        $this->assertNotSame(StudentName::fromInput('Anna Maria', 'Müller')->key(), StudentName::fromInput('Anna', 'Maria Müller')->key());
    }

    public function testDerNameSchluesselWirdNieLaengerAlsDieSpalte(): void
    {
        // "İ" wird mit mb_strtolower zu zwei Zeichen ("i" + Kombinationspunkt); persons.name_key ist varchar(121).
        $key = StudentName::fromInput(str_repeat('İ', StudentName::MAX_LENGTH), str_repeat('İ', StudentName::MAX_LENGTH))->key();

        $this->assertSame(2 * StudentName::MAX_LENGTH + 1, mb_strlen($key));
    }
}
