<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

/**
 * Buchtitel der Buecherverwaltung (Ticket #88, GLOSSARY.md: Buchtitel; Source of Truth 17.17 Nr. 8) ueber HTTP:
 * /api/inventory/books/titles. Buchtitel gibt es nur im einen Bereich der Art `books`; wer ihn nicht sehen darf, bekommt 404.
 */
final class InventoryBookTitlesTest extends BooksTestCase
{
    public function testBuchtitelLegtAnWerDieBuecherverwaltungVerantwortet(): void
    {
        $books = $this->booksArea();

        $r = $this->post('/books/titles', ['title' => 'Mathe 7', 'isbn' => '978-3-16-148410-0'], self::RESP);

        $this->assertSame(201, $r['status'], $r['body']);
        $title = $r['json']['title'];
        $this->assertSame('Mathe 7', $title['title']);
        $this->assertSame('9783161484100', $title['isbn'], 'die ISBN steht ohne Trennzeichen da');
        $this->assertSame($books, $title['area']['id']);
        $this->assertSame(['total' => 0, 'present' => 0, 'discarded' => 0], $title['copies']);
    }

    public function testEineIsbn10WirdAlsIsbn13Gespeichert(): void
    {
        $this->booksArea();

        $r = $this->post('/books/titles', ['title' => 'Mathe 7', 'isbn' => '0306406152'], self::RESP);

        $this->assertSame('9780306406157', $r['json']['title']['isbn']);
    }

    public function testDieIsbnIstOptional(): void
    {
        $this->booksArea();

        $r = $this->post('/books/titles', ['title' => 'Deutsch 5'], self::RESP);

        $this->assertSame(201, $r['status']);
        $this->assertNull($r['json']['title']['isbn']);
    }

    public function testUngueltigeEingabenSind400(): void
    {
        $this->booksArea();

        foreach ([['title' => ''], ['title' => str_repeat('x', 121)], ['title' => 'A', 'isbn' => '9783161484101'], ['title' => 'A', 'isbn' => 5]] as $body) {
            $r = $this->post('/books/titles', $body, self::RESP);
            $this->assertSame(400, $r['status'], json_encode($body));
            $this->assertSame('invalid_request', $r['json']['code']);
        }
    }

    public function testTitelUndIsbnSindEindeutig(): void
    {
        $this->booksArea();
        $this->post('/books/titles', ['title' => 'Mathe 7', 'isbn' => '9783161484100'], self::RESP);

        $sameName = $this->post('/books/titles', ['title' => 'mathe 7'], self::RESP);
        $sameIsbn = $this->post('/books/titles', ['title' => 'Mathe 8', 'isbn' => '978-3-16-148410-0'], self::RESP);

        $this->assertSame([409, 'book_title_taken'], [$sameName['status'], $sameName['json']['code']]);
        $this->assertSame([409, 'isbn_taken'], [$sameIsbn['status'], $sameIsbn['json']['code']]);
    }

    public function testNurVerantwortlichePflegenBuchtitel(): void
    {
        $this->booksArea();
        $id = $this->title('Mathe 7');

        foreach ([['/books/titles', ['title' => 'X']], ["/books/titles/{$id}/update", ['title' => 'X']], ["/books/titles/{$id}/delete", []]] as [$path, $body]) {
            $r = $this->post($path, $body, self::TEACHER);
            $this->assertSame([403, 'forbidden'], [$r['status'], $r['json']['code']], $path);
        }
        $this->assertSame(200, $this->get("/books/titles/{$id}", self::TEACHER)['status'], 'ansehen darf, wer den Bereich sieht');
    }

    public function testOhneBuecherverwaltungIstDerBuchtitelUnbekannt(): void
    {
        $r = $this->post('/books/titles', ['title' => 'Mathe 7'], self::RESP);

        $this->assertSame([404, 'books_area_not_found'], [$r['status'], $r['json']['code']]);
        $this->assertSame(0, $this->get('/books/titles', self::RESP)['json']['total']);
    }

