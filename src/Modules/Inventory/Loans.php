<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Modules\Students\StudentLeaveRules;
use TeacherOS\Modules\Students\StudentRepository;
use TeacherOS\Modules\Teaching\TeachingRepository;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;
use TeacherOS\Shared\Uuid;

/**
 * Buchausgabe und Rueckgabe per Scan (Ticket #89, GLOSSARY.md: Buchausleihe, Exemplar; Source of Truth 17.17 Nr. 9).
 *
 * - **Ausgeben und zuruecknehmen duerfen nur die Verantwortlichen der Buecherverwaltung** ({@see InventoryAccessPolicy::MANAGE_CONTENT});
 *   die Klassenleitung liest nur. Wer das Exemplar nicht sehen darf, bekommt 404, wer es sieht, aber nicht verantwortlich ist, 403.
 * - Eine Ausleihe haengt an der Schueler/in (Person), nie an einer Mitgliedschaft, und endet nur durch Rueckgabe oder Verlust. Ein
 *   Exemplar ist hoechstens einmal offen ausgeliehen: Sperre auf dem Exemplar und `UNIQUE` auf der Datenbank (Migration 0055). Ein
 *   noch ausgeliehenes Exemplar beim Ausgeben zu scannen aendert nichts und meldet `copy_on_loan` samt Schueler/in und Klasse (nur
 *   die Verantwortlichen erreichen diese Antwort).
 * - Die Rueckgabe braucht nur die Nummer des Exemplars; ein Schaden kann als Text mitgegeben werden und haengt dann an der
 *   Ausleihe ({@see DamageJournal}). Verlust beendet die Ausleihe und traegt das Exemplar mit dem Grund "verloren" aus, in einer
 *   Transaktion; ein zurueckgeholtes Exemplar macht die beendete Ausleihe nicht wieder offen.
 * - Lesen (Klassenliste, Schueler/in, Exemplar) richtet sich nach {@see LoanAccess}: Verantwortliche sehen alles, die Klassenleitung
 *   die Schueler/innen, die heute in ihrer Klasse sind; alle anderen nichts, auch nicht ueber 403 oder andere Antworten.
 *
 * Sperren: zuerst das Exemplar (`FOR UPDATE`), dann die Schuelerschaft (gemeinsam), dann die Ausleihe; ungesperrt gelesen wird erst
 * danach (MariaDB 1020 unter Snapshot-Isolation). Die Rechtepruefung und das Aufloesen der Nummer liegen vor der Transaktion, weil ein
 * Exemplar seinen Bereich nie wechselt.
 */
final class Loans
{
    /** Der Grund, mit dem ein verlorenes Exemplar ausgetragen wird. */
    public const LOST_REASON = 'verloren';

