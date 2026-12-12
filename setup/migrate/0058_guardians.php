<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Erziehungsberechtigte, Kontaktdaten und weitere Notfallkontakte (Ticket #100, GLOSSARY.md: Erziehungsberechtigte/r, Einsicht,
// Kontakt, Notfallkontakt). Gefahrlos wiederholbar (IF NOT EXISTS). Zeichensatz und Sortierung der Fremdschluessel wie `persons.id`.
//
// `student_guardians`: je Zeile eine Zuordnung einer Person (`guardian_id`) zu einem Kind (`student_id`, die Schuelerschaft). Wer
// mindestens einem Kind zugeordnet ist, ist Erziehungsberechtigte/r; einen eigenen Datensatz dafuer gibt es nicht. `can_view`
// (Einsicht) und `can_contact` (Kontakt) sind unabhaengig. `valid_from` ist der erste Tag, `valid_until` die EXKLUSIVE Obergrenze
// (der Tag nach dem letzten Tag; leer = offen), wie bei den Zuordnungen (Shared\Assignments\Validity), aber ohne Schuljahr.
// `created_on` ist der Tag der Anlage in der Zeitzone der Schule: geloescht wird nur an diesem Tag. Keine Ueberschneidung
// derselben Person zum selben Kind prueft der Dienst unter der Sperre des Kindes. Niemand ist sein eigenes Elternteil (CHECK).
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `student_guardians` (
        `id` char(36) NOT NULL,
        `student_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        `guardian_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        `relationship` varchar(20) NOT NULL,
        `can_view` tinyint(1) NOT NULL DEFAULT 1,
        `can_contact` tinyint(1) NOT NULL DEFAULT 1,
        `valid_from` date NOT NULL,
        `valid_until` date NULL DEFAULT NULL,
        `created_on` date NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_student_guardians_student` (`student_id`, `valid_from`),
        KEY `idx_student_guardians_guardian` (`guardian_id`, `student_id`),
        CONSTRAINT `chk_student_guardians_self` CHECK (`student_id` <> `guardian_id`),
        CONSTRAINT `chk_student_guardians_validity` CHECK (`valid_until` IS NULL OR `valid_until` > `valid_from`),
        CONSTRAINT `fk_student_guardians_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`),
        CONSTRAINT `fk_student_guardians_guardian` FOREIGN KEY (`guardian_id`) REFERENCES `persons` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

// Telefonnummern einer Person (mehrere, je mit Bezeichnung `mobile`, `home` oder `work`), in der gespeicherten Reihenfolge.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `person_phones` (
        `id` char(36) NOT NULL,
        `person_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        `label` varchar(10) NOT NULL,
        `number` varchar(30) NOT NULL,
        `position` smallint NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_person_phones_person` (`person_id`, `position`),
        CONSTRAINT `fk_person_phones_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

// Hoechstens eine Postadresse je Person (`person_id` ist zugleich Primaer- und Fremdschluessel).
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `person_addresses` (
        `person_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        `street` varchar(120) NOT NULL,
        `postal_code` varchar(10) NOT NULL,
        `city` varchar(80) NOT NULL,
        PRIMARY KEY (`person_id`),
        CONSTRAINT `fk_person_addresses_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

// Weitere Notfallkontakte eines Kindes: genau Name, Beziehung und Nummer; keine Person, kein Konto, nur fuer dieses Kind.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `student_emergency_contacts` (
        `id` char(36) NOT NULL,
        `student_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        `name` varchar(120) NOT NULL,
        `relationship` varchar(60) NOT NULL,
        `phone` varchar(30) NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_student_emergency_contacts_student` (`student_id`, `created_at`),
        CONSTRAINT `fk_student_emergency_contacts_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`person_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
