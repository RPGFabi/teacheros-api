<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Ein Inventarbereich (GLOSSARY.md: Inventarbereich) mit seinen Einstellungen. `visibility` und `withdrawal` sind je `teachers`
 * (alle Lehrkraefte, Vorgabe), `selected` (ausgewaehlte Konten) oder `managers` (nur Verantwortliche); die Entnahme ist nie weiter
 * als die Sichtbarkeit. `kind` ist `general` oder `books` (Buecherverwaltung, hoechstens einer je Schulinstanz).
 */
final class Area
{
    public const KIND_GENERAL = 'general';
    public const KIND_BOOKS = 'books';
    public const TEACHERS = 'teachers';
    public const SELECTED = 'selected';
    public const MANAGERS = 'managers';

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $kind,
        public readonly string $visibility,
        public readonly string $withdrawal,
    ) {
    }

    /** @return list<string> von weit nach eng */
    public static function scopes(): array
    {
        return [self::TEACHERS, self::SELECTED, self::MANAGERS];
    }

    /** Ist die Entnahme-Einstellung hoechstens so weit wie die Sichtbarkeit? */
    public static function withdrawalFits(string $visibility, string $withdrawal): bool
    {
        return array_search($withdrawal, self::scopes(), true) >= array_search($visibility, self::scopes(), true);
    }

    /** Der Verweis auf den Bereich in Antworten anderer Objekte. @return array{id:string,name:string,kind:string} */
    public function ref(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'kind' => $this->kind];
    }
}