    public function testWerDenBereichNichtSiehtErfaehrtNichts(): void
    {
        $this->booksArea(['visibility' => 'managers', 'withdrawal' => 'managers']);
        $id = $this->title('Mathe 7');

        $this->assertSame(404, $this->get("/books/titles/{$id}", self::TEACHER)['status']);
        $this->assertSame(404, $this->post('/books/titles', ['title' => 'X'], self::TEACHER)['status'], 'auch Schreiben ist 404 statt 403');
        $list = $this->get('/books/titles?q=Mathe', self::TEACHER)['json'];
        $this->assertSame([[], 0], [$list['titles'], $list['total']]);
        $unknown = $this->get('/books/titles/' . self::UNKNOWN_ID, self::TEACHER);
        $this->assertSame($this->get("/books/titles/{$id}", self::TEACHER)['body'], $unknown['body'], 'dieselbe Antwort wie bei unbekannter Kennung');
    }

    public function testDieVerwaltungSiehtBuchtitelAberPflegtSieNicht(): void
    {
        $this->booksArea(['visibility' => 'managers', 'withdrawal' => 'managers']);
        $id = $this->title('Mathe 7');

        $this->assertSame(200, $this->get("/books/titles/{$id}", self::MANAGER)['status']);
        $this->assertSame(403, $this->post('/books/titles', ['title' => 'X'], self::MANAGER)['status']);
    }

    public function testListeSuchtInTitelUndIsbnUndBlaettert(): void
    {
        $this->booksArea();
        $this->title('Mathe 7', '9783161484100');
        $this->title('Mathe 8');
        $this->title('Deutsch 5');

        $math = $this->get('/books/titles?q=mathe', self::TEACHER)['json'];
        $this->assertSame(['Mathe 7', 'Mathe 8'], array_column($math['titles'], 'title'));
        $this->assertSame(2, $math['total']);
        $this->assertSame(['Mathe 7'], array_column($this->get('/books/titles?q=148410', self::TEACHER)['json']['titles'], 'title'));
        $paged = $this->get('/books/titles?per_page=2&page=2', self::TEACHER)['json'];
        $this->assertSame(['Mathe 8'], array_column($paged['titles'], 'title'));
        $this->assertSame(3, $paged['total']);
        $this->assertSame(400, $this->get('/books/titles?page=0', self::TEACHER)['status']);
    }

    public function testUmbenennenAendertAuchDenNamenDerExemplare(): void
    {
        $this->booksArea();
        $id = $this->title('Mathe 7');
        $this->copies($id, 2);

        $r = $this->post("/books/titles/{$id}/update", ['title' => 'Mathematik 7', 'isbn' => null], self::RESP);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('Mathematik 7', $r['json']['title']['title']);
        $names = array_column($this->get('/items?status=all', self::RESP)['json']['items'], 'name');
        $this->assertSame(['Mathematik 7', 'Mathematik 7'], $names);
    }

    public function testEinBuchtitelMitExemplarenLaesstSichNichtLoeschenEinLeererSchon(): void
    {
        $this->booksArea();
        $used = $this->title('Mathe 7');
        $this->copies($used, 1);
        $empty = $this->title('Deutsch 5');

        $linked = $this->post("/books/titles/{$used}/delete", [], self::RESP);
        $this->assertSame([409, 'book_title_linked'], [$linked['status'], $linked['json']['code']]);
        $this->assertSame(200, $this->post("/books/titles/{$empty}/delete", [], self::RESP)['status']);
        $this->assertSame(404, $this->get("/books/titles/{$empty}", self::RESP)['status']);
    }

    public function testEinBereichNurMitBuchtitelLaesstSichNichtLoeschen(): void
    {
        $books = $this->booksArea();
        $this->title('Mathe 7');

        $r = $this->post("/areas/{$books}/delete", [], self::MANAGER);

        $this->assertSame([409, 'area_linked'], [$r['status'], $r['json']['code']]);
    }

    public function testOhneModulFreigabeIstDasModulAus(): void
    {
        $this->booksArea();
        $this->app->resetModules();

        $r = $this->get('/books/titles', self::RESP);

        $this->assertSame([403, 'module_disabled'], [$r['status'], $r['json']['code']]);
    }

    public function testOhneTokenKommt401(): void
    {
        $this->assertSame(401, $this->app->request('GET', self::API . '/books/titles')['status']);
    }

    public function testOhneRechtKommt403(): void
    {
        $this->booksArea();

        $this->assertSame(403, $this->get('/books/titles', self::NOBODY)['status']);
    }
}
