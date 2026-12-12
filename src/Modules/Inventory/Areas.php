<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Database\MysqlError;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Uuid;

/**
 * Inventarbereiche einrichten und einstellen (Ticket #86, GLOSSARY.md: Inventarbereich, Bereichsverantwortliche/r; Source of Truth
 * 17.17 Nr. 3): anlegen, umbenennen, Sichtbarkeit und Entnahmerecht einstellen (`teachers`, `selected`, `managers`), Verantwortliche
 * und ausgewaehlte Konten festlegen, leere Bereiche loeschen. Das ist die Verwaltung (Recht `inventory.manage`): sie sieht alle
 * Bereiche samt Inhalt (nur lesend), pflegt den Inhalt aber nur, wo es selbst verantwortlich ist ({@see InventoryAccessPolicy}).
 *
 * Sperren: zuerst die Bereichszeile (`FOR UPDATE`), dann die Konten (gemeinsam), dann geschrieben; Inhalte (Einzelstuecke, Bestaende)
 * sperren den Bereich gemeinsam, so laufen sie und das Loeschen oder Umstellen nacheinander.
 */
final class Areas
{
    /** Obergrenze der Konten je Liste. */
    public const MAX_ACCOUNTS = 200;

    public function __construct(
        private readonly AreaRepository $repository = new AreaRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly AuditLog $audit = new AuditLog(),
        private readonly AreaAccess $access = new AreaAccess(),
    ) {
    }

    /**
     * Die Bereiche, die das Konto sehen darf, nach Name. Wer `inventory.manage` hat, sieht alle Bereiche (Einstellungen,
     * Verantwortliche und ausgewaehlte Konten); die Rechte am Inhalt stehen je Bereich unter `access`. Alle anderen sehen nur die
     * Bereiche, die die Policy ihnen zeigt, ohne die Liste der ausgewaehlten Konten.
     *
     * @return list<array<string,mixed>>
     */
    public function list(string $accountId): array
    {
        $manage = in_array(PermissionCatalog::INVENTORY_MANAGE, PermissionCatalog::effectiveFor($accountId), true);
        $actions = $this->access->actionsByArea($accountId);
        $areas = array_values(array_filter($this->repository->all(), static fn (Area $a): bool => $manage || ($actions[$a->id]['view'] ?? false)));
        usort($areas, static fn (Area $a, Area $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));

        $ids = array_map(static fn (Area $a): string => $a->id, $areas);
        $managers = $this->repository->accountsOf('managers', $ids);
        $selected = $manage ? $this->repository->accountsOf('selected', $ids) : [];
        $named = [];
        foreach ([...array_values($managers), ...array_values($selected)] as $accountIds) {
            array_push($named, ...$accountIds);
        }
        $names = $this->accounts->loginNames(array_values(array_unique($named)));
        $refs = static fn (array $list): array => array_map(static fn (string $id): array => ['id' => $id, 'login_name' => $names[$id] ?? ''], $list);

        return array_map(static fn (Area $a): array => [
            ...$a->ref(),
            'visibility' => $a->visibility,
            'withdrawal' => $a->withdrawal,
            'responsibles' => $refs($managers[$a->id] ?? []),
            ...($manage ? ['selected_accounts' => $refs($selected[$a->id] ?? [])] : []),
            'access' => $actions[$a->id] ?? ['view' => false, 'withdraw' => false, 'manage_content' => false],
        ], $areas);
    }

    /**
     * Die Konten, die als Verantwortliche oder ausgewaehlte Konten waehlbar sind: alle nicht deaktivierten, nur mit Anmeldenamen.
     *
     * @return list<array{id:string,login_name:string}>
     */
    public function selectableAccounts(): array
    {
        return $this->accounts->notDeactivatedRefs();
    }

