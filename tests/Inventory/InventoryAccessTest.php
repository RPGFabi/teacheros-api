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

    /** Feinschnitt zu #85: `inventory.manage` sieht alle Bereiche samt Inhalt, ändert aber nur dort etwas, wo das Konto verantwortlich ist. */
    public function testDieVerwaltungMitInventoryManageSiehtAlleInhalteNurLesend(): void
    {
        $manageAndView = '86868686-0000-4586-8586-0000000000b1';
        $this->app->createAccount($manageAndView, 'active', null, 'beides');
        $this->app->grantPermission($manageAndView, 'inventory.manage');
        $this->app->grantPermission($manageAndView, 'inventory.view');

        // MANAGER nur mit inventory.manage, ADMIN ueber Wildcard, dazu ein Konto mit beiden Rechten.
        foreach ([self::MANAGER, self::ADMIN, $manageAndView] as $sub) {
            $items = $this->get('/items', $sub);
            $this->assertSame(200, $items['status'], $sub);
            $this->assertSame(1, $items['json']['total'], $sub . ': Anzahl enthaelt auch den Bereich, den nur die Verwaltung sieht');
            $this->assertSame(200, $this->get("/items/{$this->hiddenItem['id']}", $sub)['status'], $sub);
            $this->assertSame(1, $this->get('/items?q=Geheim', $sub)['json']['total'], $sub . ': Suche');
            $this->assertSame($this->hiddenItem['id'], $this->get("/lookup?number={$this->hiddenItem['number']}", $sub)['json']['item']['id'], $sub . ': Nummernsuche');
            $this->assertSame(1, $this->get("/stocks?area_id={$this->hidden}", $sub)['json']['total'], $sub);
            $this->assertSame(200, $this->get("/stocks/{$this->hiddenStock['id']}", $sub)['status'], $sub);
            $this->assertSame(200, $this->get("/stocks/{$this->hiddenStock['id']}/entries", $sub)['status'], $sub);
            $this->assertSame(['Tresor'], array_column($this->get("/locations?area_id={$this->hidden}", $sub)['json']['locations'], 'name'), $sub);
            $this->assertCount(2, $this->get('/areas', $sub)['json']['areas'], $sub);
        }

        // Schreiben in einen nur verwalteten Bereich: sichtbar, aber nicht verantwortlich = 403 (nicht 404).
        foreach ([self::MANAGER, self::ADMIN, $manageAndView] as $sub) {
            foreach ([
                ['/items', ['area_id' => $this->hidden, 'name' => 'X']],
                ["/items/{$this->hiddenItem['id']}/update", ['name' => 'X']],
                ["/items/{$this->hiddenItem['id']}/discard", ['reason' => 'x']],
                ["/items/{$this->hiddenItem['id']}/delete", []],
                ['/stocks', ['area_id' => $this->hidden, 'name' => 'X', 'unit' => 'g']],
                ["/stocks/{$this->hiddenStock['id']}/receipt", ['quantity' => 1]],
                ["/stocks/{$this->hiddenStock['id']}/correction", ['quantity' => 1]],
                ["/stocks/{$this->hiddenStock['id']}/discard", ['quantity' => 1, 'reason' => 'x']],
                ['/locations', ['area_id' => $this->hidden, 'name' => 'X']],
                ["/locations/{$this->hiddenLocation['id']}/delete", []],
            ] as [$path, $body]) {
                $r = $this->post($path, $body, $sub);
                $this->assertSame(403, $r['status'], "$sub $path");
                $this->assertSame('forbidden', $r['json']['code'], "$sub $path");
            }
        }

        // Rechte je Bereich: sehen ja, entnehmen und pflegen nein (die Entnahme-Einstellung "managers" gilt nur fuer Verantwortliche).
        $open = array_column($this->get('/areas', self::MANAGER)['json']['areas'], null, 'id')[$this->open];
        $this->assertSame(['view' => true, 'withdraw' => false, 'manage_content' => false], $open['access']);
        $this->assertSame(['view' => true, 'withdraw' => false, 'manage_content' => false], array_column($this->get('/areas', self::ADMIN)['json']['areas'], null, 'id')[$this->hidden]['access']);

        // Ist die Verwaltung selbst verantwortlich, pflegt sie dort den Inhalt.
        $this->post("/areas/{$this->hidden}/responsibles", ['account_ids' => [self::RESP, self::MANAGER]], self::MANAGER);
        $this->assertSame(201, $this->post('/items', ['area_id' => $this->hidden, 'name' => 'Eigenes'], self::MANAGER)['status']);
        $this->assertSame(['view' => true, 'withdraw' => true, 'manage_content' => true], array_column($this->get('/areas', self::MANAGER)['json']['areas'], null, 'id')[$this->hidden]['access']);
    }

    /**
     * Wer entnehmen darf, sieht den Bereich auch (Source of Truth 17.17 Nr. 3): Sichtbarkeit `teachers` mit Entnahmerecht `selected` zeigt
     * den Bereich auch einem ausgewählten Konto ohne Lehrkraftrolle. Erwartet sind Literale je (Sichtbarkeit, Entnahme) und Konto:
     * [sieht, entnimmt]; OUTSIDER ist keine Lehrkraft, TEACHER ist eine.
     */
    public function testWerEntnehmenDarfSiehtDenBereichAuchInAllenKombinationen(): void
    {
        $table = [
            // [Sichtbarkeit, Entnahme] => [ausgewählt: OUTSIDER => [OUTSIDER sieht, entnimmt, TEACHER sieht, entnimmt], ausgewählt: TEACHER => [...]]
            'teachers/teachers' => [[false, false, true, true], [false, false, true, true]],
            'teachers/selected' => [[true, true, true, false], [false, false, true, true]],
            'teachers/managers' => [[false, false, true, false], [false, false, true, false]],
            'selected/selected' => [[true, true, false, false], [false, false, true, true]],
            'selected/managers' => [[true, false, false, false], [false, false, true, false]],
            'managers/managers' => [[false, false, false, false], [false, false, false, false]],
        ];
        $areas = [];
        foreach (array_keys($table) as $combo) {
            [$visibility, $withdrawal] = explode('/', $combo);
            foreach ([0 => self::OUTSIDER, 1 => self::TEACHER] as $variant => $selected) {
                $id = $this->area("{$combo} {$variant}", [self::RESP], ['visibility' => $visibility, 'withdrawal' => $withdrawal]);
                $this->assertSame(200, $this->post("/areas/{$id}/selected-accounts", ['account_ids' => [$selected]], self::MANAGER)['status']);
                $areas[$combo][$variant] = $id;
            }
        }

        foreach ([self::OUTSIDER => 0, self::TEACHER => 2] as $sub => $offset) {
            $listed = array_column($this->get('/areas', $sub)['json']['areas'], 'access', 'id');
            foreach ($table as $combo => $variants) {
                foreach ($variants as $variant => $expected) {
                    $access = $listed[$areas[$combo][$variant]] ?? ['view' => false, 'withdraw' => false];
                    $this->assertSame([$expected[$offset], $expected[$offset + 1]], [$access['view'], $access['withdraw']], "{$combo}, ausgewählt " . ($variant === 0 ? 'OUTSIDER' : 'TEACHER') . ", Konto {$sub}");
                }
            }
        }
    }

    public function testEinAusgewaehltesKontoOhneLehrkraftrolleEntnimmtAusEinemBereichNurFuerAusgewaehlte(): void
    {
        $area = $this->area('Werkraum', [self::RESP], ['visibility' => 'teachers', 'withdrawal' => 'selected']);
        $this->post("/areas/{$area}/selected-accounts", ['account_ids' => [self::OUTSIDER]], self::MANAGER);
        $stock = $this->stock($area, 'Leim', 'ml');
        $this->post("/stocks/{$stock['id']}/receipt", ['quantity' => 10], self::RESP);

        $this->assertSame(200, $this->get("/stocks/{$stock['id']}", self::OUTSIDER)['status']);
        $this->assertSame(200, $this->post("/stocks/{$stock['id']}/withdrawal", ['quantity' => 1], self::OUTSIDER)['status']);
        $this->assertSame(403, $this->post("/stocks/{$stock['id']}/withdrawal", ['quantity' => 1], self::TEACHER)['status'], 'sichtbar für alle Lehrkräfte, entnehmen nur die Ausgewählten');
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
