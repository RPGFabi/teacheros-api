<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

/** Sekunden seit Unix-Epoche; fest einstellbar fuer Tests, unabhaengig von der fachlichen Tagesuhr. */
final readonly class OutboxClock
{
    public function __construct(private ?int $fixed = null)
    {
    }

    public function now(): int
    {
        return $this->fixed ?? time();
    }
}
