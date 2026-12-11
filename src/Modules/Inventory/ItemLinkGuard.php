<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Extension\LinkGuard;

/**
 * Erweiterungspunkt der Verknuepfungspruefung eines Einzelstuecks (Ticket #86, Source of Truth 17.17 Nr. 7: "Endgueltig geloescht wird
 * nur, was nie benutzt wurde"). Spaetere Stufen (Schaeden, Buchausleihe) melden bei {@see ItemLinkGuards} an, woran ein Einzelstueck
 * haengt; `isLinked` ist wahr, sobald es je etwas gab, auch Erledigtes.
 */
interface ItemLinkGuard extends LinkGuard
{
}
