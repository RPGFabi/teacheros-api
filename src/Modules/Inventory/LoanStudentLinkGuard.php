<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Modules\Students\StudentLinkGuard;

/**
 * Eine Schueler/in mit Ausleihhistorie wird nicht endgueltig geloescht (Ticket #89, Source of Truth 17.17 Nr. 9 und 11): die Historie
 * bleibt, solange das Exemplar besteht. Der Fremdschluessel `inventory_loans.student_id` sichert dasselbe auf der Datenbank ab;
 * diese Pruefung liefert vorher `student_linked`. Sie gilt auch bei ausgeschaltetem Modul, denn die Daten bleiben bestehen.
 */
final class LoanStudentLinkGuard implements StudentLinkGuard
{
    public function __construct(private readonly LoanRepository $loans = new LoanRepository())
    {
    }

    public function label(): string
    {
        return 'Buchausleihe';
    }

    public function isLinked(string $id): bool
    {
        return $this->loans->existsForStudent($id);
    }
}
