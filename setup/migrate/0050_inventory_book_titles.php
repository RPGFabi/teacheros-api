<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 3 (Ticket #88, GLOSSARY.md: Buchtitel, Buecherverwaltung): Buchtitel gibt es nur im einen Inventarbereich der Art
// `books`; das prueft der Dienst, weil die Art des Bereichs sich nie aendert. Der Name ist je Bereich ohne Gross-/Kleinschreibung
// eindeutig (`title_key`, binaer verglichen, auf die vierfache Laenge ausgelegt), damit die CSV-Uebernahme einen Buchtitel eindeutig
// ueber seinen Namen findet. Die ISBN ist optional, steht immer als ISBN-13 ohne Trennzeichen da und ist eindeutig.
// Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_book_titles` (
        `id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `title` varchar(120) NOT NULL,
        `title_key` varchar(480) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `isbn` char(13) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_inventory_book_titles_key` (`area_id`, `title_key`),
        UNIQUE KEY `uniq_inventory_book_titles_isbn` (`isbn`),
        CONSTRAINT `fk_inventory_book_titles_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
