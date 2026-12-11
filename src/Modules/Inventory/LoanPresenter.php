<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Security\AccountRepository;

/**
 * Die Antwortform der Ausleihen (Ticket #89), in einem Durchgang fuer viele: Exemplar (Nummer, Buchtitel), Schueler/in (Name),
 * Klasse heute, Konten als Anmeldename und die Schaeden, die bei der Rueckgabe gemeldet wurden. Der Aufrufer hat vorher geprueft, dass
 * das Konto diese Ausleihen sehen darf ({@see LoanAccess}); hier steht keine Sichtpruefung.
 */
final class LoanPresenter
{
    public function __construct(
        private readonly LoanRepository $loans = new LoanRepository(),
        private readonly DamageRepository $damages = new DamageRepository(),
        private readonly LoanAccess $access = new LoanAccess(),
        private readonly AccountRepository $accounts = new AccountRepository(),
    ) {
    }

    /**
     * @param list<Loan> $loans
     * @return list<array<string,mixed>>
     */
    public function present(array $loans): array
    {
        if ($loans === []) {
            return [];
        }
        $studentIds = array_map(static fn (Loan $l): string => $l->studentId, $loans);
        $students = $this->loans->students($studentIds);
        $classes = $this->access->classesOf($studentIds);
        $copies = $this->loans->copies(array_map(static fn (Loan $l): string => $l->itemId, $loans));
        $damages = $this->damages->forLoans(array_map(static fn (Loan $l): string => $l->id, $loans));
        $accountIds = [];
        foreach ($loans as $l) {
            $accountIds[] = $l->issuedBy;
            if ($l->endedBy !== null) {
                $accountIds[] = $l->endedBy;
            }
        }
        $names = $this->accounts->loginNames(array_values(array_unique($accountIds)));
        $ref = static fn (string $id): array => ['id' => $id, 'login_name' => $names[$id] ?? ''];
        return array_map(static function (Loan $l) use ($students, $classes, $copies, $damages, $ref): array {
            $copy = $copies[$l->itemId] ?? ['id' => $l->itemId, 'number' => '', 'title_id' => null, 'title' => ''];
            return [
                'id' => $l->id,
                'status' => $l->endKind ?? 'open',
                'issued_on' => $l->issuedOn,
                'issued_by' => $ref($l->issuedBy),
                'ended_on' => $l->endedOn,
                'ended_by' => $l->endedBy === null ? null : $ref($l->endedBy),
                'copy' => ['id' => $copy['id'], 'number' => $copy['number'], 'title' => ['id' => $copy['title_id'], 'title' => $copy['title']]],
                'student' => $students[$l->studentId] ?? ['id' => $l->studentId, 'first_name' => '', 'last_name' => ''],
                'class' => $classes[$l->studentId] ?? null,
                'damages' => array_values(array_map(
                    static fn (Damage $d): array => ['id' => $d->id, 'description' => $d->description, 'reported_on' => $d->reportedOn, 'status' => $d->isRepaired() ? 'repaired' : 'open'],
                    array_filter($damages, static fn (Damage $d): bool => $d->loanId === $l->id),
                )),
            ];
        }, $loans);
    }
}
