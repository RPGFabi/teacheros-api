<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

/**
 * "Wer einen Bereich nicht sehen darf, erfaehrt auch ueber Suche und Direktaufruf nichts davon" (Ticket #86, Source of Truth 17.17 Nr. 3):
 * Objekte eines unsichtbaren Bereichs antworten genau wie unbekannte Kennungen (404, gleicher Text), in Listen, Suche, Anzahl,
 * Fehlertexten und beim Nummernscan. Wer sichtbar, aber nicht verantwortlich ist, bekommt bei Aenderungen 403.
 */
final class InventoryAccessTest extends InventoryTestCase
{
    private string $hidden;
    private string $open;
    private array $hiddenItem;
    private array $hiddenStock;
    private array $hiddenLocation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hidden = $this->area('Gefahrstoffe', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);
        $this->open = $this->area('Physik', [self::TEACHER]);
        $this->hiddenItem = $this->item($this->hidden, 'Geheimes Mikroskop');
        $this->hiddenStock = $this->stock($this->hidden, 'Geheimsäure');
        $this->hiddenLocation = $this->post('/locations', ['area_id' => $this->hidden, 'name' => 'Tresor'], self::RESP)['json']['location'];
    }

    /** Die Antwort ist fuer Unbekanntes und Verstecktes dieselbe, bis auf nichts. */
    private function assertSameAsUnknown(array $hiddenResponse, array $unknownResponse, string $what): void
    {
        $this->assertSame(404, $hiddenResponse['status'], $what);
        $this->assertSame($unknownResponse['status'], $hiddenResponse['status'], $what);
        $this->assertSame($unknownResponse['body'], $hiddenResponse['body'], $what);
    }

    public function testDirektaufrufVersteckterObjekteIstEinsMitUnbekannten(): void
    {
        $unknown = self::UNKNOWN_ID;
        $this->assertSameAsUnknown($this->get("/items/{$this->hiddenItem['id']}", self::TEACHER), $this->get("/items/{$unknown}", self::TEACHER), 'Einzelstueck');
        $this->assertSameAsUnknown($this->get("/stocks/{$this->hiddenStock['id']}", self::TEACHER), $this->get("/stocks/{$unknown}", self::TEACHER), 'Bestand');
        $this->assertSameAsUnknown($this->get("/stocks/{$this->hiddenStock['id']}/entries", self::TEACHER), $this->get("/stocks/{$unknown}/entries", self::TEACHER), 'Buchungen');
        $this->assertSameAsUnknown($this->get("/items?area_id={$this->hidden}", self::TEACHER), $this->get("/items?area_id={$unknown}", self::TEACHER), 'Einzelstuecke des Bereichs');
        $this->assertSameAsUnknown($this->get("/stocks?area_id={$this->hidden}", self::TEACHER), $this->get("/stocks?area_id={$unknown}", self::TEACHER), 'Bestaende des Bereichs');
        $this->assertSameAsUnknown($this->get("/locations?area_id={$this->hidden}", self::TEACHER), $this->get("/locations?area_id={$unknown}", self::TEACHER), 'Lagerorte des Bereichs');
    }

    public function testAenderungenAnVersteckterObjektenSindEbenfalls404UndKein403(): void
    {
        $unknown = self::UNKNOWN_ID;
        $cases = [
            ['/items', ['area_id' => $this->hidden, 'name' => 'X'], ['area_id' => $unknown, 'name' => 'X']],
            ["/items/{$this->hiddenItem['id']}/update", ['name' => 'X'], null],
            ["/items/{$this->hiddenItem['id']}/discard", ['reason' => 'x'], null],
            ["/items/{$this->hiddenItem['id']}/restore", [], null],
            ["/items/{$this->hiddenItem['id']}/delete", [], null],
            ['/stocks', ['area_id' => $this->hidden, 'name' => 'X', 'unit' => 'g'], ['area_id' => $unknown, 'name' => 'X', 'unit' => 'g']],
            ["/stocks/{$this->hiddenStock['id']}/receipt", ['quantity' => 1], null],
            ["/stocks/{$this->hiddenStock['id']}/correction", ['quantity' => 1], null],
            ["/stocks/{$this->hiddenStock['id']}/discard", ['quantity' => 1, 'reason' => 'x'], null],
            ["/stocks/{$this->hiddenStock['id']}/update", ['name' => 'X', 'unit' => 'g'], null],
            ["/stocks/{$this->hiddenStock['id']}/delete", [], null],
            ['/locations', ['area_id' => $this->hidden, 'name' => 'X'], ['area_id' => $unknown, 'name' => 'X']],
            ["/locations/{$this->hiddenLocation['id']}/update", ['name' => 'X'], null],
            ["/locations/{$this->hiddenLocation['id']}/delete", [], null],
        ];
        foreach ($cases as [$path, $body, $unknownBody]) {
            $hidden = $this->post($path, $body, self::TEACHER);
            $reference = $unknownBody === null
                ? $this->post(str_replace([$this->hiddenItem['id'], $this->hiddenStock['id'], $this->hiddenLocation['id']], $unknown, $path), $body, self::TEACHER)
                : $this->post($path, $unknownBody, self::TEACHER);
            $this->assertSameAsUnknown($hidden, $reference, $path);
        }
    }

    public function testSucheUndAnzahlZaehlenVersteckteObjekteNichtMit(): void
    {
        $this->item($this->open, 'Offenes Mikroskop', self::TEACHER);
        $this->stock($this->open, 'Offene Säure', 'ml', self::TEACHER);

        $items = $this->get('/items', self::TEACHER)['json'];
        $this->assertSame(['Offenes Mikroskop'], array_column($items['items'], 'name'));
        $this->assertSame(1, $items['total']);
        $this->assertSame(0, $this->get('/items?q=Geheimes', self::TEACHER)['json']['total']);
        $this->assertSame(0, $this->get('/items?q=' . $this->hiddenItem['number'], self::TEACHER)['json']['total'], 'auch nicht ueber die Nummer');
        $this->assertSame(0, $this->get('/items?status=all&q=Mikroskop+Geheimes', self::TEACHER)['json']['total']);
        $stocks = $this->get('/stocks', self::TEACHER)['json'];
        $this->assertSame(['Offene Säure'], array_column($stocks['stocks'], 'name'));
        $this->assertSame(1, $stocks['total']);
        $this->assertSame(0, $this->get('/stocks?q=Geheim', self::TEACHER)['json']['total']);
        $this->assertSame(2, $this->get('/items', self::RESP)['json']['total'], 'wer verantwortlich ist, sieht beides');
    }

    public function testNummernscanVersteckterOderUnbekannterNummernAntwortetGleich(): void
    {
        $this->app->request('POST', '/api/test/inventory-reserve', $this->headers(self::MANAGER), ['barcode' => 'FREMD-1']);
        $unknown = $this->get('/lookup?number=99999999', self::TEACHER);

        $this->assertSameAsUnknown($this->get("/lookup?number={$this->hiddenItem['number']}", self::TEACHER), $unknown, 'Nummer eines versteckten Einzelstuecks');
        $this->assertSameAsUnknown($this->get('/lookup?number=FREMD-1', self::TEACHER), $unknown, 'fremder Strichcode ohne aufloesbaren Traeger');
        $this->assertSameAsUnknown($this->get('/lookup', self::TEACHER), $unknown, 'ohne Nummer');
        $this->assertSame('number_not_found', $unknown['json']['code']);
        $this->assertSame($this->hiddenItem['id'], $this->get("/lookup?number={$this->hiddenItem['number']}", self::RESP)['json']['item']['id']);
    }

    public function testEineNummerNennenFuehrtNieZuNumberTakenFuerVersteckteObjekte(): void
    {
        // Ein Einzelstueck waehlt keine Nummer: es gibt keinen Weg, eine Nummer vorzuschlagen und aus 409 auf Verstecktes zu schliessen.
        $r = $this->post('/items', ['area_id' => $this->open, 'name' => 'X', 'number' => $this->hiddenItem['number']], self::TEACHER);

        $this->assertSame(201, $r['status'], 'TEACHER ist hier verantwortlich; die mitgeschickte Nummer wird ignoriert');
        $this->assertNotSame($this->hiddenItem['number'], $r['json']['item']['number']);
    }

    public function testSichtbarAberNichtVerantwortlichBedeutet403(): void
    {
        $physikItem = $this->item($this->open, 'Beamer', self::TEACHER);

        foreach ([['/items', ['area_id' => $this->open, 'name' => 'X']], ["/items/{$physikItem['id']}/update", ['name' => 'X']], ["/items/{$physikItem['id']}/delete", []], ['/stocks', ['area_id' => $this->open, 'name' => 'X', 'unit' => 'g']], ['/locations', ['area_id' => $this->open, 'name' => 'X']]] as [$path, $body]) {
            $r = $this->post($path, $body, self::RESP);
            $this->assertSame(403, $r['status'], $path);
            $this->assertSame('forbidden', $r['json']['code'], $path);
        }
    }

    public function testDieVerwaltungMitInventoryManageSiehtKeineInhalte(): void
    {
        $manageAndView = '86868686-0000-4586-8586-0000000000b1';
        $this->app->createAccount($manageAndView, 'active', null, 'beides');
        $this->app->grantPermission($manageAndView, 'inventory.manage');
        $this->app->grantPermission($manageAndView, 'inventory.view');

        $this->assertSame(403, $this->get('/items', self::MANAGER)['status'], 'ohne inventory.view');
        foreach ([$manageAndView, self::ADMIN] as $sub) {
            $this->assertSame(0, $this->get('/items', $sub)['json']['total'], $sub);
            $this->assertSame(404, $this->get("/items/{$this->hiddenItem['id']}", $sub)['status'], $sub . ': die Wildcard hebt die Policy nicht auf');
            $this->assertSame(404, $this->post('/items', ['area_id' => $this->open, 'name' => 'X'], $sub)['status'], $sub);
        }
        $this->assertCount(2, $this->get('/areas', $manageAndView)['json']['areas'], 'die Bereiche selbst sieht die Verwaltung');
    }

    public function testEinEntzogenerZugangWirktSofort(): void
    {
        $area = $this->area('Bio', [self::RESP], ['visibility' => 'selected', 'withdrawal' => 'selected']);
        $item = $this->item($area);
        $this->post("/areas/{$area}/selected-accounts", ['account_ids' => [self::OUTSIDER]], self::MANAGER);
        $this->assertSame(200, $this->get("/items/{$item['id']}", self::OUTSIDER)['status']);

        $this->post("/areas/{$area}/selected-accounts", ['account_ids' => []], self::MANAGER);

        $this->assertSame(404, $this->get("/items/{$item['id']}", self::OUTSIDER)['status']);
        $this->post("/areas/{$area}/responsibles", ['account_ids' => []], self::MANAGER);
        $this->assertSame(404, $this->get("/items/{$item['id']}", self::RESP)['status'], 'auch Verantwortliche verlieren den Zugang, wenn sie nicht mehr eingetragen sind und nicht ausgewaehlt');
    }

    public function testDieModulpruefungLaeuftAuchBeiInhalten(): void
    {
        $this->app->resetModules();

        foreach (['/items', '/stocks', '/locations?area_id=' . $this->open, '/lookup?number=1'] as $path) {
            $r = $this->get($path, self::RESP);
            $this->assertSame('module_disabled', $r['json']['code'], $path);
        }
        $r = $this->app->request('GET', '/api/test/observe-inventory/items', $this->headers(self::NOBODY));
        $this->assertSame('module_disabled', $r['json']['code'], 'vor dem fehlenden Recht');
    }

    public function testFehlendesRechtAnInhaltenIst403(): void
    {
        foreach (['/items', '/stocks', '/lookup?number=1', '/locations?area_id=' . $this->open] as $path) {
            $r = $this->get($path, self::NOBODY);
            $this->assertSame(403, $r['status'], $path);
            $this->assertSame('forbidden', $r['json']['code'], $path);
        }
    }
}
