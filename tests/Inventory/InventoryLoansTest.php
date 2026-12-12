<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use TeacherOS\Modules\Inventory\Loans;

/**
 * Buchausgabe und Rueckgabe per Scan (Ticket #89, GLOSSARY.md: Buchausleihe; Source of Truth 17.17 Nr. 9) ueber HTTP:
 * POST /api/inventory/books/loans (ausgeben), .../loans/return (zuruecknehmen, nur die Nummer), .../loans/:id/lost (verloren).
 * Die Sichtbarkeit der Ausleihen pruft {@see InventoryLoanVisibilityTest}.
 */
final class InventoryLoansTest extends LoansTestCase
{
    // --- Ausgeben ---

    public function testDieVerantwortlicheGibtEinExemplarAnEineSchuelerinAus(): void
    {
        $r = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)]);

        $this->assertSame(201, $r['status'], $r['body']);
        $loan = $r['json']['loan'];
        $this->assertSame('open', $loan['status']);
        $this->assertSame(self::TODAY, $loan['issued_on']);
        $this->assertSame($this->number(0), $loan['copy']['number']);
        $this->assertSame('Mathe 7', $loan['copy']['title']['title']);
        $this->assertSame(['Anna', 'Zander'], [$loan['student']['first_name'], $loan['student']['last_name']]);
        $this->assertSame('7a', $loan['class']['name']);
        $this->assertSame(['id' => self::RESP, 'login_name' => 'verantwortlich'], $loan['issued_by']);
        $this->assertSame(1, $this->openLoans());
    }

    public function testMehrereBuecherNacheinanderAnDieselbeSchuelerin(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->anna, 1);

        $r = $this->lget("/books/students/{$this->anna}/loans");

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertEqualsCanonicalizing([$this->number(0), $this->number(1)], array_column(array_column($r['json']['loans'], 'copy'), 'number'));
    }

    public function testEinNochAusgeliehenesExemplarWirdGemeldetUndNichtsGeaendert(): void
    {
        $first = $this->issue($this->anna, 0);

        $other = $this->lpost('/books/loans', ['student_id' => $this->carl, 'number' => $this->number(0)]);
        $same = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)]);

        $this->assertSame([409, 'copy_on_loan'], [$other['status'], $other['json']['code']]);
        $this->assertSame($first['id'], $other['json']['loan_id']);
        $this->assertSame(['Anna Zander', '7a', false], [$other['json']['student_name'], $other['json']['class_name'], $other['json']['same_student']]);
        $this->assertStringContainsString('Anna Zander (7a)', $other['json']['error']);
        $this->assertSame([409, true], [$same['status'], $same['json']['same_student']]);
        $this->assertSame(1, $this->openLoans());
        $this->assertSame($this->anna, $this->app->pdo()->query('SELECT `student_id` FROM `inventory_loans`')->fetchColumn());
    }

    public function testGleichzeitigesAusgebenDesselbenExemplarsGelingtNurEinmal(): void
    {
        $requests = array_map(fn (string $student): array => ['POST', self::DATED . '/books/loans', $this->headers(self::RESP) + ['TEST_TODAY' => self::TODAY], ['student_id' => $student, 'number' => $this->number(0)]], [$this->anna, $this->ben, $this->carl, $this->anna, $this->ben]);

        $results = $this->app->requestConcurrently($requests);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409, 409, 409, 409], $statuses, json_encode(array_column($results, 'body')));
        $this->assertSame(1, $this->openLoans());
    }

    public function testDieDatenbankLaesstKeineZweiteOffeneAusleiheDesselbenExemplarsZu(): void
    {
        $loan = $this->issue($this->anna, 0);
        $pdo = $this->app->pdo();

        $this->expectException(\PDOException::class);
        $this->expectExceptionCode(23000);
        try {
            $pdo->prepare('INSERT INTO `inventory_loans` (`id`, `item_id`, `student_id`, `area_id`, `issued_on`, `issued_by`) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute(['89898989-0000-4589-8589-0000000000aa', $loan['copy']['id'], $this->ben, $this->booksArea, self::TODAY, self::RESP]);
        } finally {
            $this->assertSame(1, $this->openLoans());
        }
    }

    public function testNachDerRueckgabeLaesstSichDasExemplarWiederAusgeben(): void
    {
        $this->issue($this->anna, 0);
        $this->assertSame(200, $this->lpost('/books/loans/return', ['number' => $this->number(0)])['status']);

        $this->issue($this->carl, 0);

        $this->assertSame(1, $this->openLoans());
        $this->assertSame(2, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_loans`')->fetchColumn());
    }

    public function testUnbekannteNummerUnbekannteSchuelerinUndAusgetragenesExemplar(): void
    {
        $unknown = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => '99999999']);
        $this->assertSame([404, 'copy_not_found'], [$unknown['status'], $unknown['json']['code']]);

        $item = $this->item($this->area('Chemie'));
        $notCopy = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $item['number']]);
        $this->assertSame([404, 'copy_not_found'], [$notCopy['status'], $notCopy['json']['code']], 'ein Einzelstueck ist kein Exemplar');

        $student = $this->lpost('/books/loans', ['student_id' => self::UNKNOWN_ID, 'number' => $this->number(0)]);
        $this->assertSame([404, 'student_not_found'], [$student['status'], $student['json']['code']]);

        $this->assertSame(200, $this->post("/items/{$this->copies[1]['id']}/discard", ['reason' => 'zerstört'], self::RESP)['status']);
        $discarded = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(1)]);
        $this->assertSame([409, 'copy_discarded'], [$discarded['status'], $discarded['json']['code']]);

        foreach ([[null, $this->number(0)], [$this->anna, null], [$this->anna, ''], [5, $this->number(0)]] as [$studentId, $number]) {
            $r = $this->lpost('/books/loans', ['student_id' => $studentId, 'number' => $number]);
            $this->assertSame([400, 'invalid_request'], [$r['status'], $r['json']['code']], json_encode([$studentId, $number]));
        }
        $this->assertSame(0, $this->openLoans());
    }

    public function testEineAusgetreteneSchuelerinBekommtKeineBuecher(): void
    {
        $this->assertSame(200, $this->app->request('POST', self::DATED_STUDENTS . "/{$this->anna}/leave", $this->headers(self::ADMIN) + ['TEST_TODAY' => self::TODAY], ['last_day' => '2090-11-21'])['status']);

        $r = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::RESP, '2090-11-22');

        $this->assertSame([409, 'student_left'], [$r['status'], $r['json']['code']]);
    }

    public function testNurDieVerantwortlichenGebenAusKlassenleitungUndAndereNicht(): void
    {
        $viewer = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::TEACHER);
        $leader = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::LEADER_A);
        $manager = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::MANAGER);
        $admin = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::ADMIN);

        $this->assertSame([403, 'forbidden'], [$viewer['status'], $viewer['json']['code']]);
        $this->assertSame(403, $leader['status']);
        $this->assertSame(200, $this->post("/areas/{$this->booksArea}/update", ['name' => 'Bücherverwaltung', 'visibility' => 'managers', 'withdrawal' => 'managers'], self::MANAGER)['status']);
        $hidden = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::TEACHER);
        $this->assertSame([404, 'copy_not_found'], [$hidden['status'], $hidden['json']['code']], 'ohne Sicht auf den Bereich 404');
        $this->assertSame(404, $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)], self::LEADER_A)['status']);
        $this->assertSame([403, 403], [$manager['status'], $admin['status']], 'die Verwaltung sieht den Bereich, gibt aber nicht aus');
        $this->assertSame(0, $this->openLoans());
    }

    public function testOhneRechtModulAusUndOhneTokenSindDieAntwortenDieBekannten(): void
    {
        $body = ['student_id' => $this->anna, 'number' => $this->number(0)];

        $this->assertSame([403, 'forbidden'], [($r = $this->lpost('/books/loans', $body, self::NOBODY))['status'], $r['json']['code']]);
        $this->assertSame(401, $this->app->request('POST', self::DATED . '/books/loans', ['TEST_TODAY' => self::TODAY], $body)['status']);
        $this->app->resetModules();
        $this->assertSame([403, 'module_disabled'], [($r = $this->lpost('/books/loans', $body))['status'], $r['json']['code']]);
        foreach (['/books/classes', "/books/classes/{$this->class7a}/students", "/books/students/{$this->anna}/loans", "/books/copies/{$this->copies[0]['id']}/loans", '/books/loans'] as $path) {
            $this->assertSame([403, 'module_disabled'], [($r = $this->lget($path))['status'], $r['json']['code']], $path);
        }
        $this->assertSame([403, 'module_disabled'], [($r = $this->lpost('/books/loans/return', ['number' => $this->number(0)]))['status'], $r['json']['code']]);
    }

    // --- Rueckgabe ---

    public function testZurRueckgabeGenuegtDerScanDesExemplars(): void
    {
        $loan = $this->issue($this->anna, 0);

        $r = $this->lpost('/books/loans/return', ['number' => $this->number(0)], self::RESP, '2090-11-25');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['returned', '2090-11-25', $loan['id']], [$r['json']['loan']['status'], $r['json']['loan']['ended_on'], $r['json']['loan']['id']]);
        $this->assertSame('verantwortlich', $r['json']['loan']['ended_by']['login_name']);
        $this->assertNull($r['json']['damage_id']);
        $this->assertSame(0, $this->openLoans());
    }

    public function testEinNichtAusgeliehenesExemplarLaesstSichNichtZuruecknehmen(): void
    {
        $r = $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->assertSame([409, 'copy_not_lent'], [$r['status'], $r['json']['code']]);

        $this->issue($this->anna, 0);
        $this->assertSame(200, $this->lpost('/books/loans/return', ['number' => $this->number(0)])['status']);
        $again = $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->assertSame([409, 'copy_not_lent'], [$again['status'], $again['json']['code']]);
        $this->assertSame([404, 'copy_not_found'], [($u = $this->lpost('/books/loans/return', ['number' => '99999999']))['status'], $u['json']['code']]);
    }

    public function testGleichzeitigeRueckgabeGelingtNurEinmal(): void
    {
        $this->issue($this->anna, 0);
        $requests = array_fill(0, 4, ['POST', self::DATED . '/books/loans/return', $this->headers(self::RESP) + ['TEST_TODAY' => self::TODAY], ['number' => $this->number(0), 'damage' => 'Rücken lose']]);

        $results = $this->app->requestConcurrently($requests);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409, 409, 409], $statuses, json_encode(array_column($results, 'body')));
        $this->assertSame(1, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_damages`')->fetchColumn(), 'der Schaden wird nur einmal gemeldet');
    }

    public function testNurDieVerantwortlichenNehmenZurueck(): void
    {
        $this->issue($this->anna, 0);

        foreach ([self::TEACHER, self::LEADER_A, self::MANAGER, self::ADMIN] as $sub) {
            $this->assertSame(403, $this->lpost('/books/loans/return', ['number' => $this->number(0)], $sub)['status'], $sub);
        }
        $this->assertSame(1, $this->openLoans());
    }

    public function testEinSchadenBeiDerRueckgabeHaengtAnExemplarUndAusleihe(): void
    {
        $loan = $this->issue($this->anna, 0);

        $r = $this->lpost('/books/loans/return', ['number' => $this->number(0), 'damage' => 'Seite eingerissen, Anna Zander hat es gemeldet']);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['Seite eingerissen, Anna Zander hat es gemeldet'], array_column($r['json']['loan']['damages'], 'description'));
        $row = $this->app->pdo()->query('SELECT `subject_kind`, `subject_id`, `loan_id`, `area_id` FROM `inventory_damages`')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['item', $this->copies[0]['id'], $loan['id'], $this->booksArea], [$row['subject_kind'], $row['subject_id'], $row['loan_id'], $row['area_id']]);
        $damage = $this->get("/items/{$this->copies[0]['id']}/damages", self::RESP)['json']['damages'][0];
        $this->assertSame([$loan['id'], $this->anna, 'Zander'], [$damage['loan_id'], $damage['student']['id'], $damage['student']['last_name']]);
        $this->assertSame('Mathe 7', $damage['subject']['name']);
        $this->assertStringNotContainsString('Zander', json_encode($this->app->auditLog(), JSON_THROW_ON_ERROR), 'im Audit stehen Kennungen, nie Namen oder Schadenstext');
    }

    public function testEinLeererSchadenstextIstKeinSchadenEinZuLangerIstEinFehler(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->ben, 1);

        $tooLong = $this->lpost('/books/loans/return', ['number' => $this->number(0), 'damage' => str_repeat('x', 501)]);
        $this->assertSame([400, 'invalid_request'], [$tooLong['status'], $tooLong['json']['code']]);
        $this->assertSame(2, $this->openLoans(), 'bei einem Fehler bleibt die Ausleihe offen');

        $blank = $this->lpost('/books/loans/return', ['number' => $this->number(1), 'damage' => '  ']);
        $this->assertSame(200, $blank['status']);
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_damages`')->fetchColumn());
    }

    public function testEinBeiDerAusgabeGemeldeterSchadenGehoertNichtZurAusleiheUndNichtZurSchuelerin(): void
    {
        $r = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0), 'damage' => 'Einband eingerissen, schon vor der Ausgabe']);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertSame([], $r['json']['loan']['damages'], 'der Schaden gehört nicht zu dieser Ausleihe');
        $row = $this->app->pdo()->query('SELECT `subject_kind`, `subject_id`, `loan_id`, `area_id` FROM `inventory_damages`')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['item', $this->copies[0]['id'], null, $this->booksArea], [$row['subject_kind'], $row['subject_id'], $row['loan_id'], $row['area_id']]);
        $this->assertSame($r['json']['damage_id'], $this->app->pdo()->query('SELECT `id` FROM `inventory_damages`')->fetchColumn());
        // Der Schaden ist nicht der der Schüler/in: jede Lehrkraft, die den Bereich sieht, findet ihn ohne Hinweis auf sie.
        $seen = $this->get("/items/{$this->copies[0]['id']}/damages", self::TEACHER);
        $this->assertSame(['Einband eingerissen, schon vor der Ausgabe'], array_column($seen['json']['damages'], 'description'));
        $this->assertNull($seen['json']['damages'][0]['loan_id']);
        $this->assertNull($seen['json']['damages'][0]['student']);
        $this->assertStringNotContainsString('Zander', $seen['body']);
        $this->assertStringNotContainsString('Anna', $seen['body']);
        // Nach der Rückgabe bleibt er ein gewöhnlicher Schaden und taucht nicht in der Ausleihe auf.
        $back = $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->assertSame([], $back['json']['loan']['damages']);
    }

    public function testOhneSchadenstextBeiDerAusgabeEntstehtKeinSchadenUndEinFehlerhafterTextVerhindertDieAusgabe(): void
    {
        $plain = $this->lpost('/books/loans', ['student_id' => $this->anna, 'number' => $this->number(0)]);
        $blank = $this->lpost('/books/loans', ['student_id' => $this->ben, 'number' => $this->number(1), 'damage' => '  ']);
        $tooLong = $this->lpost('/books/loans', ['student_id' => $this->carl, 'number' => $this->number(2), 'damage' => str_repeat('x', 501)]);

        $this->assertSame([201, null], [$plain['status'], $plain['json']['damage_id']]);
        $this->assertSame([201, null], [$blank['status'], $blank['json']['damage_id']]);
        $this->assertSame([400, 'invalid_request'], [$tooLong['status'], $tooLong['json']['code']]);
        $this->assertSame(2, $this->openLoans(), 'bei einem Fehler wird nichts ausgegeben');
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_damages`')->fetchColumn());
    }

    public function testScheitertDieAusgabeBleibtAuchDerSchadenAusDerAnfrageAus(): void
    {
        $this->issue($this->anna, 0);

        $r = $this->lpost('/books/loans', ['student_id' => $this->ben, 'number' => $this->number(0), 'damage' => 'Fleck']);

        $this->assertSame([409, 'copy_on_loan'], [$r['status'], $r['json']['code']]);
        $this->assertSame(0, (int) $this->app->pdo()->query('SELECT COUNT(*) FROM `inventory_damages`')->fetchColumn());
    }

    public function testEinSchadenAnEinemAusgeliehenenExemplarHaengtNurBeiSichtAufDieAusleihenAnDieseAusleihe(): void
    {
        $loan = $this->issue($this->anna, 0);
        $id = $this->copies[0]['id'];

        // Die Verantwortlichen sehen die Ausleihen des Bereichs: der Schaden hängt an der offenen Ausleihe.
        $mine = $this->post('/damages', ['item_id' => $id, 'description' => 'Seite 4 lose'], self::RESP);
        $this->assertSame(201, $mine['status'], $mine['body']);
        $this->assertSame([$loan['id'], $this->anna], [$mine['json']['damage']['loan_id'], $mine['json']['damage']['student']['id']]);
        $this->assertSame(['Seite 4 lose'], array_column($this->lget("/books/students/{$this->anna}/loans")['json']['loans'][0]['damages'], 'description'));

        // Alle anderen speichern ihn ohne Ausleihe und erfahren nichts von ihr.
        foreach ([self::TEACHER, self::LEADER_A, self::MANAGER] as $sub) {
            $r = $this->post('/damages', ['item_id' => $id, 'description' => "Fleck von {$sub}"], $sub);
            $this->assertSame(201, $r['status'], $sub . $r['body']);
            $this->assertNull($r['json']['damage']['loan_id'], $sub);
            $this->assertNull($r['json']['damage']['student'], $sub);
            $this->assertStringNotContainsString('Zander', $r['body'], $sub);
            $this->assertStringNotContainsString($loan['id'], $r['body'], $sub);
        }
        $this->assertSame(['Seite 4 lose'], array_column($this->lget("/books/students/{$this->anna}/loans")['json']['loans'][0]['damages'], 'description'), 'fremde Meldungen gehören nicht zur Ausleihe');
    }

    public function testEinSchadenAnEinemNichtAusgeliehenenExemplarHaengtAnKeinerAusleihe(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);

        $r = $this->post('/damages', ['item_id' => $this->copies[0]['id'], 'description' => 'Rücken gebrochen'], self::RESP);

        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertNull($r['json']['damage']['loan_id'], 'die Ausleihe ist beendet');
        $this->assertNull($r['json']['damage']['student']);
    }

    // --- Verlust ---

    public function testVerlustBeendetDieAusleiheUndTraegtDasExemplarMitGrundVerlorenAus(): void
    {
        $loan = $this->issue($this->anna, 0);

        $r = $this->lpost("/books/loans/{$loan['id']}/lost", [], self::RESP, '2090-12-01');

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['lost', '2090-12-01'], [$r['json']['loan']['status'], $r['json']['loan']['ended_on']]);
        $item = $this->get("/items/{$this->copies[0]['id']}", self::RESP)['json']['item'];
        $this->assertSame(['discarded', 'verloren', '2090-12-01'], [$item['status'], $item['discard_reason'], $item['discarded_on']]);
        $this->assertSame(['created', 'discarded'], array_column($item['history'], 'kind'));
        $this->assertSame(0, $this->openLoans());
        $again = $this->lpost("/books/loans/{$loan['id']}/lost", []);
        $this->assertSame([409, 'loan_not_open'], [$again['status'], $again['json']['code']]);
    }

    public function testEinZurueckgeholtesVerlorenesExemplarMachtDieAusleiheNichtWiederOffen(): void
    {
        $loan = $this->issue($this->anna, 0);
        $this->lpost("/books/loans/{$loan['id']}/lost", []);

        $restored = $this->post("/items/{$this->copies[0]['id']}/restore", [], self::RESP);

        $this->assertSame(200, $restored['status'], $restored['body']);
        $this->assertSame(0, $this->openLoans());
        $history = $this->lget("/books/copies/{$this->copies[0]['id']}/loans")['json']['loans'];
        $this->assertSame(['lost'], array_column($history, 'status'), 'die beendete Ausleihe bleibt beendet');
        $this->assertSame(['status' => 409, 'code' => 'copy_not_lent'], ['status' => ($r = $this->lpost('/books/loans/return', ['number' => $this->number(0)]))['status'], 'code' => $r['json']['code']]);
        $this->issue($this->carl, 0);
        $this->assertSame(1, $this->openLoans());
    }

    public function testNurDieVerantwortlichenMeldenVerlustUndAndereSehenNichtEinmalDieAusleihe(): void
    {
        $loan = $this->issue($this->anna, 0);

        foreach ([self::TEACHER, self::LEADER_A, self::MANAGER, self::ADMIN, self::OUTSIDER] as $sub) {
            $this->assertSame([404, 'loan_not_found'], [($r = $this->lpost("/books/loans/{$loan['id']}/lost", [], $sub))['status'], $r['json']['code']], $sub);
        }
        $this->assertSame(404, $this->lpost('/books/loans/' . self::UNKNOWN_ID . '/lost', [])['status']);
        $this->assertSame(1, $this->openLoans());
    }

    // --- Schutz des Exemplars ---

    public function testEinAusgeliehenesExemplarLaesstSichWederAustragenNochLoeschen(): void
    {
        $this->issue($this->anna, 0);
        $id = $this->copies[0]['id'];

        $discard = $this->post("/items/{$id}/discard", ['reason' => 'defekt'], self::RESP);
        $delete = $this->post("/items/{$id}/delete", [], self::RESP);

        $this->assertSame([409, 'item_on_loan'], [$discard['status'], $discard['json']['code']]);
        $this->assertSame([409, 'item_linked'], [$delete['status'], $delete['json']['code']]);
        $this->assertSame('present', $this->get("/items/{$id}", self::RESP)['json']['item']['status']);
    }

    public function testEinExemplarMitAusleihhistorieLaesstSichNieLoeschenAberAustragen(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $id = $this->copies[0]['id'];

        $delete = $this->post("/items/{$id}/delete", [], self::RESP);
        $this->assertSame([409, 'item_linked'], [$delete['status'], $delete['json']['code']]);
        $this->assertStringContainsString('Ausleihen', $delete['json']['error']);
        $this->assertSame(200, $this->post("/items/{$id}/discard", ['reason' => 'abgenutzt'], self::RESP)['status']);
        $this->assertSame(409, $this->post("/items/{$id}/delete", [], self::RESP)['status']);
        $this->assertSame(1, (int) $this->app->pdo()->query("SELECT COUNT(*) FROM `inventory_loans` WHERE `item_id` = '{$id}'")->fetchColumn());
    }

    public function testEinExemplarOhneAusleiheLaesstSichWeiterLoeschen(): void
    {
        $this->assertSame(200, $this->post("/items/{$this->copies[2]['id']}/delete", [], self::RESP)['status']);
    }

    public function testDasAustragenDerEinzelstueckeAnderswoBleibtUnberuehrt(): void
    {
        $item = $this->item($this->area('Chemie'));

        $this->assertSame(200, $this->post("/items/{$item['id']}/discard", ['reason' => 'kaputt'], self::RESP)['status']);
    }

    // --- Klassenwechsel, Austritt, Schuljahresende ---

    public function testKlassenwechselAustrittUndSchuljahresendeBeendenKeineAusleihe(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->ben, 1);
        $this->issue($this->carl, 2);

        $this->moveToClass($this->anna, $this->class7a, $this->class7b);
        $leave = $this->app->request('POST', self::DATED_STUDENTS . "/{$this->ben}/leave", $this->headers(self::ADMIN) + ['TEST_TODAY' => self::TODAY], ['last_day' => '2090-11-30']);
        $this->assertSame(200, $leave['status'], $leave['body']);

        $this->assertSame(3, $this->openLoans());
        $afterYear = $this->lget("/books/students/{$this->carl}/loans", self::RESP, '2091-09-15');
        $this->assertSame(200, $afterYear['status']);
        $this->assertSame([$this->number(2)], array_column(array_column($afterYear['json']['loans'], 'copy'), 'number'), 'auch im naechsten Schuljahr offen, ohne Klasse');
        $this->assertNull($afterYear['json']['class']);
        $this->assertSame(3, $this->openLoans());
    }

    public function testEineSchuelerinMitAusleihhistorieLaesstSichNichtLoeschen(): void
    {
        $this->issue($this->anna, 0);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->app->pdo()->exec("DELETE FROM `class_memberships` WHERE `student_id` = '{$this->anna}'");

        $r = $this->app->request('POST', "/api/students/{$this->anna}/delete", $this->headers(self::ADMIN));

        $this->assertSame([409, 'student_linked'], [$r['status'], $r['json']['code']]);
        $this->assertStringContainsString('Buchausleihe', $r['json']['error']);
        $this->app->resetModules();
        $this->assertSame(409, $this->app->request('POST', "/api/students/{$this->anna}/delete", $this->headers(self::ADMIN))['status'], 'der Schutz gilt auch bei ausgeschaltetem Modul');
    }

    public function testDerAustrittWarntMitDerZahlOffenerBuecherOhneTitelUndBlockiertNicht(): void
    {
        $this->issue($this->anna, 0);
        $this->issue($this->anna, 1);
        $warn = fn (string $student) => $this->app->request('GET', "/api/students/{$student}/leave-warnings", $this->headers(self::ADMIN));

        $r = $warn($this->anna);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertCount(1, $r['json']['warnings']);
        $this->assertSame(['books_open', 2], [$r['json']['warnings'][0]['code'], $r['json']['warnings'][0]['count']]);
        $this->assertStringNotContainsString('Mathe', $r['body']);
        $this->assertStringNotContainsString($this->number(0), $r['body']);
        $this->assertSame([], $warn($this->ben)['json']['warnings']);
        $this->assertSame(404, $warn(self::UNKNOWN_ID)['status']);
        $leave = $this->app->request('POST', "/api/students/{$this->anna}/leave", $this->headers(self::ADMIN), ['last_day' => (new \TeacherOS\Shared\Clock\SystemClock())->today()]);
        $this->assertSame(200, $leave['status'], 'blockiert nicht');
        $this->assertSame(2, $this->openLoans());
    }

    public function testAusgeschaltetesModulMachtDenAustrittWieZuvor(): void
    {
        $this->issue($this->anna, 0);
        $this->app->resetModules();

        $r = $this->app->request('GET', "/api/students/{$this->anna}/leave-warnings", $this->headers(self::ADMIN));

        $this->assertSame([200, []], [$r['status'], $r['json']['warnings']]);
        $this->assertSame(401, $this->app->request('GET', "/api/students/{$this->anna}/leave-warnings")['status']);
        $this->assertSame(403, $this->app->request('GET', "/api/students/{$this->anna}/leave-warnings", $this->headers(self::TEACHER))['status']);
    }

    // --- Audit ---

    public function testAusgabeRueckgabeUndVerlustStehenMitKennungenImAuditProtokoll(): void
    {
        $a = $this->issue($this->anna, 0);
        $b = $this->issue($this->ben, 1);
        $this->lpost('/books/loans/return', ['number' => $this->number(0)]);
        $this->lpost("/books/loans/{$b['id']}/lost", []);

        $log = $this->app->auditLog();

        $this->assertSame(['inventory_loan.issued', 'inventory_loan.issued', 'inventory_loan.returned', 'inventory_loan.lost', 'inventory_item.discarded'], array_values(array_filter(array_column($log, 'action'), static fn (string $a): bool => str_starts_with($a, 'inventory_loan') || $a === 'inventory_item.discarded')));
        $json = json_encode($log, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($this->anna, $json);
        $this->assertStringNotContainsString('Zander', $json);
        $this->assertStringNotContainsString('Albers', $json);
        $this->assertStringNotContainsString(Loans::LOST_REASON, $json, 'auch der Verlustgrund steht nicht im Audit, nur in der Historie des Exemplars');
        $discard = array_values(array_filter($log, static fn (array $e): bool => $e['action'] === 'inventory_item.discarded'))[0];
        $this->assertArrayNotHasKey('reason', json_decode((string) $discard['context'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertNotSame($a['id'], $b['id']);
    }
}
