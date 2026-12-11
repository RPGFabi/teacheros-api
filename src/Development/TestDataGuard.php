<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Hoelzle\Core\Config\Config;
use TeacherOS\Shared\Exceptions\CodedException;

final class TestDataGuard
{
    /** Vor jedem Datenbank- oder Auth-Zugriff pruefen, auch bei --reset. */
    public static function assertEnabled(): void
    {
        if (Config::getString('TEST_DATA_GENERATOR_ENABLED') !== 'true'
            || !in_array(Config::getString('APP_ENV'), ['local', 'development', 'dev', 'test'], true)) {
            throw new CodedException('test_data_disabled', 403, 'Der Testdaten-Generator braucht TEST_DATA_GENERATOR_ENABLED=true und eine Entwicklungs- oder Testinstanz (APP_ENV=local/development/dev/test).');
        }
    }
}
