<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Audit\Actor;

/**
 * Was ein Modul beim Austritt einer Schueler/in tut (Ticket #75), angemeldet an {@see StudentLeaveHandlers}: Die Mitgliedschafts-
 * Module beenden ihre laufenden Mitgliedschaften am Stichtag und loeschen die, die erst danach beginnen. Aufgerufen in der
 * Transaktion des Austritts, wenn die Schueler/in (Person, dann Schuelerschaft) und ihre Austritte schon gesperrt sind; der
 * Handler sperrt seine Zeilen danach, vor dem ersten nicht sperrenden Lesen. Er schreibt seine eigenen Audit-Eintraege.
 */
interface StudentLeaveHandler
{
    /**
     * @param string $lastDay der Stichtag (letzter Tag an der Schule), fruehestens $today
     * @param string $today der heutige Tag der Schule (die Uhr des Austritts)
     */
    public function onLeave(Actor $actor, string $studentId, string $lastDay, string $today): void;
}
