<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Uuid;

/**
 * Die Stelle, an der ein Schaden entsteht (Ticket #87): schreibt den Eintrag und den Audit-Eintrag in die laufende Transaktion des
 * Aufrufers. Gedacht fuer jede Stufe, die einen Schaden meldet: die Meldung an einem Einzelstueck ({@see Damages::report()}) und
 * die Rueckgabe eines Exemplars mit Schaden (Ticket #89), bei der `$loanId` den Schaden an die Ausleihe haengt, in der er entstand.
 *
 * Der Aufrufer prueft Zugriff und Eingaben ({@see DamageInput}) und haelt die Sperre des Traegers (`FOR UPDATE`), damit das
 * Loeschen des Traegers und die Meldung sich nicht ueberholen; hier wird nichts davon wiederholt. Im Audit-Protokoll stehen nur
 * Kennungen, nie der Text (er kann Namen enthalten).
 */
final class DamageJournal
{
    public function __construct(
        private readonly DamageRepository $repository = new DamageRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /**
     * @param string $subjectKind Art des Traegers: {@see Damage::SUBJECT_ITEM}; ein Exemplar ist ein Einzelstueck und traegt seinen Schaden ebenfalls als `item`
     * @param string|null $loanId die Ausleihe, in der der Schaden entstand (Ticket #89)
     * @return string die Kennung des Schadens
     */
    public function record(string $accountId, string $areaId, string $subjectKind, string $subjectId, string $description, string $day, ?string $loanId = null): string
    {
        $id = Uuid::v4();
        $this->repository->insert($id, $areaId, $subjectKind, $subjectId, $loanId, $description, $day, $accountId);
        $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_DAMAGE_REPORTED, 'inventory_damage', $id, ['area_id' => $areaId, 'subject_kind' => $subjectKind, 'subject_id' => $subjectId, 'day' => $day] + ($loanId === null ? [] : ['loan_id' => $loanId]));
        return $id;
    }
}
