# TeacherOS

Schulplattform für den integrierten Unterrichts-, Leistungs- und Organisationsalltag allgemeinbildender Schulen. Jede Schule wird als eigene, vollständig getrennte Schulinstanz betrieben.

## Identität und Zugang

**Schulinstanz**:
Der vollständig getrennte Betrieb von TeacherOS für genau eine Schule, mit eigenen Daten, Konten und Zugängen.
_Avoid_: Mandant, Tenant, Installation

**Person**:
Die fachliche Identität eines Menschen an einer Schule (z. B. Lehrkraft, Schüler/in, Erziehungsberechtigte/r) mit dauerhafter ID und Namen; existiert auch ohne Konto. Eine Person mit Konto oder mit gespeicherter Zuordnung zu einem Kind lässt sich nicht löschen. Telefonnummern und Postadresse hängen an der Person.
_Avoid_: User, Benutzer, Profil

**Konto**:
Der Anmeldezugang einer Person an genau einer Schulinstanz. Jedes Konto gehört zu genau einer Person, die bei der Einladung gewählt oder angelegt wird; eine Person hat an einer Schulinstanz höchstens ein Konto, auch wenn sie mehrere Rollen innehat. Ausnahme ist das Schuladmin-Konto: ein technisches Konto ohne Person. Ein falsch verknüpftes Konto wird ausdrücklich auf eine andere Person umgehängt; dabei enden alle seine Sitzungen. Die Verknüpfung vergibt keine Rolle: Zugriff auf die Daten der eigenen Person braucht das Recht aus der Rolle und die Verknüpfung (ADR 0009).
_Avoid_: Account, User, Login, Benutzerkonto

**Rolle**:
Eine benannte Funktion, die ein Konto an der Schulinstanz innehat (z. B. Lehrkraft, Erziehungsberechtigte/r, Admin). Ein Konto kann mehrere Rollen haben; jede Rolle wird einzeln vergeben und beendet, ohne das Konto oder andere Rollen zu berühren.
_Avoid_: Gruppe, Typ

**Standardrolle**:
Eine Rolle, die es an jeder Schulinstanz gibt (Schuladmin, Admin, Schüler/in, Lehrkraft, Erziehungsberechtigte/r, Sekretariat, Schulleitung) und die nicht gelöscht werden kann. Die Rechte von Schuladmin, Admin und Schüler/in liegen fest, die der übrigen Standardrollen legt die Schule fest. Daneben kann eine Schule eigene Rollen anlegen.
_Avoid_: Systemrolle, Grundrolle

**Recht**:
Die Erlaubnis, eine bestimmte Art von Handlung an der Schulinstanz auszuführen (z. B. Konten einladen). Ein Konto erhält Rechte über seine Rollen und über Einzelrechte; ob es auf ein bestimmtes Objekt zugreifen darf, entscheidet zusätzlich seine Zuordnung.
_Avoid_: Permission, Berechtigung, Befugnis

**Einzelrecht**:
Ein Recht, das einem einzelnen Konto abweichend von seinen Rollen zusätzlich gewährt oder entzogen wird. Konten mit der Rolle Schuladmin oder Schüler/in haben keine Einzelrechte.
_Avoid_: Override, Sonderrecht, Ausnahme

**Anmeldename**:
Die an der Schulinstanz eindeutige Kennung, mit der sich ein Konto anmeldet; zugleich der Name, unter dem das Konto im Anmeldedienst erscheint. Ohne eigene Vergabe ist er die E-Mail-Adresse; Konten ohne E-Mail-Adresse (typisch Schüler/innen) melden sich nur mit ihm an.
_Avoid_: Username, Login, Benutzername

**Einladung**:
Der einzige Weg, auf dem an einer Schulinstanz ein Konto entsteht. Das Konto ist bis zur Annahme `eingeladen`; die Person nimmt an, indem sie ihr Passwort setzt, und das Konto wird bei der ersten Anmeldung `aktiv`. Eine erneute Einladung macht die vorige ungültig.
_Avoid_: Registrierung, Provisionierung

**Deaktivierung**:
Die Sperre eines aktiven Kontos durch die Verwaltung: Das Konto kann sich nicht mehr anmelden, laufende Sitzungen enden sofort. Konto, Person, Rollen und Daten bleiben erhalten; das Konto ist `deaktiviert`. Die **Reaktivierung** hebt die Sperre auf und stellt den vorigen Zugang wieder her, ohne alte Sitzungen zurückzubringen.
_Avoid_: Sperrung, Löschung, inaktiv

