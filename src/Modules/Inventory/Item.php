<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Ein Einzelstueck (GLOSSARY.md: Einzelstueck): ein Ding mit eigener Nummer. Ausgetragen ist es, solange `discardedOn` gesetzt ist
 * (GLOSSARY.md: Austragen); es bleibt dann auffindbar und laesst sich zurueckholen.
 */
final class Item
{
    public function __construct(
        public readonly string $id,
        public readonly string $areaId,
        public readonly string $number,
        public readonly string $name,
        public readonly ?string $description,
        public readonly ?string $locationId,
        public readonly ?string $discardedOn,
        public readonly ?string $discardReason,
    ) {
    }

    public function isDiscarded(): bool
    {
        return $this->discardedOn !== null;
    }
}
