<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Was die Verwaltung an einer Rolle selbst tun kann (Ticket #33, Review #11). Der Wert ist der Name der Aktion in `actions` der
 * Rollenseite ({@see RoleManagementView}) und im Web. Die Regeln dazu stehen in {@see RoleManagementRules}.
 */
enum RoleManagementAction: string
{
    case Edit = 'edit';
    case Delete = 'delete';
    case SetMfa = 'set_mfa';
}