    /**
     * Legt einen Bereich an. Die Eindeutigkeit des Namens (ohne Gross-/Kleinschreibung) und die hoechstens eine Buecherverwaltung
     * sichern die eindeutigen Schluessel der Tabelle auch bei gleichzeitigen Anfragen.
     *
     * @throws CodedException `invalid_request` (400), `area_name_taken` (409), `books_area_exists` (409)
     */
    public function create(string $accountId, mixed $name, mixed $kind, mixed $visibility, mixed $withdrawal): Area
    {
        $name = InventoryText::required($name, AreaInput::MAX_NAME_LENGTH, 'einen Namen');
        $kind = AreaInput::kind($kind);
        $visibility = AreaInput::scope($visibility, Area::TEACHERS, 'die Sichtbarkeit (visibility)');
        $withdrawal = AreaInput::scope($withdrawal, Area::TEACHERS, 'das Entnahmerecht (withdrawal)');
        AreaInput::assertFits($visibility, $withdrawal);

        $id = Uuid::v4();
        try {
            Transactions::run(function () use ($accountId, $id, $name, $kind, $visibility, $withdrawal): void {
                $this->repository->insert($id, $name, $kind, $visibility, $withdrawal);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_AREA_CREATED, 'inventory_area', $id, ['name' => $name, 'kind' => $kind, 'visibility' => $visibility, 'withdrawal' => $withdrawal]);
            });
        } catch (\PDOException $e) {
            throw $this->taken($e);
        }
        return new Area($id, $name, $kind, $visibility, $withdrawal);
    }

    /**
     * Aendert Name, Sichtbarkeit und Entnahmerecht; was fehlt, bleibt. Die Art des Bereichs aendert sich nie. Die Eingabe wird
     * geprueft, sobald der Bereich gesperrt ist: unbekannt (404) geht der Eingabepruefung (400) vor.
     *
     * @throws CodedException `area_not_found` (404), `invalid_request` (400), `area_name_taken` (409)
     */
    public function update(string $accountId, string $id, mixed $name, mixed $visibility, mixed $withdrawal): Area
    {
        $area = null;
        try {
            Transactions::run(function () use ($accountId, $id, $name, $visibility, $withdrawal, &$area): void {
                $before = $this->lockedArea($id);
                $newName = $name === null ? $before->name : InventoryText::required($name, AreaInput::MAX_NAME_LENGTH, 'einen Namen');
                $newVisibility = AreaInput::scope($visibility, $before->visibility, 'die Sichtbarkeit (visibility)');
                $newWithdrawal = AreaInput::scope($withdrawal, $before->withdrawal, 'das Entnahmerecht (withdrawal)');
                AreaInput::assertFits($newVisibility, $newWithdrawal);
                $this->repository->update($id, $newName, $newVisibility, $newWithdrawal);
                $area = new Area($id, $newName, $before->kind, $newVisibility, $newWithdrawal);
                $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_AREA_UPDATED, 'inventory_area', $id, ['old_name' => $before->name, 'name' => $newName, 'visibility' => $newVisibility, 'withdrawal' => $newWithdrawal]);
            });
        } catch (\PDOException $e) {
            throw $this->taken($e);
        }
        return $area;
    }

    /**
     * Setzt die Verantwortlichen des Bereichs auf genau diese Konten (auch leer). Ein Konto muss es geben und darf nicht deaktiviert
     * sein; `inventory.manage` darf sich selbst eintragen.
     *
     * @param mixed $accountIds Liste von Konto-Kennungen
     * @throws CodedException `area_not_found` (404), `invalid_request` (400), `account_not_selectable` (409)
     */
    public function setResponsibles(string $accountId, string $id, mixed $accountIds): void
    {
        $this->setAccounts($accountId, $id, 'managers', AuditLog::INVENTORY_AREA_RESPONSIBLES_CHANGED, $accountIds);
    }

    /**
     * Setzt die ausgewaehlten Konten des Bereichs (die Liste, die `selected` bei Sichtbarkeit und Entnahmerecht meint).
     *
     * @throws CodedException `area_not_found` (404), `invalid_request` (400), `account_not_selectable` (409)
     */
    public function setSelectedAccounts(string $accountId, string $id, mixed $accountIds): void
    {
        $this->setAccounts($accountId, $id, 'selected', AuditLog::INVENTORY_AREA_SELECTED_CHANGED, $accountIds);
    }

    /**
     * Loescht einen Bereich endgueltig, solange nichts darin liegt (Lagerort, Einzelstueck, Bestand). Sonst wird abgelehnt.
     *
     * @throws CodedException `area_not_found` (404), `area_linked` (409)
     */
    public function delete(string $accountId, string $id): void
    {
        Transactions::run(function () use ($accountId, $id): void {
            $area = $this->lockedArea($id);
            if ($this->repository->hasContent($id)) {
                throw new CodedException('area_linked', 409, 'Im Inventarbereich liegen Lagerorte, Einzelstücke oder Bestände und er kann nicht gelöscht werden.');
            }
            $this->repository->replaceAccounts('managers', $id, []);
            $this->repository->replaceAccounts('selected', $id, []);
            $this->repository->delete($id);
            $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_AREA_DELETED, 'inventory_area', $id, ['name' => $area->name, 'kind' => $area->kind]);
        });
    }

    /** @throws CodedException `area_not_found` (404) */
    private function lockedArea(string $id): Area
    {
        return $this->repository->find($id, LockMode::Update) ?? throw new CodedException('area_not_found', 404, 'Den Inventarbereich gibt es nicht.');
    }

    private function setAccounts(string $actorId, string $id, string $list, string $action, mixed $accountIds): void
    {
        $wanted = AreaInput::accountIds($accountIds, self::MAX_ACCOUNTS);
        Transactions::run(function () use ($actorId, $id, $list, $action, $wanted): void {
            $this->lockedArea($id);
            $before = $this->repository->accountsOf($list, [$id], LockMode::Update)[$id] ?? [];
            $found = $this->accounts->notDeactivatedIds($wanted, lock: true);
            // Wer schon in der Liste steht, bleibt auch dann, wenn das Konto inzwischen deaktiviert ist; neu hinzu kommt nur, wer waehlbar ist.
            if (array_diff($wanted, $found, $before) !== []) {
                throw new CodedException('account_not_selectable', 409, 'Ein Konto gibt es nicht oder es ist deaktiviert.');
            }
            sort($wanted);
            $this->repository->replaceAccounts($list, $id, $wanted);
            $this->audit->record(Actor::account($actorId), $action, 'inventory_area', $id, ['added' => array_values(array_diff($wanted, $before)), 'removed' => array_values(array_diff($before, $wanted))]);
        });
    }

    private function taken(\PDOException $e): \Throwable
    {
        if (MysqlError::of($e) !== MysqlError::DUPLICATE_ENTRY) {
            return $e;
        }
        return str_contains($e->getMessage(), 'books_slot')
            ? new CodedException('books_area_exists', 409, 'Es gibt bereits eine Bücherverwaltung. Es ist höchstens eine je Schule möglich.')
            : new CodedException('area_name_taken', 409, 'Es gibt bereits einen Inventarbereich mit diesem Namen.');
    }
}
