<?php

declare(strict_types=1);

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;
use TeacherOS\Development\TestDataGenerator;
use TeacherOS\Development\TestDataOptions;
use TeacherOS\Shared\AuthService\AuthServiceUnavailableException;
use TeacherOS\Shared\Exceptions\CodedException;

require_once dirname(__DIR__) . '/vendor/autoload.php';

try {
    $options = TestDataOptions::parse(array_slice($argv, 1));
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

Application::initialize(dirname(__DIR__));
Config::load();

try {
    $counts = (new TestDataGenerator())->generate($options);
} catch (AuthServiceUnavailableException $e) {
    fwrite(STDERR, "Fehler (auth_unavailable): {$e->getMessage()}\nBereits erzeugte Daten bleiben erhalten; ein weiterer Lauf wird bei Bestand abgelehnt.\n");
    exit(4);
} catch (CodedException $e) {
    fwrite(STDERR, "Abgelehnt ({$e->errorCode}): {$e->getMessage()}\n");
    exit(3);
} catch (\Throwable) {
    fwrite(STDERR, "Fehler (test_data_failed): Die Erzeugung ist fehlgeschlagen. Pruefen Sie Migrationen und Konfiguration. Bereits erzeugte Daten bleiben erhalten; ein weiterer Lauf wird bei Bestand abgelehnt.\n");
    exit(1);
}

echo "Testdaten erstellt (Seed {$options->seed}): {$counts['school_years']} Schuljahre, {$counts['classes']} Klassen, {$counts['students']} Schueler/innen, {$counts['guardians']} Erziehungsberechtigte, {$counts['teachers']} aktive Lehrkraefte, {$counts['teaching_groups']} Fachgruppen.\n";
echo "Verwaltung: {$counts['school_leaders']} Schulleitungen, {$counts['secretariat']} Sekretariatskonten, {$counts['school_admins']} Schuladmin. Inventar: {$counts['inventory_areas']} Bereiche, {$counts['book_copies']} Buchexemplare, {$counts['book_loans']} Beispielausleihen.\n";
echo "Erziehungsberechtigte sind Personen ohne Konto, dem Kind zugeordnet (Einsicht und Kontakt an), mit fiktiven Kontaktdaten. Siehe docs/test-data-generator.md.\n";
