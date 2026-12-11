<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Die Buecherverwaltung finden und das Konto dort pruefen (Ticket #88): es gibt hoechstens einen Bereich der Art `books`
 * (GLOSSARY.md: Buecherverwaltung), alle Buchtitel und Exemplare liegen dort. Wer ihn nicht sehen darf, bekommt dieselbe Antwort wie
 * ohne Buecherverwaltung (404), auch beim Schreiben. Die Art eines Bereichs aendert sich nie, die Pruefung darf deshalb vor der
 * Transaktion laufen.
 */
final class BookAreas
{
    public function __construct(private readonly AreaAccess $access = new AreaAccess())
    {
    }

    /** Die Kennung der Buecherverwaltung oder null. */
    public function id(): ?string
    {
        $id = DB::getInstance()->query("SELECT `id` FROM `inventory_areas` WHERE `kind` = 'books'")->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /**
     * Prueft die Aktion in der Buecherverwaltung und liefert deren Kennung.
     *
     * @param CodedException|null $notFound Antwort ohne Buecherverwaltung oder ohne Sicht darauf (Vorgabe `books_area_not_found`)
     * @throws CodedException 404 oder `forbidden` (403)
     */
    public function authorize(string $accountId, string $action, ?CodedException $notFound = null): string
    {
        $notFound ??= self::notFound();
        $id = $this->id() ?? throw $notFound;
        $this->access->authorize($accountId, $action, $id, $notFound);
        return $id;
    }

    /** Die Kennung der Buecherverwaltung, wenn das Konto sie sieht, sonst null (fuer Listen). */
    public function visibleId(string $accountId): ?string
    {
        $id = $this->id();
        return $id !== null && $this->access->can($accountId, InventoryAccessPolicy::VIEW, $id) ? $id : null;
    }

    public static function notFound(): CodedException
    {
        return new CodedException('books_area_not_found', 404, 'Es gibt keine Bücherverwaltung oder Sie dürfen sie nicht sehen.');
    }
}
