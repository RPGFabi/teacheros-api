<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Extension\LinkGuardRegistry;

/** Sammelt die {@see ItemLinkGuard}s (Muster {@see LinkGuardRegistry}). Ohne Anmeldung gilt ein Einzelstueck als unverknuepft. */
final class ItemLinkGuards extends LinkGuardRegistry
{
    public function register(ItemLinkGuard $guard): void
    {
        $this->add($guard);
    }

    protected function errorCode(): string
    {
        return 'item_linked';
    }

    protected function subject(): string
    {
        return 'Das Einzelstück';
    }

    protected function advice(): string
    {
        return 'Bitte stattdessen austragen.';
    }
}