**Sitzungswiderruf**:
Das sofortige Beenden aller laufenden Sitzungen eines Kontos, durch die Verwaltung oder durch die Person selbst. Anmeldung, Passwort und TOTP bleiben unverändert; eine neue Anmeldung ist sofort möglich.
_Avoid_: Logout, Abmelden, Session-Kill

**TOTP-Zurücksetzung**:
Das Entfernen von TOTP und Recovery-Codes eines Kontos durch die Verwaltung, etwa nach Verlust des Geräts; sie schließt einen Sitzungswiderruf ein. Gilt für das Konto eine MFA-Pflicht, richtet es TOTP bei der nächsten Anmeldung neu ein. Die eigene TOTP-Zurücksetzung über die Verwaltung gibt es nicht.
_Avoid_: MFA-Reset, 2FA löschen

**Einladungscode**:
Ein kurzer, einmal angezeigter Code, mit dem eine Person ohne E-Mail-Adresse ihre Einladung annimmt; er wird auf einer ausgedruckten Einladungskarte (Text und QR-Code) weitergegeben. Eine erneute Einladung macht ihn ungültig.
_Avoid_: PIN, Zugangscode, Passwort

**Reset-Code**:
Ein einmal angezeigter Code, mit dem eine Person ohne E-Mail-Adresse nach einem Passwort-Reset durch die Schulverwaltung oder ihre Klassenleitung ein neues Passwort festlegt; er steht auf einer ausgedruckten Reset-Karte (gleiche Form wie die Einladungskarte), gilt 72 Stunden und wird nur als Hash gespeichert. Der Reset beendet sofort alle Sitzungen; ein neuer Reset macht frühere Codes ungültig. Bestätigt der Anmeldedienst den Reset nicht, bleibt der Zugang gesperrt („Reset unvollständig“), bis die Verwaltung ihn fortsetzt.
_Avoid_: Einmalpasswort, Reset-PIN

**Anmeldedienst**:
Der getrennte Dienst je Schulinstanz, der Anmeldung, Passwörter, TOTP und Einladungen verwaltet.
_Avoid_: Auth-Server, Identity Provider

**Schuladmin**:
Das technische Erstkonto einer Schulinstanz und seine Rolle: genau eines je Schulinstanz, ohne Person, mit allen Rechten außer dem Zugriff auf private ICE-Daten. Es entsteht nur über die Plattform (CLI); dort wird auch ein verlorener Zugang neu ausgestellt. In der Verwaltung lassen sich weder die Rolle noch das Konto ändern. Nur der Schuladmin vergibt und entzieht die Rolle Admin und sperrt, reaktiviert oder setzt Admin-Konten zurück.
_Avoid_: Administrator, Superuser, Erstadmin

**Admin**:
Eine Standardrolle mit allen Rechten an der Schulinstanz, außer dem Zugriff auf private ICE-Daten; die Rechte liegen fest, MFA ist Pflicht. Es kann mehrere Admins geben. Ein Admin darf alles, was der Schuladmin darf, außer die Rolle Admin zu vergeben oder zu entziehen und Admin-Konten zu sperren, zu reaktivieren oder zurückzusetzen.
_Avoid_: Administrator, Superuser, Schuladmin (für Personen mit Admin-Rolle)

**Audit-Eintrag**:
Ein datensparsamer Nachweis einer administrativen oder sicherheitsrelevanten Handlung: wer, wann, welche Handlung, an welchem Objekt. Er enthält keine Kopie fachlicher Daten.
_Avoid_: Log, Protokoll, History

## Betrieb

**Betriebshinweis**:
Ein Hinweis auf einen länger ausstehenden Abgleich mit dem Anmeldedienst. Schuladmins und ausdrücklich berechtigte Konten sehen die offenen Ereignisse; eine stündliche Sammelwarnung endet nach vollständiger Behebung. Der Hinweis gewährt keine zusätzlichen Verwaltungsrechte.
_Avoid_: Alert, Incident, Benachrichtigung

**Modul**:
Ein abgegrenzter Produktbereich von TeacherOS mit fester Kennung (z. B. `observe` für Beobachtungen). `core` (Stammdaten, Konten, Rollen) gehört zu jeder Schulinstanz und ist immer aktiv.
_Avoid_: Feature, Plugin, Paket

