<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Passwort-Reset per Code (Ticket #30): Die Standardrolle Lehrkraft bekommt einmalig das neue Recht `accounts.reset_password_own_students`
// als Vorgabe. Es wirkt nur fuer die Schueler/innen der Klassen, die eine Lehrkraft heute leitet (Klassenleitung); ohne Klassenleitung
// gibt es nichts zurueckzusetzen. Das schulweite Recht `accounts.reset_password` bekommt niemand automatisch (ausser Schuladmin und
// Admin ueber `*`); die Schule vergibt es z. B. dem Sekretariat. Die Migration laeuft nur einmal: entzieht die Schule das Recht spaeter,
// bleibt es entzogen. Fehlt die Rolle, geschieht nichts. Wie Migration 0044.
$pdo = DB::getInstance();
$role = $pdo->prepare("SELECT `id`, `name` FROM `permission_roles` WHERE `role_key` = 'lehrkraft'");
$role->execute();
$row = $role->fetch(\PDO::FETCH_ASSOC);
if ($row === false) {
    return;
}
$roleId = $row['id'];
$pdo->beginTransaction();
try {
    $grant = $pdo->prepare("INSERT IGNORE INTO `permission_role_permissions` (`role_id`, `permission`) VALUES (:id, 'accounts.reset_password_own_students')");
    $grant->execute(['id' => $roleId]);
    if ($grant->rowCount() > 0) {
        $pdo->prepare(
            "INSERT INTO `audit_log` (`actor_type`, `actor_account_id`, `action`, `object_type`, `object_id`, `context`)
             VALUES ('cli', NULL, 'role.updated', 'role', :id, :context)"
        )->execute(['id' => $roleId, 'context' => json_encode(['role' => 'lehrkraft', 'name' => $row['name'], 'added' => 'accounts.reset_password_own_students'], JSON_THROW_ON_ERROR)]);
    }
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
