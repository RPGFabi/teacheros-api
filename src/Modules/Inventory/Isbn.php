<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * ISBN-13 (Praefix 978 oder 979, Pruefziffer wie EAN) und ISBN-10 (Modulo 11) erkennen (Ticket #88, Source of Truth 17.17 Nr. 6:
 * "Eine ISBN ist keine Nummer eines Exemplars"). Bindestriche und Leerzeichen zaehlen nicht; nur eine gueltige ISBN gilt als ISBN,
 * ein beliebiger Strichcode aus Ziffern nicht.
 */
final class Isbn
{
    /** Eine gueltige ISBN-13 oder ISBN-10 (mit oder ohne Trennzeichen)? */
    public static function isValid(string $text): bool
    {
        return self::normalize($text) !== null;
    }

    /**
     * Ist ein Strichcode eine ISBN? Zehn reine Ziffern zaehlen hier nicht: auf Buechern steht die ISBN als EAN-13 im Strichcode, und
     * jeder elfte zehnstellige Strichcode einer Schule haette zufaellig eine gueltige ISBN-10-Pruefziffer. Vorhandene Strichcodes
     * bleiben gueltig (17.17 Nr. 6).
     */
    public static function isBarcode(string $text): bool
    {
        return preg_match('/^\d{10}$/', $text) !== 1 && self::isValid($text);
    }

    /**
     * Die ISBN als ISBN-13 ohne Trennzeichen (eine ISBN-10 wird umgerechnet) oder null, wenn der Text keine gueltige ISBN ist.
     */
    public static function normalize(string $text): ?string
    {
        $compact = strtoupper(preg_replace('/[\s-]+/', '', $text) ?? '');
        if (preg_match('/^(97[89])\d{10}$/', $compact) === 1) {
            return self::checkDigit13(substr($compact, 0, 12)) === (int) $compact[12] ? $compact : null;
        }
        if (preg_match('/^\d{9}[\dX]$/', $compact) === 1 && self::isValid10($compact)) {
            $body = '978' . substr($compact, 0, 9);
            return $body . self::checkDigit13($body);
        }
        return null;
    }

    private static function checkDigit13(string $body): int
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $body[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        return (10 - $sum % 10) % 10;
    }

    private static function isValid10(string $isbn): bool
    {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += ($isbn[$i] === 'X' ? 10 : (int) $isbn[$i]) * (10 - $i);
        }
        return $sum % 11 === 0;
    }
}
