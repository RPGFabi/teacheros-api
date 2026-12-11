<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Extension\GuardRegistry;

/** Sammelt die {@see ItemDiscardGuard}s (Muster {@see GuardRegistry}). Ohne Anmeldung darf jedes Einzelstueck ausgetragen werden. */
final class ItemDiscardGuards extends GuardRegistry
{
    public function register(ItemDiscardGuard $guard): void
    {
        $this->add($guard);
    }

    /** @throws CodedException 409 des ersten Waechters, der das Austragen verbietet */
    public function assertDiscardable(string $itemId): void
    {
        foreach ($this->guards() as $guard) {
            if ($guard instanceof ItemDiscardGuard) {
                $guard->assertDiscardable($itemId);
            }
        }
    }
}
