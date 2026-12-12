<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

/**
 * Lagerorte, Einzelstuecke und die gemeinsame Nummernreihe (Ticket #86, Source of Truth 17.17 Nr. 4, 6, 7) ueber HTTP:
 * /api/inventory/locations, /items, /lookup. Nach `resetInventory()` beginnt die Reihe bei 1000000: die Nummern dieser Tests sind von Hand
 * nach GS1 gerechnet (10000007, 10000014, 10000021).
 */
final class InventoryItemsTest extends InventoryTestCase
{
    // --- Lagerorte ---

    public function testLagerorteGehoerenZumBereichUndSindDortEindeutig(): void
    {
        $chemie = $this->area('Chemie');
        $physik = $this->area('Physik');

        $a = $this->post('/locations', ['area_id' => $chemie, 'name' => 'Schrank 1'], self::RESP);
        $this->assertSame(201, $a['status'], $a['body']);
        $dup = $this->post('/locations', ['area_id' => $chemie, 'name' => 'schrank 1'], self::RESP);
        $this->assertSame(409, $dup['status']);
        $this->assertSame('storage_location_name_taken', $dup['json']['code']);

        $this->assertSame(201, $this->post('/locations', ['area_id' => $physik, 'name' => 'Schrank 1'], self::RESP)['status'], 'in einem anderen Bereich ist derselbe Name frei');
    }

    public function testLagerorteListeNatuerlichSortiert(): void
    {
        $id = $this->area('Chemie');
        foreach (['Schrank 10', 'Schrank 2', 'Schrank 1'] as $name) {
            $this->post('/locations', ['area_id' => $id, 'name' => $name], self::RESP);
        }

        $names = array_column($this->get("/locations?area_id={$id}", self::TEACHER)['json']['locations'], 'name');

        $this->assertSame(['Schrank 1', 'Schrank 2', 'Schrank 10'], $names);
    }

    public function testNurVerantwortlichePflegenLagerorte(): void
    {
        $id = $this->area('Chemie');
        $loc = $this->post('/locations', ['area_id' => $id, 'name' => 'Schrank 1'], self::RESP)['json']['location']['id'];

        $create = $this->post('/locations', ['area_id' => $id, 'name' => 'Schrank 2'], self::TEACHER);
        $this->assertSame(403, $create['status']);
        $this->assertSame('forbidden', $create['json']['code']);
        $this->assertSame(403, $this->post("/locations/{$loc}/update", ['name' => 'X'], self::TEACHER)['status']);
        $this->assertSame(403, $this->post("/locations/{$loc}/delete", [], self::TEACHER)['status']);

        $renamed = $this->post("/locations/{$loc}/update", ['name' => 'Gefahrstoffschrank'], self::RESP);
        $this->assertSame('Gefahrstoffschrank', $renamed['json']['location']['name']);
        $this->assertSame(200, $this->post("/locations/{$loc}/delete", [], self::RESP)['status']);
    }

    public function testEinLagerortMitInhaltLaesstSichNichtLoeschen(): void
    {
        $id = $this->area('Chemie');
        $loc = $this->post('/locations', ['area_id' => $id, 'name' => 'Schrank 1'], self::RESP)['json']['location']['id'];
        $this->item($id, 'Mikroskop', self::RESP, ['location_id' => $loc]);

        $r = $this->post("/locations/{$loc}/delete", [], self::RESP);

        $this->assertSame(409, $r['status']);
        $this->assertSame('storage_location_linked', $r['json']['code']);
    }

