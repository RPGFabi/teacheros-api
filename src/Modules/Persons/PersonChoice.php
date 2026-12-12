<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Person, zu der ein Konto gehoeren soll (Ticket #99): eine vorhandene ({@see self::$personId}) oder eine, die im selben Schritt
 * neu angelegt wird ({@see self::$newName}). Eine neue Person mit einem Namen, den es schon gibt, entsteht nur mit
 * {@see self::$allowDuplicate}; sonst antwortet die API mit dem Dublettenhinweis (`person_duplicate`).
 *
 * JSON: `{"person_id": "<uuid>"}` oder `{"person": {"first_name": "...", "last_name": "..."}, "allow_duplicate": true|false}`.
 */
final class PersonChoice
{
    private function __construct(
        public readonly ?string $personId,
        public readonly ?PersonName $newName,
        public readonly bool $allowDuplicate,
    ) {
    }

    public static function existing(string $personId): self
    {
        return new self($personId, null, false);
    }

    public static function create(PersonName $name, bool $allowDuplicate = false): self
    {
        return new self(null, $name, $allowDuplicate);
    }

    /** @throws CodedException `person_required` (400), `invalid_request` (400) */
    public static function fromInput(mixed $personId, mixed $person, mixed $allowDuplicate): self
    {
        if ($personId !== null && $person !== null) {
            throw new CodedException('invalid_request', 400, 'Bitte entweder eine vorhandene Person wählen oder eine neue anlegen, nicht beides.');
        }
        if (is_string($personId) && trim($personId) !== '') {
            return self::existing(trim($personId));
        }
        if (is_array($person)) {
            if ($allowDuplicate !== null && !is_bool($allowDuplicate)) {
                throw new CodedException('invalid_request', 400, 'Bitte allow_duplicate als true oder false angeben.');
            }
            return self::create(PersonName::fromInput($person['first_name'] ?? null, $person['last_name'] ?? null), $allowDuplicate === true);
        }
        throw new CodedException('person_required', 400, 'Bitte eine Person wählen oder neu anlegen. Jedes Konto gehört zu einer Person.');
    }
}
