<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Access\AccessPolicy;
use TeacherOS\Shared\Access\ResourceRef;
use TeacherOS\Shared\Security\AccountRepository;
use TeacherOS\Shared\Security\PermissionCatalog;
use TeacherOS\Shared\Security\StandardRoles;

/**
 * Die Policy des Inventars (Ticket #86, ADR 0002 B6, Source of Truth 17.17 Nr. 3): ob ein Konto einen Inventarbereich sieht
 * (`view`), aus ihm entnehmen darf (`withdraw`) oder seinen Inhalt pflegt (`manage_content`). Eine einzige Stelle fuer alle
 * Bereiche und alle Stufen; die Entnahme (Stufe 2) und die Buecher (Stufe 3) fragen hier, statt die Regeln zu wiederholen.
 *
 * - Verantwortliche des Bereichs sehen, entnehmen und pflegen immer.
 * - `teachers`: Konten mit der Standardrolle Lehrkraft (ADR 0007), zum Zeitpunkt der Anfrage ausgewertet; `selected`: die
 *   ausgewaehlten Konten des Bereichs; `managers`: sonst niemand.
 * - Entnehmen darf, wer die Entnahme-Einstellung erfuellt; wer das darf, sieht den Bereich auch (Sichtbarkeit `teachers` mit Entnahmerecht
 *   `selected`: die ausgewaehlten Konten sehen ihn auch ohne Lehrkraftrolle).
 * - Ein Konto, dessen wirksame Rechte `inventory.manage` enthalten (auch ueber das Wildcard-Recht), sieht ALLE Bereiche samt Inhalt
 *   (`view`), entnimmt aber nur nach der Entnahme-Einstellung oder als Verantwortliche/r und pflegt den Inhalt nur dort, wo es
 *   selbst verantwortlich ist (Feinschnitt zu #85). Schreiben in einen nur verwalteten Bereich ist deshalb 403, nicht 404.
 * - Das Recht `inventory.view` spielt hier keine Rolle: die Route prueft das Recht, diese Policy das Objekt.
 * - `loans` (Ticket #89, Source of Truth 17.17 Nr. 9): wer welches Buch hat, sieht von den Konten des Bereichs nur, wer ihn
 *   verantwortet. Die Aktion baut auf der Verantwortung (`$manager`) auf, nicht auf `$view`: weder `inventory.manage` noch die
 *   Sicht auf die Buecherverwaltung noch das Entnahmerecht geben sie. Die Klassenleitung sieht Ausleihen der eigenen Klasse, das ist
 *   keine Frage des Bereichs und steht in {@see LoanAccess}.
 * - `bookers`: wer im Buchungsjournal eines Bestands als buchendes Konto steht, erfahren nur die Verantwortlichen des Bereichs und Konten
 *   mit `inventory.manage` (auch ueber das Wildcard-Recht); alle anderen mit Sicht auf den Bestand sehen die Buchungen ohne Konto.
 *
 * Zuordnungen haben hier keinen Tag (anders als im Unterrichtszugang), `$day` ist deshalb ohne Wirkung.
 */
final class InventoryAccessPolicy implements AccessPolicy
{
    public const VIEW = 'view';
    public const WITHDRAW = 'withdraw';
    public const MANAGE_CONTENT = 'manage_content';
    public const LOANS = 'loans';
    public const BOOKERS = 'bookers';
    public const AREA_RESOURCE = 'inventory_area';

    /** @var \Closure(string):bool|null Hat das Konto `inventory.manage` (wirksam, auch ueber Wildcard)? */
    private readonly ?\Closure $administers;

    public function __construct(
        private readonly AreaRepository $areas = new AreaRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        ?\Closure $administers = null,
    ) {
        $this->administers = $administers;
    }

    private function administers(string $accountId): bool
    {
        return $this->administers !== null
            ? ($this->administers)($accountId)
            : PermissionCatalog::service()->can($accountId, PermissionCatalog::INVENTORY_MANAGE);
    }

    public function allows(string $accountId, string $action, ResourceRef $resource, string $day): bool
    {
        return $resource->type === self::AREA_RESOURCE && ($this->allActionsByArea($accountId)[$resource->id][$action] ?? false);
    }

    public function allowedIds(string $accountId, string $action, string $resourceType, string $day): array
    {
        if ($resourceType !== self::AREA_RESOURCE) {
            return [];
        }
        $ids = [];
        foreach ($this->allActionsByArea($accountId) as $areaId => $actions) {
            if ($actions[$action] ?? false) {
                $ids[] = $areaId;
            }
        }
        return $ids;
    }

    /**
     * Was das Konto in jedem Bereich darf, in einem Durchgang (fuer Listen mit den Rechten je Bereich).
     *
     * @return array<string,array{view:bool,withdraw:bool,manage_content:bool}> nach Bereich (ohne `loans`: das ist keine Angabe fuer die Anzeige)
     */
    public function actionsByArea(string $accountId): array
    {
        return array_map(
            static fn (array $a): array => [self::VIEW => $a[self::VIEW], self::WITHDRAW => $a[self::WITHDRAW], self::MANAGE_CONTENT => $a[self::MANAGE_CONTENT]],
            $this->allActionsByArea($accountId),
        );
    }

    /** @return array<string,array{view:bool,withdraw:bool,manage_content:bool,loans:bool,bookers:bool}> */
    private function allActionsByArea(string $accountId): array
    {
        $managed = array_flip($this->areas->areaIdsOfAccount('managers', $accountId));
        $selected = array_flip($this->areas->areaIdsOfAccount('selected', $accountId));
        $teacher = $this->accounts->isAssignableWithRole($accountId, StandardRoles::LEHRKRAFT);
        $administers = $this->administers($accountId);
        $actions = [];
        foreach ($this->areas->all() as $area) {
            $manager = isset($managed[$area->id]);
            $matches = static fn (string $scope): bool => match ($scope) {
                Area::TEACHERS => $teacher,
                Area::SELECTED => isset($selected[$area->id]),
                default => false,
            };
            // Wer entnehmen darf, sieht den Bereich auch (17.17 Nr. 3): Sichtbarkeit `teachers` mit Entnahmerecht `selected` zeigt ihn
            // auch einem ausgewaehlten Konto ohne Lehrkraftrolle.
            $member = $manager || $matches($area->visibility) || $matches($area->withdrawal);
            $view = $member || $administers;
            $actions[$area->id] = [
                self::VIEW => $view,
                // Die Verwaltungssicht allein berechtigt nicht zur Entnahme: nur Zugehoerigkeit und Einstellung.
                self::WITHDRAW => $manager || ($member && $matches($area->withdrawal)),
                self::MANAGE_CONTENT => $manager,
                self::LOANS => $manager,
                self::BOOKERS => $manager || $administers,
            ];
        }
        return $actions;
    }
}
