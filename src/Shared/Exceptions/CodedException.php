<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Exceptions;

use Hoelzle\Core\Exceptions\ApiException;

/**
 * Fachlicher Fehler mit maschinenlesbarem Code (z. B. `username_taken`, `already_active`)
 * und HTTP-Status. Der Code ist fuer Clients und die CLI gedacht, die Nachricht fuer Menschen. `$details` sind zusaetzliche
 * Felder der Antwort (z. B. die aktuelle Menge eines Bestands bei einer zu grossen Entnahme); `error` und `code` ueberschreiben sie nie.
 */
class CodedException extends ApiException
{
    /** @param array<string,mixed> $details nur JSON-faehige Werte (Zahlen, Text, Listen), z. B. die Zeilen einer abgelehnten CSV-Pruefung */
    public function __construct(public readonly string $errorCode, int $httpCode, string $message = '', public readonly array $details = [])
    {
        parent::__construct($message !== '' ? $message : $errorCode, $httpCode);
    }
}