    public function testEinLagerortEinesAnderenBereichsIstFuerEinzelstueckeUnbekannt(): void
    {
        $chemie = $this->area('Chemie');
        $physik = $this->area('Physik', [self::RESP]);
        $loc = $this->post('/locations', ['area_id' => $physik, 'name' => 'Schrank 1'], self::RESP)['json']['location']['id'];

        $r = $this->post('/items', ['area_id' => $chemie, 'name' => 'Mikroskop', 'location_id' => $loc], self::RESP);

        $this->assertSame(404, $r['status']);
        $this->assertSame('storage_location_not_found', $r['json']['code']);
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_items`')->fetchColumn());
    }

    // --- Einzelstuecke und Nummern ---

    public function testDieErstenNummernKommenAusDerReiheMitPruefziffer(): void
    {
        $id = $this->area('Chemie');

        $numbers = [$this->item($id, 'A')['number'], $this->item($id, 'B')['number'], $this->item($id, 'C')['number']];

        $this->assertSame(['10000007', '10000014', '10000021'], $numbers);
    }

    public function testEinzelstueckAnlegenZeigtBereichLagerortUndStatus(): void
    {
        $id = $this->area('Chemie');
        $loc = $this->post('/locations', ['area_id' => $id, 'name' => 'Schrank 1'], self::RESP)['json']['location']['id'];

        $item = $this->item($id, '  Mikroskop ', self::RESP, ['description' => 'Okular defekt?', 'location_id' => $loc]);

        $this->assertSame('Mikroskop', $item['name']);
        $this->assertSame('Okular defekt?', $item['description']);
        $this->assertSame(['id' => $id, 'name' => 'Chemie', 'kind' => 'general'], $item['area']);
        $this->assertSame(['id' => $loc, 'name' => 'Schrank 1'], $item['location']);
        $this->assertSame('present', $item['status']);
        $this->assertSame(['created'], array_column($item['history'], 'kind'));
        $audit = array_values(array_filter($this->app->auditLog(), static fn (array $a): bool => $a['action'] === 'inventory_item.created'));
        $this->assertSame($item['id'], $audit[0]['object_id']);
    }

    public function testUngueltigeEingabenKommenAls400(): void
    {
        $id = $this->area('Chemie');

        foreach ([['name' => ''], ['name' => str_repeat('x', 121)], ['name' => 'A', 'description' => str_repeat('x', 501)], ['name' => 'A', 'location_id' => 'kurz'], ['name' => 'A', 'description' => 5]] as $body) {
            $r = $this->post('/items', ['area_id' => $id] + $body, self::RESP);
            $this->assertSame(400, $r['status'], json_encode($body) . $r['body']);
        }
        $this->assertSame(400, $this->post('/items', ['name' => 'A'], self::RESP)['status'], 'ohne Bereich');
    }

    public function testNurVerantwortlichePflegenEinzelstuecke(): void
    {
        $id = $this->area('Chemie');
        $item = $this->item($id);

        foreach ([['/items', ['area_id' => $id, 'name' => 'X']], ["/items/{$item['id']}/update", ['name' => 'X']], ["/items/{$item['id']}/discard", ['reason' => 'defekt']], ["/items/{$item['id']}/delete", []]] as [$path, $body]) {
            $r = $this->post($path, $body, self::TEACHER);
            $this->assertSame(403, $r['status'], $path);
            $this->assertSame('forbidden', $r['json']['code'], $path);
        }
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_items`')->fetchColumn());
    }

    public function testEinzelstueckBearbeiten(): void
    {
        $id = $this->area('Chemie');
        $item = $this->item($id);

        $r = $this->post("/items/{$item['id']}/update", ['name' => 'Binokular', 'description' => null], self::RESP);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('Binokular', $r['json']['item']['name']);
        $this->assertSame($item['number'], $r['json']['item']['number'], 'die Nummer bleibt');
    }

    public function testDieNummernVergebenGleichzeitigeAnfragenNurEinmal(): void
    {
        $id = $this->area('Chemie');
        $call = fn (string $name): array => ['POST', self::API . '/items', $this->headers(self::RESP), ['area_id' => $id, 'name' => $name]];

        $results = $this->app->requestConcurrently([$call('A'), $call('B'), $call('C')]);

        $this->assertSame([201, 201, 201], array_column($results, 'status'));
        $numbers = array_map(static fn (array $r): string => $r['json']['item']['number'], $results);
        sort($numbers);
        $this->assertSame(['10000007', '10000014', '10000021'], $numbers);
    }

    public function testEineNummerWirdNachDemEndgueltigenLoeschenNieNeuVergeben(): void
    {
        $id = $this->area('Chemie');
        $first = $this->item($id, 'A');
        $this->assertSame(200, $this->post("/items/{$first['id']}/delete", [], self::RESP)['status']);

        $second = $this->item($id, 'B');

        $this->assertSame('10000007', $first['number']);
        $this->assertSame('10000014', $second['number']);
        $this->assertSame(1, (int) $this->app->pdo()->query("SELECT COUNT(*) FROM `inventory_numbers` WHERE `number` = '10000007'")->fetchColumn(), 'die Nummer bleibt reserviert');
        $this->assertSame(404, $this->get("/items/{$first['id']}", self::RESP)['status']);
    }

