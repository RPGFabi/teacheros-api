<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

/**
 * Wer welches Buch hat (Ticket #89, Source of Truth 17.17 Nr. 9): nur die Verantwortlichen der Buecherverwaltung und die
 * Klassenleitung fuer die Schueler/innen, die HEUTE in ihrer Klasse sind. `inventory.manage` allein (auch ueber das Wildcard-Recht)
 * und die gewoehnliche Sicht auf die Buecherverwaltung zeigen nichts davon, auch nicht ueber Exemplardetail, Nummernsuche,
 * Schadenslisten oder Fehlermeldungen.
 */
final class InventoryLoanVisibilityTest extends LoansTestCase
{
    /** Konten, die den Bereich sehen, aber keine Ausleihen: die gewoehnliche Sicht, die Verwaltung und der Admin mit Wildcard. */
    private const BLIND = [self::TEACHER, self::MANAGER, self::ADMIN];

    // --- Verantwortliche ---

    public function testDieVerantwortlichenSehenAlleKlassenMitDerZahlOffenerBuecher(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->ben, 1);
        $this->issue($this->carl, 2);
        $this->lpost('/books/loans/return', ['number' => $this->number(1)]);

        $r = $this->lget('/books/classes');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([['7a', 1], ['7b', 1]], array_map(static fn (array $c): array => [$c['name'], $c['open_loans']], $r['json']['classes']));
        $this->assertSame(0, $r['json']['without_class']);
    }

    public function testDieKlassenlisteNenntDieSchuelerinnenMitIhrenOffenenBuechern(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->anna, 1);

        $r = $this->lget("/books/classes/{$this->class7a}/students");

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['7a', self::TODAY], [$r['json']['class']['name'], $r['json']['on']]);
        $this->assertSame(['Ben Albers', 'Anna Zander'], array_map(static fn (array $s): string => $s['first_name'] . ' ' . $s['last_name'], $r['json']['students']));
        $this->assertSame([0, 2], array_map(static fn (array $s): int => count($s['open_loans']), $r['json']['students']));
        $this->assertSame('Mathe 7', $r['json']['students'][1]['open_loans'][0]['copy']['title']['title']);
    }

    public function testEineSchuelerinOhneKlasseSehenNurDieVerantwortlichen(): void
    {
        $this->issue($this->anna, 0);
        $this->app->pdo()->exec("DELETE FROM `class_memberships` WHERE `student_id` = '{$this->anna}'");

        $classes = $this->lget('/books/classes');
        $without = $this->lget('/books/loans?without_class=1');

        $this->assertSame(1, $classes['json']['without_class']);
        $this->assertSame([$this->anna], array_column(array_column($without['json']['loans'], 'student'), 'id'));
        $this->assertNull($without['json']['loans'][0]['class']);
        $this->assertSame(404, $this->lget("/books/students/{$this->anna}/loans", self::LEADER_A)['status']);
        $this->assertSame(200, $this->lget("/books/students/{$this->anna}/loans", self::RESP)['status']);
    }

    public function testDieGesamtlisteDerAusleihenFiltertNachStatusUndKlasse(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->carl, 1);
        $this->lpost('/books/loans/return', ['number' => $this->number(1)]);
        $this->issue($this->ben, 2);

        $open = $this->lget('/books/loans');
        $returned = $this->lget('/books/loans?status=returned');
        $all = $this->lget('/books/loans?status=all');
        $class = $this->lget("/books/loans?status=all&class_id={$this->class7a}");

        $this->assertSame([2, 1, 3, 2], [$open['json']['total'], $returned['json']['total'], $all['json']['total'], $class['json']['total']]);
        $this->assertSame(['returned'], array_column($returned['json']['loans'], 'status'));
        $this->assertSame(400, $this->lget('/books/loans?status=x')['status']);
        $this->assertSame(404, $this->lget('/books/loans?class_id=' . self::UNKNOWN_ID)['status']);
        $this->assertSame(1, $this->lget('/books/loans?status=all&per_page=2&page=2')['json']['total'] - 2);
    }

    public function testDasExemplarZeigtDenAktuellenUndFruehereLeiher(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->issue($this->carl, 0);
        $id = $this->copies[0]['id'];

        $copy = $this->lget("/books/copies/{$id}")['json']['copy'];
        $loans = $this->lget("/books/copies/{$id}/loans")['json']['loans'];
        $lookup = $this->lget('/lookup?number=' . $this->number(0))['json'];
        $list = $this->lget('/books/copies')['json']['copies'];

        $this->assertSame(['Carl', '7b'], [$copy['loan']['student']['first_name'], $copy['loan']['class']['name']]);
        $this->assertSame(['open', 'returned'], array_column($copy['loans'], 'status'));
        $this->assertSame(['open', 'returned'], array_column($loans, 'status'));
        $this->assertSame('Carl', $lookup['copy']['loan']['student']['first_name']);
        $this->assertSame(['Carl', null, null], array_map(static fn (array $c): ?string => $c['loan']['student']['first_name'] ?? null, $list));
    }

    // --- Klassenleitung ---

    public function testDieKlassenleitungSiehtNurDieSchuelerinnenIhrerKlasse(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->carl, 1);

        $classes = $this->lget('/books/classes', self::LEADER_A);
        $own = $this->lget("/books/classes/{$this->class7a}/students", self::LEADER_A);
        $other = $this->lget("/books/classes/{$this->class7b}/students", self::LEADER_A);
        $student = $this->lget("/books/students/{$this->anna}/loans", self::LEADER_A);
        $foreign = $this->lget("/books/students/{$this->carl}/loans", self::LEADER_A);

        $this->assertSame([['7a', 1]], array_map(static fn (array $c): array => [$c['name'], $c['open_loans']], $classes['json']['classes']));
        $this->assertNull($classes['json']['without_class'], 'die Zahl ohne Klasse kennen nur die Verantwortlichen');
        $this->assertSame(200, $own['status']);
        $this->assertSame([404, 'class_not_found'], [$other['status'], $other['json']['code']]);
        $this->assertSame([$this->number(0)], array_column(array_column($student['json']['loans'], 'copy'), 'number'));
        $this->assertSame([404, 'student_not_found'], [$foreign['status'], $foreign['json']['code']]);
        $unknown = $this->lget('/books/students/' . self::UNKNOWN_ID . '/loans', self::LEADER_A);
        $this->assertSame([404, $foreign['json']['error']], [$unknown['status'], $unknown['json']['error']], 'fremd und unbekannt sind nicht zu unterscheiden');
        $this->assertSame(['loans' => [], 'page' => 1, 'per_page' => 50, 'total' => 0], $this->lget('/books/loans', self::LEADER_A)['json'], 'die Gesamtliste ist nur fuer Verantwortliche');
    }

    public function testDieKlassenleitungVerliertDieSichtWennDieSchuelerinDieKlasseWechselt(): void
    {
        $this->issue($this->anna, 0);
        $this->assertSame(200, $this->lget("/books/students/{$this->anna}/loans", self::LEADER_A)['status']);

        $this->moveToClass($this->anna, $this->class7a, $this->class7b, '2090-11-01');

        $this->assertSame(404, $this->lget("/books/students/{$this->anna}/loans", self::LEADER_A)['status']);
        $this->assertSame(0, $this->lget('/books/classes', self::LEADER_A)['json']['classes'][0]['open_loans']);
        $own = $this->lget("/books/classes/{$this->class7a}/students", self::LEADER_A);
        $this->assertSame([[0]], [array_map(static fn (array $s): int => count($s['open_loans']), $own['json']['students'])], 'in 7a bleibt nur Ben, ohne Buch');
        $this->assertNull($this->lget("/books/copies/{$this->copies[0]['id']}", self::LEADER_A)['json']['copy']['loan']);
        $moved = $this->lget("/books/students/{$this->anna}/loans", self::LEADER_B);
        $this->assertSame([200, '7b'], [$moved['status'], $moved['json']['class']['name']], 'die Klassenleitung der neuen Klasse sieht die Ausleihe');
        $this->assertSame(1, $this->openLoans(), 'der Klassenwechsel beendet die Ausleihe nicht');
    }

    public function testDieKlassenleitungSiehtImExemplarNurDieAusleihenIhrerKlasse(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->issue($this->carl, 0);
        $id = $this->copies[0]['id'];

        $a = $this->lget("/books/copies/{$id}", self::LEADER_A)['json']['copy'];
        $b = $this->lget("/books/copies/{$id}", self::LEADER_B)['json']['copy'];

        $this->assertNull($a['loan']);
        $this->assertSame(['returned'], array_column($a['loans'], 'status'));
        $this->assertSame('Carl', $b['loan']['student']['first_name']);
        $this->assertSame(['open'], array_column($b['loans'], 'status'));
    }

    public function testDieKlassenleitungLiestNurUndSiehtSchadenDerRueckgabenNurUeberDieAusleihe(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0), 'damage' => 'Einband gerissen']);

        $viaLoan = $this->lget("/books/students/{$this->anna}/loans?status=all", self::LEADER_A);
        $general = $this->get('/damages?status=all', self::LEADER_A);

        $this->assertSame(['Einband gerissen'], array_column($viaLoan['json']['loans'][0]['damages'], 'description'));
        $this->assertSame(200, $general['status']);
        $this->assertSame(0, $general['json']['total'], 'in der allgemeinen Schadensliste fehlen Schaeden an Ausleihen');
    }

    public function testDieKlassenleitungOhneSichtAufDieBuecherverwaltungErreichtTrotzdemDieOffenenBuecher(): void
    {
        $this->issue($this->anna, 0);
        $this->assertSame(200, $this->post("/areas/{$this->booksArea}/update", ['visibility' => 'managers', 'withdrawal' => 'managers'], self::MANAGER)['status']);

        $leader = $this->lget('/areas', self::LEADER_A);
        $this->assertSame(200, $leader['status'], $leader['body']);
        $this->assertSame([], $leader['json']['areas'], 'der Bereich bleibt für sie unsichtbar');
        $this->assertTrue($leader['json']['has_open_books'], 'die offenen Bücher ihrer Klasse erreicht sie trotzdem (17.17 Nr. 9)');
        $this->assertTrue($this->lget('/areas', self::RESP)['json']['has_open_books'], 'die Verantwortlichen sowieso');
    }

    public function testKontenOhneVerantwortungOhneKlasseOderOhneBuecherverwaltungBekommenKeinenAbschnitt(): void
    {
        foreach ([self::TEACHER, self::MANAGER, self::ADMIN, self::OUTSIDER] as $sub) {
            $r = $this->lget('/areas', $sub);
            $this->assertSame(200, $r['status'], $sub);
            $this->assertFalse($r['json']['has_open_books'], $sub);
        }
        // Ohne Bücherverwaltung gibt es nichts zu zeigen, auch nicht für die Verantwortlichen und die Klassenleitung.
        $this->app->pdo()->exec("UPDATE `inventory_areas` SET `kind` = 'general', `books_slot` = NULL");
        foreach ([self::RESP, self::LEADER_A] as $sub) {
            $this->assertFalse($this->lget('/areas', $sub)['json']['has_open_books'], $sub);
        }
    }

    // --- Verwaltung und gewoehnliche Sicht ---

    public function testWerNurDenBereichSiehtErfaehrtNirgendwoWerEinBuchHat(): void
    {
        $this->issue($this->anna, 0);
        $id = $this->copies[0]['id'];

        foreach (self::BLIND as $sub) {
            $classes = $this->lget('/books/classes', $sub);
            $this->assertSame([200, [], null], [$classes['status'], $classes['json']['classes'], $classes['json']['without_class']], $sub);
            $this->assertSame([404, 'class_not_found'], [($r = $this->lget("/books/classes/{$this->class7a}/students", $sub))['status'], $r['json']['code']], $sub);
            $this->assertSame(404, $this->lget("/books/students/{$this->anna}/loans", $sub)['status'], $sub);
            $this->assertSame([200, []], [($r = $this->lget("/books/copies/{$id}/loans", $sub))['status'], $r['json']['loans']], $sub);
            $this->assertSame(0, $this->lget('/books/loans?status=all', $sub)['json']['total'], $sub);
            $copy = $this->lget("/books/copies/{$id}", $sub)['json']['copy'];
            $this->assertArrayNotHasKey('loan', $copy, $sub);
            $this->assertArrayNotHasKey('loans', $copy, $sub);
            $lookup = $this->lget('/lookup?number=' . $this->number(0), $sub)['json'];
            $this->assertArrayNotHasKey('loan', $lookup['copy'], $sub);
            foreach ($this->lget('/books/copies', $sub)['json']['copies'] as $c) {
                $this->assertArrayNotHasKey('loan', $c, $sub);
            }
        }
        $this->assertStringNotContainsString('Anna', json_encode($this->lget("/books/copies/{$id}", self::MANAGER)['json'], JSON_THROW_ON_ERROR));
    }

    public function testSchaedenAnAusleihenFehlenFuerAlleAusserDieVerantwortlichen(): void
    {
        $loan = $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0), 'damage' => 'Seite fehlt']);
        $this->report($this->copies[1]['id'], 'Fleck auf Seite 3');
        $id = $this->copies[0]['id'];

        foreach (self::BLIND as $sub) {
            foreach (['/damages?status=all', "/items/{$id}/damages", '/damages?q=Seite', "/damages?area_id={$this->booksArea}"] as $path) {
                $r = $this->get($path, $sub);
                $this->assertSame(200, $r['status'], $sub . $path);
                $this->assertNotContains('Seite fehlt', array_column($r['json']['damages'], 'description'), $sub . $path);
                $this->assertStringNotContainsString($loan['id'], $r['body'], $sub . $path);
                $this->assertStringNotContainsString('Zander', $r['body'], $sub . $path);
            }
            $this->assertSame(1, $this->get('/damages?status=all', $sub)['json']['total'], $sub . ': nur der gewoehnliche Schaden zaehlt');
            $this->assertSame(0, $this->get("/items/{$id}/damages", $sub)['json']['total'], $sub);
        }
        $mine = $this->get('/damages?status=all', self::RESP)['json'];
        $this->assertSame(2, $mine['total']);
        $withLoan = array_values(array_filter($mine['damages'], static fn (array $d): bool => $d['loan_id'] !== null))[0];
        $this->assertSame([$loan['id'], 'Anna', 'Zander'], [$withLoan['loan_id'], $withLoan['student']['first_name'], $withLoan['student']['last_name']]);
        $plain = array_values(array_filter($mine['damages'], static fn (array $d): bool => $d['loan_id'] === null))[0];
        $this->assertNull($plain['student']);
    }

    public function testEinSchadenAnEinerAusleiheLaesstSichNurVonVerantwortlichenAlsRepariertMarkieren(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0), 'damage' => 'Seite fehlt']);
        $damage = $this->get('/damages', self::RESP)['json']['damages'][0]['id'];

        foreach ([self::TEACHER, self::MANAGER, self::ADMIN] as $sub) {
            $this->assertSame([404, 'damage_not_found'], [($r = $this->post("/damages/{$damage}/repair", [], $sub))['status'], $r['json']['code']], $sub);
        }
        $this->assertSame(200, $this->lpost("/damages/{$damage}/repair", [], self::RESP)['status']);
    }

    public function testEinSchadenImNormalenAblaufBleibtFuerDieSichtbarWieZuvor(): void
    {
        $this->report($this->copies[0]['id'], 'Kratzer');

        foreach ([self::TEACHER, self::MANAGER, self::RESP] as $sub) {
            $this->assertSame(['Kratzer'], array_column($this->get('/damages', $sub)['json']['damages'], 'description'), $sub);
        }
    }

    public function testDerLoeschfehlerEinesExemplarsNenntNurDenVerantwortlichenDieAusleihen(): void
    {
        $this->issue($this->anna, 0);
        $id = $this->copies[0]['id'];

        foreach ([self::TEACHER, self::MANAGER, self::ADMIN] as $sub) {
            $r = $this->post("/items/{$id}/delete", [], $sub);
            $this->assertSame(403, $r['status'], $sub);
            $this->assertStringNotContainsString('Ausleih', $r['body'], $sub);
            $d = $this->post("/items/{$id}/discard", ['reason' => 'x'], $sub);
            $this->assertSame(403, $d['status'], $sub);
            $this->assertStringNotContainsString('ausgeliehen', $d['body'], $sub);
        }
    }

    public function testObjektDasNurDieVerantwortlichenSehenDarfBleibtFuerAndere404(): void
    {
        $this->issue($this->anna, 0);
        $this->assertSame(200, $this->post("/areas/{$this->booksArea}/update", ['name' => 'Bücherverwaltung', 'visibility' => 'managers', 'withdrawal' => 'managers'], self::MANAGER)['status']);
        $id = $this->copies[0]['id'];

        foreach ([self::TEACHER, self::LEADER_A] as $sub) {
            $this->assertSame(404, $this->lget("/books/copies/{$id}/loans", $sub)['status'], $sub);
            $this->assertSame(404, $this->lget("/books/copies/{$id}", $sub)['status'], $sub);
            $this->assertSame(404, $this->lget('/lookup?number=' . $this->number(0), $sub)['status'], $sub);
        }
        $this->assertSame(200, $this->lget("/books/students/{$this->anna}/loans", self::LEADER_A)['status'], 'die Klassenleitung sieht die Ausleihen ihrer Klasse unabhaengig vom Bereich');
    }

    private function report(string $itemId, string $text): void
    {
        $this->assertSame(201, $this->post('/damages', ['item_id' => $itemId, 'description' => $text], self::RESP)['status']);
    }
}
