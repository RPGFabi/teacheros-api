<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Wie eine Zeile beim Lesen gesperrt wird. Schreibende Ablaeufe lesen zuerst gesperrt (Reihenfolge der Sperren siehe
 * {@see Areas}), erst danach ungesperrt: sonst bricht ein gleichzeitig geaenderter Stand unter Snapshot-Isolation mit Fehler 1020 ab.
 */
enum LockMode
{
    case None;
    case Share;
    case Update;

    /** Der SQL-Zusatz hinter dem SELECT, mit fuehrendem Leerzeichen. */
    public function sql(): string
    {
        return match ($this) {
            self::None => '',
            self::Share => ' LOCK IN SHARE MODE',
            self::Update => ' FOR UPDATE',
        };
    }
}
