<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Security\ActorPermissions;
use TeacherOS\Shared\Security\PermissionCatalog;

final class OutboxDigest
{
    public function __construct(
        private readonly MailTransport $transport = new LocalMailTransport(),
        private readonly OutboxClock $clock = new OutboxClock(),
        private readonly OutboxRepository $repository = new OutboxRepository(),
    ) {
    }

    /** Vom exklusiven Worker aufrufen. Ein Versandfehler verhindert niemals das weitere Nachholen. */
    public function send(): int
    {
        $pdo = DB::getInstance();
        $events = $this->repository->events();
        if ($events === []) {
            $this->repository->clearIfResolved();
            return 0;
        }
        $now = $this->clock->now();
        if (!$this->repository->warningActive() && !self::warning($events, $now)) {
            return 0;
        }
        $pdo->prepare('UPDATE outbox_worker_state SET warning_since = COALESCE(warning_since, FROM_UNIXTIME(?)) WHERE id = 1')
            ->execute([$now]);
        $sent = 0;
        foreach ($pdo->query("SELECT public_user_id, email FROM accounts WHERE status = 'active' AND email IS NOT NULL") as $recipient) {
            if (!(new ActorPermissions($recipient['public_user_id']))->can(PermissionCatalog::OPERATIONS_VIEW)
                || !filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            // Vor dem externen Versand reservieren: Prozessabbrueche erzeugen keine Mailschleife.
            $pdo->prepare('INSERT IGNORE INTO outbox_digest_deliveries (account_id, next_send_at) VALUES (?, FROM_UNIXTIME(?))')
                ->execute([$recipient['public_user_id'], $now]);
            $claim = $pdo->prepare('UPDATE outbox_digest_deliveries SET next_send_at = FROM_UNIXTIME(?)
                WHERE account_id = ? AND next_send_at <= FROM_UNIXTIME(?)');
            $claim->execute([$now + 3600, $recipient['public_user_id'], $now]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $lines = [
                'Der Abgleich mit dem Anmeldedienst ist weiterhin offen.',
                'Schulinstanz: ' . Config::getString('OUTBOX_INSTANCE_NAME', 'TeacherOS'),
                'Nicht behobene Ereignisse: ' . count($events),
                '',
            ];
            foreach ($events as $event) {
                $lines[] = '- ' . self::label($event['operation']) . ': '
                    . ((bool) $event['paused'] ? 'automatisch pausiert' : 'erneuter Versuch geplant')
                    . ($event['rejection_code'] === null ? '' : ' (' . self::safeCode($event['rejection_code']) . ')');
            }
            $lines[] = '';
            $lines[] = 'Betriebshinweise: ' . Config::getString('OUTBOX_NOTICE_URL');
            $messageId = '<teacheros-outbox-' . hash('sha256', $recipient['public_user_id'] . ':' . $now) . '@teacheros.invalid>';
            try {
                $this->transport->send($recipient['email'], 'TeacherOS: Abgleich mit Anmeldedienst offen', implode("\n", $lines), $messageId);
                $pdo->prepare('UPDATE outbox_digest_deliveries SET last_sent_at = FROM_UNIXTIME(?), last_error = NULL WHERE account_id = ?')
                    ->execute([$now, $recipient['public_user_id']]);
                $sent++;
            } catch (\Throwable) {
                $pdo->prepare("UPDATE outbox_digest_deliveries SET last_error = 'mail_delivery_failed' WHERE account_id = ?")
                    ->execute([$recipient['public_user_id']]);
            }
        }
        return $sent;
    }

    public static function warning(array $events, int $now): bool
    {
        foreach ($events as $event) {
            if ($event['first_failed_at'] !== null && (int) $event['first_failed_at'] + RetryPolicy::WARNING_AFTER <= $now) {
                return true;
            }
        }
        return false;
    }

    public static function label(string $operation): string
    {
        return match ($operation) {
            'disable_login' => 'Deaktivierung',
            'revoke_sessions' => 'Sitzungswiderruf',
            'reset_totp' => 'TOTP-Zurücksetzung',
            'mfa_requirement' => 'MFA-Pflicht',
            default => 'Abgleich',
        };
    }

    public static function safeCode(string $code): string
    {
        return preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : 'auth_rejected';
    }
}
