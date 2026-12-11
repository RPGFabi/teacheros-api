<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Die Pruefziffer nach GS1 (Modulo 10, Gewichte 3 und 1 von rechts, beginnend mit 3 an der letzten Stelle des Rumpfes). Die
 * Nummern des Inventars sind 7 laufende Ziffern plus diese Pruefziffer (Ticket #86); das Verfahren ist dasselbe wie bei EAN.
 */
final class Gs1CheckDigit
{
    /** Die Pruefziffer zum Rumpf aus Ziffern. */
    public static function of(string $digits): int
    {
        if ($digits === '' || !ctype_digit($digits)) {
            throw new \InvalidArgumentException('Der Rumpf der Nummer besteht nur aus Ziffern.');
        }
        $sum = 0;
        $weight = 3;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $sum += (int) $digits[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }
        return (10 - $sum % 10) % 10;
    }

    /** Stimmt die letzte Ziffer mit der Pruefziffer der uebrigen ueberein? */
    public static function isValid(string $number): bool
    {
        return strlen($number) >= 2 && ctype_digit($number) && self::of(substr($number, 0, -1)) === (int) substr($number, -1);
    }
}
