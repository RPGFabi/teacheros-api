<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

final class RetryPolicy
{
    public const WARNING_AFTER = 3600;

    public static function delay(int $failures): int
    {
        return min(3600, 60 * (2 ** min(6, max(0, $failures - 1))));
    }
}
