<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Ein Schaden (Ticket #87, GLOSSARY.md: Maengelmeldung): ein eigener Eintrag zu einem Einzelstueck (auch ein Exemplar ist eins,
 * {@see self::$subjectKind} ist immer `item`), mit Text, Tag der Meldung und meldendem Konto. Repariert ist er, sobald `repairedOn` gesetzt ist;
 * er bleibt dokumentiert. `loanId` haengt einen Schaden an die Ausleihe, in der er entstand (Ticket #89), `studentId` ist deren Schueler/in; beides sieht nur,
 * wer die Ausleihe sehen darf ({@see LoanAccess}).
 */
final class Damage
{
    public const SUBJECT_ITEM = 'item';

    public function __construct(
        public readonly string $id,
        public readonly string $areaId,
        public readonly string $subjectKind,
        public readonly string $subjectId,
        public readonly ?string $loanId,
        public readonly string $description,
        public readonly string $reportedOn,
        public readonly string $reportedBy,
        public readonly ?string $repairedOn,
        public readonly ?string $repairedBy,
        public readonly ?string $subjectNumber = null,
        public readonly ?string $subjectName = null,
        public readonly ?string $studentId = null,
    ) {
    }

    public function isRepaired(): bool
    {
        return $this->repairedOn !== null;
    }
}
