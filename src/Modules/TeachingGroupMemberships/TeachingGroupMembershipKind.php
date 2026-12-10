<?php

declare(strict_types=1);

namespace TeacherOS\Modules\TeachingGroupMemberships;

use TeacherOS\Shared\Assignments\AssignmentKind;
use TeacherOS\Shared\Audit\AuditLog;

/**
 * Die Fachgruppenmitgliedschaft (Ticket #74, GLOSSARY.md: Fachgruppenmitgliedschaft) als {@see AssignmentKind}: Tabelle
 * `teaching_group_memberships` am Elternobjekt `teaching_groups`, Mitglied ist die Schueler/in (`student_id`), Audit
 * `teaching_group_membership.*`, ohne Obergrenze je Fachgruppe. Damit gelten Speicher, Verknuepfung und Schuljahr-Einwand der
 * Zuordnungen auch hier; was nur diese Mitgliedschaft kennt (erster Tag in einer Klasse der Fachgruppe, Sammelhinzufuegen, Liste zum
 * Datum), steht in {@see TeachingGroupMemberships}.
 */
final class TeachingGroupMembershipKind
{
    public static function get(): AssignmentKind
    {
        return new AssignmentKind(
            table: 'teaching_group_memberships',
            parentTable: 'teaching_groups',
            parentColumn: 'teaching_group_id',
            objectType: 'teaching_group_membership',
            collectionKey: 'teaching_group_memberships',
            parentLabel: 'die Fachgruppe (teaching_group_id)',
            auditCreated: AuditLog::TEACHING_GROUP_MEMBERSHIP_CREATED,
            auditEnded: AuditLog::TEACHING_GROUP_MEMBERSHIP_ENDED,
            auditDeleted: AuditLog::TEACHING_GROUP_MEMBERSHIP_DELETED,
            parentNotFoundCode: 'teaching_group_not_found',
            parentNotFoundMessage: 'Die Fachgruppe gibt es nicht.',
            parentArchivedCode: 'teaching_group_archived',
            parentArchivedMessage: 'Die Fachgruppe ist archiviert. Ihr lässt sich niemand neu zuordnen; bestehende Mitgliedschaften laufen weiter und lassen sich beenden.',
            notFoundCode: 'teaching_group_membership_not_found',
            notFoundMessage: 'Die Fachgruppenmitgliedschaft gibt es nicht.',
            schoolYearCode: 'school_year_has_teaching_group_memberships',
            schoolYearOutsideMessage: 'Im neuen Zeitraum würden Fachgruppenmitgliedschaften herausfallen. Bitte zuerst die Mitgliedschaften beenden oder löschen.',
            schoolYearLossMessage: 'Das neue Schuljahresende liegt vor heute, aber Fachgruppenmitgliedschaften laufen schon und gelten bis zum Schuljahresende: Ihre bereits gegoltenen Tage würden gekürzt. Bitte zuerst die Mitgliedschaften beenden.',
            memberColumn: 'student_id',
        );
    }
}