    public function __construct(
        private readonly LoanRepository $repository = new LoanRepository(),
        private readonly ItemRepository $items = new ItemRepository(),
        private readonly CopyRepository $copies = new CopyRepository(),
        private readonly StudentRepository $students = new StudentRepository(),
        private readonly TeachingRepository $teaching = new TeachingRepository(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly LoanAccess $loanAccess = new LoanAccess(),
        private readonly LoanPresenter $presenter = new LoanPresenter(),
        private readonly DamageJournal $damages = new DamageJournal(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Gibt das Exemplar mit dieser Nummer an die Schueler/in aus. Ein Schaden, den das Exemplar schon hatte, kann als Text mitkommen
     * (wie bei der Rueckgabe, Source of Truth 17.17 Nr. 9): er entsteht in derselben Transaktion, haengt aber an keiner Ausleihe, denn es ist
     * nicht der Schaden dieser Schueler/in.
     *
     * @return array{loan:array<string,mixed>,damage_id:?string}
     * @throws CodedException `copy_not_found` (404, auch ohne Sicht), `forbidden` (403), `invalid_request` (400), `student_not_found` (404),
     *     `student_left` (409), `copy_discarded` (409), `copy_on_loan` (409, mit `loan_id`, `student_id`, `student_name`, `class_name`, `same_student`)
     */
    public function issue(string $accountId, mixed $studentId, mixed $number, mixed $damage = null): array
    {
        $studentId = is_string($studentId) && $studentId !== '' ? $studentId : throw new CodedException('invalid_request', 400, 'Bitte die Schüler/in angeben (student_id).');
        $copy = $this->copy($accountId, $number);
        $id = Uuid::v4();
        $today = $this->clock->today();
        $input = self::damageInput($damage, $today);
        $damageId = null;
        Transactions::run(function () use ($accountId, $studentId, $copy, $id, $today, $input, &$damageId): void {
            $damageId = null;
            $item = $this->items->find($copy['id'], LockMode::Update) ?? throw self::copyNotFound();
            if ($item->isDiscarded()) {
                throw new CodedException('copy_discarded', 409, 'Das Exemplar ist ausgetragen und kann nicht ausgeliehen werden.');
            }
            if (!$this->repository->lockStudent($studentId)) {
                throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
            }
            $open = $this->repository->findOpenOfItem($item->id, LockMode::Update);
            if ($open !== null) {
                throw $this->onLoan($open, $studentId);
            }
            $student = $this->students->find($studentId, $today) ?? throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht.');
            if ($student->status === StudentLeaveRules::STATUS_LEFT) {
                throw new CodedException('student_left', 409, 'Die Schüler/in ist ausgetreten. Bücher werden nur an Schüler/innen ausgegeben, die an der Schule sind.');
            }
            $this->repository->insert($id, $item->id, $studentId, $item->areaId, $today, $accountId);
            if ($input !== null) {
                $damageId = $this->damages->record($accountId, $item->areaId, Damage::SUBJECT_ITEM, $item->id, $input->description, $input->day);
            }
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_LOAN_ISSUED, 'inventory_loan', $id, ['area_id' => $item->areaId, 'item_id' => $item->id, 'student_id' => $studentId]);
        });
        return ['loan' => $this->presented($id), 'damage_id' => $damageId];
    }

    /**
     * Nimmt das Exemplar mit dieser Nummer zurueck; die Schueler/in muss nicht gewaehlt werden. Ein Schaden kann als Text mitkommen.
     *
     * @return array{loan:array<string,mixed>,damage_id:?string}
     * @throws CodedException `copy_not_found` (404), `forbidden` (403), `invalid_request` (400), `copy_not_lent` (409)
     */
    public function takeBack(string $accountId, mixed $number, mixed $damage): array
    {
        $copy = $this->copy($accountId, $number);
        $today = $this->clock->today();
        $input = self::damageInput($damage, $today);
        $loanId = null;
        $damageId = null;
        Transactions::run(function () use ($accountId, $copy, $today, $input, &$loanId, &$damageId): void {
            $damageId = null;
            $item = $this->items->find($copy['id'], LockMode::Update) ?? throw self::copyNotFound();
            $loan = $this->repository->findOpenOfItem($item->id, LockMode::Update) ?? throw new CodedException('copy_not_lent', 409, 'Das Exemplar ist nicht ausgeliehen.');
            $this->repository->end($loan->id, Loan::RETURNED, $today, $accountId);
            if ($input !== null) {
                $damageId = $this->damages->record($accountId, $item->areaId, Damage::SUBJECT_ITEM, $item->id, $input->description, $input->day, $loan->id);
            }
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_LOAN_RETURNED, 'inventory_loan', $loan->id, ['area_id' => $item->areaId, 'item_id' => $item->id, 'student_id' => $loan->studentId] + ($damageId === null ? [] : ['damage_id' => $damageId]));
            $loanId = $loan->id;
        });
        return ['loan' => $this->presented((string) $loanId), 'damage_id' => $damageId];
    }

    /**
     * Meldet ein ausgeliehenes Exemplar als verloren: die Ausleihe endet und das Exemplar wird mit dem Grund "verloren" ausgetragen,
     * in einer Transaktion.
     *
     * @return array{loan:array<string,mixed>}
     * @throws CodedException `loan_not_found` (404), `forbidden` (403), `loan_not_open` (409)
     */
    public function lose(string $accountId, string $loanId): array
    {
        $found = $this->repository->find($loanId) ?? throw self::loanNotFound();
        // Wer die Ausleihen des Bereichs nicht sehen darf, erfaehrt auch ueber 403 nichts von ihr.
        if (!$this->access->can($accountId, InventoryAccessPolicy::LOANS, $found->areaId)) {
            throw self::loanNotFound();
        }
        $today = $this->clock->today();
        Transactions::run(function () use ($accountId, $found, $today): void {
            $item = $this->items->find($found->itemId, LockMode::Update) ?? throw self::copyNotFound();
            $loan = $this->repository->find($found->id, LockMode::Update) ?? throw self::loanNotFound();
            if (!$loan->isOpen()) {
                throw new CodedException('loan_not_open', 409, 'Die Ausleihe ist bereits beendet.');
            }
            $this->repository->end($loan->id, Loan::LOST, $today, $accountId);
            $this->items->setDiscarded($item->id, $today, self::LOST_REASON);
            $this->items->addEvent($item->id, 'discarded', $today, self::LOST_REASON, $accountId);
            $actor = Actor::account($accountId);
            $this->audit->record($actor, AuditLog::INVENTORY_LOAN_LOST, 'inventory_loan', $loan->id, ['area_id' => $item->areaId, 'item_id' => $item->id, 'student_id' => $loan->studentId]);
            $this->audit->record($actor, AuditLog::INVENTORY_ITEM_DISCARDED, 'inventory_item', $item->id, ['area_id' => $item->areaId, 'number' => $item->number, 'day' => $today, 'reason' => self::LOST_REASON]);
        });
        return ['loan' => $this->presented($found->id)];
    }

    /**
     * Die Klassen, deren offene Buecher das Konto sehen darf, mit der Zahl offener Buecher: die Verantwortlichen alle Klassen des
     * Schuljahres von heute und die Zahl der Schueler/innen ohne Klasse, die Klassenleitung ihre Klassen. Wer nichts sehen darf, bekommt
     * eine leere Liste.
     *
     * @return array{classes:list<array{id:string,name:string,open_loans:int}>,without_class:?int}
     */
    public function classes(string $accountId): array
    {
        $scope = $this->loanAccess->scope($accountId);
        if ($scope->isEmpty()) {
            return ['classes' => [], 'without_class' => null];
        }
        $counts = $this->repository->openCountsByClass($this->clock->today());
        $classes = $scope->all ? $this->repository->classesOn($this->clock->today()) : array_values(array_filter(array_map(fn (string $id): ?array => $this->teaching->classRef($id), $scope->classIds)));
        return [
            'classes' => array_map(static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'open_loans' => $counts['by_class'][$c['id']] ?? 0], $classes),
            'without_class' => $scope->all ? $counts['without_class'] : null,
        ];
    }

