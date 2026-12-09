<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Personen und Schuelerschaft (GLOSSARY.md: Person, Schueler/in; ADR 0008, Ticket #72). Die Person ist die dauerhafte Identitaet
// (UUID, Vor- und Nachname, optional Geburtsdatum) und existiert auch fuer Lehrkraefte und Erziehungsberechtigte, die spaeter an
// dieselbe Tabelle haengen; die Schuelerschaft ist eine eigene Eigenschaft der Person (1:1, `person_id` ist zugleich Primaer- und
// Fremdschluessel) und bekommt in den Folge-Tickets ihren Austritt. Die Kennung aendert sich nie, der Name wird ueberschrieben.
// `name_key` (beide Namen kleingeschrieben, durch Zeilenumbruch getrennt, binaer verglichen) und `birth_date` tragen den
// Dublettenhinweis ohne Ruecksicht auf Gross-/Kleinschreibung; der Index ist bewusst nicht eindeutig (ein Hinweis, keine Sperre).
// Der Fremdschluessel verhindert, dass eine Person mit Schuelerschaft verschwindet, ohne dass diese zuerst geloescht wird.
// Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `persons` (
        `id` char(36) NOT NULL,
        `first_name` varchar(60) NOT NULL,
        `last_name` varchar(60) NOT NULL,
        `birth_date` date NULL DEFAULT NULL,
        `name_key` varchar(121) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_persons_name` (`last_name`, `first_name`),
        KEY `idx_persons_duplicate` (`name_key`, `birth_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `students` (
        `person_id` char(36) NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`person_id`),
        CONSTRAINT `fk_students_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
