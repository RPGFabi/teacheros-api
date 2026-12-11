<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Ein Einzelstueck, das je ausgetragen oder zurueckgeholt wurde, wurde benutzt und bleibt erhalten (Ticket #86). */
final class ItemHistoryGuard implements ItemLinkGuard
{
    public function label(): string
    {
        return 'Austragen und Zurückholen';
    }

    public function isLinked(string $itemId): bool
    {
        $stmt = DB::getInstance()->prepare("SELECT 1 FROM `inventory_item_events` WHERE `item_id` = :id AND `kind` <> 'created' LIMIT 1");
        $stmt->execute(['id' => $itemId]);
        return $stmt->fetchColumn() !== false;
    }
}
