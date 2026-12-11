<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use TeacherOS\Shared\Uuid;

/**
 * Exemplare der Buecherverwaltung (Ticket #88, GLOSSARY.md: Exemplar; Source of Truth 17.17 Nr. 6, 8) ueber HTTP:
 * /api/inventory/books/titles/:id/copies (viele auf einmal), /books/titles/:id/adopt (vorhandener Strichcode), /books/copies,
 * dazu das Zusammenspiel mit den Einzelstuecken (/items) und der Nummernsuche. Nach `resetInventory()` beginnt die Reihe bei 1000000:
 * die ersten Nummern sind von Hand nach GS1 gerechnet (10000007, 10000014, 10000021).
 */
final class InventoryCopiesTest extends BooksTestCase
{
    // --- Viele auf einmal ---

    public function testDreissigExemplareAufEinmalMitFortlaufendenNummern(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        $r = $this->post("/books/titles/{$title}/copies", ['quantity' => 30, 'request_id' => Uuid::v4()], self::RESP);

        $this->assertSame(201, $r['status'], $r['body']);
        $copies = $r['json']['copies'];
        $this->assertCount(30, $copies);
        $this->assertSame(['10000007', '10000014', '10000021'], array_column(array_slice($copies, 0, 3), 'number'));
        $this->assertCount(30, array_unique(array_column($copies, 'number')));
        $this->assertFalse($r['json']['replayed']);
        $this->assertSame('Mathe 7', $copies[0]['title']['title']);
        $this->assertSame(['present', 'generated'], [$copies[0]['status'], $copies[0]['origin']]);
        $this->assertSame(['total' => 30, 'present' => 30, 'discarded' => 0], $this->get("/books/titles/{$title}", self::TEACHER)['json']['title']['copies']);
    }

    public function testDieNummernKommenAusDerReiheDerEinzelstuecke(): void
    {
        $chemie = $this->area('Chemie');
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $this->assertSame('10000007', $this->item($chemie)['number']);

        $copies = $this->copies($title, 2);

        $this->assertSame(['10000014', '10000021'], array_column($copies, 'number'));
    }

