# TeacherOS Roadmap

## P0 – Core
- Authentifizierung
- Schuljahre und Klassen
- Fächer und Fachgruppen
- Schülerstammdaten und CSV-Import
- Berechtigungsgrundlagen

## P1 – Bewertung
- ICE-Schnellerfassung
- Beobachtungen und Kurznotizen
- Bewertungsraster
- Notenbuch und Feedbackvorlagen

## P2 – Unterricht
- persönlicher Stundenplan
- Unterrichtstermine
- Stoffverteilungsplan
- Klassenbuch
- Anwesenheit und Materialien

## P3 – Schule und Portale
- Eltern-/Schülerportal
- Formulare und Rückläufer
- Krankmeldungen und Atteste
- Nachrichten und Benachrichtigungen

## P4 – Planung
- Kontingentstundentafel
- Lehrer-/Raum-/Ausfallplanung
- Vertretungsplanung
- Veröffentlichungs- und Freigabeprozesse

## P5 – Inventar und Einkauf (ein optionales Modul `inventory`, außerhalb des V1-Kerns)

Ein gemeinsames Modul mit einer Modulfreigabe (Source of Truth 17.17 und 17.19, Dach-Spezifikation #120). Die frühere Planung „danach: eigenes Modul für den Einkauf“ ist durch die Entscheidung vom 12.12.2026 ersetzt.

Inventar (Spec #85):
- Inventarbereiche, Lagerorte, Einzelstücke und Bestände (#86, erledigt)
- Entnahme, QR-Codes, Mindestbestand und Schäden (#87, erledigt)
- Buchtitel, Exemplare, Etiketten und CSV-Übernahme (#88, erledigt)
- Buchausgabe und Rückgabe per Scan (#89, erledigt)
- Einsicht für SuS und Eltern, Ausgabe-Info und Mängelmeldung (#90, unabhängiger späterer Teil; blockiert den Einkauf nicht)

Zentrale Grundlagen im Core, dafür vorgezogen (ohne vollständiges P2/P3/P4, ohne fertigen Stundenplan oder ASV-Anbindung):
- Fachschaften aus Fächern mit Leitungen und Jahresmitgliedschaften (#122)
- Schulkalender: Ferien und Schulwochen je Schuljahr (#123)
- verpflichtender Schuljahresstart mit Freigabe und paralleler Stundenplanung (#124)

Inventar und Einkauf (Spec #120):
- gemeinsames Modul, Glossar und Roadmap (#121)
- Fachschaftseigentum, Mitgliedspflege und Nutzbarkeitsstatus (#125)
- Fachbudgets, Jahresregeln und Budgetbuchungen (#126)
- Beschaffungswünsche mit Inventarbedarf und Folgeschuljahren (#127)
- gemeinsame Anschaffungen mit festen Fachanteilen und Genehmigung (#128)
- Materialpakete und Budgetvorschläge (#129)
- Budgetanträge digital einreichen und drucken (#130)
- Genehmigung, Fachschaftsbestellungen und Budgetbindung (#131)
- Teillieferungen und Wareneingang ins Inventar (#132)
- Rechnungsbelege, Teilrechnungen und Budgetabgleich (#133)
- Storno, Rückgaben und Rückbuchungen (#134)

Nicht enthalten: Bestellung beim Lieferanten (erfolgt extern), Zahlungsabwicklung, Unterrichtseinsatzplanung und ein Excel-Import oder -Export.
