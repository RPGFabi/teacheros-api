<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Access;

/**
 * Die Objektfrage (ADR 0002 B6, Nachtrag #20): darf das Konto die Aktion an diesem Objekt am Tag `$day` ausfuehren? Je Fachmodul
 * eine Implementierung. Geprueft wird nach Modulfreigabe und Recht; alle drei muessen zustimmen. Eine Policy liest nur
 * Zuordnungen, die an `$day` gelten, und kennt keine Rechte: ein Wildcard-Recht hebt ihre Ablehnung deshalb nicht auf.
 *
 * Gegenueber dem Entwurf in ADR 0002 ist der Zeitpunkt der Schultag (`JJJJ-MM-TT`, Zuordnungen gelten tageweise) und der
 * Nutzer das Konto (`public_user_id`); dazu kommt {@see allowedIds()}, weil Listen filtern statt jedes Objekt einzeln zu pruefen.
 */
interface AccessPolicy
{
    public function allows(string $accountId, string $action, ResourceRef $resource, string $day): bool;

    /**
     * Die Kennungen aller Objekte der Art `$resourceType`, an denen das Konto die Aktion am Tag `$day` ausfuehren darf.
     *
     * @return list<string>
     */
    public function allowedIds(string $accountId, string $action, string $resourceType, string $day): array;
}
