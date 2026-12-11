<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

/**
 * Erweiterungspunkt gegen das Verkuerzen oder Loeschen von Klassenmitgliedschaften (Review #74). Ein Modul, dem an der
 * Klassenmitgliedschaft einer Schueler/in etwas haengt (die Fachgruppenmitgliedschaft verlangt am ersten Tag eine Klasse der
 * Fachgruppe), implementiert dies und meldet es in seiner Modul-Registrierung bei {@see ClassMembershipChangeGuards} an.
 *
 * Gefragt wird nach dem Schreiben (Beenden, Loeschen, Klassenwechsel), in derselben Transaktion und unter der Sperre der
 * Schueler/in: Der Waechter sieht die Klassenmitgliedschaften also schon im neuen Stand. Ein Einwand rollt alles zurueck.
 */
interface ClassMembershipChangeGuard
{
    /**
     * Einwand gegen den neuen Stand der Klassenmitgliedschaften der Schueler/in, die sich ab dem Tag $fromDay geaendert haben,
     * oder null, wenn nichts dagegen spricht.
     */
    public function objectionAfterChange(string $studentId, string $fromDay): ?ClassMembershipObjection;
}
