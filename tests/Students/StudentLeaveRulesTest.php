<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Students;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Students\StudentLeave;
use TeacherOS\Modules\Students\StudentLeaveRules;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Regeln von Austritt, Ruecknahme und Rueckkehr (Ticket #75, GLOSSARY.md: Austritt) ohne Datenbank, mit festem "heute"
 * (2026-11-21).
 */
final class StudentLeaveRulesTest extends TestCase
{
    private StudentLeaveRules $rules;

    protected function setUp(): void
    {
        $this->rules = new StudentLeaveRules(new FixedClock('2026-11-21'));
    }

    private function assertRejected(string $code, int $status, \Closure $call): void
    {
        try {
            $call();
            $this->fail("{$code} erwartet");
        } catch (CodedException $e) {
            $this->assertSame([$code, $status], [$e->errorCode, $e->getHttpCode()]);
        }
    }

    public function testStichtagFruehestensHeuteAuchInDerZukunft(): void
    {
        $this->assertSame('2026-11-21', $this->rules->leave([], '2026-11-21'));
        $this->assertSame('2027-07-31', $this->rules->leave([], '2027-07-31'));
        $this->assertRejected('leave_date_in_past', 422, fn () => $this->rules->leave([], '2026-11-20'));
        $this->assertRejected('invalid_request', 400, fn () => $this->rules->leave([], '2026-02-30'));
    }

    public function testNeuerAustrittNurOhneOffenenUndNichtVorDerRueckkehr(): void
    {
        $this->assertRejected('student_leave_planned', 409, fn () => $this->rules->leave([new StudentLeave('a', '2026-12-31', null)], '2027-01-31'));
        $this->assertRejected('student_already_left', 409, fn () => $this->rules->leave([new StudentLeave('a', '2026-10-31', null)], '2027-01-31'));
        $returned = [new StudentLeave('a', '2026-10-31', '2026-12-01')];
        $this->assertRejected('leave_before_return', 422, fn () => $this->rules->leave($returned, '2026-11-30'));
        $this->assertSame('2026-12-01', $this->rules->leave($returned, '2026-12-01'));
    }

    public function testRuecknahmeBisEinschliesslichZumStichtag(): void
    {
        $this->assertSame('a', $this->rules->withdrawable([new StudentLeave('a', '2026-11-21', null)])->id);
        $this->assertRejected('student_already_left', 409, fn () => $this->rules->withdrawable([new StudentLeave('a', '2026-11-20', null)]));
        $this->assertRejected('student_no_planned_leave', 409, fn () => $this->rules->withdrawable([new StudentLeave('a', '2026-10-31', '2026-11-02')]));
    }

    public function testRueckkehrNurWennAusgetretenFruehestensHeute(): void
    {
        [$leave, $day] = $this->rules->returned([new StudentLeave('a', '2026-11-20', null)], '2026-11-21');
        $this->assertSame(['a', '2026-11-21'], [$leave->id, $day]);
        $this->assertRejected('return_date_in_past', 422, fn () => $this->rules->returned([new StudentLeave('a', '2026-10-31', null)], '2026-11-20'));
        $this->assertRejected('student_leave_planned', 409, fn () => $this->rules->returned([new StudentLeave('a', '2026-11-21', null)], '2026-11-25'));
        $this->assertRejected('student_not_left', 409, fn () => $this->rules->returned([], '2026-11-25'));
    }

    public function testStatusFolgtAlleinAusDemDatum(): void
    {
        $this->assertSame('active', $this->rules->status([new StudentLeave('a', '2026-11-21', null)]), 'am Stichtag noch aktiv');
        $this->assertSame('left', $this->rules->status([new StudentLeave('a', '2026-11-20', null)]));
        $this->assertSame('left', $this->rules->status([new StudentLeave('a', '2026-11-01', '2026-11-22')]), 'bis zum Vortag der Rueckkehr');
        $this->assertSame('active', $this->rules->status([new StudentLeave('a', '2026-11-01', '2026-11-21')]), 'ab dem ersten Tag zurueck');
        $this->assertSame('active', $this->rules->status([]));
    }

    public function testNeueMitgliedschaftNurAnAktivenTagen(): void
    {
        $planned = [new StudentLeave('a', '2027-01-31', null)];
        $this->rules->assertActiveThroughout($planned, '2026-09-01', '2027-02-01');
        $this->assertRejected('membership_after_leave', 422, fn () => $this->rules->assertActiveThroughout($planned, '2026-09-01', '2027-02-02'));

        $history = [new StudentLeave('a', '2026-10-31', '2026-11-15'), new StudentLeave('b', '2026-11-19', null)];
        $this->rules->assertActiveThroughout($history, '2026-09-01', '2026-11-01');
        $this->rules->assertActiveThroughout($history, '2026-11-15', '2026-11-20');
        $this->assertRejected('student_inactive', 409, fn () => $this->rules->assertActiveThroughout($history, '2026-11-14', '2026-11-16'));
        $this->assertRejected('student_inactive', 409, fn () => $this->rules->assertActiveThroughout($history, '2026-11-15', '2026-11-21'));
    }
}
