<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Uuid;

/**
 * Buchtitel der Buecherverwaltung (Ticket #88, GLOSSARY.md: Buchtitel; Source of Truth 17.17 Nr. 8): anlegen, umbenennen, loeschen,
 * solange kein Exemplar daran haengt. Lesen darf, wer den Bereich sieht; pflegen, wer ihn verantwortet. Wer ihn nicht sehen darf,
 * bekommt 404 wie bei einer unbekannten Kennung, auch in der Suche und der Zaehlung. Der Name eines Exemplars ist der Titel: wird er
 * geaendert, ziehen die Namen der Exemplare mit.
 *
 * Sperren (wie bei den Einzelstuecken): zuerst gesperrt lesen (Bereich gemeinsam, dann der Buchtitel `FOR UPDATE`), erst danach
 * ungesperrt; die Rechtepruefung liegt vor der Transaktion, weil die Art eines Bereichs und der Bereich eines Buchtitels fest sind.
 */
final class BookTitles
{
    public function __construct(
        private readonly BookTitleRepository $repository = new BookTitleRepository(),
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly BookAreas $bookAreas = new BookAreas(),
        private readonly AreaAccess $access = new AreaAccess(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /**
     * Eine Seite der Buchtitel nach Name; leer, wenn das Konto die Buecherverwaltung nicht sieht.
     *
     * @return array{titles:list<array<string,mixed>>,page:int,per_page:int,total:int}
     */
    public function list(string $accountId, Page $page): array
    {
        $areaId = $this->bookAreas->visibleId($accountId);
        $titles = $areaId === null ? [] : $this->repository->page($areaId, $page->terms, $page->perPage, $page->offset());
        return [
            'titles' => $this->present($titles),
            'page' => $page->page,
            'per_page' => $page->perPage,
            'total' => $areaId === null ? 0 : $this->repository->count($areaId, $page->terms),
        ];
    }

    /**
     * @return array<string,mixed>
     * @throws CodedException `book_title_not_found` (404), auch ohne Sicht auf die Buecherverwaltung
     */
    public function get(string $accountId, string $id): array
    {
        return $this->present([$this->visible($accountId, $id)])[0];
    }

    /**
     * @return array<string,mixed>
     * @throws CodedException `books_area_not_found` (404), `forbidden` (403), `invalid_request` (400), `book_title_taken` (409), `isbn_taken` (409)
     */
    public function create(string $accountId, BookTitleInput $input): array
    {
        $areaId = $this->bookAreas->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT);
        $id = Uuid::v4();
        try {
            Transactions::run(function () use ($accountId, $areaId, $id, $input): void {
                $this->areas->find($areaId, LockMode::Share) ?? throw BookAreas::notFound();
                $this->repository->insert($id, $areaId, $input->title, $input->isbn);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_BOOK_TITLE_CREATED, 'inventory_book_title', $id, ['area_id' => $areaId, 'title' => $input->title, 'isbn' => $input->isbn]);
            });
        } catch (\PDOException $e) {
            throw self::taken($e);
        }
        return $this->get($accountId, $id);
    }

    /**
     * @return array<string,mixed>
     * @throws CodedException `book_title_not_found` (404), `forbidden` (403), `invalid_request` (400), `book_title_taken` (409), `isbn_taken` (409)
     */
    public function update(string $accountId, string $id, BookTitleInput $input): array
    {
        $this->managed($accountId, $id);
        try {
            Transactions::run(function () use ($accountId, $id, $input): void {
                $before = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
                $this->repository->update($id, $input->title, $input->isbn);
                $this->repository->renameCopies($id, $input->title);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_BOOK_TITLE_UPDATED, 'inventory_book_title', $id, ['area_id' => $before->areaId, 'old_title' => $before->title, 'title' => $input->title, 'isbn' => $input->isbn]);
            });
        } catch (\PDOException $e) {
            throw self::taken($e);
        }
        return $this->get($accountId, $id);
    }

    /**
     * Loescht den Buchtitel, solange kein Exemplar daran haengt (auch kein ausgetragenes oder geloeschtes: das Loeschen eines
     * Exemplars entfernt es aus der Zaehlung, seine Nummer bleibt reserviert).
     *
     * @throws CodedException `book_title_not_found` (404), `forbidden` (403), `book_title_linked` (409)
     */
    public function delete(string $accountId, string $id): void
    {
        $this->managed($accountId, $id);
        Transactions::run(function () use ($accountId, $id): void {
            $title = $this->repository->find($id, LockMode::Update) ?? throw self::notFound();
            if ($this->repository->hasCopies($id)) {
                throw new CodedException('book_title_linked', 409, 'Zum Buchtitel gibt es Exemplare. Er lässt sich erst löschen, wenn es keine mehr gibt.');
            }
            $this->repository->delete($id);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_BOOK_TITLE_DELETED, 'inventory_book_title', $id, ['area_id' => $title->areaId, 'title' => $title->title]);
        });
    }

    /** Der Buchtitel, wenn das Konto die Buecherverwaltung sieht; sonst 404 wie bei einer unbekannten Kennung. */
    public function visible(string $accountId, string $id): BookTitle
    {
        $title = $this->repository->find($id);
        if ($title === null || !$this->access->can($accountId, InventoryAccessPolicy::VIEW, $title->areaId)) {
            throw self::notFound();
        }
        return $title;
    }

    /** Der Buchtitel, wenn das Konto die Buecherverwaltung pflegt: ohne Sicht 404, mit Sicht ohne Verantwortung 403. */
    public function managed(string $accountId, string $id): BookTitle
    {
        $title = $this->repository->find($id) ?? throw self::notFound();
        $this->access->authorize($accountId, InventoryAccessPolicy::MANAGE_CONTENT, $title->areaId, self::notFound());
        return $title;
    }

    /**
     * Die Antwortform: Titel, ISBN, Bereich und die Zahl der Exemplare.
     *
     * @param list<BookTitle> $titles
     * @return list<array<string,mixed>>
     */
    private function present(array $titles): array
    {
        $areas = [];
        foreach ($this->areas->all() as $area) {
            $areas[$area->id] = $area->ref();
        }
        $counts = $this->repository->copyCounts(array_map(static fn (BookTitle $t): string => $t->id, $titles));
        return array_map(static fn (BookTitle $t): array => [
            'id' => $t->id,
            'title' => $t->title,
            'isbn' => $t->isbn,
            'area' => $areas[$t->areaId] ?? null,
            'copies' => $counts[$t->id],
        ], $titles);
    }

    public static function notFound(): CodedException
    {
        return new CodedException('book_title_not_found', 404, 'Den Buchtitel gibt es nicht.');
    }

    private static function taken(\PDOException $e): \Throwable
    {
        if (MysqlError::of($e) !== MysqlError::DUPLICATE_ENTRY) {
            return $e;
        }
        return str_contains($e->getMessage(), 'isbn')
            ? new CodedException('isbn_taken', 409, 'Zu dieser ISBN gibt es bereits einen Buchtitel.')
            : new CodedException('book_title_taken', 409, 'Es gibt bereits einen Buchtitel mit diesem Namen. Groß- und Kleinschreibung zählt nicht.');
    }
}
