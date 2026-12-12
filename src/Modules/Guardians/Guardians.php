<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonDirectory;
use TeacherOS\Modules\Persons\PersonRepository;
use TeacherOS\Modules\Students\StudentRepository;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Uuid;

/**
 * Erziehungsberechtigte mit Kindzuordnung, Kontaktdaten und weitere Notfallkontakte (Ticket #100, GLOSSARY.md: Erziehungsberechtigte/r,
 * Einsicht, Kontakt, Notfallkontakt; Regeln in {@see GuardianRules}). Erfasst wird von der Schueler/in aus: vorhandene Person waehlen
 * oder neu anlegen, mit dem Dublettenhinweis aus #99 (`person_duplicate`).
 *
 * - Niemand aendert Zuordnungen, in denen er oder sie selbst das Elternteil ist (`own_guardian_link`), auch nicht als Admin.
 * - Niemand ist sein eigenes Elternteil (`self_guardian`).
 * - Sperren: zuerst das Kind (Person, dann Schuelerschaft), dann die erziehungsberechtigte Person, dann die Zuordnungen des Kindes.
 *   Was der Aufrufer liefert, wird vor der Transaktion gelesen; darin wird bis zu den Schreibzugriffen nur sperrend gelesen.
 * - Audit je Aenderung nur mit Kennungen, Schaltern und Tagen, nie mit Namen, Telefonnummern oder Adressen.
 */
final class Guardians
{
    private readonly GuardianRules $rules;

    public function __construct(
        Clock $clock = new SystemClock(),
        private readonly GuardianLinkRepository $links = new GuardianLinkRepository(),
        private readonly ContactRepository $contacts = new ContactRepository(),
        private readonly EmergencyContactRepository $emergency = new EmergencyContactRepository(),
        private readonly StudentRepository $students = new StudentRepository(),
        private readonly PersonRepository $persons = new PersonRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
        $this->rules = new GuardianRules($clock);
    }

    /**
     * Die Erziehungsberechtigten des Kindes mit ihrer Person (Name, Konto ja/nein, Kontaktdaten) und die weiteren Notfallkontakte.
     * `is_self` sagt, ob der Betrachter selbst die Person ist (dann darf er die Zuordnung nicht aendern).
     *
     * @return array{guardians:list<array<string,mixed>>,emergency_contacts:list<array<string,mixed>>}
     * @throws CodedException `student_not_found` (404)
     */
    public function overview(?string $viewerId, string $studentId): array
    {
        $today = $this->rules->today();
        $this->students->find($studentId, $today) ?? self::studentNotFound();
        $links = $this->links->ofStudent($studentId);
        $ids = array_values(array_unique(array_map(static fn (GuardianLink $l): string => $l->guardianId, $links)));
        $persons = array_column($this->persons->details($ids, $today), null, 'id');
        $contacts = $this->contacts->ofPersons($ids);
        $own = $this->personOf($viewerId);
        return [
            'guardians' => array_map(static fn (GuardianLink $l): array => [
                ...$l->toArray($today),
                'person' => [
                    'id' => $l->guardianId,
                    'first_name' => $persons[$l->guardianId]['first_name'] ?? '',
                    'last_name' => $persons[$l->guardianId]['last_name'] ?? '',
                    'has_account' => $persons[$l->guardianId]['has_account'] ?? false,
                    'is_self' => $own !== null && $own === $l->guardianId,
                    ...$contacts[$l->guardianId]->toArray(),
                ],
            ], $links),
            'emergency_contacts' => array_map(static fn (array $c): array => [
                'id' => $c['id'],
                'name' => $c['name'],
                'relationship' => $c['relationship'],
                'phone' => $c['phone'],
            ], $this->emergency->ofStudent($studentId)),
        ];
    }

