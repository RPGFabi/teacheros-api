<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Inventar, Stufe 4 (Ticket #89): Der Schaden, der bei einer Rueckgabe gemeldet wird, haengt an der Ausleihe (`loan_id`, Migration 0045).
// Der Fremdschluessel kommt hier, weil die Tabelle der Ausleihen (0055) erst jetzt existiert. Ein Schaden eines Exemplars ist wie der
// eines Einzelstuecks ein Schaden mit `subject_kind` `item`: ein Exemplar IST ein Einzelstueck, eine eigene Art gibt es nicht.
// Gefahrlos wiederholbar (IF NOT EXISTS) und ohne Abhaengigkeit von der eigenen Nummer.
DB::getInstance()->exec(
    'ALTER TABLE `inventory_damages` ADD FOREIGN KEY IF NOT EXISTS `fk_inventory_damages_loan` (`loan_id`) REFERENCES `inventory_loans` (`id`)'
);
