<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Inventory\Isbn;

/** ISBN-13 und ISBN-10 erkennen (Ticket #88, Source of Truth 17.17 Nr. 6): Beispiele aus dem ISBN-Handbuch bzw. von Hand gerechnet, ohne HTTP. */
final class IsbnTest extends TestCase
{
    /** @return array<string,array{0:string}> */
    public static function valid(): array
    {
        return [
            'ISBN-13 mit Bindestrichen' => ['978-3-16-148410-0'],
            'ISBN-13 ohne Trennzeichen' => ['9783161484100'],
            'ISBN-13 mit 979' => ['9791034337590'],
            'ISBN-10' => ['0306406152'],
            'ISBN-10 mit X als Pruefziffer' => ['080442957X'],
            'ISBN-10 mit kleinem x und Leerzeichen' => ['0 8044 2957 x'],
        ];
    }

    /** @return array<string,array{0:string}> */
    public static function notIsbn(): array
    {
        return [
            'ISBN-13 mit falscher Pruefziffer' => ['9783161484101'],
            'EAN-13 ohne Praefix 978 oder 979' => ['4006381333931'],
            'ISBN-10 mit falscher Pruefziffer' => ['0306406153'],
            'eigene Nummer mit 8 Ziffern' => ['10000007'],
            'Text' => ['BUCH-0001'],
            'leer' => [''],
            'X mitten in der ISBN-10' => ['03064X6152'],
        ];
    }

    #[DataProvider('valid')]
    public function testGueltigeIsbnWirdErkannt(string $text): void
    {
        $this->assertTrue(Isbn::isValid($text));
    }

    #[DataProvider('notIsbn')]
    public function testKeineIsbn(string $text): void
    {
        $this->assertFalse(Isbn::isValid($text));
    }

    public function testNormalisiertAufIsbn13OhneTrennzeichen(): void
    {
        $this->assertSame('9783161484100', Isbn::normalize('978-3-16-148410-0'));
        // 0-306-40615-2 wird mit 978 davor und neuer Pruefziffer zur ISBN-13
        $this->assertSame('9780306406157', Isbn::normalize('0-306-40615-2'));
        $this->assertSame('9780804429573', Isbn::normalize('080442957X'));
        $this->assertNull(Isbn::normalize('9783161484101'));
    }
}
