<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Schaeden an Einzelstuecken (Ticket #87, Source of Truth 17.17 Nr. 5, 7) ueber HTTP: POST /api/inventory/damages,
 * GET /api/inventory/damages, POST .../damages/:id/repair. Jeder Schaden ist ein eigener Eintrag; melden darf, wer den Bereich
 * sieht, als repariert markieren nur die Verantwortlichen; der Schaden bleibt dokumentiert und haelt das Einzelstueck am Leben.
 */
final class InventoryDamagesTest extends InventoryTestCase
{
    private string $area;
    /** @var array<string,mixed> */
    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = $this->area('Physik');
        $this->item = $this->item($this->area, 'Beamer');
    }

    private function report(array $body, string $sub = self::TEACHER): array
    {
        return $this->post('/damages', ['item_id' => $this->item['id']] + $body, $sub);
    }

    public function testJedeLehrkraftDieDenBereichSiehtMeldetEinenSchadenMitTextUndDatum(): void
    {
        $r = $this->report(['description' => ' Linse zerkratzt ', 'day' => '2020-03-02']);

        $this->assertSame(201, $r['status'], $r['body']);
        $damage = $r['json']['damage'];
        $this->assertSame('Linse zerkratzt', $damage['description']);
        $this->assertSame('2020-03-02', $damage['reported_on']);
        $this->assertSame('open', $damage['status']);
        $this->assertNull($damage['repaired_on']);
        $this->assertSame(['id' => self::TEACHER, 'login_name' => 'lehrkraft'], $damage['reported_by']);
        $this->assertSame(['id' => $this->item['id'], 'kind' => 'item', 'number' => $this->item['number'], 'name' => 'Beamer'], $damage['subject']);
        $this->assertSame(['id' => $this->area, 'name' => 'Physik', 'kind' => 'general'], $damage['area']);
        $this->assertNull($damage['loan_id']);
    }

    public function testOhneDatumGiltHeuteNachDerUhrDerSchuleUndNieDieZukunft(): void
    {
        $dated = $this->headers(self::TEACHER) + ['TEST_TODAY' => '2090-11-21'];

        $ok = $this->app->request('POST', '/api/test/dated-inventory/damages', $dated, ['item_id' => $this->item['id'], 'description' => 'Kratzer']);
        $future = $this->app->request('POST', '/api/test/dated-inventory/damages', $dated, ['item_id' => $this->item['id'], 'description' => 'Kratzer', 'day' => '2090-11-22']);

        $this->assertSame(201, $ok['status'], $ok['body']);
        $this->assertSame('2090-11-21', $ok['json']['damage']['reported_on']);
        $this->assertSame(400, $future['status']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidReports(): array
    {
        return [
            'ohne Text' => [[]],
            'leerer Text' => [['description' => '   ']],
            'zu langer Text' => [['description' => str_repeat('x', 501)]],
            'kein Text sondern Zahl' => [['description' => 5]],
            'kein Datum' => [['description' => 'x', 'day' => 'gestern']],
        ];
    }

    #[DataProvider('invalidReports')]
    public function testUngueltigeMeldungenKommenAls400(array $body): void
    {
        $r = $this->report($body);

        $this->assertSame(400, $r['status'], $r['body']);
        $this->assertSame('invalid_request', $r['json']['code']);
        $this->assertSame(0, $this->get('/damages', self::RESP)['json']['total']);
    }

    public function testJederSchadenIstEinEigenerEintrag(): void
    {
        $first = $this->report(['description' => 'Kratzer'])['json']['damage'];
        $again = $this->report(['description' => 'Kratzer'])['json']['damage'];
        $other = $this->report(['description' => 'Kabel lose'], self::RESP)['json']['damage'];

        $this->assertCount(3, array_unique([$first['id'], $again['id'], $other['id']]));
        $list = $this->get('/damages', self::TEACHER)['json'];
        $this->assertSame(3, $list['total']);
        $this->assertSame([$other['id'], $again['id'], $first['id']], array_column($list['damages'], 'id'), 'die neueste Meldung zuerst');
    }

    public function testNurWerDenBereichSiehtDarfMeldenSonstGleichwieUnbekannt(): void
    {
        $hiddenArea = $this->area('Geheim', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);
        $hidden = $this->item($hiddenArea, 'Tresor');

        $unknown = $this->post('/damages', ['item_id' => self::UNKNOWN_ID, 'description' => 'x'], self::TEACHER);
        $hiddenReport = $this->post('/damages', ['item_id' => $hidden['id'], 'description' => 'x'], self::TEACHER);
        $outsider = $this->report(['description' => 'x'], self::OUTSIDER);

        $this->assertSame(404, $unknown['status']);
        $this->assertSame('item_not_found', $unknown['json']['code']);
        $this->assertSame([404, $unknown['body']], [$hiddenReport['status'], $hiddenReport['body']]);
        $this->assertSame([404, $unknown['body']], [$outsider['status'], $outsider['body']]);
        $this->assertSame(403, $this->report(['description' => 'x'], self::NOBODY)['status'], 'ohne Recht');
        $this->assertSame(0, $this->get('/damages', self::RESP)['json']['total'], 'nichts wurde gemeldet');
    }

    public function testDieVerwaltungMeldetAuchOhneVerantwortungAberRepariertNicht(): void
    {
        $r = $this->report(['description' => 'Kratzer'], self::MANAGER);

        $this->assertSame(201, $r['status'], 'sie sieht den Bereich');
        $repair = $this->post("/damages/{$r['json']['damage']['id']}/repair", [], self::MANAGER);
        $this->assertSame(403, $repair['status']);
        $this->assertSame('forbidden', $repair['json']['code']);
    }

    public function testEinAusgetragenesEinzelstueckKannKeinenSchadenMehrBekommen(): void
    {
        $this->post("/items/{$this->item['id']}/discard", ['reason' => 'Schrott'], self::RESP);

        $r = $this->report(['description' => 'x']);

        $this->assertSame(409, $r['status']);
        $this->assertSame('item_discarded', $r['json']['code']);
    }

    public function testNurVerantwortlicheMarkierenAlsRepariertDerSchadenBleibtDokumentiert(): void
    {
        $damage = $this->report(['description' => 'Linse zerkratzt', 'day' => '2020-03-02'])['json']['damage'];

        $denied = $this->post("/damages/{$damage['id']}/repair", [], self::TEACHER);
        $this->assertSame(403, $denied['status'], 'sichtbar, aber nicht verantwortlich');
        $this->assertSame('open', $this->get('/damages', self::TEACHER)['json']['damages'][0]['status']);

        $done = $this->post("/damages/{$damage['id']}/repair", ['day' => '2020-03-05'], self::RESP);
        $this->assertSame(200, $done['status'], $done['body']);
        $repaired = $done['json']['damage'];
        $this->assertSame('repaired', $repaired['status']);
        $this->assertSame('2020-03-05', $repaired['repaired_on']);
        $this->assertSame(['id' => self::RESP, 'login_name' => 'verantwortlich'], $repaired['repaired_by']);
        $this->assertSame('Linse zerkratzt', $repaired['description']);
        $this->assertSame('2020-03-02', $repaired['reported_on']);
        $listed = $this->get('/damages', self::TEACHER)['json'];
        $this->assertSame(1, $listed['total'], 'bleibt in der Liste');
        $this->assertSame('repaired', $listed['damages'][0]['status']);
    }

    public function testDoppeltReparierenUndFalschesDatumSindAbgelehnt(): void
    {
        $damage = $this->report(['description' => 'x', 'day' => '2020-03-02'])['json']['damage'];

        $before = $this->post("/damages/{$damage['id']}/repair", ['day' => '2020-03-01'], self::RESP);
        $future = $this->post("/damages/{$damage['id']}/repair", ['day' => '2999-01-01'], self::RESP);
        $ok = $this->post("/damages/{$damage['id']}/repair", [], self::RESP);
        $twice = $this->post("/damages/{$damage['id']}/repair", [], self::RESP);

        $this->assertSame(400, $before['status'], 'vor der Meldung');
        $this->assertSame(400, $future['status']);
        $this->assertSame(200, $ok['status'], $ok['body']);
        $this->assertSame(409, $twice['status']);
        $this->assertSame('damage_already_repaired', $twice['json']['code']);
    }

    public function testZweiGleichzeitigeReparaturenSindEineUndEinKonflikt(): void
    {
        $damage = $this->report(['description' => 'x'])['json']['damage'];
        $call = fn (): array => ['POST', self::API . "/damages/{$damage['id']}/repair", $this->headers(self::RESP), []];

        $statuses = array_column($this->app->requestConcurrently([$call(), $call()]), 'status');

        sort($statuses);
        $this->assertSame([200, 409], $statuses);
    }

    public function testEinVersteckterOderUnbekannterSchadenIstEinsMitUnbekannt(): void
    {
        $hiddenArea = $this->area('Geheim', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);
        $hiddenItem = $this->item($hiddenArea, 'Tresor');
        $hiddenDamage = $this->post('/damages', ['item_id' => $hiddenItem['id'], 'description' => 'x'], self::RESP)['json']['damage'];

        $unknown = $this->post('/damages/' . self::UNKNOWN_ID . '/repair', [], self::TEACHER);
        $hidden = $this->post("/damages/{$hiddenDamage['id']}/repair", [], self::TEACHER);

        $this->assertSame(404, $unknown['status']);
        $this->assertSame('damage_not_found', $unknown['json']['code']);
        $this->assertSame([404, $unknown['body']], [$hidden['status'], $hidden['body']]);
    }

    public function testListeFiltertNachStatusBereichUndEinzelstueckUndZaehltNurSichtbares(): void
    {
        $hiddenArea = $this->area('Geheim', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);
        $hiddenItem = $this->item($hiddenArea, 'Tresor');
        $this->post('/damages', ['item_id' => $hiddenItem['id'], 'description' => 'versteckt'], self::RESP);
        $second = $this->item($this->area, 'Overhead');
        $open = $this->report(['description' => 'offen'])['json']['damage'];
        $fixed = $this->report(['description' => 'behoben'])['json']['damage'];
        $this->post("/damages/{$fixed['id']}/repair", [], self::RESP);
        $this->post('/damages', ['item_id' => $second['id'], 'description' => 'Lampe'], self::TEACHER);

        $this->assertSame(3, $this->get('/damages', self::TEACHER)['json']['total'], 'ohne den versteckten Bereich');
        $this->assertSame(4, $this->get('/damages', self::RESP)['json']['total']);
        $this->assertSame(2, $this->get('/damages?status=open', self::TEACHER)['json']['total']);
        $this->assertSame([$fixed['id']], array_column($this->get('/damages?status=repaired', self::TEACHER)['json']['damages'], 'id'));
        $this->assertSame(2, $this->get("/damages?item_id={$this->item['id']}", self::TEACHER)['json']['total']);
        $this->assertSame(1, $this->get('/damages?q=lampe', self::TEACHER)['json']['total'], 'Suche im Text');
        $this->assertSame(1, $this->get('/damages?q=overhead', self::TEACHER)['json']['total'], 'Suche im Namen des Einzelstuecks');
        $this->assertSame(3, $this->get("/damages?area_id={$this->area}", self::RESP)['json']['total']);
        $this->assertSame(404, $this->get("/damages?area_id={$hiddenArea}", self::TEACHER)['status']);
        $this->assertSame(404, $this->get("/damages?item_id={$hiddenItem['id']}", self::TEACHER)['status']);
        $this->assertSame(400, $this->get('/damages?status=halb', self::TEACHER)['status']);
        $this->assertSame($open['id'], $this->get('/damages?status=open&per_page=1&page=2', self::TEACHER)['json']['damages'][0]['id'] ?? null, 'Seiten');
    }

    public function testEinEinzelstueckMitSchadenLaesstSichNichtEndgueltigLoeschenAuchWennRepariert(): void
    {
        $damage = $this->report(['description' => 'x'])['json']['damage'];
        $this->post("/damages/{$damage['id']}/repair", [], self::RESP);

        $r = $this->post("/items/{$this->item['id']}/delete", [], self::RESP);

        $this->assertSame(409, $r['status']);
        $this->assertSame('item_linked', $r['json']['code']);
        $this->assertSame(200, $this->get("/items/{$this->item['id']}", self::RESP)['status']);
        $clean = $this->item($this->area, 'Sauber');
        $this->assertSame(200, $this->post("/items/{$clean['id']}/delete", [], self::RESP)['status'], 'ohne Schaden bleibt Loeschen moeglich');
    }

    public function testDasEinzelstueckZeigtSeineSchaedenUnterDemEigenenEndpunkt(): void
    {
        $this->report(['description' => 'Kratzer']);
        $this->report(['description' => 'Kabel lose'], self::RESP);

        $r = $this->get("/items/{$this->item['id']}/damages", self::TEACHER);

        $this->assertSame(200, $r['status']);
        $this->assertSame(['Kabel lose', 'Kratzer'], array_column($r['json']['damages'], 'description'));
        $this->assertSame(404, $this->get('/items/' . self::UNKNOWN_ID . '/damages', self::TEACHER)['status']);
    }

    public function testSchadenWerdenImAuditProtokollOhneTextVermerkt(): void
    {
        $damage = $this->report(['description' => 'Name Max Mustermann'])['json']['damage'];
        $this->post("/damages/{$damage['id']}/repair", [], self::RESP);

        $log = $this->app->auditLog();
        $actions = array_column($log, 'action');
        $this->assertContains('inventory_damage.reported', $actions);
        $this->assertContains('inventory_damage.repaired', $actions);
        $this->assertStringNotContainsString('Mustermann', json_encode($log, JSON_THROW_ON_ERROR));
    }

    /** Vorbereitung fuer #89: ein Schaden an einem Exemplar haengt an der Ausleihe, in der er entstand; der Dienst laeuft in der Transaktion des Aufrufers. */
    public function testEinSchadenLaesstSichAnEineAusleiheHaengen(): void
    {
        $loan = '89898989-0000-4589-8589-000000000001';

        $r = $this->app->request('POST', '/api/test/inventory-damage-for-loan', $this->headers(self::MANAGER), ['item_id' => $this->item['id'], 'loan_id' => $loan, 'description' => 'Seite eingerissen']);

        $this->assertSame(201, $r['status'], $r['body']);
        $damage = $this->get('/damages', self::TEACHER)['json']['damages'][0];
        $this->assertSame($loan, $damage['loan_id']);
        $this->assertSame('Seite eingerissen', $damage['description']);
        $this->assertSame(['id' => self::MANAGER, 'login_name' => 'verwaltung'], $damage['reported_by']);
        $this->assertContains('inventory_damage.reported', array_column($this->app->auditLog(), 'action'));
    }
}
