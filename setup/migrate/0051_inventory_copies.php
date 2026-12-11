<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 3 (Ticket #88, GLOSSARY.md: Exemplar): Ein Exemplar ist ein Einzelstueck (Migration 0042) eines Buchtitels
// (Migration 0050). Nummer, Austragen, Zurueckholen und Historie bleiben beim Einzelstueck; diese Tabelle ergaenzt nur den
// Buchtitel. Wird das Einzelstueck endgueltig geloescht, faellt die Zeile mit (ON DELETE CASCADE). `origin` sagt, woher das
// Exemplar kommt: `generated` (neue Nummern auf einmal erzeugt), `imported` (CSV) oder `scanned` (vorhandener Strichcode gescannt).
// `batch_id` ist die Kennung des Erzeugens auf einmal (Migration 0052), sonst leer.
// Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_copies` (
        `item_id` char(36) NOT NULL,
        `title_id` char(36) NOT NULL,
        `origin` varchar(10) NOT NULL,
        `batch_id` char(36) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`item_id`),
        KEY `idx_inventory_copies_title` (`title_id`),
        KEY `idx_inventory_copies_batch` (`batch_id`),
        CONSTRAINT `chk_inventory_copies_origin` CHECK (`origin` IN ('generated', 'imported', 'scanned')),
        CONSTRAINT `fk_inventory_copies_item` FOREIGN KEY (`item_id`) REFERENCES `inventory_items` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_inventory_copies_title` FOREIGN KEY (`title_id`) REFERENCES `inventory_book_titles` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