    /**
     * Die Schueler/innen einer Klasse (heute) mit ihren offenen Buechern.
     *
     * @return array{class:array{id:string,name:string},on:string,students:list<array<string,mixed>>}
     * @throws CodedException `class_not_found` (404), auch ohne Sicht auf die Ausleihen der Klasse
     */
    public function classStudents(string $accountId, string $classId): array
    {
        $scope = $this->loanAccess->scope($accountId);
        $class = $scope->all || in_array($classId, $scope->classIds, true) ? $this->teaching->classRef($classId) : null;
        if ($class === null) {
            throw new CodedException('class_not_found', 404, 'Die Klasse gibt es nicht oder Sie dürfen ihre Ausleihen nicht sehen.');
        }
        $day = $this->clock->today();
        $members = $this->teaching->classMembersOn($classId, $day);
        $loans = $this->presenter->present($this->repository->openOfStudents(array_map(static fn (array $m): string => $m['id'], $members)));
        $byStudent = [];
        foreach ($loans as $loan) {
            $byStudent[$loan['student']['id']][] = $loan;
        }
        return [
            'class' => $class,
            'on' => $day,
            'students' => array_map(static fn (array $m): array => ['id' => $m['id'], 'first_name' => $m['first_name'], 'last_name' => $m['last_name'], 'open_loans' => $byStudent[$m['id']] ?? []], $members),
        ];
    }

    /**
     * Die Ausleihen einer Schueler/in, die das Konto sehen darf: die offenen oder alle (Historie).
     *
     * @return array{student:array<string,mixed>,class:?array{id:string,name:string},loans:list<array<string,mixed>>}
     * @throws CodedException `student_not_found` (404), auch ohne Sicht auf ihre Ausleihen
     */
    public function ofStudent(string $accountId, string $studentId, bool $openOnly): array
    {
        $scope = $this->loanAccess->scope($accountId);
        $student = $this->repository->students([$studentId])[$studentId] ?? null;
        $class = $this->loanAccess->classesOf([$studentId])[$studentId] ?? null;
        if ($student === null || !$scope->sees($class['id'] ?? null) || $scope->isEmpty()) {
            throw new CodedException('student_not_found', 404, 'Die Schüler/in gibt es nicht oder Sie dürfen ihre Ausleihen nicht sehen.');
        }
        return ['student' => $student, 'class' => $class, 'loans' => $this->presenter->present($this->repository->ofStudent($studentId, $openOnly))];
    }

