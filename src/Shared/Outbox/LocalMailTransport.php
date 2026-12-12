<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

use Hoelzle\Core\Config\Config;

/** Unabhaengig vom Auth-HTTP-Dienst: Uebergabe an den lokalen, betrieblich konfigurierten Maildienst. */
final class LocalMailTransport implements MailTransport
{
    public static function checkConfiguration(): void
    {
        $from = Config::getString('OUTBOX_MAIL_FROM');
        $url = Config::getString('OUTBOX_NOTICE_URL');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from)
            || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || preg_match('/[\r\n]/', $url) || !function_exists('mail')) {
            throw new \RuntimeException('outbox_mail_configuration');
        }
    }

    public function send(string $to, string $subject, string $body, string $messageId): void
    {
        self::checkConfiguration();
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            throw new \RuntimeException('outbox_mail_recipient');
        }
        if (!@mail($to, $subject, $body, [
            'From' => Config::getString('OUTBOX_MAIL_FROM'),
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Auto-Submitted' => 'auto-generated',
            'Message-ID' => $messageId,
        ])) {
            throw new \RuntimeException('outbox_mail_delivery');
        }
    }
}
