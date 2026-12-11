<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Assignments\Validity;
use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln von Austritt, Ruecknahme und Rueckkehr (Ticket #75, GLOSSARY.md: Austritt), rein, ohne Datenbank, mit einer
 * injizierten {@see Clock} fuer "heute". Die Austritte einer Schueler/in kommen nach Stichtag sortiert ({@see StudentLeaveRepository}).
 *
 * - {@see self::leave()}: Stichtag fruehestens heute, an einem Tag, an dem die Schueler/in aktiv ist, kein offener Austritt
 * - {@see self::withdrawable()}: nur ein geplanter Austritt (Stichtag heute oder spaeter)
 * - {@see self::returned()}: nur nach einem wirksamen Austritt, erster Tag zurueck fruehestens heute
 * - {@see self::status()}: `active` oder `left`, allein aus dem Datum
 * - {@see self::assertActiveThroughout()}: neue Mitgliedschaften nur an Tagen, an denen die Schueler/in aktiv ist
 */
final class StudentLeaveRules
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_LEFT = 'left';

    public function __construct(private readonly Clock $clock)
    {
    }

    public function today(): string
    {
        return $this->clock->today();
    }

    /**
     * Der Stichtag eines neuen Austritts aus der Eingabe.
     *
     * @param list<StudentLeave> $leaves
     * @throws CodedException `invalid_request` (400), `leave_date_in_past` (422), `student_leave_planned` (409),
     *     `student_already_left` (409), `leave_before_return` (422)
     */
    public function leave(array $leaves, mixed $lastDay): string
    {
        $day = Validity::day($lastDay, 'den Stichtag (last_day)');
        $today = $this->clock->today();
        if ($day < $today) {
            throw new CodedException('leave_date_in_past', 422, 'Der Stichtag liegt in der Vergangenheit. Er ist der letzte Tag an der Schule und kann frühestens heute sein.');
        }
        $open = self::open($leaves);
        if ($open !== null) {
            throw $open->lastDay >= $today ? self::planned($open) : self::alreadyLeft();
        }
        $latest = $leaves === [] ? null : $leaves[array_key_last($leaves)];
        if ($latest !== null && $latest->returnsOn !== null && $day < $latest->returnsOn) {
            throw new CodedException('leave_before_return', 422, 'Der Stichtag liegt vor der Rückkehr am ' . $latest->returnsOn . '. Er muss ein Tag sein, an dem die Schüler/in wieder an der Schule ist.');
        }
        return $day;
    }

    /**
     * Der geplante Austritt, der zurueckgenommen werden soll; bis einschliesslich zum Stichtag moeglich.
     *
     * @param list<StudentLeave> $leaves
     * @throws CodedException `student_no_planned_leave` (409), `student_already_left` (409)
     */
    public function withdrawable(array $leaves): StudentLeave
    {
        $open = self::open($leaves);
        if ($open === null) {
            throw new CodedException('student_no_planned_leave', 409, 'Für die Schüler/in ist kein Austritt geplant.');
        }
        if ($open->lastDay < $this->clock->today()) {
            throw self::alreadyLeft();
        }
        return $open;
    }

    /**
     * Rueckkehr einer ausgetretenen Schueler/in: der Austritt, der endet, und ihr erster Tag zurueck.
     *
     * @param list<StudentLeave> $leaves
     * @return array{0:StudentLeave,1:string}
     * @throws CodedException `invalid_request` (400), `student_not_left` (409), `student_leave_planned` (409), `return_date_in_past` (422)
     */
    public function returned(array $leaves, mixed $returnsOn): array
    {
        $day = Validity::day($returnsOn, 'den ersten Tag zurück (returns_on)');
        $today = $this->clock->today();
        $open = self::open($leaves);
        if ($open === null) {
            throw new CodedException('student_not_left', 409, 'Die Schüler/in ist nicht ausgetreten.');
        }
        if ($open->lastDay >= $today) {
            throw self::planned($open);
        }
        if ($day < $today) {
            throw new CodedException('return_date_in_past', 422, 'Der erste Tag zurück liegt in der Vergangenheit. Er kann frühestens heute sein.');
        }
        return [$open, $day];
    }

    /**
     * `left`, wenn die Schueler/in heute ausgetreten ist, sonst `active`.
     *
     * @param list<StudentLeave> $leaves
     */
    public function status(array $leaves): string
    {
        $today = $this->clock->today();
        foreach ($leaves as $leave) {
            if ($leave->coversDay($today)) {
                return self::STATUS_LEFT;
            }
        }
        return self::STATUS_ACTIVE;
    }

    /**
     * Ist die Schueler/in an jedem Tag von $from bis vor $untilExclusive aktiv? Eine neue Mitgliedschaft darf weder in eine Zeit
     * nach einem wirksamen Austritt (vor der Rueckkehr) fallen noch ueber den Stichtag eines geplanten Austritts hinausreichen.
     *
     * @param list<StudentLeave> $leaves
     * @throws CodedException `membership_after_leave` (422), `student_inactive` (409)
     */
    public function assertActiveThroughout(array $leaves, string $from, string $untilExclusive): void
    {
        $today = $this->clock->today();
        foreach ($leaves as $leave) {
            if (!$leave->overlaps($from, $untilExclusive)) {
                continue;
            }
            if ($leave->returnsOn === null && $leave->lastDay >= $today) {
                throw new CodedException('membership_after_leave', 422, 'Die Schüler/in tritt mit dem ' . $leave->lastDay . ' aus. Mitgliedschaften reichen nicht über den Stichtag hinaus; bitte ein Ende bis spätestens zu diesem Tag angeben.');
            }
            $until = $leave->returnsOn === null ? '' : ' bis zur Rückkehr am ' . $leave->returnsOn;
            throw new CodedException('student_inactive', 409, 'An mindestens einem dieser Tage ist die Schüler/in ausgetreten (ab ' . $leave->firstDayLeft() . $until . '). Neue Mitgliedschaften sind nur an Tagen möglich, an denen sie an der Schule ist.');
        }
    }

    /**
     * Der Stichtag eines geplanten (noch nicht wirksamen) Austritts oder null.
     *
     * @param list<StudentLeave> $leaves
     */
    public function plannedLastDay(array $leaves): ?string
    {
        $open = self::open($leaves);
        return $open !== null && $open->lastDay >= $this->clock->today() ? $open->lastDay : null;
    }

    /** @param list<StudentLeave> $leaves der Austritt ohne Rueckkehr, falls es einen gibt (immer der letzte) */
    private static function open(array $leaves): ?StudentLeave
    {
        foreach ($leaves as $leave) {
            if ($leave->returnsOn === null) {
                return $leave;
            }
        }
        return null;
    }

    private static function planned(StudentLeave $open): CodedException
    {
        return new CodedException('student_leave_planned', 409, 'Für die Schüler/in ist schon ein Austritt mit Stichtag ' . $open->lastDay . ' geplant. Er lässt sich bis zum Stichtag zurücknehmen.');
    }

    private static function alreadyLeft(): CodedException
    {
        return new CodedException('student_already_left', 409, 'Die Schüler/in ist bereits ausgetreten. Für ihre Rückkehr bitte „Rückkehr“ verwenden.');
    }
}
