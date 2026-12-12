<?php

declare(strict_types=1);

// Ersatz ausschliesslich an der Betriebssystemgrenze: eine eigene crontab-Datei des Tests, kein echter Zeitplan.
$file = $argv[1];
if (($argv[2] ?? '') === '-l') {
    if (!is_file($file)) {
        fwrite(STDERR, 'no crontab for test');
        exit(1);
    }
    echo file_get_contents($file);
} elseif (($argv[2] ?? '') === '-') {
    file_put_contents($file, stream_get_contents(STDIN));
} else {
    exit(2);
}
