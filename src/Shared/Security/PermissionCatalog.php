<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Permissions\UserPermissionService;

/**
 * Rechte-Katalog: alle der Anwendung bekannten Rechte mit deutschem Namen und Gruppe.
 * Jedes Modul traegt hier spaeter seine eigenen Eintraege ein; ein Recht ohne Eintrag gibt es nicht.
 * Die Wildcard `*` der System-Rollen Schuladmin und Admin wird gegen diesen Katalog aufgeloest und verlaesst
 * die API nie.
 */
final class PermissionCatalog
{
    public const OPERATIONS_VIEW = 'operations.view';
    public const ACCOUNTS_VIEW = 'accounts.view';
    public const ACCOUNTS_INVITE = 'accounts.invite';
    public const ROLES_MANAGE = 'roles.manage';
    public const ROLES_ASSIGN = 'roles.assign';
    public const PERMISSIONS_ASSIGN = 'permissions.assign';
    public const ACCOUNTS_DEACTIVATE = 'accounts.deactivate';
    public const ACCOUNTS_REVOKE_SESSIONS = 'accounts.revoke_sessions';
    public const ACCOUNTS_RESET_MFA = 'accounts.reset_mfa';
    /** Ein Konto auf eine andere Person umhaengen (Ticket #99); beim Einladen genuegt `accounts.invite`. */
    public const ACCOUNTS_LINK_PERSON = 'accounts.link_person';
    /** Passwort eines Kontos ohne E-Mail schulweit per Einmal-Code zuruecksetzen (Ticket #30; Schulverwaltung). */
    public const ACCOUNTS_RESET_PASSWORD = 'accounts.reset_password';
    /** Dasselbe nur fuer Konten der Schueler/innen der heute selbst geleiteten Klassen (Ticket #30; Klassenleitung). */
    public const ACCOUNTS_RESET_PASSWORD_OWN_STUDENTS = 'accounts.reset_password_own_students';
    public const SCHOOL_YEARS_VIEW = 'school_years.view';
    public const SCHOOL_YEARS_MANAGE = 'school_years.manage';
    public const CLASSES_VIEW = 'classes.view';
    public const CLASSES_MANAGE = 'classes.manage';
    public const SUBJECTS_VIEW = 'subjects.view';
    public const SUBJECTS_MANAGE = 'subjects.manage';
    public const SCHOOL_SETTINGS_MANAGE = 'school_settings.manage';
    public const TEACHING_GROUPS_VIEW = 'teaching_groups.view';
    public const TEACHING_GROUPS_MANAGE = 'teaching_groups.manage';
    public const TEACHER_ASSIGNMENTS_MANAGE = 'teacher_assignments.manage';
    public const STUDENTS_VIEW = 'students.view';
    public const STUDENTS_MANAGE = 'students.manage';
    /** Erziehungsberechtigte, ihre Kontaktdaten und weitere Notfallkontakte ansehen (Ticket #100). */
    public const GUARDIANS_VIEW = 'guardians.view';
    /** Erziehungsberechtigte zuordnen, aendern, beenden, auch Kontaktdaten und weitere Notfallkontakte (Ticket #100). */
    public const GUARDIANS_MANAGE = 'guardians.manage';
    public const TEACHING_VIEW = 'teaching.view';
    public const INVENTORY_VIEW = 'inventory.view';
    public const INVENTORY_MANAGE = 'inventory.manage';

    /**
     * Die drei Verwaltungsrechte (ADR 0002 B4). Wer eines hat, darf Rollen, Rechte-Katalog und
     * Zuweisungen lesen; ein eigenes `roles.view` gibt es nicht.
     */
    public const ADMINISTRATION = [self::ROLES_MANAGE, self::ROLES_ASSIGN, self::PERMISSIONS_ASSIGN];

    /**
     * Die Rechte fuer Aktionen am Konto selbst, die lokal wirken und den Anmeldedienst unterrichten (ADR 0002 Nachtrag
     * #16, Ticket #47). Wer eines hat (und `accounts.view`), darf "Abgleich wiederholen", der alle offenen Aufrufe eines
     * Kontos nachholt. Der Widerruf (#48) hat `accounts.revoke_sessions`, die TOTP-Zuruecksetzung (#49) `accounts.reset_mfa`.
     */
    public const ACCOUNT_ACTION_RIGHTS = [self::ACCOUNTS_DEACTIVATE, self::ACCOUNTS_REVOKE_SESSIONS, self::ACCOUNTS_RESET_MFA];

    /**
     * Wer ein Kontodetail lesen darf, zusaetzlich zu `accounts.view` (ADR 0002 B4, Review #12): eines der drei
     * Verwaltungsrechte oder ein Konto-Recht (der Verwalter der Deaktivierung braucht die Lesesicht), auch das Umhaengen auf eine
     * andere Person (Ticket #99).
     */
    public const ACCOUNT_DETAIL_READERS = [...self::ADMINISTRATION, ...self::ACCOUNT_ACTION_RIGHTS, self::ACCOUNTS_LINK_PERSON, self::ACCOUNTS_RESET_PASSWORD];

