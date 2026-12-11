<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Bestaende und ihr Buchungsjournal (Ticket #86, Source of Truth 17.17 Nr. 4, 5, 7) ueber HTTP: /api/inventory/stocks, .../receipt,
 * .../correction, .../discard, .../entries. Die Menge ist dezimal mit 3 Nachkommastellen und wird nie negativ.
 */
final class InventoryStocksTest extends InventoryTestCase
{
    private string $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = $this->area('Chemie');
    }

    private function book(string $stockId, string $kind, array $body, string $sub = self::RESP): array
    {
        return $this->post("/stocks/{$stockId}/{$kind}", $body, $sub);
    }

    public function testBestandAnlegenMitFreierEinheitUndOptionalemMindestbestand(): void
    {
        $stock = $this->stock($this->area, ' Calciumchlorid ', 'Beutel', self::RESP, ['minimum' => '2,5', 'description' => 'wasserfrei']);

        $this->assertSame('Calciumchlorid', $stock['name']);
        $this->assertSame('Beutel', $stock['unit']);
        $this->assertSame('0', $stock['quantity']);
        $this->assertSame('2.5', $stock['minimum']);
        $this->assertTrue($stock['below_minimum']);
        $this->assertSame('wasserfrei', $stock['description']);
        $this->assertSame(['id' => $this->area, 'name' => 'Chemie', 'kind' => 'general'], $stock['area']);
        $plain = $this->stock($this->area, 'Thermit', 'g');
        $this->assertNull($plain['minimum']);
        $this->assertFalse($plain['below_minimum']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidStocks(): array
    {
        return [
            'ohne Name' => [['unit' => 'g']],
            'ohne Einheit' => [['name' => 'A']],
            'zu lange Einheit' => [['name' => 'A', 'unit' => str_repeat('x', 21)]],
            'negativer Mindestbestand' => [['name' => 'A', 'unit' => 'g', 'minimum' => '-1']],
            'Mindestbestand mit vier Stellen' => [['name' => 'A', 'unit' => 'g', 'minimum' => '1.0001']],
            'Mindestbestand Text' => [['name' => 'A', 'unit' => 'g', 'minimum' => 'viel']],
        ];
    }

    #[DataProvider('invalidStocks')]
    public function testUngueltigeEingabenKommenAls400(array $body): void
    {
        $r = $this->post('/stocks', ['area_id' => $this->area] + $body, self::RESP);

        $this->assertSame(400, $r['status'], $r['body']);
        $this->assertSame('invalid_request', $r['json']['code']);
    }

    public function testZugangKorrekturUndAustragenFuehrenDasJournal(): void
    {
        $stock = $this->stock($this->area);

        $this->assertSame('38.5', $this->book($stock['id'], 'receipt', ['quantity' => '38,5', 'reason' => 'Lieferung'])['json']['stock']['quantity']);
        $this->assertSame('40', $this->book($stock['id'], 'correction', ['quantity' => 40, 'reason' => 'gezaehlt'])['json']['stock']['quantity']);
        $this->assertSame('29.75', $this->book($stock['id'], 'discard', ['quantity' => 10.25, 'reason' => 'verschuettet', 'day' => '2020-01-15'])['json']['stock']['quantity']);

        $entries = $this->get("/stocks/{$stock['id']}/entries", self::TEACHER)['json'];
        $this->assertSame(3, $entries['total']);
        $this->assertSame(['discard', 'correction', 'receipt'], array_column($entries['entries'], 'kind'), 'die neueste zuerst');
        $this->assertSame(['-10.25', '1.5', '38.5'], array_column($entries['entries'], 'quantity'));
        $this->assertSame(['29.75', '40', '38.5'], array_column($entries['entries'], 'resulting_quantity'));
        $this->assertSame('2020-01-15', $entries['entries'][0]['day']);
        $this->assertSame('verschuettet', $entries['entries'][0]['reason']);
        $this->assertSame(['id' => self::RESP, 'login_name' => 'verantwortlich'], $entries['entries'][0]['account']);
        $this->assertNotEmpty($entries['entries'][0]['recorded_at']);
    }

    public function testEineKorrekturAufDieselbeMengeIstEineBestaetigteZaehlung(): void
    {
        $stock = $this->stock($this->area);
        $this->book($stock['id'], 'receipt', ['quantity' => 5]);

        $r = $this->book($stock['id'], 'correction', ['quantity' => 5]);

        $this->assertSame(200, $r['status']);
        $this->assertSame('0', $this->get("/stocks/{$stock['id']}/entries", self::RESP)['json']['entries'][0]['quantity']);
    }

    public function testEineZuGrosseAbbuchungIstEinKonfliktMitDerAktuellenMenge(): void
    {
        $stock = $this->stock($this->area, 'Calciumchlorid', 'g');
        $this->book($stock['id'], 'receipt', ['quantity' => 38]);

        $r = $this->book($stock['id'], 'discard', ['quantity' => '50', 'reason' => 'weg']);

        $this->assertSame(409, $r['status']);
        $this->assertSame('stock_insufficient', $r['json']['code']);
        $this->assertSame('38', $r['json']['current_quantity']);
        $this->assertSame('50', $r['json']['requested_quantity']);
        $this->assertSame('g', $r['json']['unit']);
        $this->assertSame('38', $this->get("/stocks/{$stock['id']}", self::RESP)['json']['stock']['quantity'], 'nichts wurde gebucht');
        $this->assertSame(1, $this->get("/stocks/{$stock['id']}/entries", self::RESP)['json']['total']);
        $this->assertSame(200, $this->book($stock['id'], 'discard', ['quantity' => '38', 'reason' => 'alles'])['status'], 'genau die vorhandene Menge geht');
    }

    public function testZweiGleichzeitigeAbbuchungenKommenNacheinanderDran(): void
    {
        $stock = $this->stock($this->area);
        $this->book($stock['id'], 'receipt', ['quantity' => 10]);
        $call = fn (): array => ['POST', self::API . "/stocks/{$stock['id']}/discard", $this->headers(self::RESP), ['quantity' => 6, 'reason' => 'x']];

        $results = $this->app->requestConcurrently([$call(), $call()]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses);
        $this->assertSame('4', $this->get("/stocks/{$stock['id']}", self::RESP)['json']['stock']['quantity'], 'nie negativ');
    }

    /** @return array<string,array{0:string,1:array<string,mixed>}> */
    public static function invalidBookings(): array
    {
        return [
            'Zugang 0' => ['receipt', ['quantity' => 0]],
            'Zugang negativ' => ['receipt', ['quantity' => -1]],
            'Zugang ohne Menge' => ['receipt', []],
            'Zugang vier Stellen' => ['receipt', ['quantity' => '0.0001']],
            'Zugang ohne Aufrunden' => ['receipt', ['quantity' => 0.9999999]],
            'Korrektur negativ' => ['correction', ['quantity' => '-2']],
            'Korrektur ohne Abrunden auf null' => ['correction', ['quantity' => 0.0000001]],
            'Austragen 0' => ['discard', ['quantity' => 0, 'reason' => 'x']],
            'Austragen ohne Abrunden' => ['discard', ['quantity' => 1.0000001, 'reason' => 'x']],
            'Austragen ohne Grund' => ['discard', ['quantity' => 1]],
            'Austragen in der Zukunft' => ['discard', ['quantity' => 1, 'reason' => 'x', 'day' => '2999-01-01']],
            'Austragen kein Datum' => ['discard', ['quantity' => 1, 'reason' => 'x', 'day' => 'gestern']],
        ];
    }

    #[DataProvider('invalidBookings')]
    public function testUngueltigeBuchungenKommenAls400OhneJournaleintrag(string $kind, array $body): void
    {
        $stock = $this->stock($this->area);
        $this->book($stock['id'], 'receipt', ['quantity' => 5]);

        $r = $this->book($stock['id'], $kind, $body);

        $this->assertSame(400, $r['status'], $r['body']);
        $this->assertSame(1, $this->get("/stocks/{$stock['id']}/entries", self::RESP)['json']['total']);
    }

    public function testNurVerantwortlicheBuchenUndPflegen(): void
    {
        $stock = $this->stock($this->area);

        foreach ([['receipt', ['quantity' => 1]], ['correction', ['quantity' => 1]], ['discard', ['quantity' => 1, 'reason' => 'x']], ['update', ['name' => 'X', 'unit' => 'g']], ['delete', []]] as [$kind, $body]) {
            $r = $this->book($stock['id'], $kind, $body, self::TEACHER);
            $this->assertSame(403, $r['status'], $kind);
            $this->assertSame('forbidden', $r['json']['code'], $kind);
        }
        $this->assertSame(403, $this->post('/stocks', ['area_id' => $this->area, 'name' => 'X', 'unit' => 'g'], self::TEACHER)['status']);
        $this->assertSame(0, $this->get("/stocks/{$stock['id']}/entries", self::TEACHER)['json']['total']);
    }

    public function testDieEinheitIstNachDerErstenBuchungFest(): void
    {
        $stock = $this->stock($this->area, 'Thermit', 'g');
        $this->assertSame('kg', $this->book($stock['id'], 'update', ['name' => 'Thermit', 'unit' => 'kg'])['json']['stock']['unit'], 'vor der ersten Buchung aenderbar');
        $this->book($stock['id'], 'receipt', ['quantity' => 1]);

        $r = $this->book($stock['id'], 'update', ['name' => 'Thermit', 'unit' => 'Beutel']);
        $this->assertSame(409, $r['status']);
        $this->assertSame('unit_locked', $r['json']['code']);
        $ok = $this->book($stock['id'], 'update', ['name' => 'Thermit fein', 'unit' => 'kg', 'minimum' => '3']);
        $this->assertSame(200, $ok['status'], $ok['body']);
        $this->assertSame('Thermit fein', $ok['json']['stock']['name']);
        $this->assertTrue($ok['json']['stock']['below_minimum']);
    }

    public function testEndgueltigLoeschenNurWasNieBebuchtWurde(): void
    {
        $fresh = $this->stock($this->area, 'Neu');
        $used = $this->stock($this->area, 'Benutzt');
        $this->book($used['id'], 'receipt', ['quantity' => 1]);

        $r = $this->book($used['id'], 'delete', []);
        $this->assertSame(409, $r['status']);
        $this->assertSame('stock_linked', $r['json']['code']);
        $this->assertSame(200, $this->book($fresh['id'], 'delete', [])['status']);
        $this->assertSame(404, $this->get("/stocks/{$fresh['id']}", self::RESP)['status']);
    }

    public function testBestandMitLagerortUndSucheUndSeiten(): void
    {
        $loc = $this->post('/locations', ['area_id' => $this->area, 'name' => 'Schrank 5'], self::RESP)['json']['location']['id'];
        $this->stock($this->area, 'Calciumchlorid', 'g', self::RESP, ['location_id' => $loc]);
        $this->stock($this->area, 'Natriumchlorid');
        $this->stock($this->area, 'Thermit', 'Beutel');

        $found = $this->get('/stocks?q=chlorid&per_page=1&page=2', self::TEACHER)['json'];

        $this->assertSame(['Natriumchlorid'], array_column($found['stocks'], 'name'));
        $this->assertSame(2, $found['total']);
        $this->assertSame(['id' => $loc, 'name' => 'Schrank 5'], $this->get('/stocks?q=calcium', self::TEACHER)['json']['stocks'][0]['location']);
        $this->assertSame(['Schrank 5'], array_column(array_filter(array_column($this->get('/stocks', self::TEACHER)['json']['stocks'], 'location')), 'name'));
    }

    public function testAustragenUndZugangBuchenMitDerUhrDerSchule(): void
    {
        $stock = $this->stock($this->area);
        $dated = $this->headers(self::RESP) + ['TEST_TODAY' => '2090-11-21'];

        $this->app->request('POST', "/api/test/dated-inventory/stocks/{$stock['id']}/receipt", $dated, ['quantity' => 3]);
        $discard = $this->app->request('POST', "/api/test/dated-inventory/stocks/{$stock['id']}/discard", $dated, ['quantity' => 1, 'reason' => 'x', 'day' => '2090-11-22']);

        $this->assertSame(400, $discard['status'], 'der Tag liegt nach der heutigen Uhr');
        $entries = $this->get("/stocks/{$stock['id']}/entries", self::RESP)['json']['entries'];
        $this->assertSame('2090-11-21', $entries[0]['day']);
    }
}