**Modulfreigabe**:
Die Festlegung, ob ein Modul an einer Schulinstanz ab einem Zeitpunkt läuft. Sie wird lokal gespeichert, nie überschrieben, sondern um eine neue Version mit Gültigkeitsbeginn ergänzt, und vom Betreiber gesetzt, nicht von der Schule. Eine Modulfreigabe gewährt kein Recht und keinen Zugriff auf Objekte.
_Avoid_: Lizenz, Feature-Flag, Entitlement, Aktivierung

**Schuleinstellung**:
Ein Wert, den die Schule selbst für ihre ganze Schulinstanz festlegt, gleich für alle Schuljahre (z. B. wie viele Lehrkräfte eine Fachgruppe höchstens zugleich hat). Wird ein Wert verschärft, bleibt Bestehendes unberührt; die Regel gilt nur für Neues. Anders als die Modulfreigabe setzt sie die Schule, nicht der Betreiber.
_Avoid_: Konfiguration, Option

## Stammdaten

**Schuljahr**:
Ein Zeitraum von einem ersten bis zu einem letzten Kalendertag, in dem die Schule ihren Unterricht organisiert. Schuljahre einer Schulinstanz überschneiden sich nie, dürfen aber Lücken haben. Die Bezeichnung (z. B. „2026/27“) ergibt sich aus dem Zeitraum. Ob ein Schuljahr _laufend_, _kommend_ oder _vergangen_ ist, folgt allein aus dem Datum und wird nie von Hand umgeschaltet. _Laufend_ ist das Schuljahr, in das der heutige Tag fällt, oder, wenn der heutige Tag in einer Lücke zwischen zwei Schuljahren liegt, das nächste kommende. Vor dem ersten Schuljahr ist keines laufend. Ein Schuljahr mit Klassen bleibt dauerhaft bestehen.
_Avoid_: Jahr, Periode, Saison

**Klasse**:
Eine Schülergruppe mit Klassenstufe und Bezeichnung (z. B. Stufe 7, „7a“), die zu genau einem Schuljahr gehört; die Bezeichnung ist innerhalb des Schuljahres eindeutig. Dieselbe Bezeichnung im Folgejahr ist eine neue Klasse, nicht dieselbe Klasse ein Jahr später.
_Avoid_: Stammklasse, Lerngruppe, Kurs

**Klassenstufe**:
Die Stufe einer Klasse innerhalb der Schullaufbahn (z. B. 7). Sie wird bei der Klasse festgehalten und nie aus der Bezeichnung gelesen oder beim Schuljahreswechsel einfach hochgezählt.
_Avoid_: Jahrgang, Stufe, Niveau

**Fach**:
Ein Unterrichtsfach der Schulinstanz (z. B. Mathematik), unabhängig vom Schuljahr. Kürzel (z. B. „M“) und Bezeichnung werden beim Anlegen vergeben; das Kürzel ist an der Schulinstanz eindeutig und danach unveränderlich, die Bezeichnung bleibt änderbar.
_Avoid_: Unterrichtsfach, Kurs, Lernbereich

**Fachgruppe**:
Eine Schülergruppe, die in genau einem Schuljahr in genau einem Fach gemeinsam unterrichtet und bewertet wird, gebildet aus Schülerinnen und Schülern einer oder mehrerer Klassen desselben Schuljahres (z. B. „AES 1“ und „AES 2“ aus 7a–7c). Die Bezeichnung ist frei gewählt und innerhalb des Schuljahres eindeutig.
_Avoid_: Kurs, Lerngruppe, Teilgruppe, Fachschaft (das ist die Organisation der Lehrkräfte eines oder mehrerer Fächer)

**Schüler/in**:
Eine Person, die an der Schulinstanz als Schüler/in geführt wird, mit Vor- und Nachnamen und optional Geburtsdatum. Namen dürfen sich ändern; die Person, ihre Mitgliedschaften und alles, was an ihr hängt, bleiben dieselben. Sie ist _aktiv_ oder _ausgetreten_ und braucht kein Konto. Endgültig gelöscht wird sie nur, solange sie noch nie eine Mitgliedschaft hatte und weder Erziehungsberechtigte noch Notfallkontakte gespeichert sind.
_Avoid_: Schüler, SuS (im Modell), Student, Kind

