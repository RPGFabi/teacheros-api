<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Konto <-> Person (Ticket #99, ADR 0009, GLOSSARY.md: Konto, Person). Jedes Konto gehoert zu hoechstens einer Person, jede Person hat
// hoechstens ein Konto: `person_id` ist nullbar (der Schuladmin hat keine Person) und eindeutig, der Fremdschluessel haelt die Person
// fest, solange ein Konto an ihr haengt. Zeichensatz und Sortierung wie `persons.id`, sonst lehnt InnoDB den Fremdschluessel ab.
// Altbestand wird nicht verknuepft, auch nicht ueber den Namen. Gefahrlos wiederholbar.
$pdo = DB::getInstance();
$column = $pdo->query("SHOW COLUMNS FROM `accounts` LIKE 'person_id'")->fetch();
if ($column === false) {
    $pdo->exec(
        "ALTER TABLE `accounts`
            ADD COLUMN `person_id` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
            ADD UNIQUE KEY `uq_accounts_person` (`person_id`),
            ADD CONSTRAINT `fk_accounts_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`)"
    );
}
