<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Modules\Students\StudentLinkGuard;

/**
 * Eine Schueler/in mit gespeicherter Zuordnung (als Kind oder selbst als erziehungsberechtigte Person) oder mit weiteren
 * Notfallkontakten wird nicht endgueltig geloescht (Ticket #100: eine Person mit gespeicherter Zuordnung ist nicht loeschbar). Die
 * Fremdschluessel sichern dasselbe auf der Datenbank ab; diese Pruefung liefert vorher `student_linked`.
 */
final class GuardianStudentLinkGuard implements StudentLinkGuard
{
    public function __construct(
        private readonly GuardianLinkRepository $links = new GuardianLinkRepository(),
        private readonly EmergencyContactRepository $emergency = new EmergencyContactRepository(),
    ) {
    }

    public function label(): string
    {
        return 'Erziehungsberechtigte oder Notfallkontakte';
    }

    public function isLinked(string $id): bool
    {
        return $this->links->hasAnyFor($id) || $this->emergency->existsFor($id);
    }
}
