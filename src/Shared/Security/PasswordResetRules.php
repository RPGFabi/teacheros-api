<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use Hoelzle\Core\Database\DB;
use TeacherOS\Modules\Teaching\TeachingRepository;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Wann ein Akteur das Passwort eines Kontos per Einmal-Code zuruecksetzen darf (Ticket #30). Eine Quelle fuer die Ausfuehrung
 * ({@see \TeacherOS\Modules\Accounts\PasswordResets}) und die Lesesichten (Kontodetail, Klassenliste der Klassenleitung).
 *
 * Pruefreihenfolge:
 * 1. Recht: `accounts.reset_password` (schulweit) oder `accounts.reset_password_own_students` (403 `forbidden`). Die Rolle allein genuegt nie.
 * 2. Nicht das eigene Konto (409 `self_password_reset`).
 * 3. Schuladmin und Admins ({@see AdminProtection}): den Schuladmin setzt nur der Betreiber per CLI zurueck, Admins nur der Schuladmin.
 * 4. Nur mit dem Recht fuer eigene Schueler/innen: Die Person des Kontos ist heute Mitglied einer Klasse, die der Akteur heute leitet
 *    (403 `not_own_student`). Fremde und fruehere Klassen zaehlen nicht.
 * 5. P2: wer nicht alle Rechte des Zielkontos besitzt, setzt es nicht zurueck (403 `permission_not_held`), auch als Klassenleitung.
 * 6. Nur aktive Konten (409 `account_not_active`) ohne E-Mail (409 `account_has_email`; sie nutzen "Passwort vergessen").
 */
final class PasswordResetRules
{
    private readonly ActorPermissions $actor;

    /** @param string|null $actorId Konto des Akteurs; null = Betreiber (CLI) */
    public function __construct(?string $actorId, private readonly Clock $clock = new SystemClock())
    {
        $this->actor = new ActorPermissions($actorId);
    }

    public function refusal(Account $target): ?CodedException
    {
        $schoolWide = $this->actor->can(PermissionCatalog::ACCOUNTS_RESET_PASSWORD);
        if (!$schoolWide && !$this->actor->can(PermissionCatalog::ACCOUNTS_RESET_PASSWORD_OWN_STUDENTS)) {
            return new CodedException('forbidden', 403, 'Dafür fehlt Ihnen das Recht, Passwörter zurückzusetzen.');
        }
        if ($this->actor->isSelf($target->publicUserId)) {
            return new CodedException('self_password_reset', 409, 'Ihr eigenes Passwort ändern Sie unter „Mein Konto“, nicht über die Verwaltung.');
        }
        if (($refusal = (new AdminProtection($this->actor))->accountRefusal($target->publicUserId)) !== null) {
            return $refusal;
        }
        if (!$schoolWide && !$this->isOwnStudent($target)) {
            return new CodedException('not_own_student', 403, 'Sie setzen nur Passwörter der Schüler/innen Ihrer heutigen Klassen zurück.');
        }
        if ($this->actor->isBoundByP2() && !$this->actor->holdsAllRightsOf($target->publicUserId)) {
            return new CodedException('permission_not_held', 403, 'Sie besitzen nicht alle Rechte dieses Kontos und dürfen deshalb sein Passwort nicht zurücksetzen.');
        }
        if (!$target->isActive()) {
            return new CodedException('account_not_active', 409, 'Nur aktive Konten lassen sich zurücksetzen; eine offene Einladung erneuern Sie stattdessen.');
        }
        if ($target->email !== null) {
            return new CodedException('account_has_email', 409, 'Konten mit E-Mail-Adresse setzen ihr Passwort selbst über „Passwort vergessen“ zurück.');
        }
        return null;
    }

    /** Ist die Person des Kontos heute Mitglied einer Klasse, die der Akteur heute leitet? */
    private function isOwnStudent(Account $target): bool
    {
        if ($target->personId === null || $this->actor->actorId === null) {
            return false;
        }
        $day = $this->clock->today();
        $stmt = DB::getInstance()->prepare(
            'SELECT 1 FROM `class_memberships` m JOIN `classes` c ON c.`id` = m.`class_id` JOIN `school_years` y ON y.`id` = c.`school_year_id`'
            . ' JOIN `class_leaders` l ON l.`class_id` = m.`class_id`'
            . ' WHERE m.`student_id` = ? AND l.`account_id` = ? AND ' . TeachingRepository::validOn('m', 'y') . ' AND ' . TeachingRepository::validOn('l', 'y')
            . ' LIMIT 1'
        );
        $stmt->execute([$target->personId, $this->actor->actorId, $day, $day, $day, $day, $day, $day, $day, $day]);
        return $stmt->fetchColumn() !== false;
    }
}
