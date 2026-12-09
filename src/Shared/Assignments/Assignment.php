<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Assignments;

/**
 * Das, was die {@see AssignmentRules} von einer bestehenden Zuordnung wissen muessen, gleich fuer jede Art von Zuordnung
 * (Fachgruppe, Klassenleitung, Klassenmitgliedschaft): Kennung, das Mitglied (die Lehrkraft als Kennung ihres Kontos, die Schueler/in als
 * Kennung ihrer Person) und die {@see Validity}.
 */
final class Assignment
{
    public function __construct(
        public readonly string $id,
        public readonly string $memberId,
        public readonly Validity $validity,
    ) {
    }
}
