<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Entnahme und Mindestbestand (Ticket #87, Source of Truth 17.17 Nr. 3, 5) ueber HTTP: POST /api/inventory/stocks/:id/withdrawal
 * und GET /api/inventory/stocks?below_minimum=1. Entnommen wird ueber das Buchungsjournal; die Menge wird auch bei gleichzeitigen
 * Entnahmen nie negativ.
 */
final class InventoryWithdrawalsTest extends InventoryTestCase
{
    private string $area;
    /** @var array<string,mixed> */
    private array $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = $this->area('Chemie');
        $this->stock = $this->stock($this->area, 'Calciumchlorid', 'g', self::RESP, ['minimum' => 5]);
        $this->post("/stocks/{$this->stock['id']}/receipt", ['quantity' => 10], self::RESP);
    }

    private function withdraw(array $body, string $sub = self::TEACHER, ?string $id = null): array
    {
        return $this->post('/stocks/' . ($id ?? $this->stock['id']) . '/withdrawal', $body, $sub);
    }

    public function testEineLehrkraftEntnimmtMitMengeDatumUndKontoUndDasJournalFuehrtEs(): void
    {
        $r = $this->withdraw(['quantity' => '2,5', 'day' => '2020-03-02', 'reason' => 'Versuch 8b']);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('7.5', $r['json']['stock']['quantity']);
        $entries = $this->get("/stocks/{$this->stock['id']}/entries", self::RESP)['json']['entries'];
        $this->assertSame('withdrawal', $entries[0]['kind']);
        $this->assertSame('-2.5', $entries[0]['quantity']);
        $this->assertSame('7.5', $entries[0]['resulting_quantity']);
        $this->assertSame('2020-03-02', $entries[0]['day']);
        $this->assertSame('Versuch 8b', $entries[0]['reason']);
        $this->assertSame(['id' => self::TEACHER, 'login_name' => 'lehrkraft'], $entries[0]['account']);
    }

    public function testWerBuchteSehenImJournalNurDieVerantwortlichenUndDieVerwaltung(): void
    {
        $this->withdraw(['quantity' => 1, 'reason' => 'Versuch']);
        $path = "/stocks/{$this->stock['id']}/entries";

        // RESP verantwortet den Bereich, MANAGER hat nur inventory.manage, ADMIN hat es über das Wildcard-Recht.
        foreach ([self::RESP, self::MANAGER, self::ADMIN] as $sub) {
            $entries = $this->get($path, $sub)['json']['entries'];
            $this->assertSame(['id' => self::TEACHER, 'login_name' => 'lehrkraft'], $entries[0]['account'], $sub);
            $this->assertSame(['id' => self::RESP, 'login_name' => 'verantwortlich'], $entries[1]['account'], $sub);
        }

        // Alle anderen sehen die Buchungen, aber nicht, wer gebucht hat (auch nicht die eigene Buchung).
        foreach ([self::TEACHER] as $sub) {
            $r = $this->get($path, $sub);
            $this->assertSame(200, $r['status'], $sub);
            $this->assertSame(['withdrawal', 'receipt'], array_column($r['json']['entries'], 'kind'), $sub);
            $this->assertSame([null, null], array_column($r['json']['entries'], 'account'), $sub);
            $this->assertStringNotContainsString('verantwortlich', $r['body'], $sub);
            $this->assertStringNotContainsString(self::RESP, $r['body'], $sub);
        }
    }

    public function testOhneDatumGiltHeuteNachDerUhrDerSchule(): void
    {
        $dated = $this->headers(self::TEACHER) + ['TEST_TODAY' => '2090-11-21'];

        $this->app->request('POST', "/api/test/dated-inventory/stocks/{$this->stock['id']}/withdrawal", $dated, ['quantity' => 1]);
        $future = $this->app->request('POST', "/api/test/dated-inventory/stocks/{$this->stock['id']}/withdrawal", $dated, ['quantity' => 1, 'day' => '2090-11-22']);

        $this->assertSame(400, $future['status'], 'ein Tag nach heute');
        $entries = $this->get("/stocks/{$this->stock['id']}/entries", self::TEACHER)['json']['entries'];
        $this->assertSame('2090-11-21', $entries[0]['day']);
        $this->assertSame('withdrawal', $entries[0]['kind']);
        $this->assertCount(2, $entries, 'Zugang und eine Entnahme');
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidWithdrawals(): array
    {
        return [
            'ohne Menge' => [[]],
            'Menge 0' => [['quantity' => 0]],
            'negative Menge' => [['quantity' => -1]],
            'Menge Text' => [['quantity' => 'viel']],
            'vier Nachkommastellen' => [['quantity' => '0.0001']],
            'kein Datum' => [['quantity' => 1, 'day' => 'gestern']],
            'Datum in der Zukunft' => [['quantity' => 1, 'day' => '2999-01-01']],
            'zu langer Grund' => [['quantity' => 1, 'reason' => str_repeat('x', 201)]],
        ];
    }

    #[DataProvider('invalidWithdrawals')]
    public function testUngueltigeEntnahmenKommenAls400OhneBuchung(array $body): void
    {
        $r = $this->withdraw($body);

        $this->assertSame(400, $r['status'], $r['body']);
        $this->assertSame('invalid_request', $r['json']['code']);
        $this->assertSame('10', $this->get("/stocks/{$this->stock['id']}", self::TEACHER)['json']['stock']['quantity']);
        $this->assertSame(1, $this->get("/stocks/{$this->stock['id']}/entries", self::TEACHER)['json']['total']);
    }

    public function testZuVielEntnehmenIstEinKonfliktMitDerAktuellenMenge(): void
    {
        $r = $this->withdraw(['quantity' => '10.001']);

        $this->assertSame(409, $r['status']);
        $this->assertSame('stock_insufficient', $r['json']['code']);
        $this->assertSame('10', $r['json']['current_quantity']);
        $this->assertSame('10.001', $r['json']['requested_quantity']);
        $this->assertSame('g', $r['json']['unit']);
        $this->assertSame(200, $this->withdraw(['quantity' => '10'])['status'], 'genau die vorhandene Menge geht');
        $this->assertSame('0', $this->get("/stocks/{$this->stock['id']}", self::TEACHER)['json']['stock']['quantity']);
    }

    public function testGleichzeitigeEntnahmenMachenDieMengeNieNegativ(): void
    {
        $call = fn (): array => ['POST', self::API . "/stocks/{$this->stock['id']}/withdrawal", $this->headers(self::TEACHER), ['quantity' => 3]];

        $results = $this->app->requestConcurrently([$call(), $call(), $call(), $call(), $call()]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 200, 200, 409, 409], $statuses, 'bei 10 und je 3 passen genau drei');
        $stock = $this->get("/stocks/{$this->stock['id']}", self::TEACHER)['json']['stock'];
        $this->assertSame('1', $stock['quantity']);
        $journal = $this->get("/stocks/{$this->stock['id']}/entries", self::TEACHER)['json'];
        $this->assertSame(4, $journal['total'], 'Zugang und drei Entnahmen, keine fuer die abgelehnten');
        $this->assertSame(['1', '4', '7', '10'], array_column($journal['entries'], 'resulting_quantity'), 'lueckenlose Stufen');
    }

    public function testDasEntnahmerechtGiltJeBereich(): void
    {
        $managersOnly = $this->area('Giftschrank', [self::RESP], ['withdrawal' => 'managers']);
        $locked = $this->stock($managersOnly, 'Cyanid', 'g');
        $this->post("/stocks/{$locked['id']}/receipt", ['quantity' => 5], self::RESP);
        $selected = $this->area('Sammlung', [self::RESP], ['visibility' => 'selected', 'withdrawal' => 'selected']);
        $picked = $this->stock($selected, 'Magnete', 'Stück');
        $this->post("/stocks/{$picked['id']}/receipt", ['quantity' => 5], self::RESP);
        $this->post("/areas/{$selected}/selected-accounts", ['account_ids' => [self::TEACHER]], self::MANAGER);

        $this->assertSame(200, $this->withdraw(['quantity' => 1], self::RESP)['status'], 'Verantwortliche entnehmen immer');
        $this->assertSame(200, $this->withdraw(['quantity' => 1], self::RESP, $locked['id'])['status'], 'auch bei Entnahme nur fuer Verantwortliche');
        $forbidden = $this->withdraw(['quantity' => 1], self::TEACHER, $locked['id']);
        $this->assertSame(403, $forbidden['status'], 'sichtbar, aber nicht entnahmeberechtigt');
        $this->assertSame('forbidden', $forbidden['json']['code']);
        $this->assertSame(200, $this->withdraw(['quantity' => 1], self::TEACHER, $picked['id'])['status'], 'ausgewaehlt');
        $this->assertSame('4', $this->get("/stocks/{$locked['id']}", self::RESP)['json']['stock']['quantity'], 'die abgelehnte Entnahme buchte nichts');
    }

    public function testOhneSichtAufDenBereichIstEsEinsMitUnbekannt(): void
    {
        $selected = $this->area('Sammlung', [self::RESP], ['visibility' => 'selected', 'withdrawal' => 'selected']);
        $hidden = $this->stock($selected, 'Magnete', 'Stück');
        $this->post("/stocks/{$hidden['id']}/receipt", ['quantity' => 5], self::RESP);

        $unknown = $this->withdraw(['quantity' => 1], self::TEACHER, self::UNKNOWN_ID);
        $notSelected = $this->withdraw(['quantity' => 1], self::TEACHER, $hidden['id']);
        $outsider = $this->withdraw(['quantity' => 1], self::OUTSIDER);

        $this->assertSame(404, $unknown['status']);
        $this->assertSame('stock_not_found', $unknown['json']['code']);
        $this->assertSame([$unknown['status'], $unknown['body']], [$notSelected['status'], $notSelected['body']], 'nicht ausgewaehlt = unbekannt');
        $this->assertSame([$unknown['status'], $unknown['body']], [$outsider['status'], $outsider['body']], 'keine Lehrkraft = unbekannt');
        $this->assertSame('5', $this->get("/stocks/{$hidden['id']}", self::RESP)['json']['stock']['quantity']);
    }

    public function testDieVerwaltungSiehtNurUndEntnimmtNichtOhneEntnahmerecht(): void
    {
        $managersOnly = $this->area('Giftschrank', [self::RESP], ['withdrawal' => 'managers']);
        $locked = $this->stock($managersOnly, 'Cyanid', 'g');
        $this->post("/stocks/{$locked['id']}/receipt", ['quantity' => 5], self::RESP);

        foreach ([self::MANAGER, self::ADMIN] as $sub) {
            $r = $this->withdraw(['quantity' => 1], $sub, $locked['id']);
            $this->assertSame(403, $r['status'], $sub);
        }
    }

    public function testOhneRechtOderModulKommtEs403(): void
    {
        $this->assertSame(403, $this->withdraw(['quantity' => 1], self::NOBODY)['status']);
        $this->app->resetModules();
        $r = $this->withdraw(['quantity' => 1]);
        $this->assertSame(403, $r['status']);
        $this->assertSame('module_disabled', $r['json']['code']);
    }

    public function testEineAusgetrageneMengeLaesstSichNichtMehrEntnehmenAberDieLeereMengeIstEinKonflikt(): void
    {
        $this->post("/stocks/{$this->stock['id']}/discard", ['quantity' => 10, 'reason' => 'weg'], self::RESP);

        $r = $this->withdraw(['quantity' => 1]);

        $this->assertSame(409, $r['status']);
        $this->assertSame('0', $r['json']['current_quantity']);
    }

    public function testDieListeUnterMindestbestandZeigtNurSichtbareBestaendeUnterIhrerGrenze(): void
    {
        $other = $this->stock($this->area, 'Natriumchlorid', 'g', self::RESP, ['minimum' => 5]);
        $this->post("/stocks/{$other['id']}/receipt", ['quantity' => 50], self::RESP);
        $noMinimum = $this->stock($this->area, 'Sand', 'kg');
        $hiddenArea = $this->area('Geheim', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);
        $hidden = $this->stock($hiddenArea, 'Nitrat', 'g', self::RESP, ['minimum' => 5]);

        $this->assertSame(0, $this->get('/stocks?below_minimum=1', self::TEACHER)['json']['total'], '10 liegt ueber 5');
        $this->withdraw(['quantity' => 5]);
        $exact = $this->get('/stocks?below_minimum=1', self::TEACHER)['json'];
        $this->assertSame(0, $exact['total'], 'genau der Mindestbestand ist nicht darunter');
        $this->withdraw(['quantity' => '0.001']);

        $low = $this->get('/stocks?below_minimum=1', self::TEACHER)['json'];
        $this->assertSame(['Calciumchlorid'], array_column($low['stocks'], 'name'));
        $this->assertSame(1, $low['total']);
        $this->assertTrue($low['stocks'][0]['below_minimum']);
        $this->assertSame(['Calciumchlorid', 'Nitrat'], array_column($this->get('/stocks?below_minimum=1', self::RESP)['json']['stocks'], 'name'));
        $this->assertSame(1, $this->get('/stocks?below_minimum=true&area_id=' . $this->area, self::RESP)['json']['total'], 'nur dieser Bereich: Calciumchlorid');
        $this->assertSame(404, $this->get("/stocks?below_minimum=1&area_id={$hiddenArea}", self::TEACHER)['status']);
        $this->assertNull($noMinimum['minimum']);
        $this->assertTrue($hidden['below_minimum']);
    }

    public function testUngueltigerFilterWertIst400(): void
    {
        $r = $this->get('/stocks?below_minimum=vielleicht', self::TEACHER);

        $this->assertSame(400, $r['status']);
        $this->assertSame('invalid_request', $r['json']['code']);
    }
}
