<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Loest eine Nummer zu ihrem Traeger auf (Nummernscan, Ticket #86). Jede Art von Traeger (`item`, in Stufe 3 `copy`) meldet sich
 * bei {@see NumberResolvers} an. Die Umsetzung prueft selbst, ob das Konto den Bereich des Traegers sehen darf, und liefert sonst
 * `null`: der Scan gibt so nicht preis, ob es die Nummer gibt.
 */
interface NumberResolver
{
    /** Die Art des Traegers, wie sie in `inventory_numbers.kind` steht. */
    public function kind(): string;

    /**
     * Die Antwort zum Traeger (wird unter dem Namen der Art ausgegeben) oder null, wenn es ihn nicht gibt oder das Konto den Bereich
     * nicht sehen darf.
     *
     * @return array<string,mixed>|null
     */
    public function resolve(string $accountId, string $ownerId): ?array;
}
