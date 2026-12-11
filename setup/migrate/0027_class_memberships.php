<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Klassenmitgliedschaften (GLOSSARY.md: Klassenmitgliedschaft, Klassenwechsel, Gueltigkeitszeitraum; ADR 0008, Ticket #73). Eine
// Schueler/in (`student_id` = `students.person_id`) gehoert fuer einen Gueltigkeitszeitraum einer Klasse an, in derselben Form wie
// Lehrkraft-Zuordnung und Klassenleitung (Migrationen 0024, 0025): `valid_from` (erster Tag) und `valid_until` (exklusive
// Obergrenze); ohne `valid_until` ist das Ende offen und heisst "bis zum Ende des Schuljahres" der Klasse. "An keinem Tag mehr als
// eine Klasse je Schueler/in" prueft der Dienst unter der Sperre der Schueler/in, nicht die Datenbank. Die Fremdschluessel (ohne
// Kaskade) verhindern, dass eine Klasse oder Schueler/in mit Mitgliedschaft verschwindet. Gefahrlos wiederholbar (IF NOT EXISTS)
// und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `class_memberships` (
        `id` char(36) NOT NULL,
        `class_id` char(36) NOT NULL,
        `student_id` char(36) NOT NULL,
        `valid_from` date NOT NULL,
        `valid_until` date NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_class_memberships_class` (`class_id`, `valid_from`),
        KEY `idx_class_memberships_student` (`student_id`, `valid_from`),
        CONSTRAINT `chk_class_memberships_period` CHECK (`valid_until` IS NULL OR `valid_until` > `valid_from`),
        CONSTRAINT `fk_class_memberships_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`),
        CONSTRAINT `fk_class_memberships_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
