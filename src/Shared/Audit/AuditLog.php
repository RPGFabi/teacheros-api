<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Audit;

use Hoelzle\Core\Database\DB;

/**
 * Schreibt datensparsame Audit-Eintraege: wer, wann, welche Handlung, welches Objekt.
 * Keine E-Mail-Adressen oder anderen fachlichen Daten; `$context` nur fuer technische Angaben.
 * Schreibt ueber dieselbe Verbindung wie die fachliche Aenderung und damit in deren Transaktion.
 *
 * Die Handlungen sind nach Objektart gruppiert und heissen `<objekt>.<handlung>`; die Objektart ist dieselbe wie in der
 * Tabelle und im JSON (z. B. `class_leader`).
 */
final class AuditLog
{
    // --- Konten ---

    /** Ein Konto wurde eingeladen; Kontext: person_id, die Person des Kontos (Ticket #99; beim Schuladmin ohne Kontext). */
    public const ACCOUNT_INVITED = 'account.invited';
    public const ACCOUNT_REINVITED = 'account.reinvited';
    /** Eine nie angenommene Einladung wurde ersetzt; das Konto (Objekt) ist gelöscht. */
    public const ACCOUNT_INVITATION_WITHDRAWN = 'account.invitation_withdrawn';
    public const ACCOUNT_ACTIVATED = 'account.activated';

    /** Ein aktives Konto wurde von der Verwaltung deaktiviert (Ticket #41); Kontext: reason. */
    public const ACCOUNT_DEACTIVATED = 'account.deactivated';

    /** Ein deaktiviertes Konto wurde von der Verwaltung reaktiviert (Ticket #43). */
    public const ACCOUNT_REACTIVATED = 'account.reactivated';

    /** Die Verwaltung (oder das Konto selbst, Ticket #50) hat alle Sitzungen eines Kontos beendet (Ticket #48); Kontext: initiated_by (`admin` oder `self`). */
    public const ACCOUNT_SESSIONS_REVOKED = 'account.sessions_revoked';

    /** Die Verwaltung hat das TOTP eines Kontos zurueckgesetzt (Ticket #49); ohne Kontext (ob TOTP eingerichtet war, ist bei gescheitertem Abgleich unbekannt). */
    public const ACCOUNT_TOTP_RESET = 'account.totp_reset';

    /**
     * Ein verwalteter Passwort-Reset wurde gestartet oder fortgesetzt (Ticket #30), festgeschrieben vor dem Aufruf an den Anmeldedienst;
     * Kontext: continued (ein offener Reset wurde fortgesetzt bzw. ein neuer Code verlangt). Nie Passwort oder Code.
     */
    public const ACCOUNT_PASSWORD_RESET = 'account.password_reset';

    /** Der Anmeldedienst hat den Reset bestaetigt und einen Code ausgestellt (Ticket #30); Kontext: expires_at. Nie der Code. */
    public const ACCOUNT_PASSWORD_RESET_CODE_ISSUED = 'account.password_reset_code_issued';

    /** Der Betreiber hat den Zugang des Schuladmins neu ausgestellt (Ticket #98); Objekt ist das neue Konto, Kontext: replaces (das bisherige, geloeschte Konto). */
    public const ACCOUNT_ACCESS_RESTORED = 'account.access_restored';

    // --- Rollen und Rechte ---

    public const ROLE_CREATED = 'role.created';
    public const ROLE_ASSIGNED = 'role.assigned';
    public const ROLE_REVOKED = 'role.revoked';
    /** Rechte, Name, Beschreibung oder MFA-Merkmal einer Rolle geaendert (Ticket #33). */
    public const ROLE_UPDATED = 'role.updated';
    public const ROLE_DELETED = 'role.deleted';

    public const PERMISSION_GRANTED = 'permission.granted';
    public const PERMISSION_WITHDRAWN = 'permission.withdrawn';
    public const PERMISSION_OVERRIDE_CLEARED = 'permission.override_cleared';

    // --- Module ---

    /** Ein Modul wurde an der Schulinstanz freigegeben (Ticket #13); Objekt: Modul-ID, Kontext: valid_from (UTC). */
    public const MODULE_ENABLED = 'module.enabled';
    /** Die Freigabe eines Moduls wurde zurueckgenommen (Ticket #13); Objekt: Modul-ID, Kontext: valid_from (UTC). */
    public const MODULE_DISABLED = 'module.disabled';

    // --- Schuleinstellungen ---

