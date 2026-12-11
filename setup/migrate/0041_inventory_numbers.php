<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 1 (Ticket #86, Source of Truth 17.17 Nr. 6): Eine Nummernreihe fuer alle Einzelstuecke und Exemplare der
// Schulinstanz. `inventory_numbers` reserviert jede je vergebene Nummer, auch nach dem endgueltigen Loeschen ihres Trägers: eine Nummer wird nie
// neu vergeben. Eigene Nummern (8 Ziffern: 7 laufende ab 1000000 plus Pruefziffer) und fremde Strichcodes (Text bis 64 Zeichen,
// Gross-/Kleinschreibung unterschieden) liegen in derselben Spalte und sind so gemeinsam eindeutig. `kind` nennt den Traeger
// (`item`, spaeter `copy`), `owner_id` dessen Kennung (ohne Fremdschluessel, die Art ist offen). `inventory_number_series` hat eine
// einzige Zeile mit der naechsten laufenden Nummer; wer vergibt, sperrt sie (FOR UPDATE), so vergeben gleichzeitige Anfragen nacheinander.
// Gefahrlos wiederholbar (IF NOT EXISTS, INSERT IGNORE) und ohne Abhaengigkeit von der eigenen Nummer.
$pdo = DB::getInstance();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_numbers` (
        `number` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        `kind` varchar(20) NOT NULL,
        `owner_id` char(36) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`number`),
        KEY `idx_inventory_numbers_owner` (`kind`, `owner_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_number_series` (
        `id` tinyint NOT NULL,
        `next_sequence` int unsigned NOT NULL,
        PRIMARY KEY (`id`),
        CONSTRAINT `chk_inventory_number_series_single` CHECK (`id` = 1)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$pdo->exec('INSERT IGNORE INTO `inventory_number_series` (`id`, `next_sequence`) VALUES (1, 1000000)');
