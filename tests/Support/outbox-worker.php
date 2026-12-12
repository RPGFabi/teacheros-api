<?php

declare(strict_types=1);

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;
use TeacherOS\Shared\Outbox\MailTransport;
use TeacherOS\Shared\Outbox\OutboxClock;
use TeacherOS\Shared\Outbox\OutboxDigest;
use TeacherOS\Shared\Outbox\OutboxWorker;
use TeacherOS\Shared\Security\MfaRequirementSync;
use TeacherOS\Shared\Security\OpenCalls;
use TeacherOS\Shared\Security\TokenBlockingCall;
use TeacherOS\Shared\Security\Account;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\Exceptions\CodedException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
Application::initialize(dirname(__DIR__, 2));
Config::load();
if (Config::getString('APP_ENV') !== 'test') {
    exit(2);
}
$clock = new OutboxClock((int) getenv('TEST_OUTBOX_NOW'));
$transport = new class implements MailTransport {
    public function send(string $to, string $subject, string $body, string $messageId): void
    {
        if (getenv('TEST_OUTBOX_MAIL_FAIL') === '1') {
            throw new \RuntimeException('simulierter Mailausfall');
        }
        file_put_contents((string) getenv('TEST_OUTBOX_MAILBOX'),
            json_encode(compact('to', 'subject', 'body', 'messageId'), JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
};
$handlers = null;
if (getenv('TEST_OUTBOX_CRASH') === '1') {
    $handlers = [new class implements TokenBlockingCall {
        public function operation(): string { return 'revoke_sessions'; }
        public function isObsolete(Account $account): bool { return false; }
        public function execute(Account $account, AuthServiceClient $client): void
        {
            $client->revokeSessions($account->publicUserId);
            exit(27); // Nach remote Erfolg, vor dem lokalen Commit. PDO rollt beim Prozessende zurueck.
        }
    }];
}
try {
    $result = (new OutboxWorker(
        calls: new OpenCalls(handlers: $handlers, clock: $clock),
        mfa: new MfaRequirementSync(clock: $clock),
        digest: new OutboxDigest($transport, $clock),
        clock: $clock,
    ))->run();
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (CodedException $e) {
    fwrite(STDERR, $e->errorCode);
    exit($e->errorCode === 'outbox_busy' ? 3 : 1);
}
