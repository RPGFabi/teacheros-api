<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Audit\AuditLog;
use TeacherOS\Shared\AuthService\AuthServiceClient;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\Administration\AccountActions;
use TeacherOS\Shared\Security\Administration\AdministrationTransaction;
use TeacherOS\Shared\Security\Administration\PermissionOverrides;
use TeacherOS\Shared\Security\Administration\RoleAssignments;
use TeacherOS\Shared\Security\Administration\RoleMaintenance;

/**
 * Der einzige Weg, Rollen, Zuweisungen, Einzelrechte und den Sperrzustand von Konten durch die Verwaltung zu aendern (ADR 0002 B4):
 * jede Aktion wird geprueft und erzeugt einen Audit-Eintrag. Zwei Ausnahmen beim Sperrzustand, beide ohne Verwaltungsrecht: der
 * eigene Sitzungswiderruf auf "Mein Konto" (Ticket #50; `OwnAccountController` ruft {@see SessionRevocation} direkt, Akteur und Ziel
 * sind dasselbe Konto, der Audit-Eintrag entsteht im Baustein) und das Nachholen offener Aufrufe ({@see OpenCalls}, auch beim
 * ersten Request nach der Sitzungsgrenze). Eine Fassade (Ticket #37) ueber fachlich getrennte, interne Teile in
 * {@see Administration}: Rollenpflege ({@see RoleMaintenance}), Zuweisung ({@see RoleAssignments}), Einzelrechte
 * ({@see PermissionOverrides}) und Aktionen am Konto ({@see AccountActions}); die Transaktionshilfe teilen sie
 * ({@see AdministrationTransaction}). Ausser dieser Klasse benutzt niemand die Teile (Test: `AccessAdministrationEntryPointTest`).
 *
 * Laeuft in der Transaktion des Aufrufers mit, wo die Aktion das erlaubt (PermissionRepository::transaction verschachtelt).
 */
final class AccessAdministration
{
    private readonly RoleMaintenance $roles;
    private readonly RoleAssignments $assignments;
    private readonly PermissionOverrides $overrides;
    private readonly AccountActions $accountActions;

    public function __construct(
        AuditLog $audit = new AuditLog(),
        RoleSettingsRepository $settings = new RoleSettingsRepository(),
    ) {
        $transaction = new AdministrationTransaction();
        $this->roles = new RoleMaintenance($audit, $settings, $transaction);
        $this->assignments = new RoleAssignments($audit, $transaction);
        $this->overrides = new PermissionOverrides($audit, $transaction);
        $this->accountActions = new AccountActions($audit, $transaction);
    }

    // --- Zuweisung von Rollen (Tickets #34, #35) ---

    /** Vergibt die Rolle Schuladmin. Hat das Konto sie schon, geschieht nichts (kein doppelter Audit-Eintrag). */
    public function grantInitialAdmin(string $publicUserId, Actor $actor): void
    {
        $this->assignments->grantInitialAdmin($publicUserId, $actor);
    }

    /**
     * Entzieht einem Konto alle Rollen und setzt alle Einzelrechte zurueck (z. B. wenn eine nie angenommene Einladung
     * ersetzt wird). Prueft P3 ({@see self::ensureAdminRemains()}, als Erstes: Rolle vor Konto) und schreibt je Rolle
     * `role.revoked` (Rollenschluessel, -name) und je Einzelrecht `permission.override_cleared` (Recht, Modus).
     *
     * @throws CodedException `last_admin` (409)
     */
    public function revokeAllRoles(string $publicUserId, Actor $actor): void
    {
        $this->assignments->revokeAll($publicUserId, $actor);
    }

    /**
     * Vergibt einem Konto eine Rolle oder entzieht sie ihm, einzeln (Ticket #34); andere Rollen und Einzelrechte bleiben. Hat das
     * Konto die Rolle schon bzw. nicht, geschieht nichts (kein Audit-Eintrag). Prueft P2, P3, P6 und "Schuladmin ohne
     * Einzelrechte" ({@see RoleAssignmentRules}), berechnet `mfa_required` neu und schreibt `role.assigned` bzw. `role.revoked`
     * mit Rollenschluessel und -name, alles in einer Transaktion.
     *
     * @throws CodedException `account_not_found`, `role_not_found` (404); `self_escalation`, `permission_not_held` (403);
     *                        beim Vergeben `student_role_exclusive`, `admin_overrides_forbidden` (409); beim Entziehen `last_admin` (409)
     */
    public function changeRole(Actor $actor, string $targetId, string $roleId, RoleAssignmentAction $action): void
    {
        $this->assignments->change($actor, $targetId, $roleId, $action);
    }

