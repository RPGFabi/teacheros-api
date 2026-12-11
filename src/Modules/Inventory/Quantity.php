<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Eine Menge eines Bestands (Ticket #86): dezimal mit hoechstens 3 Nachkommastellen, intern in Tausendsteln als ganze Zahl,
 * damit nie ein Rundungsfehler entsteht. Eingaben sind Zahlen oder Zeichenketten ("1.5", "1,5"); Ausgaben sind Zeichenketten
 * ohne ueberfluessige Nullen ("38", "1.5"). Die Obergrenze ist die der Spalte `decimal(14,3)`.
 */
final class Quantity
{
    public const MAX_MILLI = 99_999_999_999_999;

    private function __construct(public readonly int $milli)
    {
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Aus dem Wert der Datenbank (`decimal(14,3)` als Zeichenkette). */
    public static function fromDecimal(string $decimal): self
    {
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');
        $milli = (int) $whole * 1000 + (int) str_pad(substr($fraction, 0, 3), 3, '0');
        return new self($negative ? -$milli : $milli);
    }

    /**
     * Aus einer Eingabe der Anfrage.
     *
     * @throws CodedException `invalid_request` (400) bei Nichtzahl, negativ, mehr als 3 Nachkommastellen oder zu gross (bei $allowZero false auch bei 0)
     */
    public static function fromInput(mixed $value, string $what, bool $allowZero = true): self
    {
        $fail = static fn (): CodedException => new CodedException('invalid_request', 400, "Bitte {$what} als Zahl von " . ($allowZero ? '0' : 'mehr als 0') . ' bis 99999999999.999 mit höchstens 3 Nachkommastellen angeben.');
        if (is_int($value)) {
            $text = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                throw $fail();
            }
            // Die JSON-Zahl ohne Rundung pruefen: Formatieren auf feste Stellen wuerde ungueltige Mengen veraendern.
            $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } elseif (is_string($value)) {
            $text = str_replace(',', '.', trim($value));
        } else {
            throw $fail();
        }
        if (preg_match('/^(\d{1,11})(?:\.(\d{1,3}))?$/', $text, $m) !== 1) {
            throw $fail();
        }
        $milli = (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
        if ($milli > self::MAX_MILLI || (!$allowZero && $milli === 0)) {
            throw $fail();
        }
        return new self($milli);
    }

    public function plus(self $other): self
    {
        return new self($this->milli + $other->milli);
    }

    public function minus(self $other): self
    {
        return new self($this->milli - $other->milli);
    }

    public function isZero(): bool
    {
        return $this->milli === 0;
    }

    public function isNegative(): bool
    {
        return $this->milli < 0;
    }

    public function isLessThan(self $other): bool
    {
        return $this->milli < $other->milli;
    }

    public function exceedsMaximum(): bool
    {
        return $this->milli > self::MAX_MILLI;
    }

    /** Fuer die Datenbank: immer mit 3 Nachkommastellen ("38.000", "-1.500"). */
    public function toDecimal(): string
    {
        return ($this->milli < 0 ? '-' : '') . intdiv(abs($this->milli), 1000) . '.' . str_pad((string) (abs($this->milli) % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** Fuer die Antwort: ohne ueberfluessige Nullen ("38", "1.5", "-0.25"). */
    public function toString(): string
    {
        return rtrim(rtrim($this->toDecimal(), '0'), '.');
    }
}
