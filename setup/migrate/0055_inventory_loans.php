<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 4 (Ticket #89, GLOSSARY.md: Buchausleihe, Exemplar; Source of Truth 17.17 Nr. 9): Ausleihen von Exemplaren.
// Eine Ausleihe haengt an der Schueler/in (Person der Schuelerschaft), nie an einer Mitgliedschaft: Schuljahresende, Klassenwechsel und
// Austritt beruehren sie nicht. Sie endet nur durch Rueckgabe (`returned`) oder Verlust (`lost`); `ended_on`, `end_kind` und `ended_by`
// stehen beide oder keines. `item_id` ist das Einzelstueck des Exemplars (Migration 0042); ein Exemplar ist hoechstens einmal offen
// ausgeliehen, das sichert die Datenbank selbst: `open_flag` ist nur bei offener Ausleihe 1 (sonst NULL, und NULL ist in einem
// UNIQUE-Schluessel immer verschieden), und `UNIQUE (item_id, open_flag)` laesst eine zweite offene Ausleihe desselben Exemplars auch
// bei gleichzeitigen Anfragen nicht zu. (MariaDB erlaubt in einer erzeugten Spalte keine Funktion mit Textergebnis, deshalb ein Flag.) Die Historie bleibt, solange das Exemplar
// besteht (kein Loeschen, die Fremdschluessel verhindern es auch ohne den Waechter). `area_id` ist die Buecherverwaltung. Konten
// stehen ohne Fremdschluessel. Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_loans` (
        `id` char(36) NOT NULL,
        `item_id` char(36) NOT NULL,
        `student_id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `issued_on` date NOT NULL,
        `issued_by` char(36) NOT NULL,
        `ended_on` date NULL DEFAULT NULL,
        `end_kind` varchar(10) NULL DEFAULT NULL,
        `ended_by` char(36) NULL DEFAULT NULL,
        `open_flag` tinyint GENERATED ALWAYS AS (IF(`ended_on` IS NULL, 1, NULL)) STORED,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_inventory_loans_open_item` (`item_id`, `open_flag`),
        KEY `idx_inventory_loans_item` (`item_id`, `issued_on`),
        KEY `idx_inventory_loans_student` (`student_id`, `ended_on`),
        KEY `idx_inventory_loans_area` (`area_id`, `ended_on`),
        CONSTRAINT `chk_inventory_loans_end` CHECK ((`ended_on` IS NULL) = (`end_kind` IS NULL) AND (`ended_on` IS NULL) = (`ended_by` IS NULL)),
        CONSTRAINT `chk_inventory_loans_end_kind` CHECK (`end_kind` IS NULL OR `end_kind` IN ('returned', 'lost')),
        CONSTRAINT `chk_inventory_loans_period` CHECK (`ended_on` IS NULL OR `ended_on` >= `issued_on`),
        CONSTRAINT `fk_inventory_loans_item` FOREIGN KEY (`item_id`) REFERENCES `inventory_items` (`id`),
        CONSTRAINT `fk_inventory_loans_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`),
        CONSTRAINT `fk_inventory_loans_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
