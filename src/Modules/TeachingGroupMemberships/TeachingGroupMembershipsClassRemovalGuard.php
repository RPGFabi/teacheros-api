<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalGuard;
use TeacherOS\Modules\TeachingGroups\TeachingGroupClassRemovalObjection;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;

/**
 * Einwand der Fachgruppenmitgliedschaften gegen das Entfernen einer Klasse aus einer Fachgruppe (Ticket #74, Grilling #19 Q5):
 * abgelehnt (`409 teaching_group_class_has_members`), solange aktuelle oder kuenftige Mitglieder (letzter Tag heute oder spaeter)
 * aus dieser Klasse kommen, gemessen an ihrer Klassenmitgliedschaft am ersten Tag der Fachgruppenmitgliedschaft. Beendete
 * Mitgliedschaften und ein spaeterer Klassenwechsel zaehlen nicht. Laeuft in der Transaktion der Fachgruppen-Aenderung, unter der
 * Sperre der Fachgruppe; das Anlegen von Mitgliedschaften sperrt dieselbe Fachgruppe und laeuft daher nicht gleichzeitig.
 */
final class TeachingGroupMembershipsClassRemovalGuard implements TeachingGroupClassRemovalGuard
{
    public function __construct(
        private readonly Clock $clock = new SystemClock(),
        private readonly TeachingGroupMembershipRepository $repository = new TeachingGroupMembershipRepository(),
    ) {
    }

    public function objectionToRemoval(string $teachingGroupId, string $classId): ?TeachingGroupClassRemovalObjection
    {
        if (!$this->repository->anyCurrentMemberFromClass($teachingGroupId, $classId, $this->clock->today())) {
            return null;
        }
        return new TeachingGroupClassRemovalObjection(
            'teaching_group_class_has_members',
            'Aus dieser Klasse kommen aktuelle oder künftige Mitglieder der Fachgruppe. Bitte zuerst ihre Fachgruppenmitgliedschaften beenden oder löschen.',
        );
    }
}