    /** Eine Schuleinstellung wurde geaendert (Ticket #66); Objekt: Schluessel der Einstellung, Kontext: old_value (alter Wert; ohne gespeicherten Wert der Standard), value (neuer Wert). */
    public const SCHOOL_SETTING_UPDATED = 'school_setting.updated';

    // --- Schuljahre ---

    /** Ein Schuljahr wurde angelegt (Ticket #54); Objekt: Kennung des Schuljahres, Kontext: name (Bezeichnung). */
    public const SCHOOL_YEAR_CREATED = 'school_year.created';

    /** Ein Schuljahr wurde bearbeitet (Ticket #56); Objekt: Kennung, Kontext: old_name (alte Bezeichnung), name (neue Bezeichnung). */
    public const SCHOOL_YEAR_UPDATED = 'school_year.updated';

    /** Ein Schuljahr wurde geloescht (Ticket #56); Objekt: Kennung, Kontext: name (Bezeichnung). */
    public const SCHOOL_YEAR_DELETED = 'school_year.deleted';

    // --- Klassen ---

    /** Eine Klasse wurde angelegt (Ticket #55); Objekt: Kennung der Klasse, Kontext: name (Bezeichnung). */
    public const CLASS_CREATED = 'class.created';

    /** Klassenstufe oder Bezeichnung einer Klasse geaendert (Ticket #57); Objekt: Kennung, Kontext: old_name (alte Bezeichnung), name (neue Bezeichnung); Klassenstufe und Schuljahr gehoeren nicht in den Kontext. */
    public const CLASS_UPDATED = 'class.updated';

    /** Eine Klasse wurde archiviert (Ticket #57); Objekt: Kennung, Kontext: name. */
    public const CLASS_ARCHIVED = 'class.archived';

    /** Eine archivierte Klasse wurde wiederhergestellt (Ticket #57); Objekt: Kennung, Kontext: name. */
    public const CLASS_RESTORED = 'class.restored';

    /** Eine unverknuepfte Klasse wurde endgueltig geloescht (Ticket #57); Objekt: Kennung, Kontext: name. */
    public const CLASS_DELETED = 'class.deleted';

    // --- Klassenleitungen ---

    /** Eine Lehrkraft wurde Klassenleitung einer Klasse (Ticket #68); Objekt `class_leader`: Kennung der Klassenleitung, Kontext: class_id, teacher_id (Kennung des Kontos), starts_on (erster Tag), ends_on (letzter Tag einschliesslich, null = offen). */
    public const CLASS_LEADER_CREATED = 'class_leader.created';

    /** Eine Klassenleitung wurde beendet (Ticket #68); Objekt: Kennung, Kontext wie beim Anlegen, mit dem neuen Ende. */
    public const CLASS_LEADER_ENDED = 'class_leader.ended';

    /** Eine noch nie gueltige Klassenleitung wurde geloescht (Ticket #68); Objekt: Kennung, Kontext wie beim Anlegen. */
    public const CLASS_LEADER_DELETED = 'class_leader.deleted';

    // --- Faecher ---

    /** Ein Fach wurde angelegt (Ticket #62); Objekt: Kennung des Faches, Kontext: code (Kuerzel), name (Bezeichnung). */
    public const SUBJECT_CREATED = 'subject.created';

    /** Die Bezeichnung eines Faches wurde geaendert (Ticket #63); Objekt: Kennung, Kontext: code (Kuerzel), old_name (alte Bezeichnung), name (neue Bezeichnung). */
    public const SUBJECT_UPDATED = 'subject.updated';

    /** Ein Fach wurde archiviert (Ticket #63); Objekt: Kennung, Kontext: code, name. */
    public const SUBJECT_ARCHIVED = 'subject.archived';

    /** Ein archiviertes Fach wurde wiederhergestellt (Ticket #63); Objekt: Kennung, Kontext: code, name. */
    public const SUBJECT_RESTORED = 'subject.restored';

    /** Ein unverknuepftes Fach wurde endgueltig geloescht (Ticket #63); Objekt: Kennung, Kontext: code, name. */
    public const SUBJECT_DELETED = 'subject.deleted';

    // --- Fachgruppen ---

    /** Eine Fachgruppe wurde angelegt (Ticket #64); Objekt: Kennung der Fachgruppe, Kontext: name (Bezeichnung); Schuljahr, Fach und Klassen gehoeren nicht in den Kontext. */
    public const TEACHING_GROUP_CREATED = 'teaching_group.created';

