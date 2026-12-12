<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeacherOS\Tests\Support\AuthStub;
use TeacherOS\Tests\Support\HttpTestApp;
use TeacherOS\Tests\Support\TestTokens;

/**
 * Die Sonderregel zu Schuladmin und Admin (Ticket #98, ADR 0002 Nachtrag #98) ueber HTTP: Das Schuladmin-Konto und seine Rolle aendert
 * dort niemand, die Rolle Admin und Admin-Konten nur der Schuladmin. Auch eine eigene Rolle mit allen Rechten umgeht das nicht.
 */
final class AdminProtectionTest extends TestCase
{
    private const SCHULADMIN = '11111111-1111-4111-8111-111111111111';
    private const ADMIN = '22222222-2222-4222-8222-222222222222';
    private const OTHER_ADMIN = '33333333-3333-4333-8333-333333333333';
    private const TARGET = '44444444-4444-4444-8444-444444444444';
    private const FIFTH = '55555555-5555-4555-8555-555555555555';

    private HttpTestApp $app;
    private AuthStub $stub;

    protected function setUp(): void
    {
        $this->app = HttpTestApp::boot();
        $this->app->resetAccounts();
        $this->stub = AuthStub::start();
        $this->account(self::SCHULADMIN, 'schuladmin');
        $this->account(self::ADMIN, 'admin');
        $this->account(self::OTHER_ADMIN, 'admin');
        $this->app->createAccount(self::TARGET);
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
        $this->app->pdo()->exec("DELETE FROM `permission_roles` WHERE `role_key` LIKE 'r\\_%'");
    }

    private function account(string $id, string $role): void
    {
        $this->app->createAccount($id);
        $this->app->assignRole($id, $role);
    }

    private function call(string $method, string $uri, string $actor, ?array $json = null): array
    {
        return $this->app->request($method, $uri, ['HTTP_AUTHORIZATION' => 'Bearer ' . TestTokens::access($actor)] + $this->stub->env(), $json);
    }

    private function changeRole(string $actor, string $target, string $roleKey, string $action): array
    {
        return $action === 'assign'
            ? $this->call('POST', "/api/accounts/$target/roles", $actor, ['role_id' => $this->roleId($roleKey)])
            : $this->call('POST', "/api/accounts/$target/roles/{$this->roleId($roleKey)}/revoke", $actor);
    }

    private function roleId(string $key): string
    {
        $stmt = $this->app->pdo()->prepare('SELECT `id` FROM `permission_roles` WHERE `role_key` = ?');
        $stmt->execute([$key]);
        return (string) $stmt->fetchColumn();
    }

