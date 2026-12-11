<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 1 (Ticket #86, GLOSSARY.md: Bestand): Bestaende eines Bereichs mit Menge (dezimal, 3 Nachkommastellen, nie
// negativ), frei gewaehlter Einheit und optionalem Mindestbestand. `inventory_stock_entries` ist das Buchungsjournal: Zugang,
// Korrektur, Austragen (Stufe 2 fuegt `withdrawal` hinzu, `kind` ist deshalb offen). `quantity` ist die vorzeichenbehaftete Aenderung,
// `resulting_quantity` der Stand danach; Buchungen werden nie geaendert. `day` ist der Tag der Buchung (beim Austragen der
// angegebene Tag). Konten stehen ohne Fremdschluessel. Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der
// eigenen Nummer.
$pdo = DB::getInstance();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_stocks` (
        `id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `name` varchar(120) NOT NULL,
        `unit` varchar(20) NOT NULL,
        `quantity` decimal(14,3) NOT NULL DEFAULT 0,
        `minimum` decimal(14,3) NULL DEFAULT NULL,
        `description` varchar(500) NULL DEFAULT NULL,
        `location_id` char(36) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_inventory_stocks_area` (`area_id`, `name`),
        KEY `idx_inventory_stocks_location` (`location_id`),
        CONSTRAINT `chk_inventory_stocks_quantity` CHECK (`quantity` >= 0),
        CONSTRAINT `chk_inventory_stocks_minimum` CHECK (`minimum` IS NULL OR `minimum` >= 0),
        CONSTRAINT `fk_inventory_stocks_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`),
        CONSTRAINT `fk_inventory_stocks_location` FOREIGN KEY (`location_id`) REFERENCES `inventory_storage_locations` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_stock_entries` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `stock_id` char(36) NOT NULL,
        `kind` varchar(12) NOT NULL,
        `quantity` decimal(14,3) NOT NULL,
        `resulting_quantity` decimal(14,3) NOT NULL,
        `day` date NOT NULL,
        `reason` varchar(200) NULL DEFAULT NULL,
        `account_id` char(36) NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_inventory_stock_entries_stock` (`stock_id`, `id`),
        CONSTRAINT `chk_inventory_stock_entries_result` CHECK (`resulting_quantity` >= 0),
        CONSTRAINT `fk_inventory_stock_entries_stock` FOREIGN KEY (`stock_id`) REFERENCES `inventory_stocks` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
