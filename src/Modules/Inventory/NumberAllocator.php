<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Die eine Nummernreihe der Schulinstanz (Ticket #86, Source of Truth 17.17 Nr. 6) fuer alle Einzelstuecke und, in Stufe 3, Exemplare.
 *
 * - Eigene Nummern haben 8 Ziffern: 7 laufende ab 1000000 und die Pruefziffer ({@see Gs1CheckDigit}). Sie werden nie neu vergeben,
 *   auch nicht nach dem endgueltigen Loeschen des Traegers: jede Nummer steht in `inventory_numbers`, bis die Schulinstanz endet.
 * - Fremde Strichcodes (vorhandene Buecher) sind Text bis 64 Zeichen und werden mit {@see self::reserve()} in dieselbe Tabelle
 *   eingetragen; die laufende Vergabe ueberspringt belegte Nummern.
 * - Vergeben und Reservieren laufen immer innerhalb der Transaktion des Aufrufers: Die einzige Zeile der Reihe wird gesperrt
 *   (`FOR UPDATE`), so vergeben gleichzeitige Anfragen nacheinander, und scheitert der Aufrufer, verfaellt auch die Vergabe.
 *   Der Aufrufer sperrt davor seine eigenen Zeilen (Bereich) und liest erst danach ungesperrt.
 */
final class NumberAllocator
{
    public const FIRST_SEQUENCE = 1_000_000;
    public const LAST_SEQUENCE = 9_999_999;
    public const MAX_LENGTH = 64;

    /**
     * Vergibt je Traeger eine neue eigene Nummer und traegt sie als reserviert ein.
     *
     * @param string $kind Art des Traegers (`item`, spaeter `copy`)
     * @param list<string> $ownerIds Kennungen der Traeger, in der Reihenfolge der Nummern
     * @return list<string> die Nummern in derselben Reihenfolge
     * @throws CodedException `number_series_exhausted` (409)
     */
    public function allocate(string $kind, array $ownerIds): array
    {
        $pdo = DB::getInstance();
        $next = (int) $pdo->query('SELECT `next_sequence` FROM `inventory_number_series` WHERE `id` = 1 FOR UPDATE')->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `inventory_numbers` (`number`, `kind`, `owner_id`) VALUES (:number, :kind, :owner)');
        $numbers = [];
        foreach ($ownerIds as $ownerId) {
            while (true) {
                if ($next > self::LAST_SEQUENCE) {
                    throw new CodedException('number_series_exhausted', 409, 'Die Nummernreihe ist aufgebraucht.');
                }
                $number = $next . Gs1CheckDigit::of((string) $next);
                $next++;
                try {
                    $insert->execute(['number' => $number, 'kind' => $kind, 'owner' => $ownerId]);
                } catch (\PDOException $e) {
                    if (MysqlError::of($e) === MysqlError::DUPLICATE_ENTRY) {
                        continue; // ein fremder Strichcode belegt diese Nummer schon
                    }
                    throw $e;
                }
                $numbers[] = $number;
                break;
            }
        }
        $pdo->prepare('UPDATE `inventory_number_series` SET `next_sequence` = :next WHERE `id` = 1')->execute(['next' => $next]);
        return $numbers;
    }

    /** Vergibt eine eigene Nummer. @throws CodedException `number_series_exhausted` (409) */
    public function allocateOne(string $kind, string $ownerId): string
    {
        return $this->allocate($kind, [$ownerId])[0];
    }

    /**
     * Reserviert einen vorhandenen Strichcode (Text, getrimmt, 1 bis 64 Zeichen, Gross-/Kleinschreibung unterschieden) fuer einen
     * Traeger. Eine gueltige ISBN wird fuer Exemplare (`copy`) abgelehnt ({@see CopyBarcode}).
     *
     * @return string der gespeicherte, getrimmte Strichcode
     * @throws CodedException `invalid_request` (400), `isbn_not_copy_number` (400), `number_taken` (409, {@see NumberTaken}, ohne Hinweis auf den Traeger)
     */
    public function reserve(string $barcode, string $kind, string $ownerId): string
    {
        $barcode = Text::clean($barcode);
        $length = mb_strlen($barcode);
        if ($length < 1 || $length > self::MAX_LENGTH) {
            throw new CodedException('invalid_request', 400, 'Bitte einen Strichcode mit 1 bis ' . self::MAX_LENGTH . ' Zeichen angeben.');
        }
        if ($kind === Copies::KIND && Isbn::isBarcode($barcode)) {
            throw CopyBarcode::isbn(); // eine ISBN ist keine Nummer eines Exemplars (17.17 Nr. 6), auf jedem Weg
        }
        try {
            DB::getInstance()->prepare('INSERT INTO `inventory_numbers` (`number`, `kind`, `owner_id`) VALUES (:number, :kind, :owner)')
                ->execute(['number' => $barcode, 'kind' => $kind, 'owner' => $ownerId]);
        } catch (\PDOException $e) {
            throw MysqlError::of($e) === MysqlError::DUPLICATE_ENTRY ? new NumberTaken() : $e;
        }
        return $barcode;
    }
}
