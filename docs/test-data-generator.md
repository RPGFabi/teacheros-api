# Testdaten-Generator: Entwicklungsschule (Tickets #22, #140)

Der Generator befüllt eine eigene Entwicklungs-/Testinstanz mit synthetischen Daten über die normalen Domänen-Services. Er wird sowohl per CLI als auch beim n8n-Seeding aufgerufen. Er leert keine Datenbanken und überschreibt keinen Bestand.

## Voraussetzungen und Aufruf

PHP 8.4, Composer-Abhängigkeiten und eine **zuvor geleerte und frisch migrierte API-Datenbank** sind erforderlich. Standardrollen und technische Setup-Zähler zählen nicht als Fachbestand. Der eigene Anmeldedienst muss Code-Einladungen und Anmeldenamen erlauben (`INVITE_ENABLED=true`, `USERNAME_LOGIN_ENABLED=true`). API-Konfiguration: `AUTH_SERVICE_URL`, `AUTH_SERVICE_WEBHOOK_SECRET`, `AUTH_PUBLIC_KEY_PATH`, `AUTH_TOKEN_ISSUER`, `AUTH_TOKEN_AUDIENCE`, siehe [Arbeitsumgebung](workspace.md#lokale-auth-instanz-dev-schule).

In der API-Konfiguration ausdrücklich setzen:

~~~dotenv
APP_ENV=dev
TEST_DATA_GENERATOR_ENABLED=true
TEST_DATA_SEED=22
TEST_DATA_PASSWORD=
~~~

`TEST_DATA_PASSWORD` lokal oder in der n8n-Umgebung mit einem starken Dev-Passwort befüllen, das die Passwortregeln des Anmeldedienstes erfüllt. Kein Passwort ins Repository übernehmen. Es gilt für die erzeugten aktiven Demo-Konten. Fehlt es, brechen CLI und Seed-Setup **vor jedem DB-/Auth-Zugriff und Schreibzugriff** ab.

Erlaubte Umgebungen: `local`, `dev`, `development`, `test`. Jeder andere Wert, insbesondere `prod`, `production` und `staging`, bleibt gesperrt. Der Schalter muss genau `true` sein.

~~~bash
php setup/run.php --mode=migrate
php setup/run.php --mode=seed
# Alternativ direkt, mit expliziter Zufallsfolge:
php bin/generate-test-data.php --seed=22
~~~

`setup/run.php --mode=seed` lädt `setup/seed/0010_development_school.php` und verwendet `TEST_DATA_SEED` (Standard 22). Das numerische CLI-Argument `--seed=22` ist die Zufallsfolge; das Boolean `seed: true` im äußeren n8n-Aufruf schaltet dagegen den Seed-Schritt nach den Migrationen ein. Seed-Datei und Generator werden mit dem normalen API-Code ausgeliefert.

Die normalen Rate-Limits des Anmeldedienstes gelten auch hier. Ein Erstlauf braucht 43 Einladungsannahmen und 43 Anmeldungen von derselben Server-Adresse. In der **ausschließlich für Entwicklung verwendeten Auth-Instanz** ausreichende Werte für `RATE_LIMIT_RESET_PASSWORD_MAX` und `RATE_LIMIT_LOGIN_MAX` konfigurieren (beispielsweise jeweils 100 innerhalb des konfigurierten Zeitfensters). Die normalen Limits produktiver Instanzen nicht ändern. Ein HTTP 429 wird als Fehler gemeldet, nicht umgangen.

## Datensatz

| Bereich | Inhalt |
|---|---|
| Schuljahre | 2025/26 (15.09.2025–29.07.2026) und 2026/27 (14.09.2026–29.07.2027), bewusst feste Beispieldaten. Der Status ergibt sich aus dem tatsächlichen Datum. |
| Klassen | In jedem Jahr Stufen 5–10, je a/b: insgesamt 24 Klassen mit je 20–30 SuS. |
| Versetzung | Dieselben Personen rücken von 5a nach 6a usw. auf. Die alten Zehntklässler treten zum Ende des ersten Jahres aus; neue Fünftklässler kommen im zweiten Jahr hinzu. Mitgliedschaften sind auf das jeweilige Schuljahr begrenzt. Die historische Austrittsaktion wird über den normalen Service mit dem damaligen Stichtag als fester Uhr wiedergegeben. |
| Eltern | Je unterschiedlicher Schülerperson 1–2 Erziehungsberechtigte mit Zuordnung zum Kind, Einsicht/Kontakt und erkennbar fiktiven Kontaktdaten. Keine Elternkonten. |
| Lehrkräfte | Genau 40 aktive Konten mit eigener Person, Anmeldenamen `fiktiv.lehrkraft.<seed>.<1..40>`. |
| Klassenleitung | Jede Klasse hat 1–2 Klassenleitungen. Die Verteilung verwendet 36 unterschiedliche Lehrkräfte; niemand hat mehr als eine Leitung je Schuljahr. |
| Schulleitung | Die ersten beiden Lehrkräfte haben zusätzlich die Standardrolle Schulleitung (Rektorat/Konrektorat). |
| Verwaltung | Zwei aktive Sekretariatskonten `fiktiv.sekretariat.1/2` mit Personen; ein aktives technisches Konto `fiktiv.schuladmin` ohne Person. |
| Schule | Schuleinstellungen für höchstens zwei Klassenleitungen und zwei Lehrkräfte pro Fachgruppe; alle vorhandenen Module freigeschaltet. Eine Modulfreigabe implementiert keine noch fehlenden Modulfunktionen. |
| Fächer | Deutsch, Englisch, Mathematik, Geographie, Biologie, Informatik/Medienbildung, Musik, Kunst, Sport, Religion/Ethik, Geschichte, Physik, Chemie, Gemeinschaftskunde, WBS, Französisch, AES, Technik und NwT. Fachgruppen werden auf alle 40 Lehrkräfte verteilt. |
| Wahlpflicht | Ab Stufe 6 gemeinsame Gruppen aus a/b für Französisch, AES und Technik. Jede Person ist genau einem dieser Wahlgänge zugeordnet und behält die Auswahl im Folgejahr. Religion/Ethik werden ebenfalls alternativ zugeordnet. |
| Inventar | Vier allgemeine Bereiche (Naturwissenschaften, Technik, Sport, Verwaltung) plus Bücherverwaltung, Verantwortliche und Lagerorte. Acht allgemeine Einzelstücke, acht Bestände (normal, unter Mindestbestand, leer), offene/reparierte Schäden. |
| Bücher | Drei fiktive Titel mit je 40 Exemplaren; je Titel 25 Ausleihen, davon fünf zurückgegeben, eines verloren und 19 offen. Rückgaben mit Beispielschaden zeigen zusätzlich die Schadenshistorie. |

Das Fachangebot orientiert sich am [GMS-Bildungsplan BW und der Kontingentstundentafel](https://km.baden-wuerttemberg.de/de/schule/gemeinschaftsschule/bildungsplan-2016-fuer-die-gemeinschaftsschule). Die konkrete Verteilung ist ein synthetisches Demo-Angebot und keine vollständige Stundenplanung. Die Wahlpflichtgruppen ab Stufe 6 folgen der Festlegung in Ticket #140.

## Aktivierung und Auth-Grenze

Einladungen erfolgen nur mit Anmeldenamen, ohne E-Mail: kein Mailversand. Neue Einladungen werden über den normalen öffentlichen `/acceptInvite`-Endpunkt mit `TEST_DATA_PASSWORD` angenommen. Anschließend erfolgt ein normaler `/login` und derselbe API-Verifikations-/Aktivierungsweg wie bei `/api/me`: Signatur, Schule, Tokenart, Ablauf und passende Kontokennung müssen stimmen. Passwörter, Codes und Tokens werden nicht ausgegeben oder als Seed-Daten gespeichert.

Die MFA-Pflicht der Standardrollen bleibt erhalten. Ein aktives Konto richtet MFA bei seiner ersten fachlichen Nutzung regulär ein. Der Schuladmin behält ebenfalls seine MFA-Pflicht. Es gibt keinen direkten Statuswechsel per SQL und keine Abkürzung an der Authentifizierung vorbei.

Wird später nur die API-Datenbank geleert, können schon aktive, unveränderte Demo-Konten im **eigenen** Auth-Dienst mit demselben konfigurierten Passwort weiterverwendet werden. Es wird kein Passwort zurückgesetzt und kein Konto gelöscht oder erneut aktiviert. Passen Passwort oder bestehende MFA-Einrichtung nicht mehr zum automatischen Login, bricht der Lauf ab. Für einen vollständig frischen Auth-Zustand eine eigene neu eingerichtete Auth-Testinstanz verwenden; keine produktive Auth-Datenbank leeren.

## Bestand, Fehler und Reproduzierbarkeit

Vor dem ersten Schreibzugriff wird vorhandener Fachbestand einschließlich Inventar, archivierter Daten und Personen ohne Schülerschaft geprüft. Ein zweiter Lauf auf der befüllten API-Datenbank endet mit `test_data_exists`, ohne neue Einladungen oder Änderungen. `--reset` ist weiterhin kein Löschbefehl: Bei Bestand endet es mit `test_data_reset_unavailable`; auf einer leeren Datenbank ist es unschädlich.

Für einen zukünftigen Seed ist die bewusste Leerung und erneute Migration der eigenen Testdatenbank Voraussetzung. Der Generator übernimmt diesen Schritt nicht. Eine DB-Sperre verhindert parallele Generatorläufe; während der Erzeugung keine weiteren Fachdatenschreibzugriffe zulassen.

Derselbe Seed reproduziert Fachwerte und Beziehungen auf einer leeren Datenbank, unabhängig vom Ausführungstag. UUIDs, Audit-Zeitpunkte, Auth-Sicherheitswerte und Freigabezeitpunkte werden normal von den Services vergeben. Inventarbeispiele verwenden den festen Aktionstag 01.10.2026. Namen sind erkennbar fiktiv, Adressen `Fiktivweg …, 00000 Musterstadt (fiktiv)`, Rufnummern aus dem schon verwendeten fiktiven Bereich.

Jede Service-Aktion behält ihre eigene Transaktion und ihren Audit-Eintrag. Ein Fehler kann bereits angelegte Daten hinterlassen. Es gibt keinen automatischen Lösch-/Rollback-Versuch über API und Auth hinweg. Danach den Fehler beheben und einen bewusst frischen Testbestand vorbereiten; Bestand wird bei Wiederholung abgelehnt.

## Exit-Codes und Prüfungen

| CLI-Code | Bedeutung |
|---|---|
| 0 | Entwicklungsschule erzeugt |
| 1 | Unerwarteter Fehler, etwa fehlende Migrationen oder falsche DB-Konfiguration |
| 2 | Ungültiger CLI-Aufruf |
| 3 | Fachlich abgelehnt, etwa gesperrte Umgebung, fehlendes Passwort, vorhandene Daten oder abgelehnter Login |
| 4 | Anmeldedienst nicht erreichbar oder unerwartete/unlesbare Antwort |

Beim Setup gelten die Exit-Codes des Setup-Runners: Seed-Voraussetzungen werden vor dem Lauf mit Code 3 abgelehnt, ein fehlgeschlagenes Seed-Skript liefert Code 1.

~~~bash
php vendor/phpunit/phpunit/phpunit tests/Development
~~~

Die Tests verwenden eine automatisch erstellte Wegwerf-Datenbank und den lokalen HTTP-Auth-Stub. Sie prüfen den echten Seed-Einstieg, gespeicherte Mengen und Beziehungen, Versetzung/Abgang, aktive Konten und JWT-Verifikation, Eltern, Leitungen, Wahlpflicht, Inventarzustände, Sperren, Fehler und Wiederholbarkeit nach Leerung der API-Datenbank bei weiterbestehenden Auth-Konten.
