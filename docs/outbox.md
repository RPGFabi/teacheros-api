# Automatischer Abgleich mit dem Anmeldedienst (#39)

Die Outbox vollendet bereits beauftragte Änderungen. Sie übernimmt Deaktivierung, Sitzungswiderruf, TOTP-Zurücksetzung und Änderungen der MFA-Pflicht. Sie erzeugt weder Einladungs- noch Passwort-Reset-Codes und repariert keine unbeauftragten Abweichungen zwischen API und Anmeldedienst.

## Speicherung und Ausführung

Die vorhandenen Auftragsquellen bleiben maßgeblich: account_open_calls sowie accounts.mfa_sync_pending. Migration 0032 ergänzt dort Versuchsanzahl, ersten Fehlschlag, letzten Versuch, Fälligkeit und Pausierung. Die alten Spalten bleiben beim Expand-Schritt erhalten. Es gibt keine zweite Queue und keine zusätzliche allgemeine Job-Infrastruktur.

Lokale Wirkung und offener Auftrag stehen weiterhin in derselben Transaktion. Erst nach Commit erfolgt der Auth-Aufruf. Die Ausführung sperrt das Konto und liest seinen aktuellen Zustand: eine Reaktivierung oder geänderte MFA-Pflicht kann nicht durch einen alten Auftrag überschrieben werden. Die MFA-Spiegelung liest und sperrt ihre Gruppen vor dem Aufruf (höchstens 200 Konten).

Nach einem vorübergehenden Fehler folgen Versuche nach 1, 2, 4, 8, 16, 32 und danach jeweils 60 Minuten. Die Anzahl ist nicht begrenzt. Fachliche Ablehnungen pausieren den betroffenen Auftrag. Ein ausdrücklicher manueller Versuch ist weiterhin möglich; ein danach vorübergehend gescheiterter Aufruf wird wieder automatisch geplant. Der letzte fachliche Fehlercode bleibt als Information erhalten. Selbstheilung bei einem Token-Request respektiert Fälligkeit und Pausierung ebenfalls.

Sicherheitssperren bleiben bestehen. Erst die bestätigte Ausführung entfernt den Auftrag. Beim Abschluss blockierender Aufrufe wird die lokale Sitzungsgrenze erneut gesetzt: auch während des offenen Abgleichs ausgestellte Tokens werden nicht nachträglich gültig. Ein Prozessabbruch vor dem lokalen Commit lässt den Auftrag bestehen; ein wiederholter Auth-Aufruf ist idempotent.

## CLI und Überwachung

~~~sh
php bin/outbox.php run --env-dir=/srv/teacheros/fiktiv/config --limit=100
php bin/outbox.php status --env-dir=/srv/teacheros/fiktiv/config
~~~

Ohne env-dir wird die normale API-Konfiguration geladen. Mit env-dir wird die dortige .env geladen; wie bei php-core haben explizite Prozess-Umgebungsvariablen Vorrang. Der automatisch erzeugte Cron startet deshalb mit einer leeren Umgebung und einem absoluten PHP-Pfad, sodass Host-Variablen keine fremde Schulkonfiguration einschleusen.

Ein datenbankbezogener MySQL-Lock verhindert überlappende Worker. Der Lauf verarbeitet höchstens 100 Konten (einstellbar: 1–1000) und prüft zwischen Konten ein Zeitbudget von 50 Sekunden. Ein gerade laufender Auth-Aufruf endet entsprechend AUTH_SERVICE_TIMEOUT_SECONDS. Ein überlappender Cron-Takt wird übersprungen; der nächste setzt die Arbeit fort.

Exit-Codes: 0 = Lauf abgeschlossen, auch wenn fachliche Aufträge offen bleiben; 1 = unerwarteter Betriebsfehler; 2 = ungültiger Aufruf; 3 = anderer Worker läuft; 4 = Statusprüfung erkennt veralteten/fehlgeschlagenen Lauf oder fehlgeschlagene Warnzustellung. Der Betreiber überwacht den Statusbefehl unabhängig vom Worker; nach fünf Minuten ohne abgeschlossenen Lauf meldet er einen Fehler. Ein ausgestiegener Cron kann seine eigene Störung nicht zuverlässig melden.

## Automatische Instanz-Provisionierung

Die API hat einen idempotenten Provisionierungsschritt, den die Instanzerzeugung nach Bereitstellung von DB, Auth-Instanz und Konfiguration aufruft:

~~~sh
php /srv/releases/api-vX/bin/provision-instance.php setup --env-dir=/srv/teacheros/fiktiv/config
php /srv/releases/api-vY/bin/provision-instance.php update --env-dir=/srv/teacheros/fiktiv/config
php /srv/releases/api-vY/bin/provision-instance.php remove --env-dir=/srv/teacheros/fiktiv/config
~~~