    /** @return list<string> */
    private function rolesOf(string $id): array
    {
        $stmt = $this->app->pdo()->prepare('SELECT r.`role_key` FROM `permission_user_roles` ur JOIN `permission_roles` r ON r.`id` = ur.`role_id` WHERE ur.`user_uuid` = ?');
        $stmt->execute([$id]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function statusOf(string $id): string
    {
        return array_column($this->app->accounts(), 'status', 'public_user_id')[$id];
    }

    private static function assertRefused(int $status, string $code, array $response, string $message = ''): void
    {
        self::assertSame([$status, $code], [$response['status'], $response['json']['code'] ?? null], $message);
    }

    // ---- Rollen -----------------------------------------------------------------------------

    public function testDieRolleSchuladminVergibtUndEntziehtNiemandUeberDieApi(): void
    {
        foreach ([self::SCHULADMIN, self::ADMIN] as $actor) {
            foreach ([self::TARGET, self::ADMIN] as $target) {
                self::assertRefused(409, 'schuladmin_protected', $this->changeRole($actor, $target, 'schuladmin', 'assign'), "$actor an $target");
            }
            self::assertRefused(409, 'schuladmin_protected', $this->changeRole($actor, self::SCHULADMIN, 'schuladmin', 'revoke'), $actor);
        }
        $this->assertSame(['schuladmin'], $this->rolesOf(self::SCHULADMIN));
        $this->assertSame([], $this->rolesOf(self::TARGET));
        $this->assertSame([], $this->app->auditLog());
    }

    public function testDerSchuladminVergibtUndEntziehtDieRolleAdmin(): void
    {
        $this->assertSame(200, $this->changeRole(self::SCHULADMIN, self::TARGET, 'admin', 'assign')['status']);
        $this->assertSame(['admin'], $this->rolesOf(self::TARGET));
        $this->assertSame(200, $this->changeRole(self::SCHULADMIN, self::TARGET, 'admin', 'revoke')['status']);
        $this->assertSame([], $this->rolesOf(self::TARGET));
        $this->assertSame(['role.assigned', 'role.revoked'], array_column($this->app->auditLog(), 'action'));
    }

    public function testEinAdminVergibtUndEntziehtDieRolleAdminNichtAuchNichtBeiSichSelbst(): void
    {
        self::assertRefused(403, 'schuladmin_required', $this->changeRole(self::ADMIN, self::TARGET, 'admin', 'assign'));
        self::assertRefused(403, 'schuladmin_required', $this->changeRole(self::ADMIN, self::OTHER_ADMIN, 'admin', 'revoke'));
        self::assertRefused(403, 'schuladmin_required', $this->changeRole(self::ADMIN, self::ADMIN, 'admin', 'revoke'));
        $this->assertSame([], $this->app->auditLog());
    }

    public function testEinAdminVergibtAndereRollen(): void
    {
        $this->assertSame(200, $this->changeRole(self::ADMIN, self::TARGET, 'lehrkraft', 'assign')['status']);
        $this->assertSame(200, $this->changeRole(self::ADMIN, self::OTHER_ADMIN, 'lehrkraft', 'assign')['status']);
    }

    public function testEineEigeneRolleMitAllenRechtenUndEinzelrechteUmgehenDieSonderregelNicht(): void
    {
        $catalog = array_column($this->call('GET', '/api/permissions', self::ADMIN)['json']['permissions'], 'key');
        $created = $this->call('POST', '/api/roles', self::ADMIN, ['name' => 'Alles', 'permissions' => $catalog, 'requires_mfa' => false]);
        $this->assertSame(201, $created['status'], $created['body']);
        $ownRole = (string) $this->app->pdo()->query("SELECT `role_key` FROM `permission_roles` WHERE `name` = 'Alles'")->fetchColumn();
        $this->app->createAccount(self::FIFTH);
        $this->assertSame(200, $this->changeRole(self::ADMIN, self::FIFTH, $ownRole, 'assign')['status']);

        self::assertRefused(403, 'schuladmin_required', $this->changeRole(self::FIFTH, self::FIFTH, 'admin', 'assign'));
        self::assertRefused(409, 'schuladmin_protected', $this->changeRole(self::FIFTH, self::FIFTH, 'schuladmin', 'assign'));
        self::assertRefused(403, 'schuladmin_required', $this->call('POST', '/api/accounts/' . self::ADMIN . '/deactivate', self::FIFTH));

        // Dieselben Rechte einzeln statt ueber die Rolle.
        $this->app->pdo()->exec("DELETE FROM `permission_user_roles` WHERE `user_uuid` = '" . self::FIFTH . "'");
        foreach ($catalog as $permission) {
            $this->app->grantPermission(self::FIFTH, $permission);
        }
        self::assertRefused(403, 'schuladmin_required', $this->changeRole(self::FIFTH, self::TARGET, 'admin', 'assign'));
        self::assertRefused(403, 'schuladmin_required', $this->call('POST', '/api/accounts/' . self::ADMIN . '/deactivate', self::FIFTH));
    }

    // ---- Aktionen am Konto ------------------------------------------------------------------

    /** @return iterable<string, array{string, string}> Aktion und Status, in dem sie sonst ginge */
    public static function accountActions(): iterable
    {
        yield 'deaktivieren' => ['deactivate', 'active'];
        yield 'reaktivieren' => ['reactivate', 'inactive'];
        yield 'Sitzungen widerrufen' => ['revoke-sessions', 'active'];
        yield 'TOTP zuruecksetzen' => ['reset-totp', 'active'];
    }

    #[DataProvider('accountActions')]
    public function testNurDerSchuladminWirktAufAdminKonten(string $action, string $status): void
    {
        $this->app->setAccountStatus(self::OTHER_ADMIN, $status);

        self::assertRefused(403, 'schuladmin_required', $this->call('POST', '/api/accounts/' . self::OTHER_ADMIN . "/$action", self::ADMIN));
        $this->assertSame($status, $this->statusOf(self::OTHER_ADMIN));
        $this->assertSame([], $this->stub->calls());

        $r = $this->call('POST', '/api/accounts/' . self::OTHER_ADMIN . "/$action", self::SCHULADMIN);
        $this->assertSame(200, $r['status'], $r['body']);
    }

    #[DataProvider('accountActions')]
    public function testAufDasSchuladminKontoWirktNiemand(string $action, string $status): void
    {
        if ($status === 'active') { // ein deaktivierter Schuladmin kommt gar nicht durch die Anmeldung
            $own = $this->call('POST', '/api/accounts/' . self::SCHULADMIN . "/$action", self::SCHULADMIN);
            $this->assertSame(409, $own['status'], $own['body']);
            $this->assertStringStartsWith('self_', $own['json']['code']);
        }
        $this->app->setAccountStatus(self::SCHULADMIN, $status);

        self::assertRefused(409, 'schuladmin_protected', $this->call('POST', '/api/accounts/' . self::SCHULADMIN . "/$action", self::ADMIN));
        $this->assertSame($status, $this->statusOf(self::SCHULADMIN));
        $this->assertSame([], $this->stub->calls());
        $this->assertSame([], $this->app->auditLog());
    }

    public function testEinAdminDeaktiviertAndereKonten(): void
    {
        $this->assertSame(200, $this->call('POST', '/api/accounts/' . self::TARGET . '/deactivate', self::ADMIN)['status']);
    }

    // ---- Erneut einladen: der neue Code waere eine Uebernahme des Kontos --------------------

    public function testEinAdminLaedtWederSchuladminNochAdminErneutEin(): void
    {
        $this->app->setAccountStatus(self::SCHULADMIN, 'invited');
        $this->app->createAccount(self::FIFTH, 'invited', null, 'neuer.admin');
        $this->app->assignRole(self::FIFTH, 'admin');

        self::assertRefused(409, 'schuladmin_protected', $this->call('POST', '/api/accounts/' . self::SCHULADMIN . '/reinvite', self::ADMIN));
        self::assertRefused(403, 'schuladmin_required', $this->call('POST', '/api/accounts/' . self::FIFTH . '/reinvite', self::ADMIN));
        self::assertRefused(403, 'schuladmin_required', $this->call('POST', '/api/accounts/invitations', self::ADMIN, ['login_name' => 'neuer.admin', 'person' => ['first_name' => 'Fiktiv', 'last_name' => 'Admin-Neu']]));
        $this->assertSame([], $this->stub->calls(), 'die laufende Einladung bleibt gueltig');
    }

    public function testDerSchuladminLaedtEinenAdminErneutEin(): void
    {
        $this->app->createAccount(self::FIFTH, 'invited', 'neu@schule.test');
        $this->app->assignRole(self::FIFTH, 'admin');

        $this->assertSame(200, $this->call('POST', '/api/accounts/' . self::FIFTH . '/reinvite', self::SCHULADMIN)['status']);
    }

    // ---- Lesesicht --------------------------------------------------------------------------

    public function testDieLesesichtSperrtDieselbenAktionenMitBegruendung(): void
    {
        $byAdmin = $this->call('GET', '/api/accounts/' . self::OTHER_ADMIN . '/access', self::ADMIN)['json'];
        $bySchuladmin = $this->call('GET', '/api/accounts/' . self::OTHER_ADMIN . '/access', self::SCHULADMIN)['json'];

        $roles = array_column($byAdmin['role_actions'], null, 'role_key');
        $this->assertSame([false, 'schuladmin_required'], [$roles['admin']['allowed'], $roles['admin']['code']]);
        $this->assertSame([false, 'schuladmin_protected'], [$roles['schuladmin']['allowed'], $roles['schuladmin']['code']]);
        $this->assertNotEmpty($roles['admin']['reason']);
        $this->assertTrue($roles['lehrkraft']['allowed']);
        $this->assertSame('schuladmin_required', array_column($byAdmin['account_actions'], null, 'action')['deactivate']['code']);

        $this->assertTrue(array_column($bySchuladmin['role_actions'], null, 'role_key')['admin']['allowed']);
        $this->assertTrue(array_column($bySchuladmin['account_actions'], null, 'action')['deactivate']['allowed']);
    }
}