    /** Vergibt einem Konto eine Rolle, additiv ({@see self::changeRole()}). */
    public function assignRole(Actor $actor, string $targetId, string $roleId): void
    {
        $this->changeRole($actor, $targetId, $roleId, RoleAssignmentAction::Assign);
    }

    /** Entzieht einem Konto genau eine Rolle ({@see self::changeRole()}). */
    public function revokeRole(Actor $actor, string $targetId, string $roleId): void
    {
        $this->changeRole($actor, $targetId, $roleId, RoleAssignmentAction::Revoke);
    }

    /**
     * P3 als eigene Operation (Ticket #35): stellt sicher, dass nach einer Aktion, die den Konten $leavingIds die Rolle
     * Schuladmin oder den Status `active` nimmt, mindestens ein aktiver Schuladmin uebrig bleibt.
     *
     * Aufruf in der Transaktion der Aktion (sonst oeffnet sie eine eigene), als ERSTES, bevor das Zielkonto gesperrt wird:
     * Sie sperrt zuerst die Rolle Schuladmin (Mutex), dann die aktiven Admin-Konten, und liest danach den neuesten Stand.
     * Konten, die kein aktiver Schuladmin sind, aendern den Bestand nicht (nie eine Ablehnung).
     *
     * @param list<string> $leavingIds public_user_ids der Konten, die als aktive Schuladmins ausscheiden wuerden
     * @throws CodedException `last_admin` (409)
     */
    public function ensureAdminRemains(array $leavingIds): void
    {
        $this->assignments->ensureAdminRemains($leavingIds);
    }

    // --- Einzelrechte (Ticket #36) ---

    /**
     * Gewaehrt, entzieht oder setzt ein Einzelrecht zurueck ({@see PermissionOverrideAction}). Aendert sich nichts, entsteht
     * kein Audit-Eintrag. Schreibt `permission.granted` (Modus `added`), `permission.withdrawn` (Modus `removed`) bzw.
     * `permission.override_cleared` mit dem zurueckgesetzten Modus. Regeln: {@see PermissionOverrideRules}.
     *
     * @throws CodedException `account_not_found` (404); `unknown_permission` (400); `self_escalation`, `permission_not_held` (403);
     *                        `student_role_exclusive`, `admin_overrides_forbidden` (409)
     */
    public function changePermissionOverride(Actor $actor, string $targetId, string $permission, PermissionOverrideAction $action): void
    {
        $this->overrides->change($actor, $targetId, $permission, $action);
    }

    public function grantPermission(Actor $actor, string $targetId, string $permission): void
    {
        $this->changePermissionOverride($actor, $targetId, $permission, PermissionOverrideAction::Grant);
    }

    public function withdrawPermission(Actor $actor, string $targetId, string $permission): void
    {
        $this->changePermissionOverride($actor, $targetId, $permission, PermissionOverrideAction::Withdraw);
    }

    public function clearPermissionOverride(Actor $actor, string $targetId, string $permission): void
    {
        $this->changePermissionOverride($actor, $targetId, $permission, PermissionOverrideAction::Clear);
    }

    // --- Aktionen am Konto (Tickets #41 bis #43, #47 bis #49) ---

