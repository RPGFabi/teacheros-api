<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/** Ein Lagerort (GLOSSARY.md: Lagerort) in einem Inventarbereich, z. B. "Schrank 5". */
final class StorageLocation implements \JsonSerializable
{
    public function __construct(
        public readonly string $id,
        public readonly string $areaId,
        public readonly string $name,
    ) {
    }

    /** @return array{id:string,area_id:string,name:string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'area_id' => $this->areaId, 'name' => $this->name];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
