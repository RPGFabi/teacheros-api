<?php

declare(strict_types=1);

use Hoelzle\Core\Database\DB;

// Expand: vorhandene Aufrufe und die MFA-Markierung bleiben die einzigen fachlichen Auftragsquellen.
$pdo = DB::getInstance();
foreach ([
    'attempts' => 'int unsigned NOT NULL DEFAULT 0',
    'first_failed_at' => 'datetime NULL',
    'last_attempt_at' => 'datetime NULL',
    'next_attempt_at' => 'datetime NULL',
    'paused' => 'tinyint(1) NOT NULL DEFAULT 0',
] as $column => $definition) {
    $pdo->exec("ALTER TABLE account_open_calls ADD COLUMN IF NOT EXISTS $column $definition");
    $pdo->exec("ALTER TABLE accounts ADD COLUMN IF NOT EXISTS mfa_sync_$column $definition");
}
$pdo->exec('ALTER TABLE accounts ADD COLUMN IF NOT EXISTS mfa_sync_rejection_code varchar(64) NULL');
// Vorherige fachliche Ablehnungen bleiben pausiert; NULL bei voruebergehenden Fehlern bleibt wiederholbar.
$pdo->exec("UPDATE account_open_calls SET paused = 1, first_failed_at = created_at
    WHERE rejection_code IS NOT NULL AND first_failed_at IS NULL AND attempts = 0");
$pdo->exec("CREATE TABLE IF NOT EXISTS outbox_worker_state (
    id tinyint unsigned NOT NULL PRIMARY KEY,
    last_started_at datetime NULL,
    last_finished_at datetime NULL,
    warning_since datetime NULL,
    last_error varchar(64) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec('INSERT IGNORE INTO outbox_worker_state (id) VALUES (1)');
$pdo->exec('ALTER TABLE outbox_worker_state ADD COLUMN IF NOT EXISTS warning_since datetime NULL');
$pdo->exec("CREATE TABLE IF NOT EXISTS outbox_digest_deliveries (
    account_id char(36) NOT NULL PRIMARY KEY,
    next_send_at datetime NOT NULL,
    last_sent_at datetime NULL,
    last_error varchar(64) NULL,
    CONSTRAINT fk_outbox_digest_account FOREIGN KEY (account_id)
        REFERENCES accounts (public_user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