    public function testDieVergabeUeberspringtBelegteFremdeStrichcodes(): void
    {
        $id = $this->area('Chemie');
        $reserved = $this->app->request('POST', '/api/test/inventory-reserve', $this->headers(self::MANAGER), ['barcode' => '10000007']);
        $this->assertSame(201, $reserved['status'], $reserved['body']);

        $item = $this->item($id);

        $this->assertSame('10000014', $item['number'], 'die erste Nummer war von einem fremden Strichcode belegt');
    }

    public function testEinFremderStrichcodeLaesstSichNurEinmalReservierenOhneHinweisAufDenTraeger(): void
    {
        $post = fn (string $barcode): array => $this->app->request('POST', '/api/test/inventory-reserve', $this->headers(self::MANAGER), ['barcode' => $barcode]);

        $this->assertSame(201, $post('  ABC-123 ')['status']);
        $dup = $post('ABC-123');
        $this->assertSame(409, $dup['status']);
        $this->assertSame('number_taken', $dup['json']['code']);
        $this->assertSame('Diese Nummer ist bereits vergeben.', $dup['json']['error']);
        $this->assertSame(201, $post('abc-123')['status'], 'Strichcodes unterscheiden Gross- und Kleinschreibung');
        $this->assertSame(400, $post(str_repeat('9', 65))['status']);
        $this->assertSame(201, $post(str_repeat('9', 64))['status']);
        $this->assertSame(400, $post('   ')['status']);
    }

    // --- Austragen, Zurueckholen, Loeschen ---

    public function testAustragenMitDatumUndGrundBleibtAuffindbarUndLaesstSichZurueckholen(): void
    {
        $id = $this->area('Chemie');
        $item = $this->item($id);
        $dated = ['TEST_TODAY' => '2090-11-21'];

        $r = $this->app->request('POST', '/api/test/dated-inventory/items/' . $item['id'] . '/discard', $this->headers(self::RESP) + $dated, ['reason' => ' kaputt ']);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('discarded', $r['json']['item']['status']);
        $this->assertSame('2090-11-21', $r['json']['item']['discarded_on'], 'Vorgabe ist heute');
        $this->assertSame('kaputt', $r['json']['item']['discard_reason']);

        $this->assertSame([], $this->get('/items', self::TEACHER)['json']['items'], 'in der Standardsuche fehlt es');
        $found = $this->get('/items?status=discarded', self::TEACHER)['json'];
        $this->assertSame([$item['id']], array_column($found['items'], 'id'));
        $this->assertSame(1, $found['total']);
        $this->assertSame($item['id'], $this->get("/lookup?number={$item['number']}", self::TEACHER)['json']['item']['id'], 'auch der Nummernscan findet es');

        $back = $this->post("/items/{$item['id']}/restore", [], self::RESP);
        $this->assertSame(200, $back['status'], $back['body']);
        $this->assertSame('present', $back['json']['item']['status']);
        $this->assertNull($back['json']['item']['discarded_on']);
        $this->assertSame(['created', 'discarded', 'restored'], array_column($back['json']['item']['history'], 'kind'));
    }