    /**
     * Fuehrt eine Aktion am Konto aus ({@see AccountAction}); Regeln je Aktion: {@see AccountAction::refusal()}. Der Aufrufer darf
     * keine eigene Transaktion offen haben: nach dem lokalen Commit folgt der Aufruf an den Anmeldedienst (ADR 0002 B2).
     *
     * - `Deactivate`: setzt Status, Grund `admin_locked`, `inactive_since` und `sessions_valid_after`, schreibt `account.deactivated`
     *   (`reason`); Rollen und Einzelrechte bleiben. Sperrreihenfolge: Mutex der Schuladmins ({@see LastAdminGuard::lockMutex()}),
     *   Zielkonto, Admin-Zeilen. Danach `disable-login` ({@see OpenCalls}); scheitert er, bleibt die Deaktivierung, das Konto
     *   traegt "Abgleich offen".
     * - `Reactivate`: zuerst `enable-login` (synchron), erst bei Erfolg lokal `active` und `account.reactivated`; lehnt der Dienst
     *   ab oder ist er nicht erreichbar, aendert sich lokal nichts.
     * - `RevokeSessions`, `ResetTotp`: zuerst lokal Sitzungsgrenze, offener Aufruf und Audit (`account.sessions_revoked` mit
     *   `initiated_by: admin` bzw. `account.totp_reset`), nach dem Commit G3 bzw. G1 ({@see SessionTermination}). Scheitert er,
     *   bleibt der Aufruf offen und jedes Token des Kontos abgelehnt ({@see TokenBlockingCall}).
     * - `ResyncLogin`: holt alle offenen Aufrufe in fester Reihenfolge nach ({@see OpenCalls::resync()}), ohne Audit-Eintrag.
     *
     * @throws CodedException `account_not_found` (404); `forbidden`, `permission_not_held` (403); der Fehlercode gegen sich selbst,
     *                        `account_not_active`, `account_not_inactive`, `last_admin`, `sync_not_pending` (409); Ablehnungen des
     *                        Anmeldedienstes (z. B. 409 `self_deleted`, `email_unconfirmed`) und 502 `auth_unavailable` beim Reaktivieren und Abgleich
     */
    public function performAccountAction(Actor $actor, AccountAction $action, string $targetId, AuthServiceClient $authService = new AuthServiceClient(), ?string $onlyOperation = null): void
    {
        $this->accountActions->perform($actor, $action, $targetId, $authService, $onlyOperation);
    }

    public function deactivateAccount(Actor $actor, string $targetId, AuthServiceClient $authService = new AuthServiceClient()): void
    {
        $this->performAccountAction($actor, AccountAction::Deactivate, $targetId, $authService);
    }

    public function reactivateAccount(Actor $actor, string $targetId, AuthServiceClient $authService = new AuthServiceClient()): void
    {
        $this->performAccountAction($actor, AccountAction::Reactivate, $targetId, $authService);
    }

    public function revokeSessions(Actor $actor, string $targetId, AuthServiceClient $authService = new AuthServiceClient()): void
    {
        $this->performAccountAction($actor, AccountAction::RevokeSessions, $targetId, $authService);
    }

    public function resetTotp(Actor $actor, string $targetId, AuthServiceClient $authService = new AuthServiceClient()): void
    {
        $this->performAccountAction($actor, AccountAction::ResetTotp, $targetId, $authService);
    }

    // --- Rollenpflege (Ticket #33) ---

    /**
     * Legt eine eigene Rolle an. Den Schluessel vergibt die API zufaellig; er ist unveraenderlich.
     * Ohne Wildcard darf der Akteur nur Rechte vergeben, die er selbst effektiv besitzt (P2).
     *
     * @param list<string> $permissions bereits gegen den Katalog geprueft
     * @return string Rollen-ID
     * @throws CodedException `forbidden`, `permission_not_held` (403)
     */
    public function createRole(Actor $actor, string $name, ?string $description, array $permissions, bool $requiresMfa): string
    {
        return $this->roles->create($actor, $name, $description, $permissions, $requiresMfa);
    }

    /**
     * Aendert Name, Beschreibung, Rechte und (bei eigenen Rollen) das MFA-Merkmal. Aendert sich das
     * Merkmal, wird `mfa_required` aller Konten mit der Rolle in derselben Transaktion neu berechnet.
     * Ohne tatsaechliche Aenderung entsteht kein Audit-Eintrag.
     *
     * @throws CodedException `role_not_found` (404), `role_protected` (409), `forbidden`, `permission_not_held`, `self_escalation` (403)
     */
    public function updateRole(Actor $actor, string $roleId, RoleChanges $changes): void
    {
        $this->roles->update($actor, $roleId, $changes);
    }

    /**
     * Loescht eine eigene Rolle, die keinem Konto mehr zugewiesen ist (das Cascade des Pakets greift damit nie).
     *
     * @throws CodedException `role_not_found` (404), `role_protected`, `role_in_use` (409), `forbidden` (403)
     */
    public function deleteRole(Actor $actor, string $roleId): void
    {
        $this->roles->delete($actor, $roleId);
    }
}
