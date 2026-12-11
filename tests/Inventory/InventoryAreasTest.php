<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Inventarbereiche (Ticket #86, Source of Truth 17.17 Nr. 3) ueber HTTP gegen php-cgi + Test-DB: GET/POST /api/inventory/areas ...
 * Rechte (`inventory.view`, `inventory.manage`), Modulfreigabe, Einstellungen von Sichtbarkeit und Entnahme, Verantwortliche,
 * hoechstens eine Buecherverwaltung und: wer einen Bereich nicht sehen darf, erfaehrt nichts davon.
 */
final class InventoryAreasTest extends InventoryTestCase
{
    public function testKatalogFuehrtDieBeidenRechteInDerGruppeInventar(): void
    {
        $byKey = array_column($this->app->request('GET', '/api/permissions', $this->headers(self::ADMIN))['json']['permissions'], null, 'key');

        $this->assertSame(['key' => 'inventory.view', 'name' => 'Inventar ansehen', 'group' => 'Inventar'], $byKey['inventory.view']);
        $this->assertSame(['key' => 'inventory.manage', 'name' => 'Inventarbereiche verwalten', 'group' => 'Inventar'], $byKey['inventory.manage']);
    }

    public function testDasModulInventarStehtImVerzeichnisUndInDerListeDerAktivenModule(): void
    {
        $me = $this->app->request('GET', '/api/me', $this->headers(self::ADMIN))['json'];

        $this->assertContains('inventory', $me['modules']);
    }

    public function testDieMigrationGibtDerRolleLehrkraftEinmaligInventoryView(): void
    {
        $pdo = $this->app->pdo();
        $roleHas = static fn (): array => $pdo->query("SELECT p.`permission` FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft'")->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` LIKE 'inventory.%'");
        $pdo->exec('DELETE FROM `audit_log`');

        $this->app->rerunMigrations('0044_inventory_view_for_teachers.php');

        $this->assertContains('inventory.view', $roleHas());
        $this->assertNotContains('inventory.manage', $roleHas());
        $audit = $this->app->auditLog();
        $this->assertSame(['role.updated'], array_column($audit, 'action'));
        $this->assertSame(['role' => 'lehrkraft', 'name' => 'Lehrkraft', 'added' => 'inventory.view'], json_decode($audit[0]['context'], true));

        $pdo->exec("DELETE p FROM `permission_role_permissions` p JOIN `permission_roles` r ON r.`id` = p.`role_id` WHERE r.`role_key` = 'lehrkraft' AND p.`permission` = 'inventory.view'");
        $this->app->migrate();
        $this->assertNotContains('inventory.view', $roleHas(), 'entzogen bleibt entzogen');
        $pdo->exec("INSERT IGNORE INTO `permission_role_permissions` (`role_id`, `permission`) SELECT `id`, 'inventory.view' FROM `permission_roles` WHERE `role_key` = 'lehrkraft'");
    }

    // --- Anmeldung, Modul, Rechte ---

    public function testOhneTokenKommt401(): void
    {
        $this->assertSame(401, $this->app->request('GET', self::API . '/areas')['status']);
        $this->assertSame(401, $this->app->request('POST', self::API . '/areas', [], ['name' => 'Chemie'])['status']);
    }

    public function testOhneRechtKommt403Forbidden(): void
    {
        $r = $this->get('/areas', self::NOBODY);
        $this->assertSame(403, $r['status']);
        $this->assertSame('forbidden', $r['json']['code']);
    }

    public function testEinrichtenBrauchtInventoryManageSonst403(): void
    {
        foreach ([self::NOBODY, self::RESP, self::TEACHER] as $sub) {
            $r = $this->post('/areas', ['name' => 'Chemie'], $sub);
            $this->assertSame(403, $r['status'], $sub);
            $this->assertSame('forbidden', $r['json']['code'], $sub);
        }
        $this->assertSame(201, $this->post('/areas', ['name' => 'Chemie'], self::MANAGER)['status']);
    }

    public function testModulpruefungLaeuftVorDerRechtepruefung(): void
    {
        $this->app->resetModules();
        $disabled = $this->get('/areas', self::NOBODY);
        $this->assertSame(403, $disabled['status']);
        $this->assertSame('module_disabled', $disabled['json']['code'], 'ohne Freigabe ist das Modul nicht erreichbar, auch nicht fuer den Admin');
        $this->assertSame('module_disabled', $this->get('/areas', self::ADMIN)['json']['code']);
        $this->assertSame('module_disabled', $this->post('/areas', ['name' => 'Chemie'], self::ADMIN)['json']['code']);

        $this->app->insertEntitlement('inventory', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->assertSame('forbidden', $this->get('/areas', self::NOBODY)['json']['code'], 'eine Freigabe gewaehrt kein Recht');
    }

    // --- Anlegen ---

    public function testAnlegenMitVorgabenAllerLehrkraefte(): void
    {
        $r = $this->post('/areas', ['name' => '  Chemie '], self::MANAGER);

        $this->assertSame(201, $r['status'], $r['body']);
        $area = $r['json']['area'];
        $this->assertSame('Chemie', $area['name']);
        $this->assertSame('general', $area['kind']);
        $this->assertSame('teachers', $area['visibility']);
        $this->assertSame('teachers', $area['withdrawal']);
        $this->assertSame([], $area['responsibles']);
        $this->assertSame([], $area['selected_accounts']);
        $audit = array_values(array_filter($this->app->auditLog(), static fn (array $a): bool => $a['action'] === 'inventory_area.created'));
        $this->assertCount(1, $audit);
        $this->assertSame($area['id'], $audit[0]['object_id']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidAreas(): array
    {
        return [
            'ohne Name' => [[]],
            'leerer Name' => [['name' => '   ']],
            'zu langer Name' => [['name' => str_repeat('x', 61)]],
            'unbekannte Art' => [['name' => 'A', 'kind' => 'library']],
            'unbekannte Sichtbarkeit' => [['name' => 'A', 'visibility' => 'all']],
            'unbekanntes Entnahmerecht' => [['name' => 'A', 'withdrawal' => 'all']],
            'Entnahme weiter als Sichtbarkeit (managers)' => [['name' => 'A', 'visibility' => 'managers', 'withdrawal' => 'teachers']],
            'Entnahme weiter als Sichtbarkeit (selected)' => [['name' => 'A', 'visibility' => 'selected', 'withdrawal' => 'teachers']],
            'ausgewaehlte Entnahme bei nur Verantwortlichen' => [['name' => 'A', 'visibility' => 'managers', 'withdrawal' => 'selected']],
        ];
    }

    #[DataProvider('invalidAreas')]
    public function testUngueltigeEingabenKommenAls400(array $body): void
    {
        $r = $this->post('/areas', $body, self::MANAGER);

        $this->assertSame(400, $r['status'], $r['body']);
        $this->assertSame('invalid_request', $r['json']['code']);
        $this->assertSame([], $this->app->pdo()->query('SELECT * FROM `inventory_areas`')->fetchAll());
    }

    public function testDieEngereEntnahmeBleibtMoeglich(): void
    {
        foreach ([['teachers', 'selected', 'A1'], ['teachers', 'managers', 'A2'], ['selected', 'managers', 'A3'], ['selected', 'selected', 'A4'], ['managers', 'managers', 'A5']] as [$visibility, $withdrawal, $name]) {
            $r = $this->post('/areas', ['name' => $name, 'visibility' => $visibility, 'withdrawal' => $withdrawal], self::MANAGER);
            $this->assertSame(201, $r['status'], "{$visibility}/{$withdrawal}: " . $r['body']);
        }
    }

    public function testDerNameIstOhneGrossKleinschreibungEindeutig(): void
    {
        $this->assertSame(201, $this->post('/areas', ['name' => 'Chemie'], self::MANAGER)['status']);

        $r = $this->post('/areas', ['name' => 'CHEMIE'], self::MANAGER);

        $this->assertSame(409, $r['status']);
        $this->assertSame('area_name_taken', $r['json']['code']);
    }

    public function testHoechstensEineBuecherverwaltung(): void
    {
        $this->assertSame(201, $this->post('/areas', ['name' => 'Bücher', 'kind' => 'books'], self::MANAGER)['status']);

        $r = $this->post('/areas', ['name' => 'Schulbücher', 'kind' => 'books'], self::MANAGER);

        $this->assertSame(409, $r['status']);
        $this->assertSame('books_area_exists', $r['json']['code']);
        $this->assertSame(201, $this->post('/areas', ['name' => 'Physik'], self::MANAGER)['status'], 'gewoehnliche Bereiche bleiben moeglich');
    }

    public function testZweiGleichzeitigeBuecherverwaltungenErgebenEineUndEinenKonflikt(): void
    {
        $call = fn (string $name): array => ['POST', self::API . '/areas', $this->headers(self::MANAGER), ['name' => $name, 'kind' => 'books']];

        $results = $this->app->requestConcurrently([$call('Bücher A'), $call('Bücher B')]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $this->assertSame(1, (int) $this->app->pdo()->query("SELECT COUNT(*) FROM `inventory_areas` WHERE `kind` = 'books'")->fetchColumn());
    }

    // --- Bearbeiten ---

    public function testBearbeitenAendertNameSichtbarkeitUndEntnahme(): void
    {
        $id = $this->area();

        $r = $this->post("/areas/{$id}/update", ['name' => 'Chemie 2', 'visibility' => 'selected', 'withdrawal' => 'managers'], self::MANAGER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame(['Chemie 2', 'selected', 'managers', 'general'], [$r['json']['area']['name'], $r['json']['area']['visibility'], $r['json']['area']['withdrawal'], $r['json']['area']['kind']]);
        $this->assertSame(['verantwortlich'], array_column($r['json']['area']['responsibles'], 'login_name'), 'die Verantwortlichen bleiben');
    }

    public function testNurDieSichtbarkeitEngerStellenKollidiertMitDerBestehendenEntnahme(): void
    {
        $id = $this->area();

        $r = $this->post("/areas/{$id}/update", ['visibility' => 'managers'], self::MANAGER);

        $this->assertSame(400, $r['status'], 'die Entnahme (teachers) waere weiter als die Sichtbarkeit');
        $this->assertSame('invalid_request', $r['json']['code']);
        $this->assertSame('teachers', $this->get('/areas', self::MANAGER)['json']['areas'][0]['visibility']);
        $this->assertSame(200, $this->post("/areas/{$id}/update", ['visibility' => 'managers', 'withdrawal' => 'managers'], self::MANAGER)['status']);
    }

    public function testBearbeitenEinesUnbekanntenBereichsIst404VorDerEingabepruefung(): void
    {
        $r = $this->post('/areas/' . self::UNKNOWN_ID . '/update', ['name' => ''], self::MANAGER);

        $this->assertSame(404, $r['status']);
        $this->assertSame('area_not_found', $r['json']['code']);
    }

    public function testUmbenennenInEinenBelegtenNamenIst409(): void
    {
        $this->area('Chemie');
        $physik = $this->area('Physik');

        $r = $this->post("/areas/{$physik}/update", ['name' => 'chemie'], self::MANAGER);

        $this->assertSame(409, $r['status']);
        $this->assertSame('area_name_taken', $r['json']['code']);
    }

    // --- Verantwortliche und ausgewaehlte Konten ---

    public function testVerantwortlicheSetzenMitAnmeldenamenOhneEmail(): void
    {
        $id = $this->area('Chemie', []);

        $r = $this->post("/areas/{$id}/responsibles", ['account_ids' => [self::RESP, self::MANAGER, self::RESP]], self::MANAGER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertEqualsCanonicalizing([['id' => self::RESP, 'login_name' => 'verantwortlich'], ['id' => self::MANAGER, 'login_name' => 'verwaltung']], $r['json']['area']['responsibles'], 'doppelt genannt zaehlt einmal; das Konto mit inventory.manage darf sich selbst einsetzen');
        $audit = array_values(array_filter($this->app->auditLog(), static fn (array $a): bool => $a['action'] === 'inventory_area.responsibles_changed'));
        $this->assertSame(self::MANAGER, $audit[count($audit) - 1]['actor_account_id']);
    }

    public function testDieListeDerVerantwortlichenWirdErsetzt(): void
    {
        $id = $this->area('Chemie', [self::RESP, self::TEACHER]);

        $r = $this->post("/areas/{$id}/responsibles", ['account_ids' => [self::TEACHER]], self::MANAGER);

        $this->assertSame([self::TEACHER], array_column($r['json']['area']['responsibles'], 'id'));
        $this->assertSame([], $this->post("/areas/{$id}/responsibles", ['account_ids' => []], self::MANAGER)['json']['area']['responsibles']);
    }

    public function testEinUnbekanntesOderDeaktiviertesKontoWirdAbgelehnt(): void
    {
        $id = $this->area('Chemie', []);
        $this->app->createAccount('86868686-0000-4586-8586-0000000000a1', 'inactive', null, 'gesperrt');

        foreach ([self::UNKNOWN_ID, '86868686-0000-4586-8586-0000000000a1'] as $account) {
            $r = $this->post("/areas/{$id}/responsibles", ['account_ids' => [self::RESP, $account]], self::MANAGER);
            $this->assertSame(409, $r['status'], $account);
            $this->assertSame('account_not_selectable', $r['json']['code']);
        }
        $this->assertSame([], $this->get('/areas', self::MANAGER)['json']['areas'][0]['responsibles'], 'alles oder nichts');
    }

    public function testUngueltigeKontolisteIst400(): void
    {
        $id = $this->area('Chemie', []);

        foreach ([['account_ids' => 'x'], ['account_ids' => [1]], ['account_ids' => ['kurz']], []] as $body) {
            $this->assertSame(400, $this->post("/areas/{$id}/responsibles", $body, self::MANAGER)['status'], json_encode($body));
        }
    }

    public function testAusgewaehlteKontoeSetzenNurFuerDieVerwaltungSichtbar(): void
    {
        $id = $this->area('Chemie', [self::RESP], ['visibility' => 'selected', 'withdrawal' => 'selected']);

        $r = $this->post("/areas/{$id}/selected-accounts", ['account_ids' => [self::TEACHER]], self::MANAGER);

        $this->assertSame([self::TEACHER], array_column($r['json']['area']['selected_accounts'], 'id'));
        $this->assertArrayNotHasKey('selected_accounts', $this->get('/areas', self::RESP)['json']['areas'][0], 'wer nicht verwaltet, sieht die Auswahl nicht');
    }

    public function testDieWaehlbarenKontoeNurFuerDieVerwaltungOhneDeaktivierteUndOhneEmail(): void
    {
        $this->app->createAccount('86868686-0000-4586-8586-0000000000a1', 'inactive', 'x@example.test', 'gesperrt');

        $this->assertSame(403, $this->get('/accounts', self::RESP)['status']);
        $accounts = $this->get('/accounts', self::MANAGER)['json']['accounts'];

        $this->assertNotContains('gesperrt', array_column($accounts, 'login_name'));
        $this->assertContains('verantwortlich', array_column($accounts, 'login_name'));
        $this->assertSame(['id', 'login_name'], array_keys($accounts[0]));
    }

    // --- Sichtbarkeit ---

    public function testDieVerwaltungSiehtAlleBereicheMitInhaltAberPflegtNurEigene(): void
    {
        $chemie = $this->area('Chemie', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);

        $areas = $this->get('/areas', self::MANAGER)['json']['areas'];

        $this->assertSame([$chemie], array_column($areas, 'id'));
        $this->assertSame(['view' => true, 'withdraw' => false, 'manage_content' => false], $areas[0]['access'], 'die Verwaltung sieht alles, entnimmt und pflegt aber nur nach Einstellung und Verantwortung');
    }

    public function testAlleLehrkraeftesehenBereicheMitDerVorgabeAndereKontenNicht(): void
    {
        $this->area('Chemie');

        $this->assertSame(['Chemie'], array_column($this->get('/areas', self::TEACHER)['json']['areas'], 'name'));
        $this->assertSame([], $this->get('/areas', self::OUTSIDER)['json']['areas'], 'ohne Standardrolle Lehrkraft');
    }

    public function testAusgewaehlteKontenSehenDenBereichUndNurSie(): void
    {
        $id = $this->area('Chemie', [self::RESP], ['visibility' => 'selected', 'withdrawal' => 'selected']);
        $this->post("/areas/{$id}/selected-accounts", ['account_ids' => [self::OUTSIDER]], self::MANAGER);

        $this->assertSame(['Chemie'], array_column($this->get('/areas', self::OUTSIDER)['json']['areas'], 'name'));
        $this->assertSame([], $this->get('/areas', self::TEACHER)['json']['areas'], 'auch eine Lehrkraft sieht ihn nicht, wenn sie nicht ausgewaehlt ist');
        $this->assertSame(['Chemie'], array_column($this->get('/areas', self::RESP)['json']['areas'], 'name'), 'Verantwortliche sehen immer');
    }

    public function testNurVerantwortlicheSehenEinenBereichFuerNurVerantwortliche(): void
    {
        $this->area('Chemie', [self::RESP], ['visibility' => 'managers', 'withdrawal' => 'managers']);

        $this->assertSame(['Chemie'], array_column($this->get('/areas', self::RESP)['json']['areas'], 'name'));
        $this->assertSame([], $this->get('/areas', self::TEACHER)['json']['areas']);
    }

    public function testDieRechteJeBereichStehenInDerListe(): void
    {
        $this->area('Chemie', [self::RESP], ['visibility' => 'teachers', 'withdrawal' => 'managers']);

        $this->assertSame(['view' => true, 'withdraw' => true, 'manage_content' => true], $this->get('/areas', self::RESP)['json']['areas'][0]['access']);
        $this->assertSame(['view' => true, 'withdraw' => false, 'manage_content' => false], $this->get('/areas', self::TEACHER)['json']['areas'][0]['access']);
    }

    public function testEineAusgewaehlteEntnahmeGiltNurFuerDieAusgewaehltenLehrkraefte(): void
    {
        $id = $this->area('Chemie', [self::RESP], ['visibility' => 'teachers', 'withdrawal' => 'selected']);
        $this->post("/areas/{$id}/selected-accounts", ['account_ids' => [self::TEACHER]], self::MANAGER);

        $this->assertTrue($this->get('/areas', self::TEACHER)['json']['areas'][0]['access']['withdraw']);
        $this->assertSame([], $this->get('/areas', self::OUTSIDER)['json']['areas'], 'wer weder sehen noch ausgewaehlt ist, entnimmt auch nicht');
    }

    public function testEinAusgewaehltesKontoOhneLehrkraftRolleSiehtDenBereichAuchWennDieSichtbarkeitNurLehrkraefteNennt(): void
    {
        $id = $this->area('Chemie', [self::RESP], ['visibility' => 'teachers', 'withdrawal' => 'selected']);
        $this->post("/areas/{$id}/selected-accounts", ['account_ids' => [self::OUTSIDER]], self::MANAGER);

        $this->assertSame(['view' => true, 'withdraw' => true, 'manage_content' => false], $this->get('/areas', self::OUTSIDER)['json']['areas'][0]['access'], 'wer entnehmen darf, muss den Bereich sehen');
    }

    public function testAdminMitWildcardPflegtInhalteNurWoErVerantwortlichIst(): void
    {
        $id = $this->area('Chemie', [self::RESP]);

        $areas = $this->get('/areas', self::ADMIN)['json']['areas'];

        $this->assertSame(['view' => true, 'withdraw' => false, 'manage_content' => false], $areas[0]['access']);
        $this->post("/areas/{$id}/responsibles", ['account_ids' => [self::RESP, self::ADMIN]], self::ADMIN);
        $this->assertSame(['view' => true, 'withdraw' => true, 'manage_content' => true], $this->get('/areas', self::ADMIN)['json']['areas'][0]['access']);
    }

    // --- Loeschen ---

    public function testEinLeererBereichLaesstSichLoeschen(): void
    {
        $id = $this->area('Chemie');

        $r = $this->post("/areas/{$id}/delete", [], self::MANAGER);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame([], $this->get('/areas', self::MANAGER)['json']['areas']);
        $this->assertSame(404, $this->post("/areas/{$id}/delete", [], self::MANAGER)['status']);
    }

    public function testEinBereichMitLagerortEinzelstueckOderBestandBleibt(): void
    {
        $location = $this->area('Chemie');
        $this->assertSame(201, $this->post('/locations', ['area_id' => $location, 'name' => 'Schrank 1'], self::RESP)['status']);
        $this->assertSame(409, $this->post("/areas/{$location}/delete", [], self::MANAGER)['status']);

        $item = $this->area('Physik');
        $this->item($item);
        $r = $this->post("/areas/{$item}/delete", [], self::MANAGER);
        $this->assertSame(409, $r['status']);
        $this->assertSame('area_linked', $r['json']['code']);

        $stock = $this->area('Bio');
        $this->stock($stock);
        $this->assertSame(409, $this->post("/areas/{$stock}/delete", [], self::MANAGER)['status']);
    }
}
