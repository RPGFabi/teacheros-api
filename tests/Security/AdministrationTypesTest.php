<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Security;

use PHPUnit\Framework\TestCase;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\Security\Account;
use TeacherOS\Shared\Security\AccountAction;
use TeacherOS\Shared\Security\AccountLockState;
use TeacherOS\Shared\Security\AccountStatus;
use TeacherOS\Shared\Security\OpenCall;
use TeacherOS\Shared\Security\OverrideMode;
use TeacherOS\Shared\Security\PermissionOverrideAction;
use TeacherOS\Shared\Security\Role;
use TeacherOS\Shared\Security\RoleAssignmentAction;
use TeacherOS\Shared\Security\RoleProtection;

/** Die Typen der Rechteverwaltung (Ticket #37) ohne Datenbank: Werte des API-Vertrags und ihre Ableitungen. */
final class AdministrationTypesTest extends TestCase
{
    public function testDieWerteDerAktionenSindDerApiVertrag(): void
    {
        $this->assertSame(['assign', 'revoke'], array_column(RoleAssignmentAction::cases(), 'value'));
        $this->assertSame(['grant', 'withdraw', 'clear'], array_column(PermissionOverrideAction::cases(), 'value'));
        $this->assertSame(['added', 'removed'], array_column(OverrideMode::cases(), 'value'));
        $this->assertSame(['deactivate', 'revoke_sessions', 'reset_totp', 'resync_login', 'reactivate'], array_column(AccountAction::cases(), 'value'));
    }

    public function testRollenAktionFolgtAusDemBesitz(): void
    {
        $this->assertSame(RoleAssignmentAction::Revoke, RoleAssignmentAction::forHeld(true));
        $this->assertSame(RoleAssignmentAction::Assign, RoleAssignmentAction::forHeld(false));
        $this->assertSame(AuditLog::ROLE_ASSIGNED, RoleAssignmentAction::Assign->auditAction());
        $this->assertSame(AuditLog::ROLE_REVOKED, RoleAssignmentAction::Revoke->auditAction());
    }

    public function testEinzelrechtAktionUndModus(): void
    {
        $this->assertSame(PermissionOverrideAction::Clear, PermissionOverrideAction::forState(true, true));
        $this->assertSame(PermissionOverrideAction::Clear, PermissionOverrideAction::forState(true, false));
        $this->assertSame(PermissionOverrideAction::Withdraw, PermissionOverrideAction::forState(false, true));
        $this->assertSame(PermissionOverrideAction::Grant, PermissionOverrideAction::forState(false, false));
        $this->assertSame(OverrideMode::Added, PermissionOverrideAction::Grant->resultingMode());
        $this->assertSame(OverrideMode::Removed, PermissionOverrideAction::Withdraw->resultingMode());
        $this->assertNull(PermissionOverrideAction::Clear->resultingMode());
        $this->assertSame('individual', OverrideMode::Added->sourceKind());
        $this->assertSame('withdrawn', OverrideMode::Removed->sourceKind());
    }

    public function testKontoaktionenNennenIhreRoutenUndWannSieAngebotenWerden(): void
    {
        $this->assertSame(['deactivate', 'revoke-sessions', 'reset-totp', 'resync-login', 'reactivate'], array_map(static fn (AccountAction $a) => $a->path(), AccountAction::cases()));

        $active = new Account('a', AccountStatus::Active, false);
        $inactive = new Account('b', AccountStatus::Inactive, false, lockState: new AccountLockState(openCalls: [new OpenCall('disable_login', null)]));
        $offered = static fn (Account $account) => array_values(array_map(
            static fn (AccountAction $a) => $a->value,
            array_filter(AccountAction::cases(), static fn (AccountAction $a) => $a->isOffered($account)),
        ));
        $this->assertSame(['deactivate', 'revoke_sessions', 'reset_totp'], $offered($active));
        $this->assertSame(['deactivate', 'revoke_sessions', 'reset_totp', 'resync_login', 'reactivate'], $offered($inactive));
        $this->assertNull(AccountAction::ResyncLogin->auditAction());
    }

    public function testSchutzstufen(): void
    {
        $this->assertSame([false, false, true, true], array_map(static fn (RoleProtection $p) => $p->allowsEditing(), RoleProtection::cases()));
        $this->assertSame([false, false, false, true], array_map(static fn (RoleProtection $p) => $p->isCustom(), RoleProtection::cases()));
    }

    public function testRolleAlsJsonBleibtWieBisher(): void
    {
        $role = new Role('id1', 'schuladmin', 'Schuladmin', null, ['a.b'], true, true, RoleProtection::Wildcard, 2);
        $this->assertSame(
            ['id' => 'id1', 'key' => 'schuladmin', 'name' => 'Schuladmin', 'description' => null, 'permissions' => ['a.b'], 'all_permissions' => true, 'requires_mfa' => true, 'protection' => 'wildcard', 'account_count' => 2],
            $role->toArray(),
        );
        $this->assertTrue($role->isSchuladmin());
        $this->assertTrue($role->isWildcard());
        $this->assertFalse($role->isStudent());
    }

    public function testSperrzustand(): void
    {
        $lock = new AccountLockState(sessionsValidAfter: 100);
        $this->assertTrue($lock->revokes(100));
        $this->assertTrue($lock->revokes(null));
        $this->assertFalse($lock->revokes(101));
        $this->assertFalse((new AccountLockState())->revokes(null));
        $this->assertFalse($lock->hasOpenCalls());
    }
}
