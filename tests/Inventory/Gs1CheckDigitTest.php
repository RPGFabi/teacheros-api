<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Inventory\Gs1CheckDigit;
use TeacherOS\Modules\Inventory\Quantity;
use TeacherOS\Shared\Exceptions\CodedException;

/** Pruefziffer nach GS1 und Mengen des Inventars (Ticket #86), ohne HTTP; die erwarteten Werte stammen aus der GS1-Beschreibung bzw. von Hand gerechnet. */
final class Gs1CheckDigitTest extends TestCase
{
    /** @return array<string,array{0:string,1:int}> */
    public static function bodies(): array
    {
        return [
            'EAN-13 Beispiel der GS1' => ['400638133393', 1],
            'EAN-8 Beispiel' => ['7351353', 7],
            'erste Nummer der Reihe' => ['1000000', 7],
            'zweite Nummer' => ['1000001', 4],
            'dritte Nummer' => ['1000002', 1],
            'Grenze nach oben' => ['9999999', 5],
        ];
    }

    #[DataProvider('bodies')]
    public function testPruefzifferStimmt(string $body, int $expected): void
    {
        $this->assertSame($expected, Gs1CheckDigit::of($body));
        $this->assertTrue(Gs1CheckDigit::isValid($body . $expected));
        $this->assertFalse(Gs1CheckDigit::isValid($body . (($expected + 1) % 10)));
    }

    public function testMengenWerdenExaktUndOhneUeberfluessigeNullenAusgegeben(): void
    {
        $this->assertSame('1.5', Quantity::fromInput('1,5', 'x')->toString());
        $this->assertSame('1.500', Quantity::fromInput(1.5, 'x')->toDecimal());
        $this->assertSame('0.1', Quantity::fromInput(0.1, 'x')->toString());
        $this->assertSame('99999999999.999', Quantity::fromInput(99999999999.999, 'x')->toString());
        $this->assertSame('38', Quantity::fromDecimal('38.000')->toString());
        $this->assertSame('-0.25', Quantity::fromDecimal('-0.250')->toString());
        $this->assertSame(0, Quantity::fromInput('0', 'x')->milli);
    }

    /** @return array<string,array{0:mixed}> */
    public static function badQuantities(): array
    {
        return [
            'vier Nachkommastellen' => ['1.0001'],
            'Zahl mit sieben Nachkommastellen' => [1.0000001],
            'Zahl wird sonst aufgerundet' => [0.9999999],
            'Zahl wird sonst zu null' => [0.0000001],
            'Unendlich' => [INF],
            'Keine Zahl' => [NAN],
            'negativ' => ['-1'],
            'Text' => ['viel'],
            'leer' => [''],
            'null' => [null],
            'Liste' => [[1]],
            'zu gross' => ['100000000000'],
            'Exponent' => ['1e3'],
        ];
    }

    #[DataProvider('badQuantities')]
    public function testUngueltigeMengenWerdenAbgelehnt(mixed $value): void
    {
        $this->expectException(CodedException::class);
        Quantity::fromInput($value, 'die Menge');
    }

    public function testNullIstNurErlaubtWennGewuenscht(): void
    {
        $this->expectException(CodedException::class);
        Quantity::fromInput('0', 'die Menge', allowZero: false);
    }
}