    /** Bezeichnung oder Klassen einer Fachgruppe wurden geaendert (Ticket #65); Objekt: Kennung der Fachgruppe, Kontext: old_name (alte Bezeichnung), name (neue Bezeichnung), classes_added und classes_removed (Anzahl hinzugefuegter und entfernter Klassen); Schuljahr und Fach gehoeren nicht in den Kontext, weil sie unveraenderlich sind. */
    public const TEACHING_GROUP_UPDATED = 'teaching_group.updated';

    /** Eine Fachgruppe wurde archiviert (Ticket #65); Objekt: Kennung, Kontext: name. */
    public const TEACHING_GROUP_ARCHIVED = 'teaching_group.archived';

    /** Eine archivierte Fachgruppe wurde wiederhergestellt (Ticket #65); Objekt: Kennung, Kontext: name. */
    public const TEACHING_GROUP_RESTORED = 'teaching_group.restored';

    /** Eine unverknuepfte Fachgruppe wurde endgueltig geloescht (Ticket #65); Objekt: Kennung, Kontext: name. */
    public const TEACHING_GROUP_DELETED = 'teaching_group.deleted';

    // --- Lehrkraft-Zuordnungen ---

    /** Eine Lehrkraft wurde einer Fachgruppe zugeordnet (Ticket #67); Objekt: Kennung der Zuordnung, Kontext: teaching_group_id, teacher_id (Kennung des Kontos), starts_on (erster Tag), ends_on (letzter Tag einschliesslich, null = offen). */
    public const TEACHER_ASSIGNMENT_CREATED = 'teacher_assignment.created';

    /** Eine Zuordnung wurde beendet (Ticket #67); Objekt: Kennung, Kontext wie beim Anlegen, mit dem neuen Ende. */
    public const TEACHER_ASSIGNMENT_ENDED = 'teacher_assignment.ended';

    /** Eine noch nie gueltige Zuordnung wurde geloescht (Ticket #67); Objekt: Kennung, Kontext wie beim Anlegen. */
    public const TEACHER_ASSIGNMENT_DELETED = 'teacher_assignment.deleted';

    // --- Personen ---

    /** Eine Person ohne Schülerschaft wurde angelegt, z. B. eine erziehungsberechtigte (Ticket #22); Objekt `person`: Kennung, ohne Kontext (kein Name). */
    public const PERSON_CREATED = 'person.created';

    /**
     * Ein Konto wurde auf eine andere Person umgehaengt (Ticket #99); Objekt `account`: Kennung, Kontext: from_person_id (null, wenn
     * es noch keine hatte), to_person_id. Alle Sitzungen des Kontos endeten dabei sofort.
     */
    public const ACCOUNT_PERSON_CHANGED = 'account.person_changed';

    /**
     * Telefonnummern und Postadresse einer erziehungsberechtigten Person wurden ersetzt (Ticket #100); Objekt `person`: Kennung,
     * Kontext: phones (Anzahl), has_address. Nie Nummern oder Adressen.
     */
    public const PERSON_CONTACT_UPDATED = 'person.contact_updated';

    // --- Erziehungsberechtigte ---

    /**
     * Eine Person wurde einem Kind zugeordnet (Ticket #100); Objekt `guardian_link`: Kennung der Zuordnung, Kontext: student_id,
     * guardian_id (Kennung der Person), relationship, can_view, can_contact, starts_on, ends_on (letzter Tag, null = offen).
     */
    public const GUARDIAN_LINK_CREATED = 'guardian_link.created';

    /** Beziehung, Einsicht oder Kontakt einer Zuordnung geaendert (Ticket #100); Kontext: student_id, guardian_id, je old_* und neuer Wert. */
    public const GUARDIAN_LINK_UPDATED = 'guardian_link.updated';

    /** Eine Zuordnung wurde beendet oder befristet (Ticket #100); Kontext: student_id, guardian_id, old_ends_on, ends_on (letzter Tag). */
    public const GUARDIAN_LINK_ENDED = 'guardian_link.ended';

    /** Eine am selben Tag angelegte Zuordnung wurde geloescht (Ticket #100); Kontext: student_id, guardian_id. */
    public const GUARDIAN_LINK_DELETED = 'guardian_link.deleted';

