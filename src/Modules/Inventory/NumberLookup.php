<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Nummer oder Strichcode nachschlagen (Ticket #86): welches Einzelstueck (spaeter: Exemplar) traegt diese Nummer. Kein Zugriff auf
 * den Bereich, unbekannte Nummer, fremder Strichcode ohne Traeger und geloeschtes Einzelstueck antworten gleich mit 404, so ist der
 * Scan keine Suche nach Objekten fremder Bereiche.
 */
final class NumberLookup
{
    public function __construct(private readonly NumberResolvers $resolvers)
    {
    }

    /**
     * @return array{number:string,kind:string}&array<string,mixed> die Nummer, die Art und unter dem Namen der Art die Antwort des Traegers
     * @throws CodedException `number_not_found` (404)
     */
    public function find(string $accountId, mixed $number): array
    {
        $number = is_string($number) ? Text::clean($number) : '';
        $stmt = DB::getInstance()->prepare('SELECT `number`, `kind`, `owner_id` FROM `inventory_numbers` WHERE `number` = :number');
        $stmt->execute(['number' => $number]);
        $row = $number === '' ? false : $stmt->fetch(\PDO::FETCH_ASSOC);
        $resolver = $row === false || $row['owner_id'] === null ? null : $this->resolvers->forKind($row['kind']);
        $found = $resolver?->resolve($accountId, $row['owner_id']);
        if ($found === null) {
            throw new CodedException('number_not_found', 404, 'Zu dieser Nummer gibt es nichts.');
        }
        return ['number' => $row['number'], 'kind' => $row['kind'], $row['kind'] => $found];
    }
}