    /**
     * Ordnet dem Kind eine Person zu (vorhanden oder neu). Einsicht und Kontakt stehen ohne Angabe auf "ja".
     *
     * @throws CodedException `student_not_found` (404), `person_not_found` (404), `person_duplicate` (409), `self_guardian` (422),
     *     `own_guardian_link` (403), `guardian_link_overlap` (409), `invalid_request` (400), `invalid_validity` (422)
     */
    public function add(Actor $actor, string $studentId, PersonChoice $person, mixed $relationship, mixed $canView, mixed $canContact, mixed $startsOn, mixed $endsOn): GuardianLink
    {
        $kind = GuardianRelationship::fromInput($relationship);
        $view = GuardianRules::flag($canView, 'can_view', true);
        $contact = GuardianRules::flag($canContact, 'can_contact', true);
        [$from, $until] = $this->rules->validity($startsOn, $endsOn);
        if ($person->personId !== null) {
            if ($person->personId === $studentId) {
                throw self::selfGuardian();
            }
            $this->assertNotOwn($actor, $person->personId);
        } elseif (!$person->allowDuplicate && $person->newName !== null && ($same = $this->persons->idsWithName($person->newName)) !== []) {
            throw new CodedException(
                'person_duplicate',
                409,
                'Es gibt schon eine Person mit diesem Namen. Bitte die vorhandene Person wählen oder ausdrücklich eine neue anlegen.',
                ['candidates' => (new PersonDirectory())->describe($actor->accountId, $same)],
            );
        }
        $today = $this->rules->today();
        $id = Uuid::v4();
        return Transactions::run(function () use ($actor, $studentId, $person, $kind, $view, $contact, $from, $until, $today, $id): GuardianLink {
            $this->students->lock($studentId) ?? self::studentNotFound();
            $guardianId = $this->bindPerson($actor, $person);
            $this->rules->assertNoOverlap($this->links->ofStudent($studentId, lock: true), $guardianId, $from, $until);
            $link = new GuardianLink($id, $studentId, $guardianId, $kind, $view, $contact, $from, $until, $today);
            $this->links->insert($link);
            $this->audit->record($actor, AuditLog::GUARDIAN_LINK_CREATED, 'guardian_link', $id, [
                'student_id' => $studentId,
                'guardian_id' => $guardianId,
                'relationship' => $kind->value,
                'can_view' => $view,
                'can_contact' => $contact,
                'starts_on' => $from,
                'ends_on' => $link->lastDay(),
            ]);
            return $link;
        });
    }

    /**
     * Aendert Beziehung, Einsicht und Kontakt (fehlende Angaben bleiben). Wirkt sofort, auch in laufenden Sitzungen.
     *
     * @throws CodedException `guardian_link_not_found` (404), `own_guardian_link` (403), `guardian_link_ended` (409), `invalid_request` (400)
     */
    public function update(Actor $actor, string $linkId, mixed $relationship, mixed $canView, mixed $canContact): GuardianLink
    {
        $known = $this->links->find($linkId) ?? self::linkNotFound();
        $this->assertNotOwn($actor, $known->guardianId);
        $kind = $relationship === null ? null : GuardianRelationship::fromInput($relationship);
        if ($canView !== null) {
            GuardianRules::flag($canView, 'can_view', true);
        }
        if ($canContact !== null) {
            GuardianRules::flag($canContact, 'can_contact', true);
        }
        return Transactions::run(function () use ($actor, $known, $kind, $canView, $canContact): GuardianLink {
            $link = $this->lockLink($known);
            $this->rules->assertChangeable($link);
            $newKind = $kind ?? $link->relationship;
            $view = GuardianRules::flag($canView, 'can_view', $link->canView);
            $contact = GuardianRules::flag($canContact, 'can_contact', $link->canContact);
            if ($newKind === $link->relationship && $view === $link->canView && $contact === $link->canContact) {
                return $link;
            }
            $this->links->update($link->id, $newKind, $view, $contact);
            $this->audit->record($actor, AuditLog::GUARDIAN_LINK_UPDATED, 'guardian_link', $link->id, [
                'student_id' => $link->studentId,
                'guardian_id' => $link->guardianId,
                'old_relationship' => $link->relationship->value,
                'relationship' => $newKind->value,
                'old_can_view' => $link->canView,
                'can_view' => $view,
                'old_can_contact' => $link->canContact,
                'can_contact' => $contact,
            ]);
            return new GuardianLink($link->id, $link->studentId, $link->guardianId, $newKind, $view, $contact, $link->validFrom, $link->validUntil, $link->createdOn);
        });
    }