    /** Ein weiterer Notfallkontakt wurde angelegt (Ticket #100); Objekt `emergency_contact`: Kennung, Kontext: student_id. Nie Name oder Nummer. */
    public const EMERGENCY_CONTACT_CREATED = 'emergency_contact.created';

    /** Ein weiterer Notfallkontakt wurde geaendert (Ticket #100); Kontext: student_id. */
    public const EMERGENCY_CONTACT_UPDATED = 'emergency_contact.updated';

    /** Ein weiterer Notfallkontakt wurde geloescht (Ticket #100); Kontext: student_id. */
    public const EMERGENCY_CONTACT_DELETED = 'emergency_contact.deleted';

    // --- Schüler/innen ---

    /** Eine Schüler/in wurde angelegt (Ticket #72); Objekt `student`: Kennung der Person, ohne Kontext (weder Name noch Geburtsdatum). */
    public const STUDENT_CREATED = 'student.created';

    /** Der Name einer Schüler/in wurde überschrieben (Ticket #72); Objekt: Kennung, ohne Kontext (weder alter noch neuer Name). */
    public const STUDENT_RENAMED = 'student.renamed';

    /** Ein fehlendes Geburtsdatum wurde beim Schülerimport nachgetragen (Ticket #21); Objekt: Kennung, ohne Kontext (kein Datum). */
    public const STUDENT_BIRTH_DATE_ADDED = 'student.birth_date_added';

    /** Eine Schüler/in ohne je eine Mitgliedschaft wurde endgültig gelöscht (Ticket #72); Objekt: Kennung, ohne Kontext. */
    public const STUDENT_DELETED = 'student.deleted';

    /** Austritt einer Schüler/in (Ticket #75); Objekt `student`: Kennung, Kontext: leave_id, last_day (Stichtag). Die Mitgliedschaften, die dabei enden oder wegfallen, haben eigene Einträge. */
    public const STUDENT_LEFT = 'student.left';

    /** Ein geplanter Austritt wurde zurückgenommen (Ticket #75); Objekt `student`: Kennung, Kontext: leave_id, last_day. */
    public const STUDENT_LEAVE_WITHDRAWN = 'student.leave_withdrawn';

    /** Rückkehr einer ausgetretenen Schüler/in (Ticket #75); Objekt `student`: Kennung, Kontext: leave_id, returns_on (erster Tag zurück). */
    public const STUDENT_RETURNED = 'student.returned';

    // --- Schülerimport ---

    /** Ein Schülerimport wurde übernommen (Ticket #21), ein Eintrag je Import; Objekt `student_import`: Kennung, Kontext: school_year_id (null ohne Klassenspalte) und die Anzahlen created, changed, unchanged, skipped. Keine Inhalte der Datei; was je Schüler/in geschah, steht in den üblichen Einträgen (student.created, class_membership.created, …). */
    public const STUDENT_IMPORT_COMMITTED = 'student_import.committed';

    // --- Klassenmitgliedschaften ---

    /** Eine Schüler/in wurde Mitglied einer Klasse (Ticket #73); Objekt `class_membership`: Kennung der Mitgliedschaft, Kontext: class_id, student_id, starts_on (erster Tag), ends_on (letzter Tag einschließlich, null = offen). Keine Namen. */
    public const CLASS_MEMBERSHIP_CREATED = 'class_membership.created';

    /** Eine Klassenmitgliedschaft wurde beendet (Ticket #73); Objekt: Kennung, Kontext wie beim Anlegen, mit dem neuen Ende. */
    public const CLASS_MEMBERSHIP_ENDED = 'class_membership.ended';

    /** Eine noch nie gültige Klassenmitgliedschaft wurde gelöscht (Ticket #73); Objekt: Kennung, Kontext wie beim Anlegen. */
    public const CLASS_MEMBERSHIP_DELETED = 'class_membership.deleted';

    /** Klassenwechsel (Ticket #73), ein Eintrag für die ganze Handlung; Objekt `class_membership`: Kennung der neuen Mitgliedschaft, Kontext: student_id, from_membership_id, from_class_id, to_class_id, changes_on (erster Tag in der neuen Klasse). */
    public const CLASS_MEMBERSHIP_CHANGED = 'class_membership.changed';

    // --- Fachgruppenmitgliedschaften ---

    /** Eine Schüler/in wurde Mitglied einer Fachgruppe (Ticket #74), auch beim Sammelhinzufügen (ein Eintrag je Mitgliedschaft); Objekt `teaching_group_membership`: Kennung, Kontext: teaching_group_id, student_id, starts_on, ends_on (null = offen), beim Sammelhinzufügen zusätzlich from_class_id. Keine Namen. */
    public const TEACHING_GROUP_MEMBERSHIP_CREATED = 'teaching_group_membership.created';

