<?php

declare(strict_types=1);

use Hoelzle\Core\Setup\SetupRunner;
use Hoelzle\Core\Setup\SetupRunnerConfig;
use TeacherOS\Shared\Outbox\CommandOptions;
use TeacherOS\Shared\Outbox\CronSchedule;
use TeacherOS\Shared\Outbox\LocalMailTransport;
use TeacherOS\Shared\Outbox\OutboxWorker;

require_once dirname(__DIR__) . '/vendor/autoload.php';

try {
    $options = CommandOptions::parse(array_slice($argv, 1), ['setup', 'update', 'remove'], ['env-dir']);
    $directory = realpath($options->values['env-dir'] ?? '');
    if (!isset($options->values['env-dir']) || $directory === false || !is_file($directory . '/.env')) {
        throw new \InvalidArgumentException('Ein eigenes Instanzverzeichnis mit .env ist erforderlich.');
    }
    if (PHP_OS_FAMILY === 'Windows') {
        throw new \RuntimeException('Die automatische Provisionierung benoetigt einen POSIX-Host mit cron und lokalem Maildienst.');
    }
    $schedule = new CronSchedule();
    if ($options->action === 'remove') {
        $schedule->remove($directory);
        echo "Outbox-Zeitplan entfernt. Instanzdateien und Datenbank bleiben fuer den separaten Abbau erhalten.\n";
        exit(0);
    }
    $options->initialize(dirname(__DIR__));
    LocalMailTransport::checkConfiguration();
    $runner = new SetupRunner(new SetupRunnerConfig(
        setupDir: dirname(__DIR__) . '/setup', logFile: $directory . '/setup.log',
        allowedModes: ['migrate'], defaultMode: 'migrate', ensureDatabase: true,
    ));
    if ($runner->run(['provision-instance.php', '--mode=migrate']) !== 0) {
        throw new \RuntimeException('Die Migration ist fehlgeschlagen.');
    }
    $schedule->install(dirname(__DIR__), $directory, PHP_BINARY);
    // Ein erster Lauf prueft DB, Konfiguration und Mechanismus, ohne auf den naechsten Cron-Takt zu warten.
    (new OutboxWorker())->run();
    echo "Instanz migriert und minuetlicher Outbox-Zeitplan eingerichtet.\n";
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, "Aufruf: php bin/provision-instance.php setup|update|remove --env-dir=<Instanzverzeichnis>\n{$e->getMessage()}\n");
    exit(2);
} catch (\Throwable $e) {
    error_log('Instance provisioning: ' . get_class($e) . ' at ' . $e->getFile() . ':' . $e->getLine());
    fwrite(STDERR, "Die Instanz-Provisionierung ist unvollstaendig. Konfiguration, Migrationen, crontab und lokalen Maildienst pruefen.\n");
    exit(1);
}
