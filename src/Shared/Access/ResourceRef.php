<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Access;

/** Ein Objekt, nach dem eine {@see AccessPolicy} gefragt wird: Art (z. B. `class`, `teaching_group`) und Kennung. */
final class ResourceRef
{
    public function __construct(
        public readonly string $type,
        public readonly string $id,
    ) {
    }
}
