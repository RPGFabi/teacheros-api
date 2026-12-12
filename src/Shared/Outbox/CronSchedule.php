<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

/** Idempotenter API-Provisionierungsschritt. Kein Zugriff auf zentrale Dienste, keine Secrets in der crontab. */
final readonly class CronSchedule
{
    public function __construct(private array $command = ['crontab'])
    {
    }

    public static function marker(string $directory): string
    {
        return '# teacheros-outbox-' . substr(hash('sha256', $directory), 0, 24);
    }

    public static function line(string $root, string $directory, string $php): string
    {
        foreach ([$root, $directory, $php] as $path) {
            if ($path === '' || preg_match('/[\r\n\x00]/', $path)) {
                throw new \InvalidArgumentException('Ungueltiger Cron-Pfad.');
            }
        }
        $quote = static fn (string $value): string => "'" . str_replace("'", "'\\''", $value) . "'";
        $line = '* * * * * /usr/bin/env -i ' . $quote($php) . ' ' . $quote($root . '/bin/outbox.php')
            . ' run --env-dir=' . $quote($directory) . ' >> ' . $quote($directory . '/outbox-cron.log') . ' 2>&1 ';
        // Cron wertet Prozentzeichen auch innerhalb von Shell-Anfuehrungszeichen aus.
        return str_replace('%', '\\%', $line) . self::marker($directory);
    }

    public function install(string $root, string $directory, string $php): void
    {
        $this->write($directory, self::line($root, $directory, $php));
    }

    public function remove(string $directory): void
    {
        $this->write($directory, null);
    }

    private function write(string $directory, ?string $line): void
    {
        [$exit, $existing, $error] = $this->process(['-l']);
        if ($exit !== 0 && !($exit === 1 && $existing === '' && str_contains(strtolower($error), 'no crontab'))) {
            throw new \RuntimeException('Die vorhandene crontab konnte nicht gelesen werden.');
        }
        $lines = array_values(array_filter(preg_split('/\r?\n/', $existing) ?: [],
            static fn (string $value): bool => $value !== '' && !str_ends_with(trim($value), self::marker($directory))));
        if ($line !== null) {
            $lines[] = $line;
        }
        [$exit] = $this->process(['-'], $lines === [] ? '' : implode("\n", $lines) . "\n");
        if ($exit !== 0) {
            throw new \RuntimeException('Die crontab konnte nicht gespeichert werden.');
        }
    }

    private function process(array $arguments, string $input = ''): array
    {
        $process = proc_open([...$this->command, ...$arguments], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, null, array_merge(getenv(), ['LC_ALL' => 'C']));
        if (!is_resource($process)) {
            throw new \RuntimeException('crontab ist nicht verfuegbar.');
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out, $error];
    }
}