    public function testDasAuditProtokollNenntBeimAustragenKeinenFreienGrundDieHistorieSchon(): void
    {
        $item = $this->item($this->area('Chemie'));

        $this->assertSame(200, $this->post("/items/{$item['id']}/discard", ['reason' => 'Wasserschaden, Frau Meier hat es fallen lassen'], self::RESP)['status']);

        $entry = array_values(array_filter($this->app->auditLog(), static fn (array $a): bool => $a['action'] === 'inventory_item.discarded'))[0];
        $context = json_decode((string) $entry['context'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('reason', $context);
        $this->assertStringNotContainsString('Meier', (string) $entry['context']);
        $this->assertSame($item['id'], $entry['object_id']);
        $history = $this->get("/items/{$item['id']}", self::RESP)['json']['item']['history'];
        $this->assertSame('Wasserschaden, Frau Meier hat es fallen lassen', $history[1]['reason'], 'die Historie des Einzelstücks behält den Grund');
    }

    public function testAustragenAufEinenTagDerVergangenheitUndNichtDerZukunft(): void
    {
        $id = $this->area('Chemie');
        $item = $this->item($id);
        $dated = $this->headers(self::RESP) + ['TEST_TODAY' => '2090-11-21'];
        $path = '/api/test/dated-inventory/items/' . $item['id'] . '/discard';

        $this->assertSame(400, $this->app->request('POST', $path, $dated, ['reason' => 'x', 'day' => '2090-11-22'])['status'], 'Zukunft');
        $this->assertSame(400, $this->app->request('POST', $path, $dated, ['reason' => 'x', 'day' => '2090-02-30'])['status'], 'kein Datum');
        $this->assertSame(400, $this->app->request('POST', $path, $dated, ['reason' => 'x', 'day' => '21.11.2090'])['status'], 'Format');
        $this->assertSame(400, $this->app->request('POST', $path, $dated, ['reason' => '  '])['status'], 'ohne Grund');
        $this->assertSame(400, $this->app->request('POST', $path, $dated, ['reason' => str_repeat('x', 201)])['status']);
        $ok = $this->app->request('POST', $path, $dated, ['reason' => 'verloren', 'day' => '2090-11-01']);
        $this->assertSame(200, $ok['status'], $ok['body']);
        $this->assertSame('2090-11-01', $ok['json']['item']['discarded_on']);
    }

    public function testAustragenUndZurueckholenSindNurImPassendenZustandMoeglich(): void
    {
        $id = $this->area('Chemie');
        $item = $this->item($id);

        $notDiscarded = $this->post("/items/{$item['id']}/restore", [], self::RESP);
        $this->assertSame(409, $notDiscarded['status']);
        $this->assertSame('item_not_discarded', $notDiscarded['json']['code']);

        $this->assertSame(200, $this->post("/items/{$item['id']}/discard", ['reason' => 'defekt'], self::RESP)['status']);
        $twice = $this->post("/items/{$item['id']}/discard", ['reason' => 'defekt'], self::RESP);
        $this->assertSame(409, $twice['status']);
        $this->assertSame('item_already_discarded', $twice['json']['code']);
        $edit = $this->post("/items/{$item['id']}/update", ['name' => 'X'], self::RESP);
        $this->assertSame(409, $edit['status']);
        $this->assertSame('item_discarded', $edit['json']['code']);
    }

    public function testEndgueltigLoeschenNurWasNieBenutztWurde(): void
    {
        $id = $this->area('Chemie');
        $used = $this->item($id, 'Benutzt');
        $this->post("/items/{$used['id']}/discard", ['reason' => 'defekt'], self::RESP);
        $this->post("/items/{$used['id']}/restore", [], self::RESP);
        $linked = $this->item($id, 'Verknuepft');
        $this->app->pdo()->prepare('INSERT INTO `test_item_links` (`item_id`) VALUES (?)')->execute([$linked['id']]);
        $fresh = $this->item($id, 'Neu');

        $r = $this->post("/items/{$used['id']}/delete", [], self::RESP);
        $this->assertSame(409, $r['status']);
        $this->assertSame('item_linked', $r['json']['code']);
        $this->assertStringContainsString('austragen', $r['json']['error']);
        $this->assertSame(409, $this->post("/items/{$linked['id']}/delete", [], self::RESP)['status'], 'spaetere Stufen melden ihre Verknuepfung am Erweiterungspunkt');
        $this->assertSame(200, $this->post("/items/{$fresh['id']}/delete", [], self::RESP)['status']);
        $this->assertSame(200, $this->get("/items/{$used['id']}", self::RESP)['status']);
    }

    // --- Suche und Seiten ---

    public function testSucheNachNameNummerUndBeschreibungMitSeiten(): void
    {
        $id = $this->area('Chemie');
        $this->item($id, 'Bunsenbrenner', self::RESP, ['description' => 'Gas']);
        $this->item($id, 'Beamer', self::RESP, ['description' => 'Raum 12']);
        $this->item($id, 'Mikroskop');

        $byName = $this->get('/items?q=bunsen', self::TEACHER)['json'];
        $this->assertSame(['Bunsenbrenner'], array_column($byName['items'], 'name'));
        $this->assertSame(['Beamer'], array_column($this->get('/items?q=raum+12', self::TEACHER)['json']['items'], 'name'));
        $this->assertSame(['Mikroskop'], array_column($this->get('/items?q=10000021', self::TEACHER)['json']['items'], 'name'));
        $this->assertSame([], $this->get('/items?q=100%25', self::TEACHER)['json']['items'], 'Platzhalter sind maskiert');

        $page = $this->get('/items?per_page=2&page=2', self::TEACHER)['json'];
        $this->assertSame(['Mikroskop'], array_column($page['items'], 'name'));
        $this->assertSame([2, 2, 3], [$page['page'], $page['per_page'], $page['total']]);
        $this->assertSame(400, $this->get('/items?per_page=500', self::TEACHER)['status']);
        $this->assertSame(400, $this->get('/items?status=alle', self::TEACHER)['status']);
    }
}
