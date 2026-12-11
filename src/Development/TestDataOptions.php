<?php

declare(strict_types=1);

namespace TeacherOS\Development;

/** Unbekannte, doppelte und unvollstaendige Optionen sind Fehler. */
final readonly class TestDataOptions
{
    public const USAGE = 'Aufruf: php bin/generate-test-data.php --seed=<0..2147483647> [--reset]';

    private function __construct(public int $seed, public bool $reset)
    {
    }

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $seed = null;
        $reset = false;
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--reset' && !$reset) {
                $reset = true;
                continue;
            }
            if ($seed === null && ($argument === '--seed' || str_starts_with($argument, '--seed='))) {
                $value = $argument === '--seed' ? array_shift($arguments) : substr($argument, 7);
                if (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) === 1 && (int) $value <= 2147483647) {
                    $seed = (int) $value;
                    continue;
                }
            }
            throw new \InvalidArgumentException(self::USAGE);
        }
        return new self($seed ?? throw new \InvalidArgumentException(self::USAGE), $reset);
    }
}
