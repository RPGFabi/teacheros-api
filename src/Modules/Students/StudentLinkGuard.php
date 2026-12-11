<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Extension\LinkGuard;

/**
 * Erweiterungspunkt der Verknuepfungspruefung einer Schueler/in (Ticket #72, GLOSSARY.md: Schueler/in): Endgueltig geloescht wird
 * nur, solange sie nie eine Mitgliedschaft hatte. Die Mitgliedschafts-Tickets (Klasse, Fachgruppe) implementieren dies und
 * melden es in ihrer Modul-Registrierung bei {@see StudentLinkGuards} an (`$points->get(StudentLinkGuards::class)->register(...)`);
 * `isLinked` ist wahr, sobald es je eine Mitgliedschaft gab, auch eine beendete oder kuenftige. Der Ablauf in {@see Students} bleibt
 * unveraendert.
 */
interface StudentLinkGuard extends LinkGuard
{
}
