<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/** Ein Buchtitel (GLOSSARY.md: Buchtitel) der Buecherverwaltung; `isbn` ist, wenn gesetzt, eine gueltige ISBN-13 ohne Trennzeichen. */
final class BookTitle
{
    public function __construct(
        public readonly string $id,
        public readonly string $areaId,
        public readonly string $title,
        public readonly ?string $isbn,
    ) {
    }
}
