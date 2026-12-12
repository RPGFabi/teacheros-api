<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * ADR 0002 B4 nach der Aufteilung (Ticket #37): alle Aenderungen an Rollen, Zuweisungen, Einzelrechten und am Sperrzustand
 * laufen ueber EINEN Einstiegspunkt, {@see \TeacherOS\Shared\Security\AccessAdministration}. Seine internen Teile
 * (`Security\Administration`) benutzt sonst niemand, und die schreibenden Aufrufe stehen nur dort.
 *
 * Eine Quelltextsuche, keine Typanalyse: sie folgt dem Namen der Methode und dem Text vor `->`. Was sie nicht eindeutig als
 * erlaubt erkennt (etwa eine Kette ueber mehrere Zeilen), meldet sie; das ist ein Fehlalarm, kein Durchschlupf. Nicht erkannt
 * wird, wer die Fassade oder ein Repository erst einer anders benannten Variable zuweist und dann schreibend darauf aufruft.
 */
final class AccessAdministrationEntryPointTest extends TestCase
{
    private const FACADE = 'Shared/Security/AccessAdministration.php';
    private const PARTS = 'Shared/Security/Administration/';

    /** Schreibende Methoden des Rechte-Pakets (`UserPermissionService`) und des Rollenmerkmal-Speichers (`RoleSettingsRepository`). */
    private const RIGHTS_WRITES = ['createRole', 'updateRole', 'deleteRole', 'setUserAccess', 'assignRole', 'revokeRole', 'ensureRole', 'ensureSystemRole', 'registerIfMissing', 'setRequiresMfa'];

    /** Schreibende Methoden des Sperrzustands (`AccountRepository`). */
    private const LOCK_STATE_WRITES = ['deactivate', 'reactivate', 'revokeSessions', 'addOpenCall', 'removeOpenCall', 'rejectOpenCall'];

    /**
     * Ausser Fassade und Teilen duerfen den Sperrzustand schreiben: `AccountRepository` selbst (`reactivate` ruft `removeOpenCall`), `SessionTermination` (der Baustein hinter dem Sitzungswiderruf
     * der Verwaltung und dem eigenen auf "Mein Konto", Ticket #50; schreibt in einer Transaktion samt Audit-Eintrag) und
     * `OpenCalls` (holt offene Aufrufe nach, auch beim ersten Request nach der Sitzungsgrenze) und `PasswordResets` (Passwort-Reset
     * per Code, Ticket #30: Sitzungsgrenze und offener Aufruf vor dem Anmeldedienst, Freigabe erst nach seiner Bestaetigung, je in
     * einer Transaktion samt Audit-Eintrag). Eine neue Zeile hier ist eine bewusste Entscheidung.
     */
    private const LOCK_STATE_CALLERS = ['Shared/Security/AccountRepository.php', 'Shared/Security/SessionTermination.php', 'Shared/Security/OpenCalls.php', 'Modules/Accounts/PasswordResets.php'];

    /** Empfaenger, die `AccessAdministration` sind: die Fassade selbst und ihre Halter. */
    private const FACADE_RECEIVERS = '/(new AccessAdministration\(\)\)|\$this->access|\$access)$/';

    /** Empfaenger des Anmeldedienst-Clients: `AuthServiceClient::revokeSessions` heisst wie die Repository-Methode, ist aber kein Schreiben am Konto. */
    private const AUTH_SERVICE_RECEIVERS = '/\$(this->)?authService$/';

    public function testNurDieFassadeBenutztDieInternenTeile(): void
    {
        $offenders = [];
        foreach ($this->sourceFiles() as $path => $code) {
            if ($path === self::FACADE || str_starts_with($path, self::PARTS)) {
                continue;
            }
            if (str_contains($code, 'Security\\Administration\\') || preg_match('/\bnew (RoleMaintenance|RoleAssignments|PermissionOverrides|AccountActions|AdministrationTransaction)\b/', $code)) {
                $offenders[] = $path;
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testSchreibendeAufrufeStehenNurInFassadeUndTeilen(): void
    {
        $offenders = [];
        foreach ($this->sourceFiles() as $path => $code) {
            foreach (self::bypasses($path, $code) as $call) {
                $offenders[] = "$path: $call";
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testDieErlaubtenAufruferGibtEsNoch(): void
    {
        $files = $this->sourceFiles();
        foreach (self::LOCK_STATE_CALLERS as $path) {
            $this->assertArrayHasKey($path, $files, "$path steht in der Liste der Aufrufer, existiert aber nicht mehr.");
        }
    }

    public function testSucheErkenntUmgehungAusEinemModul(): void
    {
        $this->assertSame(['setUserAccess'], self::bypasses('Modules/Roles/RolesController.php', '$x = PermissionCatalog::service()->setUserAccess($id, [], []);'));
        $this->assertSame(['createRole', 'deleteRole'], self::bypasses('Modules/Roles/RolesController.php', '$service->createRole($a); (new AccessAdministration())->deleteRole($a, $b); PermissionCatalog::service()->deleteRole($b);'));
        $this->assertSame(['registerIfMissing'], self::bypasses('Modules/Roles/RolesController.php', '(new RoleSettingsRepository())->registerIfMissing($id, $p, true);'));
        $this->assertSame(['ensureSystemRole'], self::bypasses('Shared/Assignments/Teachers.php', '$service->ensureSystemRole("x", "X");'));
        $this->assertSame(['setRequiresMfa'], self::bypasses('Shared/Security/RoleSettingsRepository.php', '$this->settings->setRequiresMfa($id, true);'));
        $this->assertSame(['deactivate'], self::bypasses('Modules/Accounts/AccountsController.php', '(new AccountRepository())->deactivate($id, InactiveReason::AdminLocked);'));
        $this->assertSame(['revokeSessions'], self::bypasses('Modules/Accounts/OwnAccountController.php', '$this->accounts->revokeSessions($id);'));
        $this->assertSame(['addOpenCall'], self::bypasses('Shared/Security/AccountAccessView.php', '$accounts->addOpenCall($id, "x");'));
    }

    public function testSucheMeldetEineKetteUeberMehrereZeilen(): void
    {
        $this->assertSame(['assignRole'], self::bypasses('Modules/Roles/RolesController.php', "(new AccessAdministration())\n    ->assignRole(\$a, \$b);"));
    }

    public function testSucheLaesstDieFassadeUndErlaubteAufruferDurch(): void
    {
        $this->assertSame([], self::bypasses('Modules/Roles/RolesController.php', '$id = (new AccessAdministration())->createRole($actor, $name, null, [], false);'));
        $this->assertSame([], self::bypasses('Modules/Accounts/AccountInvitations.php', '$this->access->assignRole($a, $b);'));
        $this->assertSame([], self::bypasses(self::FACADE, '$this->roles->createRole($actor, $name);'));
        $this->assertSame([], self::bypasses(self::PARTS . 'RoleMaintenance.php', 'PermissionCatalog::service()->createRole($id, $name, null, []);'));
        $this->assertSame([], self::bypasses(self::PARTS . 'AccountActions.php', '(new AccountRepository())->deactivate($id, $reason);'));
        $this->assertSame([], self::bypasses('Shared/Security/SessionTermination.php', '$this->accounts->revokeSessions($id); $this->accounts->addOpenCall($id, $op);'));
        $this->assertSame([], self::bypasses('Shared/Security/OpenCalls.php', '$this->accounts->removeOpenCall($id, $op);'));
        $this->assertSame([], self::bypasses('Shared/Security/SessionEndingCall.php', '$authService->revokeSessions($account->publicUserId, includeTrustedDevices: true);'));
        $this->assertSame([], self::bypasses('Modules/Accounts/AccountsController.php', '$this->accounts->findByEmail($email);'));
    }

    /**
     * Die schreibenden Aufrufe in $code, die dort nicht stehen duerfen: Namen der aufgerufenen Methoden, in der Reihenfolge ihres Auftretens.
     * Fassade und Teile sind ausgenommen; Aufrufe des Rechte-Pakets sind sonst nur auf `AccessAdministration` selbst erlaubt (auch in
     * Controllern), Schreibzugriffe auf den Sperrzustand nur in {@see self::LOCK_STATE_CALLERS}.
     *
     * @return list<string>
     */
    private static function bypasses(string $path, string $code): array
    {
        if ($path === self::FACADE || str_starts_with($path, self::PARTS)) {
            return [];
        }
        $methods = implode('|', [...self::RIGHTS_WRITES, ...self::LOCK_STATE_WRITES]);
        preg_match_all('/(.{0,80}?)->(' . $methods . ')\(/', $code, $calls, PREG_SET_ORDER);

        $offenders = [];
        foreach ($calls as [, $receiver, $method]) {
            $receiver = rtrim($receiver);
            if (in_array($method, self::RIGHTS_WRITES, true)) {
                if (!preg_match(self::FACADE_RECEIVERS, $receiver)) {
                    $offenders[] = $method;
                }
            } elseif (!in_array($path, self::LOCK_STATE_CALLERS, true) && !preg_match(self::AUTH_SERVICE_RECEIVERS, $receiver)) {
                $offenders[] = $method;
            }
        }
        return $offenders;
    }

    /** @return array<string,string> Pfad relativ zu src/ => Inhalt */
    private function sourceFiles(): array
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root)))] = (string) file_get_contents($file->getPathname());
            }
        }
        return $files;
    }
}