    /**
     * Die Ausleihhistorie eines Exemplars, soweit das Konto sie sehen darf (leer ohne Sicht auf Ausleihen).
     *
     * @return array{loans:list<array<string,mixed>>}
     * @throws CodedException `copy_not_found` (404), auch ohne Sicht auf die Buecherverwaltung
     */
    public function ofCopy(string $accountId, string $itemId): array
    {
        $row = $this->copies->find($itemId);
        if ($row === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $row['area_id'])) {
            throw self::copyNotFound();
        }
        $scope = $this->loanAccess->scope($accountId);
        return ['loans' => $this->presenter->present($this->loanAccess->visible($scope, $this->repository->ofItem($itemId)))];
    }

    /**
     * Eine Seite aller Ausleihen der Buecherverwaltung, die juengste zuerst; nur fuer die Verantwortlichen (alle anderen bekommen eine
     * leere Seite).
     *
     * @param string|null $status `open`, `returned`, `lost` oder null fuer alle
     * @return array{loans:list<array<string,mixed>>,page:int,per_page:int,total:int}
     * @throws CodedException `class_not_found` (404)
     */
    public function list(string $accountId, Page $page, ?string $status, ?string $classId, bool $withoutClass): array
    {
        $scope = $this->loanAccess->scope($accountId);
        $empty = ['loans' => [], 'page' => $page->page, 'per_page' => $page->perPage, 'total' => 0];
        if (!$scope->all) {
            return $empty;
        }
        if ($classId !== null && $this->teaching->classRef($classId) === null) {
            throw new CodedException('class_not_found', 404, 'Die Klasse gibt es nicht.');
        }
        $day = $this->clock->today();
        return [
            'loans' => $this->presenter->present($this->repository->page($status, $classId, $withoutClass, $day, $page->perPage, $page->offset())),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $this->repository->count($status, $classId, $withoutClass, $day),
        ];
    }

    /**
     * Das Exemplar zur gescannten Nummer, nachdem das Konto als Verantwortliche/r geprueft ist.
     *
     * @return array<string,mixed> die Zeile des Exemplars ({@see CopyRepository::find()})
     */
    private function copy(string $accountId, mixed $number): array
    {
        $clean = is_string($number) ? Text::clean($number) : '';
        if ($clean === '') {
            throw new CodedException('invalid_request', 400, 'Bitte die Nummer des Exemplars angeben (number).');
        }
        $reserved = $this->copies->reservation($clean);
        $row = $reserved !== null && $reserved['kind'] === Copies::KIND && $reserved['owner_id'] !== null ? $this->copies->find($reserved['owner_id']) : null;
        if ($row === null) {
            throw self::copyNotFound();
        }
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $row['area_id'], self::copyNotFound());
        return $row;
    }

    /** Der Schadenstext aus einer Anfrage: leer oder fehlend ist kein Schaden, sonst geprueft wie bei der Meldung. @throws CodedException `invalid_request` (400) */
    private static function damageInput(mixed $damage, string $today): ?DamageInput
    {
        return $damage === null || (is_string($damage) && Text::clean($damage) === '') ? null : DamageInput::fromInput($damage, null, $today);
    }

    private function onLoan(Loan $open, string $studentId): CodedException
    {
        $student = $this->repository->students([$open->studentId])[$open->studentId] ?? ['first_name' => '', 'last_name' => ''];
        $class = $this->loanAccess->classesOf([$open->studentId])[$open->studentId] ?? null;
        $name = trim($student['first_name'] . ' ' . $student['last_name']);
        return new CodedException(
            'copy_on_loan',
            409,
            'Das Exemplar ist noch an ' . $name . ($class === null ? '' : ' (' . $class['name'] . ')') . ' ausgeliehen. Bitte zuerst zurücknehmen.',
            ['loan_id' => $open->id, 'student_id' => $open->studentId, 'student_name' => $name, 'class_name' => $class['name'] ?? null, 'same_student' => $open->studentId === $studentId],
        );
    }

    /** @return array<string,mixed> */
    private function presented(string $loanId): array
    {
        $loan = $this->repository->find($loanId) ?? throw self::loanNotFound();
        return $this->presenter->present([$loan])[0];
    }

    private static function copyNotFound(): CodedException
    {
        return new CodedException('copy_not_found', 404, 'Zu diesem Code gibt es kein Exemplar, oder Sie dürfen es nicht sehen.');
    }

    private static function loanNotFound(): CodedException
    {
        return new CodedException('loan_not_found', 404, 'Die Ausleihe gibt es nicht.');
    }
}
