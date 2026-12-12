<?php

declare(strict_types=1);

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Outbox\CommandOptions;
use TeacherOS\Shared\Outbox\OutboxRepository;
use TeacherOS\Shared\Outbox\OutboxWorker;

require_once dirname(__DIR__) . '/vendor/autoload.php';

try {
    $options = CommandOptions::parse(array_slice($argv, 1), ['run', 'status'], ['env-dir', 'limit']);
    $limit = $options->limit();
    $options->initialize(dirname(__DIR__));
    if ($options->action === 'status') {
        $repository = new OutboxRepository();
        $state = $repository->workerState();
        $stale = $state['last_finished_at'] === null || (int) $state['last_finished_at'] < time() - 300;
        $pending = count($repository->events());
        $mailFailed = $pending > 0 && $repository->mailDeliveryFailed();
        echo json_encode(['worker' => $state, 'stale' => $stale, 'pending_events' => $pending,
            'mail_delivery_failed' => $mailFailed], JSON_THROW_ON_ERROR) . "\n";
        exit($stale || $state['last_error'] !== null || $mailFailed ? 4 : 0);
    }
    echo json_encode((new OutboxWorker())->run($limit), JSON_THROW_ON_ERROR) . "\n";
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, "Aufruf: php bin/outbox.php run|status [--env-dir=<Instanzverzeichnis>] [--limit=100]\n{$e->getMessage()}\n");
    exit(2);
} catch (CodedException $e) {
    fwrite(STDERR, "Abgleich ({$e->errorCode}): {$e->getMessage()}\n");
    exit($e->errorCode === 'outbox_busy' ? 3 : 1);
} catch (\Throwable $e) {
    error_log('Outbox: ' . get_class($e) . ' at ' . $e->getFile() . ':' . $e->getLine());
    fwrite(STDERR, "Fehler (outbox_failed): Instanzkonfiguration, Migrationen und Betriebslog pruefen.\n");
    exit(1);
}
