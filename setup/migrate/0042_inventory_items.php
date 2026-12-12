<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 1 (Ticket #86, GLOSSARY.md: Einzelstueck, Austragen): Einzelstuecke eines Bereichs mit ihrer Nummer aus der
// gemeinsamen Reihe (Migration 0041; der Fremdschluessel sichert, dass die Nummer reserviert ist, und `UNIQUE` dass sie nur einmal
// hergegeben wird). Ausgetragen ist ein Einzelstueck, solange `discarded_on` und `discard_reason` gesetzt sind (beide oder keines);
// es bleibt auffindbar und laesst sich zurueckholen. `inventory_item_events` ist die unveraenderliche Historie (`created`,
// `discarded`, `restored`); "nie benutzt" heisst: nur das Ereignis `created`. Der Lagerort muss zum selben Bereich gehoeren (prueft der
// Dienst). Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
$pdo = DB::getInstance();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_items` (
        `id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `number` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `name` varchar(120) NOT NULL,
        `description` varchar(500) NULL DEFAULT NULL,
        `location_id` char(36) NULL DEFAULT NULL,
        `discarded_on` date NULL DEFAULT NULL,
        `discard_reason` varchar(200) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_inventory_items_number` (`number`),
        KEY `idx_inventory_items_area` (`area_id`, `name`),
        KEY `idx_inventory_items_location` (`location_id`),
        CONSTRAINT `chk_inventory_items_discarded` CHECK ((`discarded_on` IS NULL) = (`discard_reason` IS NULL)),
        CONSTRAINT `fk_inventory_items_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`),
        CONSTRAINT `fk_inventory_items_number` FOREIGN KEY (`number`) REFERENCES `inventory_numbers` (`number`),
        CONSTRAINT `fk_inventory_items_location` FOREIGN KEY (`location_id`) REFERENCES `inventory_storage_locations` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_item_events` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `item_id` char(36) NOT NULL,
        `kind` varchar(12) NOT NULL,
        `day` date NOT NULL,
        `reason` varchar(200) NULL DEFAULT NULL,
        `account_id` char(36) NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_inventory_item_events_item` (`item_id`, `id`),
        CONSTRAINT `chk_inventory_item_events_kind` CHECK (`kind` IN ('created', 'discarded', 'restored')),
        CONSTRAINT `fk_inventory_item_events_item` FOREIGN KEY (`item_id`) REFERENCES `inventory_items` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
