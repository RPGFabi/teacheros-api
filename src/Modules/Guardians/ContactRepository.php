<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Uuid;

/** Liest und schreibt `person_phones` und `person_addresses` (Ticket #100). */
final class ContactRepository
{
    /**
     * Die Kontaktdaten dieser Personen; Personen ohne Kontaktdaten bekommen leere.
     *
     * @param list<string> $personIds
     * @return array<string,ContactDetails>
     */
    public function ofPersons(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($personIds), '?'));
        $pdo = DB::getInstance();
        $phones = $pdo->prepare("SELECT `person_id`, `label`, `number` FROM `person_phones` WHERE `person_id` IN ($in) ORDER BY `person_id`, `position`");
        $phones->execute(array_values($personIds));
        $byPerson = [];
        foreach ($phones->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $byPerson[$r['person_id']][] = ['label' => $r['label'], 'number' => $r['number']];
        }
        $addresses = $pdo->prepare("SELECT `person_id`, `street`, `postal_code`, `city` FROM `person_addresses` WHERE `person_id` IN ($in)");
        $addresses->execute(array_values($personIds));
        $address = [];
        foreach ($addresses->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $address[$r['person_id']] = ['street' => $r['street'], 'postal_code' => $r['postal_code'], 'city' => $r['city']];
        }
        $result = [];
        foreach ($personIds as $id) {
            $result[$id] = new ContactDetails($byPerson[$id] ?? [], $address[$id] ?? null);
        }
        return $result;
    }

    /** Ersetzt die Kontaktdaten der Person ganz; der Aufrufer sorgt fuer Transaktion und Sperre der Person. */
    public function replace(string $personId, ContactDetails $details): void
    {
        $pdo = DB::getInstance();
        $pdo->prepare('DELETE FROM `person_phones` WHERE `person_id` = :id')->execute(['id' => $personId]);
        $insert = $pdo->prepare('INSERT INTO `person_phones` (`id`, `person_id`, `label`, `number`, `position`) VALUES (?, ?, ?, ?, ?)');
        foreach ($details->phones as $position => $phone) {
            $insert->execute([Uuid::v4(), $personId, $phone['label'], $phone['number'], $position]);
        }
        $pdo->prepare('DELETE FROM `person_addresses` WHERE `person_id` = :id')->execute(['id' => $personId]);
        if ($details->address !== null) {
            $pdo->prepare('INSERT INTO `person_addresses` (`person_id`, `street`, `postal_code`, `city`) VALUES (?, ?, ?, ?)')
                ->execute([$personId, $details->address['street'], $details->address['postal_code'], $details->address['city']]);
        }
    }
}
