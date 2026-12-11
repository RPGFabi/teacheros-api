<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Die Regeln fuer einen vorhandenen Strichcode, der Nummer eines Exemplars werden soll (Ticket #88, Source of Truth 17.17 Nr. 6): Text
 * von 1 bis 64 Zeichen, getrimmt, und keine ISBN (weder ISBN-13 mit 978 oder 979 noch ISBN-10 mit gueltiger Pruefziffer, mit oder
 * ohne Bindestriche). Jeder Weg, auf dem ein Strichcode zu einer Exemplar-Nummer wird (Scan, CSV), geht hier durch; die Reservierung
 * ({@see NumberAllocator::reserve()}) prueft die ISBN fuer Exemplare zusaetzlich.
 */
final class CopyBarcode
{
    /**
     * Der geprueft getrimmte Strichcode.
     *
     * @throws CodedException `invalid_request` (400), `isbn_not_copy_number` (400)
     */
    public static function clean(mixed $value): string
    {
        $barcode = is_string($value) ? Text::clean($value) : '';
        $length = mb_strlen($barcode);
        if ($length < 1 || $length > NumberAllocator::MAX_LENGTH) {
            throw new CodedException('invalid_request', 400, 'Bitte einen Strichcode mit 1 bis ' . NumberAllocator::MAX_LENGTH . ' Zeichen angeben (barcode).');
        }
        if (Isbn::isValid($barcode)) {
            throw self::isbn();
        }
        return $barcode;
    }

    public static function isbn(): CodedException
    {
        return new CodedException('isbn_not_copy_number', 400, 'Das ist eine ISBN und keine Nummer eines Exemplars. Bitte den Strichcode des einzelnen Buchs verwenden.');
    }
}
