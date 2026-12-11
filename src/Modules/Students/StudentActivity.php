<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Clock\Clock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Fuer die Mitgliedschafts-Module (Ticket #75): Ist eine Schueler/in an allen Tagen einer neuen Mitgliedschaft aktiv? Der Aufrufer
 * hat die Schueler/in schon gesperrt ({@see StudentRepository::lock()}); Austritt, Ruecknahme und Rueckkehr laufen unter derselben
 * Sperre, die Austritte hier sind also der aktuelle Stand.
 */
final class StudentActivity
{
    private readonly StudentLeaveRules $rules;

    public function __construct(Clock $clock = new SystemClock(), private readonly StudentLeaveRepository $leaves = new StudentLeaveRepository())
    {
        $this->rules = new StudentLeaveRules($clock);
    }

    /**
     * @param string $untilExclusive der Tag nach dem letzten Tag der Mitgliedschaft
     * @throws CodedException `membership_after_leave` (422), `student_inactive` (409)
     */
    public function assertActiveThroughout(string $studentId, string $from, string $untilExclusive): void
    {
        $this->rules->assertActiveThroughout($this->leaves->ofStudent($studentId), $from, $untilExclusive);
    }

    /** Der Stichtag eines geplanten Austritts der Schueler/in oder null (die Schueler/in ist gesperrt). */
    public function plannedLastDay(string $studentId): ?string
    {
        return $this->rules->plannedLastDay($this->leaves->ofStudent($studentId));
    }
}
