<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 3 (Ticket #88): Viele Exemplare auf einmal erzeugen ist eine Handlung. Die Anfrage traegt eine Kennung
// (`request_id`, vom Client je Formular erzeugt); sie steht hier als Primaerschluessel. Wiederholt sich dieselbe Anfrage (Doppelklick,
// erneutes Senden nach Netzfehler), erzeugt sie nichts neu, sondern liefert dieselben Exemplare. Es gibt keine Fremdschluessel auf
// Konten (wie bei den Verantwortlichen, Migration 0040). Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_copy_batches` (
        `request_id` char(36) NOT NULL,
        `title_id` char(36) NOT NULL,
        `account_id` char(36) NOT NULL,
        `quantity` smallint unsigned NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`request_id`),
        KEY `idx_inventory_copy_batches_title` (`title_id`),
        CONSTRAINT `fk_inventory_copy_batches_title` FOREIGN KEY (`title_id`) REFERENCES `inventory_book_titles` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
