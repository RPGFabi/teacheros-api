<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/** Ein Einzelstueck, an dem je ein Schaden gemeldet wurde (auch ein reparierter), hat Historie und bleibt erhalten (Ticket #87). */
final class ItemDamageGuard implements ItemLinkGuard
{
    public function __construct(private readonly DamageRepository $repository = new DamageRepository())
    {
    }

    public function label(): string
    {
        return 'Schadensmeldungen';
    }

    public function isLinked(string $itemId): bool
    {
        return $this->repository->existsFor(Damage::SUBJECT_ITEM, $itemId);
    }
}
