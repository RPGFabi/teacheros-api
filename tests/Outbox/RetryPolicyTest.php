<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Outbox;

use PHPUnit\Framework\TestCase;
use TeacherOS\Shared\Outbox\CommandOptions;
use TeacherOS\Shared\Outbox\CronSchedule;
use TeacherOS\Shared\Outbox\RetryPolicy;

final class RetryPolicyTest extends TestCase
{
    public function testWiederholungsabstandWaechstUndBleibtAuchNachVielenFehlernBeiHoechstensEinerStunde(): void
    {
        $this->assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600], array_map(RetryPolicy::delay(...), range(1, 8)));
        $this->assertSame(3600, RetryPolicy::delay(PHP_INT_MAX));
        $this->assertSame(3600, RetryPolicy::WARNING_AFTER);
    }

    public function testCliLehntUnbekannteDoppelteOptionenUndUnbegrenzteLaeufeAb(): void
    {
        foreach ([['run', '--other=x'], ['run', '--limit=1', '--limit=2'], ['run', '--limit=0'], ['run', '--limit=1001']] as $arguments) {
            try {
                CommandOptions::parse($arguments, ['run', 'status'], ['limit'])->limit();
                $this->fail('Ungueltige Argumente wurden angenommen.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCronIstInstanzbezogenIdempotentUndAktualisiertDieReleaseVersionOhneFremdeJobsZuLoeschen(): void
    {
        $file = sys_get_temp_dir() . '/teacheros_crontab_' . bin2hex(random_bytes(6));
        file_put_contents($file, "0 2 * * * anderer-job\n");
        try {
            $schedule = new CronSchedule([PHP_BINARY, dirname(__DIR__) . '/Support/outbox-crontab.php', $file]);
            $schedule->install('/release/v1', "/instanzen/fiktiv 'schule%1", '/usr/bin/php');
            $schedule->install('/release/v2', "/instanzen/fiktiv 'schule%1", '/usr/bin/php');
            $text = file_get_contents($file);
            $this->assertSame(1, substr_count($text, '# teacheros-outbox-'));
            $this->assertStringContainsString('anderer-job', $text);
            $this->assertStringContainsString('/release/v2/bin/outbox.php', $text);
            $this->assertStringNotContainsString('/release/v1', $text);
            $this->assertStringContainsString('/usr/bin/env -i', $text);
            $this->assertStringContainsString('\\%', $text);
            $schedule->remove("/instanzen/fiktiv 'schule%1");
            $this->assertSame("0 2 * * * anderer-job\n", file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    public function testCronPfadeKoennenKeineZusaetzlichenZeilenEinschleusen(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CronSchedule::line('/api', "/school\n* * * * * bad", '/usr/bin/php');
    }
}
