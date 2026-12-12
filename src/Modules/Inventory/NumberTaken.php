<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Nummer ist schon vergeben. Die Meldung nennt weder den Traeger noch dessen Bereich: wer eine Nummer vorschlaegt (Import
 * vorhandener Strichcodes), erfaehrt so nichts ueber Objekte in Bereichen, die er nicht sehen darf.
 */
final class NumberTaken extends CodedException
{
    public function __construct()
    {
        parent::__construct('number_taken', 409, 'Diese Nummer ist bereits vergeben.');
    }
}
