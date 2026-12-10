<?php

declare(strict_types=1);

namespace TeacherOS\Modules\ClassMemberships;

use TeacherOS\Shared\Assignments\AssignmentKind;
use TeacherOS\Shared\Audit\AuditLog;

/**
 * Die Klassenmitgliedschaft (Ticket #73, GLOSSARY.md: Klassenmitgliedschaft) als {@see AssignmentKind}: Tabelle
 * `class_memberships` am Elternobjekt `classes`, Mitglied ist die Schueler/in (`student_id`), Audit `class_membership.*`, ohne
 * Obergrenze je Klasse. Damit gelten Speicher, Verknuepfung und Schuljahr-Einwand der Zuordnungen auch hier; was nur die
 * Mitgliedschaft kennt (eine Klasse je Tag und Schueler/in, Klassenwechsel, Liste zum Datum), steht in {@see ClassMemberships}.
 */
final class ClassMembershipKind
{
    public static function get(): AssignmentKind
    {
        return new AssignmentKind(
            table: 'class_memberships',
            parentTable: 'classes',
            parentColumn: 'class_id',
            objectType: 'class_membership',
            collectionKey: 'class_memberships',
            parentLabel: 'die Klasse (class_id)',
            auditCreated: AuditLog::CLASS_MEMBERSHIP_CREATED,
            auditEnded: AuditLog::CLASS_MEMBERSHIP_ENDED,
            auditDeleted: AuditLog::CLASS_MEMBERSHIP_DELETED,
            parentNotFoundCode: 'class_not_found',
            parentNotFoundMessage: 'Die Klasse gibt es nicht.',
            parentArchivedCode: 'class_archived',
            parentArchivedMessage: 'Die Klasse ist archiviert. Ihr lässt sich niemand neu zuordnen; bestehende Mitgliedschaften laufen weiter und lassen sich beenden.',
            notFoundCode: 'class_membership_not_found',
            notFoundMessage: 'Die Klassenmitgliedschaft gibt es nicht.',
            schoolYearCode: 'school_year_has_class_memberships',
            schoolYearOutsideMessage: 'Im neuen Zeitraum würden Klassenmitgliedschaften herausfallen. Bitte zuerst die Mitgliedschaften beenden oder löschen.',
            schoolYearLossMessage: 'Das neue Schuljahresende liegt vor heute, aber Klassenmitgliedschaften laufen schon und gelten bis zum Schuljahresende: Ihre bereits gegoltenen Tage würden gekürzt. Bitte zuerst die Mitgliedschaften beenden.',
            memberColumn: 'student_id',
        );
    }
}
