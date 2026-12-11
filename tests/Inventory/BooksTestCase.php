<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use TeacherOS\Shared\Uuid;

/** Gemeinsamer Aufbau der Tests der Buecherverwaltung (Ticket #88): Buecherverwaltung, Buchtitel und Exemplare ueber die echten Endpunkte. */
abstract class BooksTestCase extends InventoryTestCase
{
    /** Legt die Buecherverwaltung an (Art `books`), Verantwortliche ist RESP. @return string die Kennung des Bereichs */
    protected function booksArea(array $settings = []): string
    {
        return $this->area('Bücherverwaltung', [self::RESP], ['kind' => 'books'] + $settings);
    }

    /** Legt einen Buchtitel an (als RESP). @return string die Kennung */
    protected function title(string $title, ?string $isbn = null): string
    {
        $r = $this->post('/books/titles', ['title' => $title] + ($isbn === null ? [] : ['isbn' => $isbn]), self::RESP);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['title']['id'];
    }

    /**
     * Erzeugt Exemplare auf einmal (als RESP).
     *
     * @return list<array<string,mixed>>
     */
    protected function copies(string $titleId, int $quantity, ?string $requestId = null): array
    {
        $r = $this->post("/books/titles/{$titleId}/copies", ['quantity' => $quantity, 'request_id' => $requestId ?? Uuid::v4()], self::RESP);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['copies'];
    }
}
