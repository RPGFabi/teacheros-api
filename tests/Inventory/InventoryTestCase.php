<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Gemeinsamer Aufbau der Inventar-Tests (Tickets #86 bis #89): Konten mit je einer Rolle im Inventar, Modul freigegeben, Hilfen fuer
 * Bereiche, Einzelstuecke und Bestaende ueber die echten Endpunkte. Spaetere Stufen erben davon und ergaenzen eigene Hilfen.
 *
 * Konten: ADMIN (Schuladmin, Wildcard), MANAGER (nur `inventory.manage`), RESP (Lehrkraft, `inventory.view`, wird Verantwortliche/r),
 * TEACHER (Lehrkraft, `inventory.view`), OUTSIDER (`inventory.view`, aber keine Lehrkraft), NOBODY (ohne Rechte).
 */
abstract class InventoryTestCase extends TestCase
{
    protected const ADMIN = '86868686-0000-4586-8586-000000000001';
    protected const MANAGER = '86868686-0000-4586-8586-000000000002';
    protected const RESP = '86868686-0000-4586-8586-000000000003';
    protected const TEACHER = '86868686-0000-4586-8586-000000000004';
    protected const OUTSIDER = '86868686-0000-4586-8586-000000000005';
    protected const NOBODY = '86868686-0000-4586-8586-000000000006';
    protected const UNKNOWN_ID = '86868686-0000-4586-8586-0000000000ff';
    protected const API = '/api/inventory';

    protected HttpTestApp $app;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->app->resetInventory();
        $this->app->resetModules();
        $this->app->insertEntitlement('inventory', true, gmdate('Y-m-d H:i:s.u', time() - 3600));
        $this->app->createAccount(self::ADMIN, 'active', null, 'admin');
        $this->app->assignRole(self::ADMIN, 'schuladmin');
        $this->app->createAccount(self::MANAGER, 'active', null, 'verwaltung');
        $this->app->grantPermission(self::MANAGER, 'inventory.manage');
        $this->app->createAccount(self::RESP, 'active', null, 'verantwortlich');
        $this->app->assignRole(self::RESP, 'lehrkraft');
        $this->app->grantPermission(self::RESP, 'inventory.view');
        $this->app->createAccount(self::TEACHER, 'active', null, 'lehrkraft');
        $this->app->assignRole(self::TEACHER, 'lehrkraft');
        $this->app->grantPermission(self::TEACHER, 'inventory.view');
        $this->app->createAccount(self::OUTSIDER, 'active', null, 'sekretariat');
        $this->app->grantPermission(self::OUTSIDER, 'inventory.view');
        $this->app->createAccount(self::NOBODY, 'active', null, 'niemand');
    }

    protected function tearDown(): void
    {
        $this->app->resetModules();
    }

    protected function headers(string $sub): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($sub)];
    }

    /** @return array{status:int,body:string,json:?array} */
    protected function get(string $path, string $sub = self::ADMIN, array $env = []): array
    {
        return $this->app->request('GET', self::API . $path, $this->headers($sub) + $env);
    }

    /** @return array{status:int,body:string,json:?array} */
    protected function post(string $path, array $body, string $sub = self::ADMIN, array $env = []): array
    {
        return $this->app->request('POST', self::API . $path, $this->headers($sub) + $env, $body);
    }

    /** Legt einen Bereich als Verwaltung an und setzt die Verantwortlichen. @param list<string> $responsibles */
    protected function area(string $name = 'Chemie', array $responsibles = [self::RESP], array $settings = []): string
    {
        $r = $this->post('/areas', ['name' => $name] + $settings, self::MANAGER);
        $this->assertSame(201, $r['status'], $r['body']);
        $id = $r['json']['area']['id'];
        $this->assertSame(200, $this->post("/areas/{$id}/responsibles", ['account_ids' => $responsibles], self::MANAGER)['status']);
        return $id;
    }

    protected function item(string $areaId, string $name = 'Mikroskop', string $sub = self::RESP, array $more = []): array
    {
        $r = $this->post('/items', ['area_id' => $areaId, 'name' => $name] + $more, $sub);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['item'];
    }

    protected function stock(string $areaId, string $name = 'Calciumchlorid', string $unit = 'g', string $sub = self::RESP, array $more = []): array
    {
        $r = $this->post('/stocks', ['area_id' => $areaId, 'name' => $name, 'unit' => $unit] + $more, $sub);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['stock'];
    }
}