    /**
     * Beendet oder befristet die Zuordnung: letzter Tag $endsOn (ohne Angabe heute), wirkt ab dem Folgetag. Auch ein spaeteres Ende ist
     * moeglich, solange es keine Ueberschneidung ergibt.
     *
     * @throws CodedException `guardian_link_not_found` (404), `own_guardian_link` (403), `guardian_link_ended` (409),
     *     `guardian_link_applied` (409), `guardian_link_overlap` (409), `invalid_request` (400), `invalid_validity` (422)
     */
    public function end(Actor $actor, string $linkId, mixed $endsOn): GuardianLink
    {
        $known = $this->links->find($linkId) ?? self::linkNotFound();
        $this->assertNotOwn($actor, $known->guardianId);
        return Transactions::run(function () use ($actor, $known, $endsOn): GuardianLink {
            $link = $this->lockLink($known, $all);
            $until = $this->rules->endedUntil($link, $endsOn);
            $this->rules->assertNoOverlap($all, $link->guardianId, $link->validFrom, $until, $link->id);
            $this->links->setUntil($link->id, $until);
            $ended = new GuardianLink($link->id, $link->studentId, $link->guardianId, $link->relationship, $link->canView, $link->canContact, $link->validFrom, $until, $link->createdOn);
            $this->audit->record($actor, AuditLog::GUARDIAN_LINK_ENDED, 'guardian_link', $link->id, [
                'student_id' => $link->studentId,
                'guardian_id' => $link->guardianId,
                'old_ends_on' => $link->lastDay(),
                'ends_on' => $ended->lastDay(),
            ]);
            return $ended;
        });
    }

    /**
     * Loescht eine am selben Tag angelegte Zuordnung (Tippfehler); danach nur noch beenden.
     *
     * @throws CodedException `guardian_link_not_found` (404), `own_guardian_link` (403), `guardian_link_not_deletable` (409)
     */
    public function delete(Actor $actor, string $linkId): void
    {
        $known = $this->links->find($linkId) ?? self::linkNotFound();
        $this->assertNotOwn($actor, $known->guardianId);
        Transactions::run(function () use ($actor, $known): void {
            $link = $this->lockLink($known);
            $this->rules->assertDeletable($link);
            $this->links->delete($link->id);
            $this->audit->record($actor, AuditLog::GUARDIAN_LINK_DELETED, 'guardian_link', $link->id, [
                'student_id' => $link->studentId,
                'guardian_id' => $link->guardianId,
            ]);
        });
    }

    /**
     * Ersetzt Telefonnummern und Postadresse einer erziehungsberechtigten Person (mindestens einem Kind zugeordnet, in irgendeinem
     * Zeitraum). Audit ohne Nummern und Adresse, nur deren Anzahl.
     *
     * @throws CodedException `person_not_found` (404), `person_not_guardian` (409)
     */
    public function setContactDetails(Actor $actor, string $personId, ContactDetails $details): ContactDetails
    {
        Transactions::run(function () use ($actor, $personId, $details): void {
            if (!$this->persons->lock($personId)) {
                throw new CodedException('person_not_found', 404, 'Die Person gibt es nicht.');
            }
            if (!$this->links->isGuardian($personId)) {
                throw new CodedException('person_not_guardian', 409, 'Kontaktdaten pflegen Sie hier nur für Erziehungsberechtigte, also Personen, die mindestens einem Kind zugeordnet sind.');
            }
            $this->contacts->replace($personId, $details);
            $this->audit->record($actor, AuditLog::PERSON_CONTACT_UPDATED, 'person', $personId, [
                'phones' => count($details->phones),
                'has_address' => $details->address !== null,
            ]);
        });
        return $this->contacts->ofPersons([$personId])[$personId];
    }

    /**
     * Ein weiterer Notfallkontakt fuer das Kind: Name, Beziehung, Nummer.
     *
     * @return array{id:string,name:string,relationship:string,phone:string}
     * @throws CodedException `student_not_found` (404), `invalid_request` (400)
     */
    public function addEmergencyContact(Actor $actor, string $studentId, mixed $name, mixed $relationship, mixed $phone): array
    {
        [$n, $r, $p] = self::emergencyInput($name, $relationship, $phone);
        $id = Uuid::v4();
        Transactions::run(function () use ($actor, $studentId, $id, $n, $r, $p): void {
            $this->students->lock($studentId) ?? self::studentNotFound();
            $this->emergency->insert($id, $studentId, $n, $r, $p);
            $this->audit->record($actor, AuditLog::EMERGENCY_CONTACT_CREATED, 'emergency_contact', $id, ['student_id' => $studentId]);
        });
        return ['id' => $id, 'name' => $n, 'relationship' => $r, 'phone' => $p];
    }

