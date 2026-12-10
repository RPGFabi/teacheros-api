<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Fachgruppenmitgliedschaften (GLOSSARY.md: Fachgruppenmitgliedschaft, Gueltigkeitszeitraum; ADR 0008, Ticket #74). Eine
// Schueler/in (`student_id` = `students.person_id`) gehoert fuer einen Gueltigkeitszeitraum einer Fachgruppe an, in derselben Form
// wie die Klassenmitgliedschaft (Migration 0027): `valid_from` (erster Tag) und `valid_until` (exklusive Obergrenze); ohne
// `valid_until` ist das Ende offen und heisst "bis zum Ende des Schuljahres" der Fachgruppe. "Dieselbe Fachgruppe nicht mit sich
// ueberschneidenden Zeitraeumen" und "am ersten Tag in einer Klasse der Fachgruppe" prueft der Dienst unter Sperren, nicht die
// Datenbank. Die Fremdschluessel (ohne Kaskade) verhindern, dass eine Fachgruppe oder Schueler/in mit Mitgliedschaft verschwindet.
// Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `teaching_group_memberships` (
        `id` char(36) NOT NULL,
        `teaching_group_id` char(36) NOT NULL,
        `student_id` char(36) NOT NULL,
        `valid_from` date NOT NULL,
        `valid_until` date NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_teaching_group_memberships_group` (`teaching_group_id`, `valid_from`),
        KEY `idx_teaching_group_memberships_student` (`student_id`, `valid_from`),
        CONSTRAINT `chk_teaching_group_memberships_period` CHECK (`valid_until` IS NULL OR `valid_until` > `valid_from`),
        CONSTRAINT `fk_teaching_group_memberships_group` FOREIGN KEY (`teaching_group_id`) REFERENCES `teaching_groups` (`id`),
        CONSTRAINT `fk_teaching_group_memberships_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