**Klassenmitgliedschaft**:
Die Festlegung, dass eine Schüler/in für einen Gültigkeitszeitraum einer Klasse angehört. An jedem Tag gehört sie höchstens einer Klasse an. Was schon gegolten hat, wird beendet, nie gelöscht oder rückwirkend verändert; nur eine Mitgliedschaft, die noch nie gegolten hat, darf geändert oder gelöscht werden.
_Avoid_: Klassenzugehörigkeit, Zuordnung, Einschreibung

**Klassenwechsel**:
Der Übergang einer Schüler/in in eine andere Klasse desselben Schuljahres zu einem Stichtag, frühestens heute: Die bisherige Klassenmitgliedschaft endet am Vortag, die neue beginnt am Stichtag. Die alte bleibt als Historie bestehen.
_Avoid_: Umzug, Versetzung, Umbuchung

**Fachgruppenmitgliedschaft**:
Die Festlegung, dass eine Schüler/in für einen Gültigkeitszeitraum einer Fachgruppe angehört, mit denselben Regeln für Historie wie die Klassenmitgliedschaft. Eine Schüler/in kann zugleich mehreren Fachgruppen angehören, auch desselben Fachs, derselben Fachgruppe aber nicht mit sich überschneidenden Zeiträumen. Am ersten Tag muss die Schüler/in einer der Klassen der Fachgruppe angehören; ein späterer Klassenwechsel beendet die Fachgruppenmitgliedschaft nicht.
_Avoid_: Kursbelegung, Kurszugehörigkeit, Zuordnung

**Austritt**:
Das Ausscheiden einer Schüler/in aus der Schule mit ihrem letzten Tag als Stichtag, frühestens heute, auch im Voraus: Alle ihre Mitgliedschaften enden am Stichtag, ab dem Folgetag ist sie _ausgetreten_; ihre Daten bleiben erhalten. Ob sie _aktiv_ oder _ausgetreten_ ist, folgt allein aus dem Datum. Ein geplanter Austritt lässt sich bis zum Stichtag zurücknehmen; beendete Mitgliedschaften bleiben dabei beendet. Die **Rückkehr** macht eine ausgetretene Schüler/in ab ihrem ersten Tag zurück (frühestens heute) wieder _aktiv_, ohne alte Mitgliedschaften wiederzubeleben; neue Mitgliedschaften beginnen frühestens an diesem Tag. Eine Schüler/in ohne laufende Mitgliedschaft (etwa in den Ferien) ist nicht ausgetreten.
_Avoid_: Abmeldung, Löschung, Abgang, Deaktivierung

**Erziehungsberechtigte/r**:
Eine Person, die mindestens einer Schüler/in als Kind zugeordnet ist; einen eigenen Datensatz dafür gibt es nicht. Je Zuordnung stehen fest: die Beziehung (Mutter, Vater, Vormund, Pflegeperson, Sonstige), _Einsicht_, _Kontakt_ und der Gültigkeitszeitraum (Ende optional, wirkt ab dem Folgetag). Beliebig viele auf beiden Seiten; auch eine Lehrkraft kann Elternteil sein. Gelöscht wird eine Zuordnung nur am Tag ihrer Anlage, danach wird sie beendet. Niemand ändert Zuordnungen, in denen er oder sie selbst das Elternteil ist.
_Avoid_: Eltern (im Modell), Sorgeberechtigte/r, Guardian, Elternteil-Datensatz

**Einsicht**:
Ob eine erziehungsberechtigte Person Daten ihres Kindes sehen darf, je Zuordnung festgelegt und anfangs „ja“. Sie gilt nur im Gültigkeitszeitraum, und ab dem Folgetag eines Austritts nicht mehr, bis zur Rückkehr. Änderungen wirken sofort, auch in laufenden Sitzungen.
_Avoid_: Leserecht, Sichtbarkeit, Freigabe

**Kontakt**:
Ob die Schule eine erziehungsberechtigte Person wegen ihres Kindes anschreiben oder anrufen darf, je Zuordnung festgelegt, anfangs „ja“ und unabhängig von der Einsicht.
_Avoid_: Kontaktbefugnis, Benachrichtigung, Erreichbarkeit

**Notfallkontakt**:
Ein weiterer Eintrag für den Notfall bei genau einem Kind, mit Name, Beziehung und Nummer. Er ist keine Person, hat kein Konto und gilt nur für dieses Kind. Erziehungsberechtigte sind keine Notfallkontakte in diesem Sinn; sie stehen mit ihren eigenen Telefonnummern an der Person.
_Avoid_: Notfallperson, Ansprechpartner

