<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Modules\Students\StudentLeaveWarning;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleEntitlements;

/**
 * Der Hinweis vor dem Austritt, dass noch Buecher ausgeliehen sind (Ticket #89, Source of Truth 17.17 Nr. 9): nur die Zahl, nie ein
 * Titel; der Austritt ist weder blockiert noch beendet die Ausleihe. Bei ausgeschaltetem Modul `inventory` gibt es keinen Hinweis,
 * der Austritt verhaelt sich dann wie ohne Inventar. Die Zahl sieht, wer den Austritt ausfuehren darf (`students.manage`); sie sagt
 * nichts darueber, welche Buecher es sind.
 */
final class OpenLoansLeaveWarning implements StudentLeaveWarning
{
    public function __construct(
        private readonly LoanRepository $loans = new LoanRepository(),
        private readonly ModuleEntitlements $modules = new ModuleEntitlements(),
    ) {
    }

    public function warningsFor(string $studentId): array
    {
        if (!$this->modules->isActive(ModuleCatalog::INVENTORY)) {
            return [];
        }
        $count = $this->loans->openCountOfStudent($studentId);
        if ($count === 0) {
            return [];
        }
        return [[
            'code' => 'books_open',
            'message' => $count === 1
                ? 'Die Schüler/in hat noch ein Buch ausgeliehen. Der Austritt beendet die Ausleihe nicht.'
                : "Die Schüler/in hat noch {$count} Bücher ausgeliehen. Der Austritt beendet die Ausleihe nicht.",
            'count' => $count,
        ]];
    }
}
