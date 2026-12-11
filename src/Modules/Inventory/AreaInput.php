<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Pruefung der Eingaben eines Inventarbereichs (Ticket #86): Name 1 bis 60 Zeichen ({@see InventoryText}), Art, Sichtbarkeit und
 * Entnahmerecht aus den festen Werten ({@see Area}), Konto-Listen als Liste eindeutiger Kennungen.
 */
final class AreaInput
{
    public const MAX_NAME_LENGTH = 60;

    /** @throws CodedException `invalid_request` (400) */
    public static function kind(mixed $value): string
    {
        $value ??= Area::KIND_GENERAL;
        if (!in_array($value, [Area::KIND_GENERAL, Area::KIND_BOOKS], true)) {
            throw new CodedException('invalid_request', 400, 'Bitte die Art des Bereichs als general oder books angeben (kind).');
        }
        return $value;
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function scope(mixed $value, string $default, string $what): string
    {
        $value ??= $default;
        if (!in_array($value, Area::scopes(), true)) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} als teachers, selected oder managers angeben.");
        }
        return $value;
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function assertFits(string $visibility, string $withdrawal): void
    {
        if (!Area::withdrawalFits($visibility, $withdrawal)) {
            throw new CodedException('invalid_request', 400, 'Wer entnehmen darf, muss den Bereich auch sehen dürfen: Das Entnahmerecht darf nicht weiter gefasst sein als die Sichtbarkeit.');
        }
    }

    /**
     * Eine Liste eindeutiger Konto-Kennungen (hoechstens $max), ohne Reihenfolge.
     *
     * @return list<string>
     * @throws CodedException `invalid_request` (400)
     */
    public static function accountIds(mixed $value, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            throw new CodedException('invalid_request', 400, "Bitte eine Liste mit höchstens {$max} Konto-Kennungen angeben (account_ids).");
        }
        foreach ($value as $id) {
            if (!is_string($id) || strlen($id) !== 36) {
                throw new CodedException('invalid_request', 400, 'Bitte nur gültige Konto-Kennungen angeben (account_ids).');
            }
        }
        return array_values(array_unique($value));
    }
}