**Schülerimport**:
Die Übernahme von Schüler/innen und auf Wunsch ihrer Klassenmitgliedschaften aus einer CSV-Datei durch die Verwaltung. Zuerst zeigt ein **Probelauf**, was geschehen würde, ohne etwas zu ändern; die Übernahme geschieht danach ganz oder gar nicht. Automatisch zugeordnet wird nur, wer als Einzige/r denselben Namen und dasselbe Geburtsdatum hat; ist das nicht eindeutig, besteht **Dublettenverdacht** und die Verwaltung entscheidet. Wer in der Datei fehlt, bleibt unverändert.
_Avoid_: Synchronisation, Abgleich mit ASV, Upload

**Lehrkraft**:
Ein Konto mit der Standardrolle Lehrkraft; eigene Rollen machen ein Konto nicht zur Lehrkraft. Zugeordnet werden kann eine Lehrkraft, solange ihr Konto nicht deaktiviert ist. Wird ihr die Rolle entzogen oder das Konto deaktiviert, bleiben ihre bisherigen Zuordnungen als Historie bestehen. Sobald es Personen für Lehrkräfte gibt, hängt die Zuordnung an der Person statt am Konto.
_Avoid_: Lehrer/in, LK, Personal

**Lehrkraft-Zuordnung**:
Die Festlegung, dass eine Lehrkraft für einen Gültigkeitszeitraum eine Fachgruppe unterrichtet. Mehrere Lehrkräfte können zugleich derselben Fachgruppe zugeordnet sein, dieselbe Lehrkraft aber nicht mit sich überschneidenden Zeiträumen. Was schon gegolten hat, wird beendet, nie gelöscht oder rückwirkend verändert; nur eine Zuordnung, die noch nie gegolten hat, darf gelöscht werden.
_Avoid_: Lehrauftrag, Zuweisung, Unterrichtsverteilung

**Klassenleitung**:
Die Lehrkraft-Zuordnung einer Lehrkraft zu einer Klasse statt zu einer Fachgruppe, mit denselben Regeln für Gültigkeitszeitraum und Historie. Eine Klasse kann zugleich mehrere Klassenleitungen haben.
_Avoid_: Klassenlehrer/in, Stammklassenleitung

**Unterrichtszugang**:
Was eine Lehrkraft über ihre eigenen, am heutigen Tag gültigen Zuordnungen sieht: die Klassen, die sie leitet, und die Fachgruppen, denen sie zugeordnet ist, jeweils mit den Schüler/innen, die heute dazugehören. Er endet mit der Zuordnung und gilt nicht im Voraus; Verwaltungsrechte erweitern ihn nicht.
_Avoid_: Lehrersicht, Zugriffsrecht, Klassenzugriff

**Gültigkeitszeitraum**:
Die Kalendertage vom ersten bis einschließlich zum letzten Tag, an denen eine Zuordnung oder Mitgliedschaft gilt; ein offenes Ende heißt „bis zum Ende des Schuljahres“. Der Zeitraum liegt immer innerhalb des Schuljahres der Fachgruppe bzw. Klasse.
_Avoid_: Laufzeit, Periode, Zeitraum

**Archivierung**:
Eine Klasse, ein Fach oder eine Fachgruppe, an der bereits etwas hängt, wird archiviert statt gelöscht: Sie bleibt mit ihrer Historie lesbar und ihre Bezeichnung bzw. ihr Kürzel belegt, ist aber für neue Zuordnungen nicht mehr wählbar. Sie lässt sich wiederherstellen. Nur was noch nirgends verknüpft ist, wird endgültig gelöscht.
_Avoid_: Deaktivierung, Soft Delete, Ausblenden

## Fachschaften und Schulkalender

Zentrale Grundlagen im Modul `core`, die das Modul Inventar und Einkauf nutzt (Source of Truth 17.19).

**Fachschaft**:
Die schuljahresübergreifende Organisation der Lehrkräfte eines oder mehrerer Fächer (z. B. „Physik“ oder „Biologie/Chemie/Physik“). Ein Fach gehört höchstens einer Fachschaft an. Fachschaft, Leitungen, ihr Inventar und offene Beschaffungswünsche bleiben über Schuljahreswechsel erhalten; die Mitglieder folgen den Lehrkraft-Zuordnungen.
_Avoid_: Fachgruppe (das ist eine Schülergruppe), Fachbereich, Fachkonferenz, Inventarbereich

