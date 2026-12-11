<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Routing\Request;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/** Suche und Seite einer Liste aus der Anfrage: `q` (jeder Begriff muss passen), `page`, `per_page` (wie bei den Schueler/innen). */
final class Page
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 200;

    /** @param list<string> $terms */
    private function __construct(
        public readonly array $terms,
        public readonly int $page,
        public readonly int $perPage,
    ) {
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function fromRequest(Request $request): self
    {
        $search = $request->getQuery('q', '');
        if (!is_string($search)) {
            throw new CodedException('invalid_request', 400, 'Bitte den Suchtext als Text angeben (q).');
        }
        $terms = array_values(array_filter(preg_split('/[\p{Z}\p{Cc}]+/u', Text::clean($search)) ?: [], static fn (string $t): bool => $t !== ''));
        return new self(
            $terms,
            self::number($request->getQuery('page'), 1, 1_000_000, 'page', 1),
            self::number($request->getQuery('per_page'), 1, self::MAX_PER_PAGE, 'per_page', self::DEFAULT_PER_PAGE),
        );
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /** Ein Suchbegriff als LIKE-Muster, Sonderzeichen maskiert. */
    public static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_' . chr(92)) . '%';
    }

    private static function number(mixed $value, int $min, int $max, string $name, int $default): int
    {
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[0-9]{1,9}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new CodedException('invalid_request', 400, "Bitte {$name} als ganze Zahl von {$min} bis {$max} angeben.");
        }
        return (int) $value;
    }
}
