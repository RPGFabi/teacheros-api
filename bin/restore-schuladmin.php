<?php

declare(strict_types=1);

// Stellt den verlorenen Zugang des Schuladmins neu aus (Ticket #98, ADR 0002 Nachtrag #98):
//   php bin/restore-schuladmin.php [--email=<adresse>] [--login-name=<name>]
// Der alte Zugang und alle seine Sitzungen enden; das Konto wird neu eingeladen (Passwort und TOTP richtet die Person neu ein).
// Ohne Angabe bleiben E-Mail und Anmeldename. Kann gefahrlos wiederholt werden.
// Exit-Codes wie bin/invite-first-admin.php: 0 ok, 2 Aufruf falsch, 3 fachlich abgelehnt, 4 Anmeldedienst nicht verfuegbar.

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;
use TeacherOS\Modules\Accounts\AccountInvitations;
use TeacherOS\Modules\Accounts\InvitationIdentifiers;
use TeacherOS\Shared\AuthService\AuthServiceUnavailableException;
use TeacherOS\Shared\Exceptions\CodedException;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$usage = "Aufruf: php bin/restore-schuladmin.php [--email=<adresse>] [--login-name=<name>]\n";
$opts = getopt('', ['email:', 'login-name:'], $rest);
// Ein Tippfehler darf nicht als "ohne Angabe" durchgehen: der Aufruf beendet den bisherigen Zugang.
if ($rest < $argc || count($opts) !== count(preg_grep('/^--/', array_slice($argv, 1)))) {
    fwrite(STDERR, $usage);
    exit(2);
}

Application::initialize(dirname(__DIR__));
Config::load();

try {
    $ids = $opts === [] ? null : InvitationIdentifiers::from($opts['email'] ?? null, $opts['login-name'] ?? null);
} catch (CodedException) {
    fwrite(STDERR, $usage);
    exit(2);
}

try {
    $result = (new AccountInvitations())->restoreSchuladmin($ids?->email, $ids?->loginName);
} catch (AuthServiceUnavailableException $e) {
    fwrite(STDERR, "Fehler (auth_unavailable): {$e->getMessage()}\nEs gibt noch keinen neuen Zugang, der alte kann schon beendet sein. Bitte den Aufruf wiederholen.\n");
    exit(4);
} catch (CodedException $e) {
    fwrite(STDERR, "Abgelehnt ({$e->errorCode}): {$e->getMessage()}\n");
    exit(3);
}

echo "Zugang neu ausgestellt: {$result->loginName} (Konto {$result->publicUserId})\n";
echo $result->inviteCode !== null
    ? "Einladungscode (wird nur jetzt angezeigt): {$result->inviteCode}\n"
    : "Die Einladung geht an {$result->email}.\n";
if ($result->inviteExpiresAt !== null) {
    echo "Gueltig bis: {$result->inviteExpiresAt}\n";
}
