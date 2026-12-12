<?php

declare(strict_types=1);

// Windows entfernt leere Werte aus proc_open-Umgebungen. Explizit leere Testwerte
// auch in $_ENV setzen, damit die lokale .env sie nicht unbemerkt ersetzt.
$overrides = json_decode(getenv('TEST_DATA_COMMAND_ENV') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
foreach ($overrides as $key => $value) {
    $_ENV[$key] = $value;
}
$entry = getenv('TEST_DATA_COMMAND_ENTRY') ?: 'bin/generate-test-data.php';
if (!in_array($entry, ['bin/generate-test-data.php', 'setup/run.php'], true)) {
    throw new \InvalidArgumentException('Unbekannter Test-Einstieg.');
}
$argv[0] = dirname(__DIR__, 2) . '/' . $entry;
$_SERVER['argv'] = $argv;
require $argv[0];
