<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Austritte und Rueckkehr (GLOSSARY.md: Austritt; ADR 0008, Ticket #75). Je Austritt eine Zeile an der Schuelerschaft:
// `last_day` ist der Stichtag (letzter Tag an der Schule), `returns_on` der erste Tag zurueck (ohne Rueckkehr leer). Ausgetreten
// ist eine Schueler/in an jedem Tag nach einem Stichtag und vor der zugehoerigen Rueckkehr; der Status folgt so allein aus dem
// Datum, ohne Job. Mehrere Austritte und Rueckkehren nacheinander bleiben als Historie stehen; hoechstens ein Austritt ohne
// Rueckkehr und keine Ueberschneidung prueft der Dienst unter der Sperre der Schueler/in, nicht die Datenbank. Ein
// zurueckgenommener (noch nicht wirksamer) Austritt wird geloescht. Gefahrlos wiederholbar (IF NOT EXISTS) und ohne
// Abhaengigkeit von der eigenen Nummer (0028 bleibt fuer die Fachgruppenmitgliedschaften aus #74).
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `student_leaves` (
        `id` char(36) NOT NULL,
        `student_id` char(36) NOT NULL,
        `last_day` date NOT NULL,
        `returns_on` date NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_student_leaves_student` (`student_id`, `last_day`),
        CONSTRAINT `chk_student_leaves_return` CHECK (`returns_on` IS NULL OR `returns_on` > `last_day`),
        CONSTRAINT `fk_student_leaves_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
