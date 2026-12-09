<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Students;

use TeacherOS\Shared\Assignments\Validity;

/**
 * Ein Austritt einer Schueler/in (Ticket #75, GLOSSARY.md: Austritt): der Stichtag `lastDay` (letzter Tag an der Schule) und,
 * nach einer Rueckkehr, ihr erster Tag zurueck `returnsOn`. Ausgetreten ist die Schueler/in vom Tag nach dem Stichtag bis zum Tag
 * vor der Rueckkehr, ohne Rueckkehr auf Dauer. Alle Tage als `JJJJ-MM-TT`.
 */
final class StudentLeave
{
    public function __construct(
        public readonly string $id,
        public readonly string $lastDay,
        public readonly ?string $returnsOn,
    ) {
    }

    /** Der erste Tag, an dem die Schueler/in ausgetreten ist. */
    public function firstDayLeft(): string
    {
        return Validity::nextDay($this->lastDay);
    }

    /** Ist die Schueler/in am Tag $day wegen dieses Austritts ausgetreten? */
    public function coversDay(string $day): bool
    {
        return $this->lastDay < $day && ($this->returnsOn === null || $day < $this->returnsOn);
    }

    /** Ueberschneidet sich die Zeit des Austritts mit den Tagen von $from bis vor $untilExclusive? */
    public function overlaps(string $from, string $untilExclusive): bool
    {
        return $this->firstDayLeft() < $untilExclusive && ($this->returnsOn === null || $from < $this->returnsOn);
    }

    /** @return array{id:string,last_day:string,returns_on:?string} die JSON-Form der API */
    public function toArray(): array
    {
        return ['id' => $this->id, 'last_day' => $this->lastDay, 'returns_on' => $this->returnsOn];
    }
}