    /** Eine Fachgruppenmitgliedschaft wurde beendet (Ticket #74); Objekt: Kennung, Kontext wie beim Anlegen, mit dem neuen Ende. */
    public const TEACHING_GROUP_MEMBERSHIP_ENDED = 'teaching_group_membership.ended';

    /** Eine noch nie gültige Fachgruppenmitgliedschaft wurde gelöscht (Ticket #74); Objekt: Kennung, Kontext wie beim Anlegen. */
    public const TEACHING_GROUP_MEMBERSHIP_DELETED = 'teaching_group_membership.deleted';

    // --- Inventar ---

    /** Ein Inventarbereich wurde angelegt (Ticket #86); Objekt `inventory_area`: Kennung, Kontext: name, kind (`general` oder `books`), visibility, withdrawal. */
    public const INVENTORY_AREA_CREATED = 'inventory_area.created';

    /** Name, Sichtbarkeit oder Entnahmerecht eines Bereichs geaendert (Ticket #86); Objekt: Kennung, Kontext: old_name, name, visibility, withdrawal. */
    public const INVENTORY_AREA_UPDATED = 'inventory_area.updated';

    /** Die Verantwortlichen eines Bereichs wurden neu gesetzt (Ticket #86); Objekt: Kennung, Kontext: added und removed (Konto-Kennungen). */
    public const INVENTORY_AREA_RESPONSIBLES_CHANGED = 'inventory_area.responsibles_changed';

    /** Die ausgewaehlten Konten eines Bereichs wurden neu gesetzt (Ticket #86); Objekt: Kennung, Kontext: added und removed (Konto-Kennungen). */
    public const INVENTORY_AREA_SELECTED_CHANGED = 'inventory_area.selected_changed';

    /** Ein leerer Bereich wurde endgueltig geloescht (Ticket #86); Objekt: Kennung, Kontext: name, kind. */
    public const INVENTORY_AREA_DELETED = 'inventory_area.deleted';

    /** Ein Lagerort wurde angelegt (Ticket #86); Objekt `inventory_location`: Kennung, Kontext: area_id, name. */
    public const INVENTORY_LOCATION_CREATED = 'inventory_location.created';

    /** Ein Lagerort wurde umbenannt (Ticket #86); Objekt: Kennung, Kontext: area_id, old_name, name. */
    public const INVENTORY_LOCATION_UPDATED = 'inventory_location.updated';

    /** Ein unbenutzter Lagerort wurde geloescht (Ticket #86); Objekt: Kennung, Kontext: area_id, name. */
    public const INVENTORY_LOCATION_DELETED = 'inventory_location.deleted';

    /** Ein Einzelstueck wurde angelegt (Ticket #86); Objekt `inventory_item`: Kennung, Kontext: area_id, number, name. */
    public const INVENTORY_ITEM_CREATED = 'inventory_item.created';

    /** Ein Einzelstueck wurde bearbeitet (Ticket #86); Objekt: Kennung, Kontext: area_id, number. */
    public const INVENTORY_ITEM_UPDATED = 'inventory_item.updated';

    /** Ein Einzelstueck wurde ausgetragen (Ticket #86); Objekt: Kennung, Kontext: area_id, number, day. Der Grund (freier Text) steht nur in der Historie des Einzelstuecks. */
    public const INVENTORY_ITEM_DISCARDED = 'inventory_item.discarded';

    /** Ein ausgetragenes Einzelstueck wurde zurueckgeholt (Ticket #86); Objekt: Kennung, Kontext: area_id, number. */
    public const INVENTORY_ITEM_RESTORED = 'inventory_item.restored';

    /** Ein nie benutztes Einzelstueck wurde endgueltig geloescht (Ticket #86); Objekt: Kennung, Kontext: area_id, number (die Nummer bleibt reserviert). */
    public const INVENTORY_ITEM_DELETED = 'inventory_item.deleted';

    /** Ein Buchtitel wurde angelegt (Ticket #88); Objekt `inventory_book_title`: Kennung, Kontext: area_id, title, isbn. */
    public const INVENTORY_BOOK_TITLE_CREATED = 'inventory_book_title.created';

