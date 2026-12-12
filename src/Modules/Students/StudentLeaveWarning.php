<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

/**
 * Ein Hinweis vor dem Austritt einer Schueler/in (Ticket #89), angemeldet an {@see StudentLeaveWarnings}: Module nennen, was vom
 * Austritt unberuehrt bleibt, aber bekannt sein sollte (z. B. noch ausgeliehene Buecher). Ein Hinweis blockiert den Austritt nie und
 * aendert nichts; er nennt nur Zahlen, nie Einzelheiten. Das Modul der Schueler/innen kennt keines der Module, die hier anmelden.
 */
interface StudentLeaveWarning
{
    /**
     * @return list<array{code:string,message:string,count:int}> die Hinweise zur Schueler/in; leer, wenn es nichts zu sagen gibt
     *     oder das Modul des Hinweises ausgeschaltet ist
     */
    public function warningsFor(string $studentId): array;
}
