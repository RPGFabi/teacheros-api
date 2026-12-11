<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 2 (Ticket #87, GLOSSARY.md: Maengelmeldung, Source of Truth 17.17 Nr. 5, 7): Schaeden. Jeder Schaden ist ein eigener
// Eintrag mit Text, Tag und meldendem Konto; "repariert" ist ein Zustand (`repaired_on` und `repaired_by`, beide oder keines), der den
// Eintrag nie loescht. `subject_kind` und `subject_id` benennen, woran der Schaden entstand: in Stufe 2 ein Einzelstueck (`item`),
// auch ein Exemplar (Stufe 3) ist ein Einzelstueck und traegt seinen Schaden als `item`. Der Verweis hat keinen Fremdschluessel, weil er auf je eine andere Tabelle zeigt; den Schutz vor
// dem Loeschen uebernimmt der Waechter des Traegers (`ItemLinkGuard`, Exemplare ebenso). `loan_id` ist fuer die Buchausleihe
// (Ticket #89) vorgesehen: der Schaden eines Exemplars haengt an der Ausleihe, in der er entstand; der Fremdschluessel kommt mit deren
// Tabelle. `area_id` steht mit im Eintrag, damit Listen vor dem Zaehlen auf sichtbare Bereiche eingeschraenkt werden (Bereiche der
// Traeger wechseln nie). Konten stehen ohne Fremdschluessel. Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der
// eigenen Nummer.
$pdo = DB::getInstance();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `inventory_damages` (
        `id` char(36) NOT NULL,
        `area_id` char(36) NOT NULL,
        `subject_kind` varchar(12) NOT NULL,
        `subject_id` char(36) NOT NULL,
        `loan_id` char(36) NULL DEFAULT NULL,
        `description` varchar(500) NOT NULL,
        `reported_on` date NOT NULL,
        `reported_by` char(36) NOT NULL,
        `repaired_on` date NULL DEFAULT NULL,
        `repaired_by` char(36) NULL DEFAULT NULL,
        `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (`id`),
        KEY `idx_inventory_damages_subject` (`subject_kind`, `subject_id`),
        KEY `idx_inventory_damages_area` (`area_id`, `repaired_on`, `reported_on`),
        KEY `idx_inventory_damages_loan` (`loan_id`),
        CONSTRAINT `chk_inventory_damages_repaired` CHECK ((`repaired_on` IS NULL) = (`repaired_by` IS NULL)),
        CONSTRAINT `fk_inventory_damages_area` FOREIGN KEY (`area_id`) REFERENCES `inventory_areas` (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
