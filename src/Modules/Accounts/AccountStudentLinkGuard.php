<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Accounts;

use TeacherOS\Modules\Students\StudentLinkGuard;
use TeacherOS\Shared\Security\AccountRepository;

/**
 * Eine Schueler/in, deren Person ein Konto hat, wird nicht endgueltig geloescht (Ticket #99, ADR 0009: eine Person ist nur loeschbar,
 * wenn sie kein Konto hat). Der Fremdschluessel `accounts.person_id` sichert dasselbe auf der Datenbank ab; diese Pruefung liefert
 * vorher `student_linked`.
 */
final class AccountStudentLinkGuard implements StudentLinkGuard
{
    public function __construct(private readonly AccountRepository $accounts = new AccountRepository())
    {
    }

    public function label(): string
    {
        return 'Konto';
    }

    public function isLinked(string $id): bool
    {
        return $this->accounts->findByPerson($id) !== null;
    }
}
