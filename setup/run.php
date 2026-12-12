<?php

declare(strict_types=1);

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Setup\SetupRunner;
use Hoelzle\Core\Setup\SetupRunnerConfig;

require_once dirname(__DIR__) . '/vendor/autoload.php';

Application::initialize(dirname(__DIR__));
Config::load();

// Seed-Voraussetzungen vor ensureDatabase und vor dem ersten Schreibzugriff pruefen.
$mode = 'migrate';
foreach ($argv ?? [] as $argument) {
    if (str_starts_with($argument, '--mode=')) {
        $mode = substr($argument, 7);
    }
}
if ($mode === 'seed') {
    try {
        \TeacherOS\Development\TestDataGuard::assertEnabled();
        \TeacherOS\Development\TestDataAccounts::password();
    } catch (\TeacherOS\Shared\Exceptions\CodedException $e) {
        fwrite(STDERR, "Abgelehnt ({$e->errorCode}): {$e->getMessage()}\n");
        exit(3);
    }
}

$runner = new SetupRunner(new SetupRunnerConfig(
    setupDir: __DIR__,
    logFile: dirname(__DIR__) . '/debug/setup.log',
    allowedModes: ['migrate', 'seed'],
    defaultMode: 'migrate',
    ensureDatabase: true,
));

exit($runner->run($argv ?? []));
