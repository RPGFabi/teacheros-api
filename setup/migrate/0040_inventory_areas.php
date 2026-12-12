<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 1 (Ticket #86, GLOSSARY.md: Inventarbereich, Bereichsverantwortliche/r, Lagerort): Alles im Inventar gehoert zu
// genau einem Inventarbereich. Der Bereich legt fest, wer ihn sieht (`visibility`) und wer entnehmen darf (`withdrawal`), jeweils
// `teachers` (Konten mit der Standardrolle Lehrkraft), `selected` (ausgewaehlte Konten, Tabelle `inventory_area_selected`) oder
// `managers` (nur Verantwortliche, Tabelle `inventory_area_managers`). Wer entnehmen darf, darf auch sehen: die Entnahme-Einstellung
// ist nie weiter als die Sichtbarkeit (CHECK). `kind` ist `general` oder `books` (Buecherverwaltung); `books_slot` ist nur bei
// `books` gesetzt und eindeutig, so gibt es hoechstens einen solchen Bereich je Schulinstanz. Der Name ist ohne Gross-/Kleinschreibung
// eindeutig (`name_key`, binaer verglichen, auf die vierfache Laenge ausgelegt). Konten stehen ohne Fremdschluessel (wie bei
// Klassenleitungen, Migration 0025). Lagerorte gehoeren zu einem Bereich und sind dort eindeutig benannt. Gefahrlos wiederholbar
// (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
$pdo = DB::getInstance();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_areas` (
        `id` char(36) NOT NULL,
        `name` varchar(60) NOT NULL,
        `name_key` varchar(240) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `kind` varchar(10) NOT NULL DEFAULT 'general',
        `books_slot` tinyint NULL DEFAULT NULL,
        `visibility` varchar(10) NOT NULL DEFAULT 'teachers',
        `withdrawal` varchar(10) NOT NULL DEFAULT 'teachers',
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_inventory_areas_name_key` (`name_key`),
        UNIQUE KEY `uniq_inventory_areas_books_slot` (`books_slot`),
        CONSTRAINT `chk_inventory_areas_kind` CHECK (`kind` IN ('general', 'books')),
        CONSTRAINT `chk_inventory_areas_books_slot` CHECK ((`kind` = 'books' AND `books_slot` = 1) OR (`kind` <> 'books' AND `books_slot` IS NULL)),
        CONSTRAINT `chk_inventory_areas_visibility` CHECK (`visibility` IN ('teachers', 'selected', 'managers')),
        CONSTRAINT `chk_inventory_areas_withdrawal` CHECK (`withdrawal` IN ('teachers', 'selected', 'managers')),
        CONSTRAINT `chk_inventory_areas_withdrawal_not_wider` CHECK (`withdrawal` = 'managers' OR `withdrawal` = `visibility` OR (`withdrawal` = 'selected' AND `visibility` = 'teachers'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
foreach (['managers', 'selected'] as $list) {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `inventory_area_{$list}` (
            `area_id` char(36) NOT NULL,
            `account_id` char(36) NOT NULL,
            `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (`area_id`, `account_id`),
            KEY `idx_inventory_area_{$list}_account` (`account_id`),
            CONSTRAINT `fk_inventory_area_{$list}_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_storage_locations` (
        `id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `name` varchar(60) NOT NULL,
        `name_key` varchar(240) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_inventory_storage_locations_name` (`area_id`, `name_key`),
        CONSTRAINT `fk_inventory_storage_locations_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