    /** Wer ueberhaupt Passwoerter per Code zuruecksetzen darf (Ticket #30): schulweit oder nur eigene Schueler/innen. */
    public const PASSWORD_RESET_RIGHTS = [self::ACCOUNTS_RESET_PASSWORD, self::ACCOUNTS_RESET_PASSWORD_OWN_STUDENTS];

    private const GROUP_ACCOUNTS = 'Konten';
    private const GROUP_ROLES = 'Rollen und Rechte';
    private const GROUP_MASTER_DATA = 'Stammdaten';
    private const GROUP_TEACHING = 'Unterricht';
    private const GROUP_INVENTORY = 'Inventar';

    /**
     * Katalogreihenfolge = Anzeigereihenfolge.
     *
     * @return list<array{key:string,name:string,group:string}>
     */
    public static function entries(): array
    {
        return [
            ['key' => self::OPERATIONS_VIEW, 'name' => 'Betriebshinweise ansehen und erhalten', 'group' => 'Betrieb'],
            ['key' => self::ACCOUNTS_VIEW, 'name' => 'Konten ansehen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_INVITE, 'name' => 'Konten einladen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_DEACTIVATE, 'name' => 'Konten deaktivieren und reaktivieren', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_REVOKE_SESSIONS, 'name' => 'Sitzungen von Konten beenden', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_RESET_MFA, 'name' => 'TOTP von Konten zurücksetzen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_LINK_PERSON, 'name' => 'Konten mit Personen verknüpfen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_RESET_PASSWORD, 'name' => 'Passwörter von Konten ohne E-Mail zurücksetzen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ACCOUNTS_RESET_PASSWORD_OWN_STUDENTS, 'name' => 'Passwörter der Schüler/innen eigener Klassen zurücksetzen', 'group' => self::GROUP_ACCOUNTS],
            ['key' => self::ROLES_MANAGE, 'name' => 'Rollen verwalten', 'group' => self::GROUP_ROLES],
            ['key' => self::ROLES_ASSIGN, 'name' => 'Rollen vergeben und entziehen', 'group' => self::GROUP_ROLES],
            ['key' => self::PERMISSIONS_ASSIGN, 'name' => 'Einzelrechte vergeben und entziehen', 'group' => self::GROUP_ROLES],
            ['key' => self::SCHOOL_YEARS_VIEW, 'name' => 'Schuljahre ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::SCHOOL_YEARS_MANAGE, 'name' => 'Schuljahre verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::CLASSES_VIEW, 'name' => 'Klassen ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::CLASSES_MANAGE, 'name' => 'Klassen verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::SUBJECTS_VIEW, 'name' => 'Fächer ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::SUBJECTS_MANAGE, 'name' => 'Fächer verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::SCHOOL_SETTINGS_MANAGE, 'name' => 'Schuleinstellungen verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::TEACHING_GROUPS_VIEW, 'name' => 'Fachgruppen ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::TEACHING_GROUPS_MANAGE, 'name' => 'Fachgruppen verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::TEACHER_ASSIGNMENTS_MANAGE, 'name' => 'Lehrkraft-Zuordnungen verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::STUDENTS_VIEW, 'name' => 'Schüler/innen ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::STUDENTS_MANAGE, 'name' => 'Schüler/innen verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::GUARDIANS_VIEW, 'name' => 'Erziehungsberechtigte ansehen', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::GUARDIANS_MANAGE, 'name' => 'Erziehungsberechtigte verwalten', 'group' => self::GROUP_MASTER_DATA],
            ['key' => self::TEACHING_VIEW, 'name' => 'Eigenen Unterricht einsehen', 'group' => self::GROUP_TEACHING],
            ['key' => self::INVENTORY_VIEW, 'name' => 'Inventar ansehen', 'group' => self::GROUP_INVENTORY],
            ['key' => self::INVENTORY_MANAGE, 'name' => 'Inventarbereiche verwalten', 'group' => self::GROUP_INVENTORY],
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_column(self::entries(), 'key');
    }

    public static function service(): UserPermissionService
    {
        return new UserPermissionService(self::all());
    }

    /**
     * Effektive Rechte eines Kontos: bei Wildcard der ganze Katalog, sonst die
     * Rechte aus Rollen und Einzelrechten, gefiltert auf den Katalog. Nie `*`.
     *
     * @return list<string>
     */
    public static function effectiveFor(string $publicUserId): array
    {
        return array_values(self::service()->getPermissionsForUser($publicUserId));
    }
}
