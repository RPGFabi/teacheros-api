<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;

/**
 * Der gemeinsame Schritt beim Austragen eines Einzelstuecks (GLOSSARY.md: Austragen): als ausgetragen markieren, das Ereignis in
 * der Historie und der Eintrag im Audit. Die Pruefungen vorher (schon ausgetragen, Haken der anderen Module) und die Transaktion
 * mit der Sperre auf dem Einzelstueck gehoeren dem Aufrufer: {@see Items::discard()} und, bei einem verlorenen Buch,
 * {@see Loans::lose()}.
 */
final class ItemDiscard
{
    public function __construct(
        private readonly ItemRepository $items = new ItemRepository(),
        private readonly AuditLog $audit = new AuditLog(),
    ) {
    }

    /** Muss in der Transaktion laufen, in der das Einzelstueck gesperrt ist. */
    public function apply(string $accountId, Item $item, string $day, string $reason): void
    {
        $this->items->setDiscarded($item->id, $day, $reason);
        $this->items->addEvent($item->id, 'discarded', $day, $reason, $accountId);
        $this->audit->record(Actor::account($accountId), AuditLog::INVENTORY_ITEM_DISCARDED, 'inventory_item', $item->id, ['area_id' => $item->areaId, 'number' => $item->number, 'day' => $day]);
    }
}