**Leitung**:
Eine ausdrücklich eingesetzte, verantwortliche Person einer Fachschaft, auch ohne eigenen Unterricht in deren Fächern. Eine Fachschaft kann mehrere gleichberechtigte Leitungen haben; alle heißen „Leitung“. Sie bleibt beim Schuljahreswechsel eingesetzt.
_Avoid_: Fachschaftsvorsitz, Fachleitung, Fachbereichsleitung, Sprecher/in

**Jahresmitgliedschaft**:
Die aus den Lehrkraft-Zuordnungen eines Schuljahres abgeleitete Zugehörigkeit einer Lehrkraft zu einer Fachschaft: Wer in dem Schuljahr ein Fach der Fachschaft unterrichtet, gehört ihr das ganze Schuljahr an, auch in den Ferien und nach dem Ende eines einzelnen Unterrichtsauftrags. Sie wird nicht von Hand gepflegt und erweitert keinen Zugriff auf Schülerdaten.
_Avoid_: Fachschaftszugehörigkeit (von Hand), Mitgliedschaft (mehrdeutig)

**Schulkalender**:
Die je Schuljahr festgelegten Ferienzeiten und der Beginn der ersten Schulwoche. Eine **Schulwoche** ist eine Kalenderwoche mit mindestens einem Unterrichtstag, durchgezählt ab der ersten; vollständige Ferienwochen zählen nicht. Für ein nicht vollständig eingerichtetes Schuljahr gibt es keine Schulwoche.
_Avoid_: Ferienplan, Unterrichtswoche, KW (für die Schulwoche)

**Schuljahresstart**:
Der geführte, verpflichtende Ablauf, mit dem die Verwaltung ein neues Schuljahr vorbereitet (Zeitraum, Schulkalender, Klassen und Schülerzuordnungen, Fachgruppen und Lehrkraft-Zuordnungen, Fachschaften) und am Ende freigibt. Bis zur Freigabe läuft das bisherige Schuljahr weiter; ein fehlender Stundenplan verhindert die Freigabe nicht.
_Avoid_: Jahreswechsel-Assistent, Versetzung, Fortschreibung

## Inventar

Das Modul `inventory` umfasst Inventar und Einkauf als **ein** Modul mit einer Modulfreigabe (Source of Truth 17.19).

**Inventar**:
Das Arbeitsverzeichnis der Schule darüber, was sie an Dingen besitzt (Geräte, Sammlungen, Bücher, Verbrauchsmaterial, Chemikalien), wo es ist und wie viel davon noch da ist. Es ist kein Vermögensnachweis und kein Gefahrstoffverzeichnis. Beschaffung, Bestellungen und Kosten führt der Einkauf im selben Modul.
_Avoid_: Anlagenbuchhaltung, Material (das sind Dateien und Links zum Unterricht), Lager

**Inventarbereich**:
Ein von der Schule frei benannter Teil des Inventars mit eigenen Verantwortlichen (z. B. „Chemie“, „Bücherverwaltung“, „Verbrauchsmaterial“). Alles im Inventar gehört zu genau einem Inventarbereich.
_Avoid_: Fachschaft, Fachgruppe, Sammlung, Kategorie

**Bereichsverantwortliche/r**:
Ein Konto, das einen Inventarbereich pflegt. Ein Inventarbereich kann mehrere haben, und ein Konto kann für mehrere Inventarbereiche verantwortlich sein.
_Avoid_: Sammlungsleitung, Inventaradmin, Verwalter/in

**Einzelstück**:
Ein Ding im Inventar, das für sich geführt wird, mit eigener Nummer und eigenen Schäden (z. B. ein Beamer, ein Mikroskop).
_Avoid_: Gerät, Artikel, Objekt

**Bestand**:
Ein Vorrat gleicher Dinge oder eines Stoffs, der als Menge in einer frei gewählten Einheit geführt wird (z. B. „Calciumchlorid, 38 g“, „Thermit, 2 Beutel“), auf Wunsch mit einem Mindestbestand, unter dem er als zur Neige gehend gilt.
_Avoid_: Vorrat, Lagermenge, Artikel

**Bücherverwaltung**:
Der eine Inventarbereich, dessen Bücher als Exemplare geführt und an Schüler/innen ausgeliehen werden. Bücher, die zu einem anderen Inventarbereich gehören (z. B. Formelsammlungen der Physik), sind dort ein gewöhnlicher Bestand ohne Ausleihe.
_Avoid_: Bibliothek, Bücherei, Lernmittelverwaltung

