<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;
use Hoelzle\Permissions\UserPermissionService;

// Standardrolle Admin und genau ein Schuladmin-Konto (Ticket #98, ADR 0002 Nachtrag #98), idempotent.
// Momentaufnahme wie Migration 0008: Die Definition steht fest hier und nicht im Anwendungscode.
//
// 1. Die Rolle Admin entsteht als System-Rolle mit Wildcard: Sie hat alle Rechte des Katalogs, auch spaetere.
// 2. Gibt es mehrere Konten mit der Rolle Schuladmin (bisher erlaubt), behaelt sie das aelteste aktive, sonst das aelteste; die
//    uebrigen werden Admin. Beide Rollen verlangen MFA, `mfa_required` aendert sich dadurch nicht.
$pdo = DB::getInstance();
$service = new UserPermissionService();
$audit = $pdo->prepare(
    "INSERT INTO `audit_log` (`actor_type`, `actor_account_id`, `action`, `object_type`, `object_id`, `context`)
     VALUES ('cli', NULL, :action, :type, :id, :context)"
);
$record = static function (string $action, string $type, string $id, string $key, string $name) use ($audit): void {
    $audit->execute(['action' => $action, 'type' => $type, 'id' => $id, 'context' => json_encode(['role' => $key, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
};

$pdo->beginTransaction();
try {
    // Zuerst die Rolle Schuladmin sperren (Mutex, wie beim Vergeben).
    $schuladminId = (string) $pdo->query("SELECT `id` FROM `permission_roles` WHERE `role_key` = 'schuladmin' FOR UPDATE")->fetchColumn();
    $adminId = $pdo->query("SELECT `id` FROM `permission_roles` WHERE `role_key` = 'admin'")->fetchColumn();
    $created = $adminId === false;
    if ($created) {
        $adminId = $service->ensureSystemRole(
            'admin',
            'Admin',
            'Alle Rechte an der Schulinstanz, außer dem Zugriff auf private ICE-Daten. Nur der Schuladmin vergibt und entzieht diese Rolle.',
        );
    }
    $pdo->prepare("INSERT IGNORE INTO `role_settings` (`role_id`, `protection`, `requires_mfa`) VALUES (?, 'wildcard', 1)")->execute([$adminId]);
    if ($created) {
        $record('role.created', 'role', (string) $adminId, 'admin', 'Admin');
    }

    $pdo->prepare('UPDATE `permission_roles` SET `description` = ? WHERE `id` = ? AND `description` = ?')->execute([
        'Das technische Erstkonto der Schulinstanz. Nur der Schuladmin vergibt und entzieht die Rolle Admin. Kein Zugriff auf private ICE-Daten.',
        $schuladminId,
        'Alle Rechte an der Schulinstanz, außer dem Zugriff auf private ICE-Daten.',
    ]);

    $holders = $pdo->prepare(
        "SELECT a.`public_user_id` FROM `accounts` a JOIN `permission_user_roles` ur ON ur.`user_uuid` = a.`public_user_id`
         WHERE ur.`role_id` = ? ORDER BY a.`status` = 'active' DESC, a.`id`"
    );
    $holders->execute([$schuladminId]);
    foreach (array_slice($holders->fetchAll(\PDO::FETCH_COLUMN), 1) as $accountId) {
        $access = $service->getUserAccess((string) $accountId);
        $roles = array_values(array_unique([...array_diff($access['role_ids'], [$schuladminId]), (string) $adminId]));
        $service->setUserAccess((string) $accountId, $roles, $access['overrides']);
        $record('role.revoked', 'account', (string) $accountId, 'schuladmin', 'Schuladmin');
        $record('role.assigned', 'account', (string) $accountId, 'admin', 'Admin');
    }
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
