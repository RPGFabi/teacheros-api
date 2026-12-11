<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Schuelerimport aus CSV (GLOSSARY.md: Schuelerimport, Ticket #21). Je Probelauf eine Zeile, die die Uebernahme an genau das bindet,
// was die Verwaltung gesehen hat: `file_hash` (Pruefsumme der Datei) und `plan_hash` (Pruefsumme von Angaben und Abgleich). Der
// Inhalt der Datei steht hier bewusst nicht. `committed_at` und die Anzahlen setzt die Uebernahme; ein zweiter Aufruf liest sie
// nur noch. Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    "CREATE TABLE IF NOT EXISTS `student_imports` (
        `id` char(36) NOT NULL,
        `file_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        `plan_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        `committed_at` timestamp(6) NULL DEFAULT NULL,
        `created_count` int unsigned NULL DEFAULT NULL,
        `changed_count` int unsigned NULL DEFAULT NULL,
        `unchanged_count` int unsigned NULL DEFAULT NULL,
        `skipped_count` int unsigned NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_student_imports_file` (`file_hash`, `committed_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