**Schaden**:
Eine einzelne, mit Text und Datum festgehaltene Beschädigung eines Einzelstücks; bei einem Exemplar gehört sie zu der Buchausleihe, in der sie entstand, oder bestand schon bei der Ausgabe. Ein Schaden bleibt dokumentiert, auch wenn er repariert ist.
_Avoid_: Defekt, Zustand, Mangel (siehe Mängelmeldung)

**Austragen**:
Die Festlegung, dass ein Einzelstück oder eine Menge eines Bestands nicht mehr zum Inventar gehört, mit Datum und Grund (z. B. defekt, verloren, abgegeben). Ein ausgetragenes Einzelstück bleibt mit seiner Historie auffindbar, seine Nummer wird nie neu vergeben, und es lässt sich zurückholen, wenn es wieder auftaucht.
_Avoid_: Löschen, Archivierung, Aussonderung, Abschreibung

**Entnahme**:
Die Buchung, dass jemand eine Menge aus einem Bestand genommen hat.
_Avoid_: Verbrauch, Abgang, Ausleihe

**Lagerort**:
Ein von der Schule benannter Platz, an dem Dinge des Inventars liegen (z. B. „Schrank 5“).
_Avoid_: Raum, Standort

**Buchtitel**:
Ein Schulbuch als Werk (z. B. „Mathe 7“), zu dem die Schule beliebig viele Exemplare besitzt.
_Avoid_: Buch (mehrdeutig), Lernmittel

**Exemplar**:
Ein einzelnes, körperlich vorhandenes Buch eines Buchtitels; ein Einzelstück, dessen Nummer als Strichcode auf dem Buch steht.
_Avoid_: Buch (mehrdeutig), Kopie

**Buchausleihe**:
Die Festlegung, dass eine Schüler/in ein Exemplar hat, von der Ausgabe bis zur Rückgabe. Ein Exemplar ist zu jeder Zeit höchstens an eine Schüler/in ausgeliehen. Sie endet nur durch Rückgabe oder Verlust, nie von selbst durch Schuljahresende, Klassenwechsel oder Austritt. Wer ein Exemplar hatte, bleibt nachvollziehbar, solange es das Exemplar gibt, wie beim Namenseintrag im Buch.
_Avoid_: Leihe, Zuordnung, Reservierung

**Mängelmeldung**:
Der Hinweis einer Schüler/in oder ihrer Eltern auf einen Mangel, den ein ausgeliehenes Exemplar schon bei der Ausgabe hatte. Sie ist nur innerhalb einer Frist ab der Ausgabe möglich, deren Länge die Schule festlegt. Die Schule legt auch fest, ob eine Mängelmeldung sofort gilt oder erst bestätigt werden muss.
_Avoid_: Schadensmeldung, Reklamation

## Einkauf

Teil des Moduls `inventory` (Source of Truth 17.19). Bestellt wird beim Lieferanten außerhalb von TeacherOS; Zahlungen wickelt TeacherOS nicht ab.

**Einkauf**:
Der Teil des Moduls Inventar und Einkauf, mit dem eine Fachschaft Beschaffungen plant, Budget beantragt, Bestellungen genehmigt und dokumentiert, Lieferungen ins Inventar übernimmt und Rechnungen gegen ihre Fachbudgets abrechnet. Er ist kein eigenes Modul und hat keine eigene Modulfreigabe.
_Avoid_: Beschaffungsmodul, Shop, Bestellsystem

**Beschaffungswunsch**:
Eine konkrete, noch offene Beschaffung einer Fachschaft bis zu ihrer Erledigung: Material oder Leistung (auch Ausflug oder Dienstleistung), Menge, Schätzpreis, Priorität, Lehr- oder Lernmittel, „benötigt bis“ und optional ein Materialpaket. Ein fehlender Preis ist „unbekannt“, 0 Euro ist ein gültiger Preis. Ein offener Wunsch bleibt im Folgejahr erhalten, ohne dass Geld übertragen wird; ein erledigter öffnet sich bei späterem Defekt nicht von selbst.
_Avoid_: Bedarf, Soll-Ausstattung, Bestellanforderung, Warenkorb

