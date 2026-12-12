<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Development;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TestDataCommandSafetyTest extends TestCase
{
    #[DataProvider('disabledConfigurations')]
    public function testSperreGreiftVorDatenbankUndAnmeldedienstAuchMitReset(string $environment, string $enabled): void
    {
        foreach ([['--seed=22'], ['--seed=22', '--reset']] as $arguments) {
            $result = $this->command($arguments, ['APP_ENV' => $environment, 'TEST_DATA_GENERATOR_ENABLED' => $enabled]);
            $this->assertSame(3, $result['code'], $result['err']);
            $this->assertStringContainsString('test_data_disabled', $result['err']);
            $this->assertSame('', $result['out']);
        }
    }

    #[DataProvider('allowedEnvironments')]
    public function testEntwicklungsUndTestumgebungenSindMitExplizitemSchalterFreigegeben(string $environment): void
    {
        $result = $this->command(['--seed=22'], ['APP_ENV' => $environment, 'TEST_DATA_GENERATOR_ENABLED' => 'true']);
        $this->assertSame(1, $result['code'], $result['err']); // Erst die absichtlich unerreichbare DB stoppt den Lauf.
        $this->assertStringContainsString('test_data_failed', $result['err']);
        $this->assertStringNotContainsString('test_data_disabled', $result['err']);
    }

    public static function allowedEnvironments(): iterable
    {
        foreach (['local', 'dev', 'development', 'test'] as $environment) {
            yield [$environment];
        }
    }

    public static function disabledConfigurations(): iterable
    {
        foreach (['local', 'dev', 'development', 'test'] as $environment) {
            foreach (['', 'false', '1', 'yes', 'TRUE', 'unexpected'] as $enabled) {
                yield "$environment/$enabled" => [$environment, $enabled];
            }
        }
        foreach (['prod', 'production', 'staging', '', 'unknown', 'TEST'] as $environment) {
            yield "$environment/true" => [$environment, 'true'];
        }
    }

    public function testFalscherAufrufHatExitZweiUndStartetKeineDienste(): void
    {
        $result = $this->command(['--seed=22', '--resett'], ['APP_ENV' => 'test', 'TEST_DATA_GENERATOR_ENABLED' => 'true']);
        $this->assertSame(2, $result['code']);
        $this->assertStringContainsString('--seed', $result['err']);
    }

    public function testSetupPrueftUmgebungUndPasswortVorJedemDienstzugriff(): void
    {
        foreach ([['production', 'true', 'Synthetic-Test-Password-140!'], ['dev', 'false', 'Synthetic-Test-Password-140!'], ['dev', 'true', '']] as [$environment, $enabled, $password]) {
            $result = $this->command(['--mode=seed'], ['APP_ENV' => $environment, 'TEST_DATA_GENERATOR_ENABLED' => $enabled, 'TEST_DATA_PASSWORD' => $password], 'setup/run.php');
            $this->assertSame(3, $result['code'], $result['out'] . $result['err']);
            $this->assertStringContainsString($password === '' ? 'test_data_password_missing' : 'test_data_disabled', $result['err']);
            $this->assertSame('', $result['out']);
        }
    }

    /** @return array{code:int,out:string,err:string} */
    private function command(array $arguments, array $env, string $entry = 'bin/generate-test-data.php'): array
    {
        $root = dirname(__DIR__, 2);
        // Unerreichbare Dienste: selbst die Fehlersperren duerfen keine Verbindung versuchen.
        $process = proc_open([PHP_BINARY, $root . '/tests/Support/test-data-command.php', ...$arguments], [
            1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, $root, array_merge(getenv(), [
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_NAME' => 'unreachable', 'DB_USER' => 'unreachable',
            'DB_PASSWORD' => 'unreachable', 'AUTH_SERVICE_URL' => 'http://127.0.0.1:1', 'LOG_LEVEL' => 'off',
            'TEST_DATA_PASSWORD' => 'Synthetic-Test-Password-140!',
        ], $env, ['TEST_DATA_COMMAND_ENTRY' => $entry, 'TEST_DATA_COMMAND_ENV' => json_encode($env, JSON_THROW_ON_ERROR)]));
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
    }
}
