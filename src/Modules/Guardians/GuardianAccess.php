<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\AccountStatus;

/**
 * Serverseitige Pruefung "darf diese Person Daten dieses Kindes sehen" (Ticket #100, GLOSSARY.md: Einsicht) fuer kuenftige Elternsichten
 * (#29, Elternportal). Sie liest bei jedem Aufruf die Datenbank: Aenderungen an Einsicht und Kontakt wirken sofort, auch in laufenden
 * Sitzungen; ein Enddatum wirkt ab dem Folgetag; nach dem Austritt des Kindes gibt die Zuordnung ab dem Folgetag des Stichtags keine
 * Einsicht mehr, nach der Rueckkehr wieder. Konten werden dabei nie deaktiviert.
 *
 * Fuer ein Konto gilt wie in ADR 0009: Rolle und Verknuepfung sind unabhaengig. {@see self::accountMayView()} prueft nur die
 * Verknuepfung (Konto -> Person -> Zuordnung mit Einsicht); das Recht der Elternsicht prueft deren Route zusaetzlich.
 */
final class GuardianAccess
{
    public function __construct(
        private readonly Clock $clock = new SystemClock(),
        private readonly GuardianLinkRepository $links = new GuardianLinkRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
    ) {
    }

    /** Darf die Person $guardianId heute Daten des Kindes $studentId sehen? */
    public function personMayView(string $guardianId, string $studentId): bool
    {
        return $this->links->grantsView($guardianId, $studentId, $this->clock->today());
    }

    /** Darf die Schule die Person $guardianId heute wegen des Kindes $studentId anschreiben oder anrufen? */
    public function personMayBeContacted(string $guardianId, string $studentId): bool
    {
        return $this->links->grantsContact($guardianId, $studentId, $this->clock->today());
    }

    /** Darf das (aktive) Konto $accountId ueber seine Person heute Daten des Kindes $studentId sehen? */
    public function accountMayView(string $accountId, string $studentId): bool
    {
        $account = $this->accounts->findByPublicUserId($accountId);
        if ($account === null || $account->status === AccountStatus::Inactive || $account->personId === null) {
            return false;
        }
        return $this->personMayView($account->personId, $studentId);
    }
}
