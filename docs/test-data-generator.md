# Testdaten-Generator (Issue #22)

Der CLI-Befehl erzeugt ausschließlich synthetische Daten über die vorhandenen, unveränderten Domänen-Services. Er ist standardmäßig ausgeschaltet.

## Aufruf und Voraussetzungen

PHP 8.4, installierte Composer-Abhängigkeiten, eine **leere und migrierte** Entwicklungs-/Testdatenbank sowie ein erreichbarer Anmeldedienst mit INVITE_ENABLED=true und USERNAME_LOGIN_ENABLED=true sind erforderlich. API-Konfiguration des Anmeldedienstes wie unter [Arbeitsumgebung](workspace.md#lokale-auth-instanz-dev-schule).

In der API-Konfiguration müssen **beide** Voraussetzungen ausdrücklich erfüllt sein:

~~~dotenv
APP_ENV=local
TEST_DATA_GENERATOR_ENABLED=true
~~~

Erlaubte Werte für APP_ENV: local, dev, development, test. Jeder andere Wert, insbesondere prod, production und staging, bleibt auch mit eingeschaltetem Schalter gesperrt. Nur der genaue Schalterwert true schaltet den Generator ein. Die Prüfung erfolgt vor jeder Datenbank- oder Auth-Verbindung.

~~~bash
php bin/generate-test-data.php --seed=22
# Auch: --seed 22; ganze Zahl von 0 bis 2147483647
php bin/generate-test-data.php --seed=22 --reset
~~~

Unbekannte, doppelte und unvollständige Optionen werden abgelehnt. --seed ist Pflicht.

## Datensatz und Reproduzierbarkeit

- Schuljahr 2026/27 vom 14.09.2026 bis 29.07.2027, bewusst feste Daten: derselbe Seed bleibt auch an einem anderen Tag reproduzierbar.
- Zwei Klassen der Stufe 7: „7a Fiktiv“ und „7b Fiktiv“, je 25–30 Schüler/innen mit Namen „Fiktiv-… Muster-…“ und synthetischen Geburtsdaten.
- Drei Konten mit Anmeldenamen fiktiv.lehrkraft.<seed>.<nummer>, Status eingeladen, Standardrolle Lehrkraft und der normalen MFA-Pflicht.
- Eine Klassenleitung je Klasse; Fächer Mathematik, Deutsch und Alltagskultur; je Klasse eine Fachgruppe pro Fach mit Lehrkraft-Zuordnung und allen Klassenmitgliedern.
- Zuordnungen und Mitgliedschaften ab Schuljahresbeginn mit offenem Ende bis zum Schuljahresende. Nach Ablauf des festen Schuljahres sind sie entsprechend Historie.

Derselbe Seed erzeugt dieselben **Fachwerte und Beziehungen** auf einer leeren Datenbank. Die normalen Services vergeben UUIDs, Audit-Zeitpunkte und Sicherheitswerte wie Einladungscodes weiterhin selbst; diese technischen Werte sind nicht reproduzierbar. Die lokale Zufallsquelle verändert den globalen Zufallszustand nicht.

**Keine Mails:** Die normalen Konten-Einladungen werden ausschließlich mit Anmeldenamen und **ohne E-Mail-Adresse** angelegt (ADR 0002 G6). Es wird keine Adresse erzeugt oder an den Anmeldedienst übergeben und damit kein Mailversand ausgelöst. Die Konten werden nicht aktiviert und erhalten kein vorbelegtes Passwort. Es werden keine Codes oder Tokens ausgegeben; bei Bedarf ist später eine normale erneute Einladung möglich. Falls spätere Erweiterungen Adressen brauchen, sind ausschließlich .test und .invalid zulässig.

## Bestand, Reset und bewusste Einschränkungen

Vor dem ersten Schreibzugriff wird der Bestand einschließlich archivierter Daten und Personen ohne Schülerschaft geprüft. Auch vorhandene Konten, Schuleinstellungen oder Modulfreigaben verhindern die Erzeugung. Die durch Migrationen angelegten Standardrollen und Audit-Einträge zählen nicht als Fachbestand. Eine Datenbank-Sperre verhindert gleichzeitige Generatorläufe; sie ersetzt keine Wartungspause für andere Schreibzugriffe. Eine ausschließlich für diese Entwicklungsschule vorgesehene Datenbank verwenden.

Bei Bestand wird ohne --reset mit test_data_exists abgebrochen. **--reset ist kein Umgehen der Domänenregeln:** Bei Bestand wird ausdrücklich test_data_reset_unavailable gemeldet, ohne Änderungen oder erneute Einladungen. Auf einer leeren Datenbank ist --reset unschädlich und erzeugt denselben Datensatz wie ohne die Option.

Diese Einschränkungen sind für #22 bewusst vereinbart, um ausschließlich vorhandene Services zu verwenden:

1. **Erziehungsberechtigte als Personen fehlen:** Es gibt auf integration/m0 keinen allgemeinen Service zur Personenanlage oder zur Anlage von Erziehungsberechtigten. Students::create würde ihnen fälschlich eine Schülerschaft geben. Der Generator erzeugt deshalb keine solchen Ersatzdatensätze. Dieser Teil des ursprünglichen Issue-Umfangs bleibt offen.
2. **Kein vollständiger Reset:** Die vorhandenen Services schützen bereits gültige Mitgliedschaften und Zuordnungen als Historie; außerdem gibt es keinen allgemeinen Service zum Entfernen eingeladener Konten. Ein SQL-Reset, gelockerte Guards, manipulierte Uhren oder Änderungen an der Rechteverwaltung werden nicht eingebaut. Für einen neuen Seed ist eine neue, migrierte Entwicklungs-/Testdatenbank nötig. Ein vollständiger Reset bleibt bis zu einer passenden Domänenschnittstelle offen.

Jede Service-Aktion behält ihre eigene Transaktion und ihren Audit-Eintrag mit Akteur cli. Ein Fehler kann deshalb bereits erfolgreich erzeugte Daten zurücklassen, insbesondere nach der ersten erfolgreichen Einladung. Es gibt keinen automatischen Löschversuch; ein weiterer Aufruf lehnt diesen Bestand ab. Bei einem Auth-Ausfall vor der ersten erfolgreichen Einladung bleibt die Datenbank unverändert und der Aufruf kann wiederholt werden.

## Exit-Codes und Tests

| Code | Bedeutung |
|---|---|
| 0 | Datensatz erzeugt (einschließlich Hinweis auf fehlende Erziehungsberechtigte und Reset) |
| 1 | Unerwarteter Fehler, etwa fehlende Migrationen oder falsche DB-Konfiguration |
| 2 | Ungültiger CLI-Aufruf |
| 3 | Abgelehnt: test_data_disabled, test_data_exists, test_data_reset_unavailable, test_data_busy oder fachlicher Service-Fehler |
| 4 | Anmeldedienst nicht erreichbar (auth_unavailable) |

Gezielt lokal ausführen:

~~~bash
php vendor/phpunit/phpunit/phpunit tests/Development
~~~

Die CLI-Tests verwenden ausschließlich die automatisch erstellte Wegwerf-Datenbank teacheros_test_<zufall> des vorhandenen Test-Harness und den HTTP-Auth-Stub. Sie prüfen den gespeicherten Fachbestand, Seed-Reproduzierbarkeit, normale Audit-Einträge und Rollenvergabe, Schutzschalter und Umgebung, Mailfreiheit, Ablehnung vorhandener Daten und nicht zulässiger Resets, Parallelität und Auth-Ausfall. Die vollständige Suite läuft in der CI.
