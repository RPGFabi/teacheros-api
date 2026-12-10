<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * ADR 0002 B4 nach der Aufteilung (Ticket #37): alle Aenderungen an Rollen, Zuweisungen, Einzelrechten und am Sperrzustand
 * laufen ueber EINEN Einstiegspunkt, {@see \TeacherOS\Shared\Security\AccessAdministration}. Seine internen Teile
 * (`Security\Administration`) benutzt sonst niemand, und die schreibenden Aufrufe des Rechte-Pakets stehen nur dort.
 */
final class AccessAdministrationEntryPointTest extends TestCase
{
    private const FACADE = 'Shared/Security/AccessAdministration.php';
    private const PARTS = 'Shared/Security/Administration/';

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

    public function testSchreibendeAufrufeDesRechtePaketsStehenNurInDenTeilen(): void
    {
        $offenders = [];
        foreach ($this->sourceFiles() as $path => $code) {
            if (str_starts_with($path, self::PARTS)) {
                continue;
            }
            if (preg_match('/->(createRole|updateRole|deleteRole|setUserAccess|assignRole)\(/', $code) && !$this->onlyFacadeDelegation($path)) {
                $offenders[] = $path;
            }
        }
        $this->assertSame([], $offenders);
    }

    /** Die Fassade und die Controller rufen gleichnamige Methoden der Fassade auf, nicht das Paket. */
    private function onlyFacadeDelegation(string $path): bool
    {
        return $path === self::FACADE || str_starts_with($path, 'Modules/');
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
