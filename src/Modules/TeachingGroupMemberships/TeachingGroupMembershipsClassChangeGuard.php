<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\ClassMemberships\ClassMembershipChangeGuard;
use TeacherOS\Modules\ClassMemberships\ClassMembershipObjection;

/**
 * Einwand der Fachgruppenmitgliedschaften gegen das Beenden, Loeschen oder Wechseln einer Klassenmitgliedschaft (Review #74):
 * Eine Fachgruppenmitgliedschaft verlangt am ersten Tag eine Klasse der Fachgruppe. Faellt diese Grundlage fuer eine
 * Mitgliedschaft weg, die ab dem geaenderten Tag beginnt, wird abgelehnt (`409 class_membership_has_teaching_group_memberships`).
 * Was schon begonnen hat, bleibt unberuehrt: Ein spaeterer Klassenwechsel beendet keine Fachgruppenmitgliedschaft. Ein Wechsel in
 * eine andere Klasse derselben Fachgruppe ist erlaubt. Laeuft nach dem Schreiben, in der Transaktion und unter der Sperre der
 * Schueler/in; das Anlegen einer Fachgruppenmitgliedschaft sperrt dieselbe Schueler/in.
 */
final class TeachingGroupMembershipsClassChangeGuard implements ClassMembershipChangeGuard
{
    public function __construct(private readonly TeachingGroupMembershipRepository $repository = new TeachingGroupMembershipRepository())
    {
    }

    public function objectionAfterChange(string $studentId, string $fromDay): ?ClassMembershipObjection
    {
        $startsOn = $this->repository->firstStartWithoutClass($studentId, $fromDay);
        if ($startsOn === null) {
            return null;
        }
        return new ClassMembershipObjection(
            'class_membership_has_teaching_group_memberships',
            'Ab dem ' . $startsOn . ' gehört die Schüler/in einer Fachgruppe an, die an dieser Klassenmitgliedschaft hängt: Am ersten Tag muss sie einer Klasse der Fachgruppe angehören. Bitte zuerst die Fachgruppenmitgliedschaft löschen oder einen anderen Tag wählen.',
        );
    }
}
