<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Assignments;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\StandardRoles;

/**
 * Wer Lehrkraft ist und zugeordnet werden kann (GLOSSARY.md: Lehrkraft, ADR 0007): ein Konto mit der Standardrolle
 * Lehrkraft, das nicht deaktiviert ist (eingeladen oder aktiv). Eigene Rollen machen ein Konto nicht zur Lehrkraft.
 * Rolle und Status zaehlen nur beim Anlegen einer Zuordnung ({@see self::assertSelectable()}); die Ausgabe bestehender
 * Zuordnungen nennt jedes Konto mit seinem heutigen Anmeldenamen und dem Namen seiner Person ({@see self::refs()}), ohne E-Mail und Status. Gemeinsam fuer
 * Fachgruppen (#67) und Klassenleitungen (#68).
 */
final class Teachers
{
    public function __construct(private readonly AccountRepository $accounts = new AccountRepository())
    {
    }

    /**
     * Die waehlbaren Lehrkraefte fuer das Formular, mit dem Namen ihrer Person (Ticket #99), nach Anmeldename.
     *
     * @return list<Teacher>
     */
    public function selectable(): array
    {
        $rows = $this->accounts->assignableWithRole(StandardRoles::LEHRKRAFT);
        $persons = $this->accounts->persons(array_column($rows, 'id'));
        return array_map(static fn (array $row): Teacher => Teacher::fromRow($row, $persons[$row['id']] ?? null), $rows);
    }

    /**
     * Das Konto muss jetzt eine waehlbare Lehrkraft sein. In einer Transaktion wird die Zeile des Kontos gesperrt, damit ein
     * gleichzeitiges Deaktivieren nicht dazwischen kommt.
     *
     * @throws CodedException `teacher_not_selectable` (409), wenn es das Konto nicht gibt, es nicht die Rolle Lehrkraft hat oder deaktiviert ist
     */
    public function assertSelectable(string $accountId): void
    {
        if (!$this->accounts->isAssignableWithRole($accountId, StandardRoles::LEHRKRAFT, lock: true)) {
            throw new CodedException('teacher_not_selectable', 409, 'Das Konto gibt es nicht, es hat nicht die Rolle Lehrkraft oder es ist deaktiviert.');
        }
    }

    /**
     * Die Verweise auf die Lehrkraefte zu diesen Konto-Kennungen: Kennung und heutiger Anmeldename. Ein Konto, das es nicht mehr
     * gibt, erscheint nur mit Kennung (ohne Namen).
     *
     * @param list<string> $accountIds
     * @return array<string,TeacherRef> nach Kennung
     */
    public function refs(array $accountIds): array
    {
        $unique = array_values(array_unique($accountIds));
        $names = $this->accounts->loginNames($unique);
        $persons = $this->accounts->persons($unique);
        $refs = [];
        foreach ($accountIds as $id) {
            $refs[$id] = new TeacherRef($id, $names[$id] ?? '', $persons[$id]['first_name'] ?? null, $persons[$id]['last_name'] ?? null);
        }
        return $refs;
    }
}
