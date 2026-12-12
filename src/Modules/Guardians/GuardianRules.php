<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln der Zuordnung von Erziehungsberechtigten (Ticket #100), rein und ohne Datenbank, mit injizierter {@see Clock} fuer
 * "heute" (Zeitzone der Schule):
 *
 * - Zeitraum: Beginn ohne Angabe heute, Ende optional und nicht vor dem Beginn; gespeichert mit exklusiver Obergrenze.
 * - Keine sich ueberschneidenden Zuordnungen derselben Person zum selben Kind; nacheinander ist erlaubt.
 * - Eine beendete Zuordnung (letzter Tag vor heute) aendert sich nicht mehr.
 * - Beenden oder befristen: das neue Ende liegt nicht vor heute (nie rueckwirkend) und nicht vor dem Beginn. Es wirkt ab dem Folgetag.
 * - Loeschen nur am Tag der Anlage (Tippfehler), danach beenden.
 */
final class GuardianRules
{
    public function __construct(private readonly Clock $clock)
    {
    }

    public function today(): string
    {
        return $this->clock->today();
    }

    /**
     * @return array{0:string,1:?string} erster Tag und exklusive Obergrenze
     * @throws CodedException `invalid_request` (400), `invalid_validity` (422)
     */
    public function validity(mixed $startsOn, mixed $endsOn): array
    {
        $from = $startsOn === null ? $this->today() : Validity::day($startsOn, 'den Beginn');
        $last = $endsOn === null ? null : Validity::day($endsOn, 'das Ende');
        if ($last !== null && $last < $from) {
            throw new CodedException('invalid_validity', 422, 'Das Ende darf nicht vor dem Beginn liegen.');
        }
        if ($last !== null && $last < $this->today()) {
            throw new CodedException('invalid_validity', 422, 'Das Ende liegt in der Vergangenheit. Eine Zuordnung, die schon beendet ist, wird nicht neu angelegt.');
        }
        return [$from, $last === null ? null : Validity::nextDay($last)];
    }

    /**
     * @param list<GuardianLink> $links die Zuordnungen des Kindes
     * @throws CodedException `guardian_link_overlap` (409)
     */
    public function assertNoOverlap(array $links, string $guardianId, string $from, ?string $until, ?string $exceptId = null): void
    {
        foreach ($links as $link) {
            if ($link->guardianId === $guardianId && $link->id !== $exceptId && $link->overlaps($from, $until)) {
                throw new CodedException('guardian_link_overlap', 409, 'Diese Person ist dem Kind in diesem Zeitraum schon zugeordnet. Zuordnungen derselben Person zum selben Kind dürfen sich nicht überschneiden.');
            }
        }
    }

    /** @throws CodedException `guardian_link_ended` (409) */
    public function assertChangeable(GuardianLink $link): void
    {
        if ($link->status($this->today()) === GuardianLink::STATUS_ENDED) {
            throw new CodedException('guardian_link_ended', 409, 'Die Zuordnung ist beendet und lässt sich nicht mehr ändern.');
        }
    }

    /**
     * Die neue exklusive Obergrenze beim Beenden oder Befristen: letzter Tag $endsOn (ohne Angabe heute), fruehestens heute und nicht
     * vor dem Beginn.
     *
     * @throws CodedException `guardian_link_ended` (409), `invalid_request` (400), `invalid_validity` (422), `guardian_link_applied` (409)
     */
    public function endedUntil(GuardianLink $link, mixed $endsOn): string
    {
        $this->assertChangeable($link);
        $last = $endsOn === null ? $this->today() : Validity::day($endsOn, 'das Ende');
        if ($last < $link->validFrom) {
            throw new CodedException('invalid_validity', 422, 'Das Ende darf nicht vor dem Beginn der Zuordnung liegen.');
        }
        if ($last < $this->today()) {
            throw new CodedException('guardian_link_applied', 409, 'Die Zuordnung hat bis heute gegolten und lässt sich nicht rückwirkend beenden. Das Ende kann frühestens heute sein.');
        }
        return Validity::nextDay($last);
    }

    /** @throws CodedException `guardian_link_not_deletable` (409) */
    public function assertDeletable(GuardianLink $link): void
    {
        if ($link->createdOn !== $this->today()) {
            throw new CodedException('guardian_link_not_deletable', 409, 'Eine Zuordnung lässt sich nur am Tag ihrer Anlage löschen (Tippfehler). Bitte beenden Sie sie stattdessen.');
        }
    }

    /** Ein Schalter aus der Eingabe; ohne Angabe $default. @throws CodedException `invalid_request` (400) */
    public static function flag(mixed $value, string $name, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (!is_bool($value)) {
            throw new CodedException('invalid_request', 400, "Bitte {$name} als true oder false angeben.");
        }
        return $value;
    }
}