**Lehrmittel** / **Lernmittel**:
Die zwei Kategorien, nach denen Beschaffungen im Budgetantrag getrennt ausgewiesen werden. Sie sind keine getrennten Geldtöpfe; die Kategorie setzt bereits, wer den Wunsch anlegt.
_Avoid_: Unterrichtsmaterial, Verbrauchsmaterial (als Kategorie)

**Materialpaket**:
Zusammengehörige Beschaffungswünsche, die nur gemeinsam nutzbar sind und im Budgetvorschlag ganz oder gar nicht berücksichtigt werden. Fehlt bei einem notwendigen Bestandteil der Preis, wird das Paket mit sichtbarem Grund ausgelassen. Es ist keine Unterrichts- oder Versuchsplanung.
_Avoid_: Set, Bündel, Versuchsaufbau, Stückliste

**Fachbudget**:
Der eine Geldtopf je Fach und Kalenderjahr (Budgetjahr), inklusive Steuer und centgenau geführt. Angezeigt werden bewilligtes Budget mit etwaigem Übertrag, tatsächliche Kosten, Bindung und der verbleibende Betrag, der negativ sein darf. Ein Schuljahreswechsel eröffnet oder überträgt kein Fachbudget.
_Avoid_: Fachschaftsbudget, Etat, Kostentopf, Lehrmitteltopf

**Kostenanteil**:
Der feste Prozentanteil, mit dem ein Fachbudget an einer gemeinsamen Anschaffung mehrerer Fachschaften beteiligt ist; alle Anteile ergeben 100 Prozent. Jede beteiligte Leitung bestätigt ihren Anteil. Der größte Anteil einer Fachschaft bestimmt die Eigentümer-Fachschaft des Gegenstands.
_Avoid_: Quote, Umlage, Aufteilung

**Budgetantrag**:
Der von einer Leitung eingereichte Antrag auf einen finanziellen Rahmen für ein Fachbudget, getrennt nach Lehr- und Lernmitteln, digital und druckbar. Die Verwaltung bewilligt ganz oder teilweise; beantragter und bewilligter Betrag bleiben nachvollziehbar. Er bindet kein Geld und ist keine Genehmigung einzelner Käufe.
_Avoid_: Bestellantrag, Haushaltsanmeldung, Budgetvorschlag (das ist der automatische Vorschlag davor)

**Bestellung**:
Die von einer Leitung genehmigte und außerhalb von TeacherOS ausgelöste Beschaffung einer Fachschaft mit ihren Positionen, festgehaltenen Mengen und Preisen sowie Versand und Nebenkosten. Mehrere Wünsche derselben Fachschaft dürfen eine Sammelbestellung bilden. Spätere Änderungen an Inventar oder Wunsch verändern eine Bestellung nicht.
_Avoid_: Auftrag, Einkauf (als Vorgang), Order

**Bindung**:
Der bei einer Bestellung bereits vom verfügbaren Fachbudget abgezogene, noch nicht abgerechnete Betrag einschließlich anteiliger Versand- und Nebenkosten. Wünsche und Budgetanträge erzeugen keine Bindung; eine Rechnung ersetzt sie, ein Storno hebt sie auf.
_Avoid_: Reservierung, Vormerkung, Obligo

**Tatsächliche Kosten**:
Die von der Verwaltung aus Rechnungen erfassten Beträge. Sie ersetzen die zugehörige Bindung und werden nie zusätzlich zu ihr abgezogen; Teil- und Schlussrechnungen sind möglich.
_Avoid_: Ist-Kosten, Ausgaben, Verbrauch

**Wareneingang**:
Die ausdrückliche Bestätigung einer ganzen oder teilweisen Lieferung durch Leitung oder Mitglieder der Fachschaft. Physisches Material wird dabei als Zugang zu einem Bestand oder als neues Einzelstück im Inventar der Eigentümer-Fachschaft gebucht, genau einmal; bei Ausflügen und Dienstleistungen wird nur die Leistung bestätigt.
_Avoid_: Lieferung (allein), Zugang (das ist die Bestandsbuchung), Abnahme

**Rückbuchung**:
Die von der Verwaltung gebuchte, tatsächlich eingegangene Rückerstattung zu einer Bestellung, mit wählbarem Ziel-Fachbudget und Budgetjahr (Vorgabe: die ursprüngliche Zuordnung). Sie wird genau einmal gutgeschrieben. Eine Rückgabe allein gibt erfasste Kosten nicht frei.
_Avoid_: Gutschrift (allein), Erstattung, Storno
