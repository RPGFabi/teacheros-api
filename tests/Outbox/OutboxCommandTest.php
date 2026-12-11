<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Outbox;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;

final class OutboxCommandTest extends TestCase
{
    private HttpTestApp $app;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->pdo()->exec('UPDATE outbox_worker_state SET last_started_at = NULL,
            last_finished_at = NULL, last_error = NULL, warning_since = NULL');
    }

    public function testOeffentlicheCliMeldetFehlendenUndVeraltetenWorkerUndRegistriertErfolgreichenLauf(): void
    {
        $this->assertSame(4, $this->app->cli('bin/outbox.php', ['status'])['code']);
        // Keine offenen Auftraege: weder Auth-HTTP-Aufruf noch echte Mail.
        $run = $this->app->cli('bin/outbox.php', ['run', '--limit=1']);
        $this->assertSame(0, $run['code'], $run['err']);
        $this->assertSame(0, json_decode($run['out'], true, flags: JSON_THROW_ON_ERROR)['pending_events']);
        $this->assertSame(0, $this->app->cli('bin/outbox.php', ['status'])['code']);
        $this->app->pdo()->exec('UPDATE outbox_worker_state SET last_finished_at = DATE_SUB(NOW(), INTERVAL 6 MINUTE)');
        $this->assertSame(4, $this->app->cli('bin/outbox.php', ['status'])['code']);
        $this->app->pdo()->exec("UPDATE outbox_worker_state SET last_finished_at = NOW(), last_error = 'worker_failed'");
        $this->assertSame(4, $this->app->cli('bin/outbox.php', ['status'])['code']);
    }

    public function testStatusMeldetFehlgeschlageneWarnzustellungOhneMailZuVersenden(): void
    {
        $id = '11111111-1111-4111-8111-111111111111';
        $this->app->createAccount($id, 'active');
        $this->app->addOpenCall($id, 'revoke_sessions');
        $this->app->pdo()->exec('UPDATE outbox_worker_state SET last_finished_at = NOW()');
        $this->app->pdo()->prepare("INSERT INTO outbox_digest_deliveries (account_id, next_send_at, last_error)
            VALUES (?, NOW(), 'mail_delivery_failed')")->execute([$id]);
        $result = $this->app->cli('bin/outbox.php', ['status']);
        $this->assertSame(4, $result['code'], $result['err']);
        $this->assertTrue(json_decode($result['out'], true, flags: JSON_THROW_ON_ERROR)['mail_delivery_failed']);
    }

    public function testOeffentlicheCliLehntFalscheArgumenteUndFehlendesInstanzverzeichnisAb(): void
    {
        foreach ([['unexpected'], ['run', '--limit=1001'], ['run', '--seed=2'],
            ['run', '--env-dir=' . sys_get_temp_dir() . '/teacheros_missing_' . bin2hex(random_bytes(6))]] as $arguments) {
            $result = $this->app->cli('bin/outbox.php', $arguments);
            $this->assertSame(2, $result['code'], $result['err']);
        }
    }
}
