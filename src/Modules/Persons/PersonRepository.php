<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use Hoelzle\Core\Database\DB;

/** Legt Zeilen in `persons` an, der gemeinsamen Tabelle aller Menschen an der Schule (ADR 0008). */
final class PersonRepository
{
    public function insert(string $id, PersonName $name, ?string $birthDate): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `persons` (`id`, `first_name`, `last_name`, `birth_date`, `name_key`) VALUES (:id, :first, :last, :birth, :key)')
            ->execute(['id' => $id, 'first' => $name->firstName, 'last' => $name->lastName, 'birth' => $birthDate, 'key' => $name->key()]);
    }
}
