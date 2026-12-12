<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Persons;

use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Text\Text;

/**
 * Personen fuer die Auswahl beim Einladen und Umhaengen eines Kontos und fuer den Dublettenhinweis (Ticket #99). Name und
 * "Konto ja/nein" sieht jeder, der Konten einladen oder verknuepfen darf; Geburtsdatum und Klasse sind Daten der Schueler/in und
 * erscheinen nur mit `students.view` ("die Daten sieht nur, wer sie auch sonst sehen darf"). `details_visible` sagt, ob sie
 * enthalten sind; sonst sind sie null. Die Kinder einer Person (Ticket #100) erscheinen nur mit `guardians.view` oder
 * `guardians.manage`; sonst ist `children` null.
 */
final class PersonDirectory
{
    public function __construct(
        private readonly PersonRepository $repository = new PersonRepository(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Personen, deren Name jeden Begriff von $search enthaelt (an Leerraum zerlegt), nach Nachname, Vorname; hoechstens
     * {@see PersonRepository::SEARCH_LIMIT}.
     *
     * @return list<array<string,mixed>>
     */
    public function search(?string $viewerId, string $search): array
    {
        $terms = array_values(array_filter(preg_split('/[\p{Z}\p{Cc}]+/u', Text::clean($search)) ?: [], static fn (string $t): bool => $t !== ''));
        return $this->describe($viewerId, $this->repository->search($terms));
    }

    /**
     * Die Personen zu diesen Kennungen in ihrer Reihenfolge, so weit der Betrachter sie sehen darf ($viewerId null: der Betreiber,
     * CLI, sieht alles).
     *
     * @param list<string> $ids
     * @return list<array{id:string,first_name:string,last_name:string,has_account:bool,details_visible:bool,is_student:?bool,birth_date:?string,class_name:?string,children:?list<array{id:string,first_name:string,last_name:string}>}>
     */
    public function describe(?string $viewerId, array $ids): array
    {
        $details = $viewerId === null || PermissionCatalog::service()->can($viewerId, PermissionCatalog::STUDENTS_VIEW);
        $children = $viewerId === null || PermissionCatalog::service()->canAny($viewerId, [PermissionCatalog::GUARDIANS_VIEW, PermissionCatalog::GUARDIANS_MANAGE])
            ? $this->repository->childrenOf($ids)
            : null;
        return array_map(static fn (array $p): array => [
            'id' => $p['id'],
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'has_account' => $p['has_account'],
            'details_visible' => $details,
            'is_student' => $details ? $p['is_student'] : null,
            'birth_date' => $details ? $p['birth_date'] : null,
            'class_name' => $details ? $p['class_name'] : null,
            'children' => $children === null ? null : ($children[$p['id']] ?? []),
        ], $this->repository->details($ids, $this->clock->today()));
    }
}
