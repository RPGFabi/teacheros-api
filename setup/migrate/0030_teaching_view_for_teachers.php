<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Unterrichtszugang (GLOSSARY.md, Ticket #20): Die Standardrolle Lehrkraft bekommt einmalig das neue Recht `teaching.view` als
// Vorgabe. Es gibt nur frei, was die Zuordnungen der Lehrkraft am heutigen Tag erlauben (Policy), deshalb anders als die
// schulweiten Stammdatenrechte. Die Migration laeuft nur einmal (`_setup_migrations`): entzieht die Schule das Recht spaeter,
// bleibt es entzogen. Fehlt die Rolle, geschieht nichts.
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
    $grant = $pdo->prepare("INSERT IGNORE INTO `permission_role_permissions` (`role_id`, `permission`) VALUES (:id, 'teaching.view')");
    $grant->execute(['id' => $roleId]);
    if ($grant->rowCount() > 0) {
        $pdo->prepare(
            "INSERT INTO `audit_log` (`actor_type`, `actor_account_id`, `action`, `object_type`, `object_id`, `context`)
             VALUES ('cli', NULL, 'role.updated', 'role', :id, :context)"
        )->execute(['id' => $roleId, 'context' => json_encode(['role' => 'lehrkraft', 'name' => $row['name'], 'added' => 'teaching.view'], JSON_THROW_ON_ERROR)]);
    }
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
