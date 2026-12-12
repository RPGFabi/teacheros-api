<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

/**
 * Markiert einen {@see OpenCallHandler}, den niemand automatisch nachholt (Ticket #30): weder die Outbox (#39) noch die
 * Selbstheilung der Authentifizierung ({@see OpenCalls::releaseTokens()}) noch "Abgleich wiederholen". Sein Aufruf liefert etwas,
 * das nur der handelnde Mensch sehen darf (den Reset-Code), darum fuehrt ihn allein dieser gezielt aus. Bleibt er offen, sperrt er
 * als {@see TokenBlockingCall} weiter jedes Token des Kontos.
 */
interface ManualOnlyCall extends OpenCallHandler
{
}
