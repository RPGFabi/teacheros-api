<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

interface MailTransport
{
    public function send(string $to, string $subject, string $body, string $messageId): void;
}
