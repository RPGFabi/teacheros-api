<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Routing\Request;
use Hoelzle\Core\Routing\Response;
use TeacherOS\Modules\Accounts\AccountInvitations;
use TeacherOS\Modules\Accounts\InvitationResult;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonName;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\AuthService\AuthServiceUnavailableException;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\AuthenticationMiddleware;
use TeacherOS\Shared\Security\RoleOverview;

/** Echte Einladungsannahme und Anmeldung, keine direkten Auth-/Status-Schreibzugriffe. */
final class TestDataAccounts
{
    public static function password(): string
    {
        $password = Config::getString('TEST_DATA_PASSWORD');
        if ($password === '') {
            throw new CodedException('test_data_password_missing', 409, 'TEST_DATA_PASSWORD muss fuer die Entwicklungsschule konfiguriert sein.');
        }
        return $password;
    }

    /** @return array{teachers:list<string>,secretariat:list<string>,admin:string} */
    public function create(TestDataPlan $plan, #[\SensitiveParameter] string $password): array
    {
        $roles = array_column((new RoleOverview())->list(), null, 'key');
        foreach (['lehrkraft', 'schulleitung', 'sekretariat', 'schuladmin'] as $key) {
            if (!isset($roles[$key])) {
                throw new CodedException('test_data_role_missing', 409, 'Eine Standardrolle fehlt; bitte zuerst migrieren.');
            }
        }
        $actor = Actor::cli();
        $access = new AccessAdministration();
        $teachers = [];
        foreach ($plan->teachers as $index => $login) {
            $teachers[] = $this->inviteAndActivate($login, $plan->teacherNames[$index], [$roles['lehrkraft']->id], $password);
        }
        foreach (array_slice($teachers, 0, 2) as $id) {
            $access->assignRole($actor, $id, $roles['schulleitung']->id);
        }
        $secretariat = [];
        foreach ([1, 2] as $i) {
            $secretariat[] = $this->inviteAndActivate("fiktiv.sekretariat.$i", ['first_name' => "Fiktiv-Sekretariat-$i", 'last_name' => 'Muster-Verwaltung'], [$roles['sekretariat']->id], $password);
        }
        $invitation = (new AccountInvitations())->inviteFirstSchuladmin(null, 'fiktiv.schuladmin');
        $this->activate($invitation, $password);
        return ['teachers' => $teachers, 'secretariat' => $secretariat, 'admin' => $invitation->publicUserId];
    }

    private function inviteAndActivate(string $login, array $name, array $roles, #[\SensitiveParameter] string $password): string
    {
        $invitation = (new AccountInvitations())->invite(null, $login, Actor::cli(), PersonChoice::create(PersonName::fromInput($name['first_name'], $name['last_name']), allowDuplicate: true));
        foreach ($roles as $role) {
            (new AccessAdministration())->assignRole(Actor::cli(), $invitation->publicUserId, $role);
        }
        $this->activate($invitation, $password);
        return $invitation->publicUserId;
    }

    private function activate(#[\SensitiveParameter] InvitationResult $invitation, #[\SensitiveParameter] string $password): void
    {
        // Nach erneutem Leeren nur der API-DB koennen die eigenen Dev-Konten im Auth-Dienst schon aktiv sein.
        // In diesem Fall nichts zuruecksetzen: mit dem konfigurierten Passwort normal anmelden.
        if ($invitation->inviteCode !== null) {
            $this->post('/acceptInvite', ['code' => $invitation->inviteCode, 'password' => $password]);
        }
        $answer = $this->post('/login', ['login' => $invitation->loginName, 'password' => $password, 'rememberMe' => false]);
        $token = $answer['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new CodedException('test_data_login_failed', 409, 'Der Anmeldedienst hat kein Access-Token geliefert.');
        }
        $parts = explode('.', $token);
        $claims = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/'), true) ?: '', true);
        if (($claims['sub'] ?? null) !== $invitation->publicUserId) {
            throw new CodedException('test_data_activation_failed', 409, 'Das Access-Token gehoert nicht zur eingeladenen Person.');
        }
        // Derselbe Verifikations-/Aktivierungsweg wie GET /api/me: RS256, Schule, Ablauf und Konto normal pruefen.
        $request = new class($token) extends Request {
            public function __construct(#[\SensitiveParameter] private readonly string $token) {}
            public function getBearerToken(): ?string { return $this->token; }
        };
        ob_start();
        try {
            $authenticated = AuthenticationMiddleware::handleAllowingMfaEnrollment($request, new Response());
        } finally {
            ob_end_clean();
        }
        if (!$authenticated || AuthenticationMiddleware::current()->account->publicUserId !== $invitation->publicUserId) {
            throw new CodedException('test_data_activation_failed', 409, 'Die normale API-Authentifizierung hat das Konto nicht bestaetigt.');
        }
    }

    /** Keine Antwortinhalte, Passwoerter, Codes oder Tokens in Fehlermeldungen ausgeben. */
    private function post(string $path, #[\SensitiveParameter] array $payload): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($payload, JSON_THROW_ON_ERROR),
            'timeout' => (float) Config::getString('AUTH_SERVICE_TIMEOUT_SECONDS', '5'),
            'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $response = @file_get_contents(rtrim(Config::getString('AUTH_SERVICE_URL'), '/') . $path, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        $answer = $response === false ? null : json_decode($response, true);
        if ($response === false || $status >= 500 || !is_array($answer)) {
            throw new AuthServiceUnavailableException('Entwicklungsschule: keine gueltige Antwort auf Einladungsannahme/Anmeldung.');
        }
        if ($status !== 200 || ($path === '/acceptInvite' && !isset($answer['ok']))) {
            throw new CodedException('test_data_auth_rejected', 409, "Der Anmeldedienst lehnt die Einladungsannahme/Anmeldung ab (HTTP $status); Passwortregeln, eigene Testinstanz und Rate-Limits pruefen.");
        }
        return $answer;
    }
}