Voraussetzungen sind ein POSIX-Host mit PHP 8.4, crontab und lokalem Maildienst sowie ein eigenes Konfigurationsverzeichnis pro Schule mit .env. Derselbe Betriebssystemnutzer führt Provisionierung und Cron aus; er erhält ausschließlich die für seine Instanzen nötigen Zugänge. Die zentrale Plattform braucht später nur diesen Provisionierungsschritt aufzurufen; der periodische Betrieb braucht danach keine Verbindung zur Control Plane.

Setup/Update prüfen die Mail-Konfiguration, führen die Vorwärtsmigrationen aus, registrieren genau einen minütlichen Cron pro Konfigurationsverzeichnis und starten einen ersten Lauf. Updates ersetzen den Release-Pfad dieses Jobs; andere Schulen und fremde Cron-Einträge bleiben erhalten. Remove entfernt ausschließlich diesen Zeitplan und muss vor dem Löschen des Konfigurationsverzeichnisses aufgerufen werden. Dateien, Datenbank und fachliche Daten werden dabei nicht gelöscht.

Ein Fehler meldet die Instanz als unvollständig provisioniert. Bereits ausgeführte Vorwärtsmigrationen werden nicht zurückgerollt; erneutes Setup/Update ist der Wiederherstellungsweg. Die Befehle ersetzen nicht die getrennte Bereitstellung von Domains, TLS, Datenbanken, Auth-Schlüsseln oder die spätere zentrale Control Plane.

## Sammelwarnung und Mail

Nach einer Stunde seit dem ersten noch offenen Fehlschlag erscheint eine Warnung. Jeder aktive Schuladmin und jedes aktive Konto mit operations.view erhält, sofern eine gültige E-Mail-Adresse vorhanden ist, höchstens eine Sammelmail je Stunde. Sie enthält alle noch offenen Ereignisse, auch junge und pausierte. Die Warnfolge bleibt aktiv, bis alle Ereignisse behoben sind; die nächste Störung beginnt mit einer neuen Wartefrist.

Es werden keine Namen, Anmeldenamen, E-Mail-Adressen betroffener Konten, Tokens oder Einladungscodes in den Mailtext aufgenommen. Die Detailübersicht liegt hinter Anmeldung, MFA und operations.view. Kontonamen sind zusätzlich durch accounts.view geschützt. Das reine Recht für Betriebshinweise erlaubt keinen manuellen Abgleich: dafür gelten zusätzlich die bestehenden Kontenverwaltungsrechte beziehungsweise Verwaltungsrechte für die MFA-Spiegelung.

~~~dotenv
OUTBOX_INSTANCE_NAME=Fiktive Entwicklungsschule
OUTBOX_MAIL_FROM=betrieb@fiktiv.test
OUTBOX_NOTICE_URL=https://fiktiv.teacheros.test/#/betrieb
~~~

Der Versand erfolgt über PHP mail() an den lokalen MTA (php.ini: sendmail_path); er hängt nicht vom Auth-HTTP-Dienst ab. Der Betreiber konfiguriert Zustellung und deren Überwachung. Ohne geeigneten Maildienst bleibt die Warnung in TeacherOS sichtbar. Versandfehler werden vermerkt und verhindern das Nachholen nicht.

Der stündliche Versandversuch wird vor Übergabe an den MTA reserviert. Damit erzeugt auch ein Prozessabbruch keine sofortige Mailschleife. Bei einem Abbruch nach Reservierung oder einem Übergabefehler erfolgt der nächste Versuch erst in der nächsten Stunde. Die tatsächliche Zustellung nach erfolgreicher Übergabe ist Aufgabe des MTA.

## API und Tests

Der Vertrag steht in [contracts/outbox.openapi.yaml](contracts/outbox.openapi.yaml). Die neue Übersicht nutzt GET /api/operations/outbox und POST /api/operations/outbox/:id/:operation/retry. Die bisherigen Konto-Endpunkte bleiben erhalten; die neue gezielte Aktion wiederholt ausschließlich den ausgewählten Aufruf.

Gezielt lokal:

~~~sh
php vendor/phpunit/phpunit/phpunit tests/Outbox
npm test -- src/operations/OutboxPage.test.tsx src/App.test.tsx src/app/routes.test.ts
~~~

API-Tests benutzen eine automatisch angelegte Wegwerf-Testdatenbank, den HTTP-Auth-Stub und einen injizierten Mail-Ersatz. Cron-Tests verwenden ausschließlich eine eigene Testdatei anstelle der echten crontab. Es werden keine echten Mails versendet oder Zeitpläne des Rechners verändert. Vollständige CI höchstens einmal täglich gemäß Projektregel.