    public function testObergrenzeUndEingabenWerdenGeprueft(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        foreach ([0, -1, 201, '30', 2.5, null] as $quantity) {
            $r = $this->post("/books/titles/{$title}/copies", ['quantity' => $quantity, 'request_id' => Uuid::v4()], self::RESP);
            $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], json_encode($quantity));
        }
        foreach ([null, '', 'abc', 5] as $requestId) {
            $r = $this->post("/books/titles/{$title}/copies", ['quantity' => 3, 'request_id' => $requestId], self::RESP);
            $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], json_encode($requestId));
        }
        $this->assertSame(200, $this->get("/books/copies?title_id={$title}", self::RESP)['status']);
        $this->assertSame(0, $this->get("/books/copies?title_id={$title}", self::RESP)['json']['total']);
        $this->assertSame(201, $this->post("/books/titles/{$title}/copies", ['quantity' => 200, 'request_id' => Uuid::v4()], self::RESP)['status'], '200 ist erlaubt');
    }

    public function testWiederholteAnfrageMitDerselbenKennungErzeugtNichtsNeu(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $request = Uuid::v4();
        $first = $this->post("/books/titles/{$title}/copies", ['quantity' => 3, 'request_id' => $request], self::RESP);

        $again = $this->post("/books/titles/{$title}/copies", ['quantity' => 3, 'request_id' => $request], self::RESP);

        $this->assertSame([201, 200, true], [$first['status'], $again['status'], $again['json']['replayed']]);
        $this->assertSame(array_column($first['json']['copies'], 'id'), array_column($again['json']['copies'], 'id'));
        $this->assertSame(3, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_items`')->fetchColumn());
        $this->assertSame(3, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_numbers`')->fetchColumn());
    }

    public function testDieKennungGiltNurFuerDieselbeAnfrage(): void
    {
        $this->booksArea();
        $a = $this->title('Mathe 7');
        $b = $this->title('Mathe 8');
        $request = Uuid::v4();
        $this->copies($a, 1, $request);

        $other = $this->post("/books/titles/{$b}/copies", ['quantity' => 1, 'request_id' => $request], self::RESP);

        $this->assertSame([409, 'request_id_reused'], [$other['status'], $other['json']['code']]);
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_items`')->fetchColumn());
    }

    public function testZweiGleichzeitigeAnfragenMitDerselbenKennungErzeugenNurEinmal(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $call = ['POST', self::API . "/books/titles/{$title}/copies", $this->headers(self::RESP), ['quantity' => 5, 'request_id' => Uuid::v4()]];

        $responses = $this->app->requestConcurrently([$call, $call, $call]);

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([200, 200, 201], $statuses);
        $this->assertSame(5, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_items`')->fetchColumn());
        $ids = array_map(static fn (array $r): array => array_column($r['json']['copies'], 'id'), $responses);
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame($ids[0], $ids[2]);
    }

    public function testIstDieReiheAufgebrauchtWirdNichtsAngelegt(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $this->app->pdo()->exec('UPDATE `inventory_number_series` SET `next_sequence` = 9999999');

        $r = $this->post("/books/titles/{$title}/copies", ['quantity' => 2, 'request_id' => Uuid::v4()], self::RESP);

        $this->assertSame([409, 'number_series_exhausted'], [$r['status'], $r['json']['code']]);
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_numbers`')->fetchColumn());
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_copies`')->fetchColumn());
        $this->assertSame(9999999, (int) $this->app->pdo()->query('SELECT `next_sequence` FROM `inventory_number_series`')->fetchColumn());
    }

    public function testNurVerantwortlicheErzeugenExemplare(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        $r = $this->post("/books/titles/{$title}/copies", ['quantity' => 3, 'request_id' => Uuid::v4()], self::TEACHER);

        $this->assertSame([403, 'forbidden'], [$r['status'], $r['json']['code']]);
        $unknown = $this->post('/books/titles/' . self::UNKNOWN_ID . '/copies', ['quantity' => 3, 'request_id' => Uuid::v4()], self::RESP);
        $this->assertSame([404, 'book_title_not_found'], [$unknown['status'], $unknown['json']['code']]);
    }

    public function testDasErzeugenSchreibtEinenAuditEintragOhneNamenVonPersonen(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $request = Uuid::v4();
        $this->copies($title, 3, $request);

        $entries = array_values(array_filter($this->app->auditLog(), static fn (array $e): bool => $e['action'] === 'inventory_copies.created'));

        $this->assertCount(1, $entries);
        $this->assertSame($title, $entries[0]['object_id']);
        $context = json_decode((string) $entries[0]['context'], true);
        $this->assertSame([3, '10000007', '10000021', $request], [$context['quantity'], $context['first_number'], $context['last_number'], $context['request_id']]);
    }

    // --- Exemplare sind Einzelstuecke ---

    public function testExemplareSindEinzelstueckeMitAustragenZurueckholenUndHistorie(): void
    {
        $books = $this->booksArea();
        $title = $this->title('Mathe 7');
        [$copy] = $this->copies($title, 2);

        $items = $this->get("/items?area_id={$books}", self::TEACHER)['json'];
        $this->assertSame(2, $items['total']);
        $this->assertSame('Mathe 7', $items['items'][0]['name']);

        $discard = $this->post("/items/{$copy['id']}/discard", ['reason' => 'Wasserschaden'], self::RESP);
        $this->assertSame(200, $discard['status'], $discard['body']);
        $this->assertSame(['total' => 2, 'present' => 1, 'discarded' => 1], $this->get("/books/titles/{$title}", self::RESP)['json']['title']['copies']);
        $detail = $this->get("/books/copies/{$copy['id']}", self::TEACHER)['json']['copy'];
        $this->assertSame('discarded', $detail['status']);
        $this->assertSame(['created', 'discarded'], array_column($detail['history'], 'kind'));

        $this->assertSame(200, $this->post("/items/{$copy['id']}/restore", [], self::RESP)['status']);
        $this->assertSame(['total' => 2, 'present' => 2, 'discarded' => 0], $this->get("/books/titles/{$title}", self::RESP)['json']['title']['copies']);
    }

    public function testEinBenutztesExemplarLaesstSichNichtLoeschenEinUnbenutztesSchon(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        [$used, $fresh] = $this->copies($title, 2);
        $this->post("/items/{$used['id']}/discard", ['reason' => 'verloren'], self::RESP);

        $linked = $this->post("/items/{$used['id']}/delete", [], self::RESP);
        $this->assertSame([409, 'item_linked'], [$linked['status'], $linked['json']['code']]);
        $this->assertSame(200, $this->post("/items/{$fresh['id']}/delete", [], self::RESP)['status']);

        $this->assertSame(['total' => 1, 'present' => 0, 'discarded' => 1], $this->get("/books/titles/{$title}", self::RESP)['json']['title']['copies']);
        $this->assertSame(1, (int) $this->app->pdo()->query("SELECT COUNT(*) FROM `inventory_numbers` WHERE `number` = '{$fresh['number']}'")->fetchColumn(), 'die Nummer bleibt reserviert');
    }

    public function testInDerBuecherverwaltungEntstehenEinzelstueckeNurAlsExemplar(): void
    {
        $books = $this->booksArea();

        $r = $this->post('/items', ['area_id' => $books, 'name' => 'Mikroskop'], self::RESP);

        $this->assertSame([409, 'books_area_items_are_copies'], [$r['status'], $r['json']['code']]);
    }

    public function testDerNameEinesExemplarsIstDerTitelOrtUndBeschreibungSindFrei(): void
    {
        $books = $this->booksArea();
        $title = $this->title('Mathe 7');
        [$copy] = $this->copies($title, 1);
        $location = $this->post('/locations', ['area_id' => $books, 'name' => 'Schrank 1'], self::RESP)['json']['location']['id'];

        $renamed = $this->post("/items/{$copy['id']}/update", ['name' => 'Anderer Name'], self::RESP);
        $this->assertSame([409, 'copy_name_fixed'], [$renamed['status'], $renamed['json']['code']]);
        $moved = $this->post("/items/{$copy['id']}/update", ['name' => 'Mathe 7', 'location_id' => $location, 'description' => 'Einband gelöst'], self::RESP);

        $this->assertSame(200, $moved['status'], $moved['body']);
        $shown = $this->get("/books/copies/{$copy['id']}", self::TEACHER)['json']['copy'];
        $this->assertSame(['Schrank 1', 'Einband gelöst'], [$shown['location']['name'], $shown['description']]);
    }

    // --- Liste und Nummernsuche ---

    public function testExemplareListeFiltertNachTitelStatusUndNummer(): void
    {
        $this->booksArea();
        $a = $this->title('Mathe 7');
        $b = $this->title('Deutsch 5');
        $copiesA = $this->copies($a, 3);
        $this->copies($b, 2);
        $this->post("/items/{$copiesA[0]['id']}/discard", ['reason' => 'verloren'], self::RESP);

        $this->assertSame(5, $this->get('/books/copies?status=all', self::TEACHER)['json']['total']);
        $this->assertSame(2, $this->get("/books/copies?title_id={$a}", self::TEACHER)['json']['total'], 'Vorgabe: nur vorhandene');
        $this->assertSame(3, $this->get("/books/copies?title_id={$a}&status=all", self::TEACHER)['json']['total']);
        $this->assertSame(1, $this->get("/books/copies?title_id={$a}&status=discarded", self::TEACHER)['json']['total']);
        $byNumber = $this->get("/books/copies?q={$copiesA[1]['number']}", self::TEACHER)['json'];
        $this->assertSame([$copiesA[1]['id']], array_column($byNumber['copies'], 'id'));
        $this->assertSame(400, $this->get('/books/copies?status=foo', self::TEACHER)['status']);
        $this->assertSame(404, $this->get('/books/copies?title_id=' . self::UNKNOWN_ID, self::TEACHER)['status']);
    }

    public function testDieNummernsucheFindetDasExemplar(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        [$copy] = $this->copies($title, 1);

        $r = $this->get("/lookup?number={$copy['number']}", self::TEACHER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('copy', $r['json']['kind']);
        $this->assertSame([$copy['id'], 'Mathe 7'], [$r['json']['copy']['id'], $r['json']['copy']['title']['title']]);
    }

    public function testWerDieBuecherverwaltungNichtSiehtFindetExemplareWederInListeNochPerNummer(): void
    {
        $this->booksArea(['visibility' => 'managers', 'withdrawal' => 'managers']);
        $title = $this->title('Mathe 7');
        [$copy] = $this->copies($title, 1);

        $this->assertSame(404, $this->get("/lookup?number={$copy['number']}", self::TEACHER)['status']);
        $this->assertSame(404, $this->get("/books/copies/{$copy['id']}", self::TEACHER)['status']);
        $this->assertSame(0, $this->get('/books/copies?status=all', self::TEACHER)['json']['total']);
        $this->assertSame(0, $this->get('/items?status=all', self::TEACHER)['json']['total']);
        $this->assertSame(404, $this->get("/books/copies?title_id={$title}", self::TEACHER)['status']);
    }

    // --- Vorhandene Strichcodes uebernehmen (Scan) ---

    public function testEinVorhandenerStrichcodeWirdZumExemplar(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        $r = $this->post("/books/titles/{$title}/adopt", ['barcode' => ' MB-0042 '], self::RESP);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame(['MB-0042', 'scanned', 'present'], [$r['json']['copy']['number'], $r['json']['copy']['origin'], $r['json']['copy']['status']]);
        $this->assertFalse($r['json']['already_adopted']);
        $this->assertSame('Mathe 7', $this->get('/lookup?number=MB-0042', self::TEACHER)['json']['copy']['title']['title']);
    }

    public function testDerselbeStrichcodeZweimalFuerDenselbenTitelIstKeinFehler(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $first = $this->post("/books/titles/{$title}/adopt", ['barcode' => 'MB-0042'], self::RESP);

        $again = $this->post("/books/titles/{$title}/adopt", ['barcode' => 'MB-0042'], self::RESP);

        $this->assertSame([200, true], [$again['status'], $again['json']['already_adopted']]);
        $this->assertSame($first['json']['copy']['id'], $again['json']['copy']['id']);
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_copies`')->fetchColumn());
    }

    public function testEinBereitsVergebenerStrichcodeEinesAnderenWirdAbgelehnt(): void
    {
        $this->booksArea();
        $a = $this->title('Mathe 7');
        $b = $this->title('Mathe 8');
        $this->post("/books/titles/{$a}/adopt", ['barcode' => 'MB-0042'], self::RESP);

        $other = $this->post("/books/titles/{$b}/adopt", ['barcode' => 'MB-0042'], self::RESP);
        $ownNumber = $this->copies($a, 1)[0]['number'];
        $own = $this->post("/books/titles/{$b}/adopt", ['barcode' => $ownNumber], self::RESP);

        $this->assertSame([409, 'number_taken'], [$other['status'], $other['json']['code']]);
        $this->assertSame([409, 'number_taken'], [$own['status'], $own['json']['code']]);
    }

    public function testEinStrichcodeAusEinemAnderenBereichVerraetNichtsUeberDenTraeger(): void
    {
        $chemie = $this->area('Chemie');
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $item = $this->item($chemie);

        $r = $this->post("/books/titles/{$title}/adopt", ['barcode' => $item['number']], self::RESP);

        $this->assertSame([409, 'number_taken'], [$r['status'], $r['json']['code']]);
        $this->assertSame('Diese Nummer ist bereits vergeben.', $r['json']['error']);
    }

    public function testEineIsbnIstKeineNummerEinesExemplars(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        foreach (['978-3-16-148410-0', '9783161484100', '0-306-40615-2', '080442957X', '9791034337590'] as $isbn) {
            $r = $this->post("/books/titles/{$title}/adopt", ['barcode' => $isbn], self::RESP);
            $this->assertSame([400, 'isbn_not_copy_number'], [$r['status'], $r['json']['code']], $isbn);
        }
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_numbers`')->fetchColumn());
        // eine Ziffernfolge ohne gueltige ISBN-Pruefziffer ist ein gewoehnlicher fremder Strichcode
        $this->assertSame(201, $this->post("/books/titles/{$title}/adopt", ['barcode' => '9783161484101'], self::RESP)['status']);
        // zehn reine Ziffern sind ein vorhandener Strichcode, auch wenn die Pruefziffer zufaellig zu einer ISBN-10 passt
        $this->assertSame(201, $this->post("/books/titles/{$title}/adopt", ['barcode' => '0306406152'], self::RESP)['status']);
    }

    public function testStrichcodeEingabenWerdenGeprueft(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        foreach (['', '   ', str_repeat('9', 65), 123, null] as $barcode) {
            $r = $this->post("/books/titles/{$title}/adopt", ['barcode' => $barcode], self::RESP);
            $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], json_encode($barcode));
        }
        $this->assertSame(403, $this->post("/books/titles/{$title}/adopt", ['barcode' => 'X1'], self::TEACHER)['status']);
    }

    public function testNeueNummernUeberspringenUebernommeneStrichcodes(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $this->post("/books/titles/{$title}/adopt", ['barcode' => '10000007'], self::RESP);

        $copies = $this->copies($title, 2);

        $this->assertSame(['10000014', '10000021'], array_column($copies, 'number'));
    }

    public function testFremdeStrichcodeLassenSichUebernehmenUndFindenAuchMitSonderzeichen(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');

        foreach (['4006381333931', 'ABC-123 äö', '12'] as $barcode) {
            $this->assertSame(201, $this->post("/books/titles/{$title}/adopt", ['barcode' => $barcode], self::RESP)['status'], $barcode);
        }
        $this->assertSame(3, $this->get("/books/copies?title_id={$title}", self::TEACHER)['json']['total']);
    }

    public function testZweiGleichzeitigeScansDesselbenStrichcodesLegenNurEinExemplarAn(): void
    {
        $this->booksArea();
        $title = $this->title('Mathe 7');
        $call = ['POST', self::API . "/books/titles/{$title}/adopt", $this->headers(self::RESP), ['barcode' => 'MB-0001']];

        $responses = $this->app->requestConcurrently([$call, $call]);

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([200, 201], $statuses);
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_copies`')->fetchColumn());
    }
}
