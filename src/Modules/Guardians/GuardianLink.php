<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Shared\Assignments\Validity;

/**
 * Eine Zuordnung einer erziehungsberechtigten Person zu einem Kind (Ticket #100, GLOSSARY.md: Erziehungsberechtigte/r). Gespeichert
 * wie die anderen Zuordnungen: erster Tag und EXKLUSIVE Obergrenze ({@see Validity}); offen heisst hier wirklich offen, es gibt kein
 * Schuljahr. Im JSON stehen erster und letzter Tag (`starts_on`, `ends_on`).
 */
final class GuardianLink
{
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';

    public function __construct(
        public readonly string $id,
        public readonly string $studentId,
        public readonly string $guardianId,
        public readonly GuardianRelationship $relationship,
        public readonly bool $canView,
        public readonly bool $canContact,
        public readonly string $validFrom,
        public readonly ?string $validUntil,
        public readonly string $createdOn,
    ) {
    }

    /** Der letzte Tag (einschliesslich) oder null bei offenem Ende. */
    public function lastDay(): ?string
    {
        return $this->validUntil === null ? null : Validity::previousDay($this->validUntil);
    }

    public function coversDay(string $day): bool
    {
        return $this->validFrom <= $day && ($this->validUntil === null || $day < $this->validUntil);
    }

    /** Gilt diese Zuordnung an mindestens einem Tag zugleich mit dem Zeitraum [$from, $until)? Nacheinander ist erlaubt. */
    public function overlaps(string $from, ?string $until): bool
    {
        return ($until === null || $this->validFrom < $until) && ($this->validUntil === null || $from < $this->validUntil);
    }

    public function status(string $today): string
    {
        if ($this->validFrom > $today) {
            return self::STATUS_UPCOMING;
        }
        return $this->coversDay($today) ? self::STATUS_ACTIVE : self::STATUS_ENDED;
    }

    /** @return array<string,mixed> */
    public function toArray(string $today): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->studentId,
            'guardian_id' => $this->guardianId,
            'relationship' => $this->relationship->value,
            'can_view' => $this->canView,
            'can_contact' => $this->canContact,
            'starts_on' => $this->validFrom,
            'ends_on' => $this->lastDay(),
            'status' => $this->status($today),
            // Loeschen nur am Tag der Anlage (Tippfehler), danach beenden.
            'deletable' => $this->createdOn === $today,
        ];
    }
}