    /** Ein Buchtitel wurde bearbeitet (Ticket #88); Objekt: Kennung, Kontext: area_id, old_title, title, isbn. */
    public const INVENTORY_BOOK_TITLE_UPDATED = 'inventory_book_title.updated';

    /** Ein Buchtitel ohne Exemplare wurde geloescht (Ticket #88); Objekt: Kennung, Kontext: area_id, title. */
    public const INVENTORY_BOOK_TITLE_DELETED = 'inventory_book_title.deleted';

    /** Viele Exemplare eines Buchtitels wurden auf einmal erzeugt (Ticket #88); Objekt `inventory_book_title`: Kennung des Buchtitels, Kontext: area_id, quantity, first_number, last_number, request_id. */
    public const INVENTORY_COPIES_CREATED = 'inventory_copies.created';

    /** Ein vorhandenes Buch wurde mit seinem Strichcode als Exemplar uebernommen (Ticket #88); Objekt `inventory_item`: Kennung, Kontext: area_id, title_id, number, origin (`scanned`). */
    public const INVENTORY_COPY_ADOPTED = 'inventory_copy.adopted';

    /** Exemplare wurden aus einer CSV-Datei uebernommen (Ticket #88); Objekt `inventory_area`: Kennung der Buecherverwaltung, Kontext: area_id, copies, new_titles. */
    public const INVENTORY_COPIES_IMPORTED = 'inventory_copies.imported';

    /** Ein Bestand wurde angelegt (Ticket #86); Objekt `inventory_stock`: Kennung, Kontext: area_id, name, unit. Buchungen stehen im Buchungsjournal des Bestands, nicht hier. */
    public const INVENTORY_STOCK_CREATED = 'inventory_stock.created';

    /** Ein Bestand wurde bearbeitet (Ticket #86); Objekt: Kennung, Kontext: area_id, name. */
    public const INVENTORY_STOCK_UPDATED = 'inventory_stock.updated';

    /** Ein nie bebuchter Bestand wurde endgueltig geloescht (Ticket #86); Objekt: Kennung, Kontext: area_id, name. */
    public const INVENTORY_STOCK_DELETED = 'inventory_stock.deleted';

    /** Ein Schaden wurde gemeldet (Ticket #87); Objekt `inventory_damage`: Kennung, Kontext: area_id, subject_kind (immer `item`, auch ein Exemplar ist ein Einzelstueck), subject_id, day, bei einer Ausleihe loan_id. Der Text steht nicht im Protokoll. */
    public const INVENTORY_DAMAGE_REPORTED = 'inventory_damage.reported';

    /** Ein Schaden wurde als repariert markiert (Ticket #87); Objekt: Kennung, Kontext: area_id, subject_kind, subject_id, day. */
    public const INVENTORY_DAMAGE_REPAIRED = 'inventory_damage.repaired';

    /** Ein Exemplar wurde ausgeliehen (Ticket #89); Objekt `inventory_loan`: Kennung, Kontext: area_id, item_id, student_id (nur die Kennung, kein Name). */
    public const INVENTORY_LOAN_ISSUED = 'inventory_loan.issued';

    /** Ein Exemplar wurde zurueckgegeben (Ticket #89); Objekt: Kennung, Kontext: area_id, item_id, student_id, damage_id (wenn bei der Rueckgabe ein Schaden gemeldet wurde; der Text steht nicht im Protokoll). */
    public const INVENTORY_LOAN_RETURNED = 'inventory_loan.returned';

    /** Ein ausgeliehenes Exemplar gilt als verloren (Ticket #89); die Ausleihe endet, das Exemplar wird mit Grund "verloren" ausgetragen. Objekt: Kennung, Kontext: area_id, item_id, student_id. */
    public const INVENTORY_LOAN_LOST = 'inventory_loan.lost';

    /** @param array<string,scalar>|null $context */
    public function record(Actor $actor, string $action, string $objectType, string $objectId, ?array $context = null): void
    {
        DB::getInstance()->prepare(
            'INSERT INTO `audit_log` (`actor_type`, `actor_account_id`, `action`, `object_type`, `object_id`, `context`)
             VALUES (:type, :actor, :action, :otype, :oid, :context)'
        )->execute([
            'type' => $actor->type,
            'actor' => $actor->accountId,
            'action' => $action,
            'otype' => $objectType,
            'oid' => $objectId,
            'context' => $context === null ? null : json_encode($context, JSON_THROW_ON_ERROR),
        ]);
    }
}