    /**
     * @return array{id:string,name:string,relationship:string,phone:string}
     * @throws CodedException `emergency_contact_not_found` (404), `invalid_request` (400)
     */
    public function updateEmergencyContact(Actor $actor, string $id, mixed $name, mixed $relationship, mixed $phone): array
    {
        [$n, $r, $p] = self::emergencyInput($name, $relationship, $phone);
        Transactions::run(function () use ($actor, $id, $n, $r, $p): void {
            $studentId = $this->emergency->lock($id) ?? self::emergencyNotFound();
            $this->emergency->update($id, $n, $r, $p);
            $this->audit->record($actor, AuditLog::EMERGENCY_CONTACT_UPDATED, 'emergency_contact', $id, ['student_id' => $studentId]);
        });
        return ['id' => $id, 'name' => $n, 'relationship' => $r, 'phone' => $p];
    }

    /** @throws CodedException `emergency_contact_not_found` (404) */
    public function deleteEmergencyContact(Actor $actor, string $id): void
    {
        Transactions::run(function () use ($actor, $id): void {
            $studentId = $this->emergency->lock($id) ?? self::emergencyNotFound();
            $this->emergency->delete($id);
            $this->audit->record($actor, AuditLog::EMERGENCY_CONTACT_DELETED, 'emergency_contact', $id, ['student_id' => $studentId]);
        });
    }

    /** @return array{0:string,1:string,2:string} */
    private static function emergencyInput(mixed $name, mixed $relationship, mixed $phone): array
    {
        return [
            ContactDetails::text($name, 120, 'den Namen'),
            ContactDetails::text($relationship, 60, 'die Beziehung'),
            ContactDetails::phoneNumber($phone),
        ];
    }

    /**
     * Sperrt das Kind und seine Zuordnungen und liefert die Zuordnung im gesperrten Stand; $all bekommt alle Zuordnungen des Kindes.
     *
     * @param list<GuardianLink>|null $all
     */
    private function lockLink(GuardianLink $known, ?array &$all = null): GuardianLink
    {
        $this->students->lock($known->studentId) ?? self::linkNotFound();
        $all = $this->links->ofStudent($known->studentId, lock: true);
        foreach ($all as $link) {
            if ($link->id === $known->id) {
                return $link;
            }
        }
        self::linkNotFound();
    }

    /** In der Transaktion: die vorhandene Person sperren oder die neue anlegen. */
    private function bindPerson(Actor $actor, PersonChoice $person): string
    {
        if ($person->personId === null) {
            $id = Uuid::v4();
            $this->persons->insert($id, $person->newName ?? throw new \LogicException('Neue Person ohne Namen'), null);
            $this->audit->record($actor, AuditLog::PERSON_CREATED, 'person', $id);
            return $id;
        }
        if (!$this->persons->lock($person->personId)) {
            throw new CodedException('person_not_found', 404, 'Die Person gibt es nicht.');
        }
        return $person->personId;
    }

    /** @throws CodedException `own_guardian_link` (403) */
    private function assertNotOwn(Actor $actor, string $guardianId): void
    {
        if ($this->personOf($actor->accountId) === $guardianId) {
            throw new CodedException('own_guardian_link', 403, 'Zuordnungen, in denen Sie selbst die erziehungsberechtigte Person sind, ändern Sie nicht selbst.');
        }
    }

    private function personOf(?string $accountId): ?string
    {
        return $accountId === null ? null : $this->accounts->findByPublicUserId($accountId)?->personId;
    }

    private static function studentNotFound(): never
    {
        throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
    }

    private static function linkNotFound(): never
    {
        throw new CodedException('guardian_link_not_found', 404, 'Die Zuordnung gibt es nicht.');
    }

    private static function emergencyNotFound(): never
    {
        throw new CodedException('emergency_contact_not_found', 404, 'Den Notfallkontakt gibt es nicht.');
    }

    private static function selfGuardian(): CodedException
    {
        return new CodedException('self_guardian', 422, 'Niemand ist sein eigenes Elternteil. Bitte eine andere Person wählen.');
    }
}
