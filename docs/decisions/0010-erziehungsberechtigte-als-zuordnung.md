---
status: accepted
date: 2026-12-12
---

# Erziehungsberechtigte sind Personen mit Zuordnung zum Kind

Für #100 bilden wir Erziehungsberechtigte nicht als eigene Tabelle ab, sondern als **Zuordnung** einer Person zu einer Schülerschaft (`student_guardians`): Erziehungsberechtigte/r ist, wer mindestens einem Kind zugeordnet ist. Damit bleibt es bei einer Identität für alle Menschen an der Schule (ADR 0008), und eine Lehrkraft mit Konto kann zugleich Elternteil sein (ADR 0009). Die Source of Truth sah eine eigene Tabelle `guardians` vor (P3); diese entfällt, ihre Kontaktdaten hängen an der Person (`person_phones`, `person_addresses`).

## Regeln

- **Je Zuordnung:** Beziehung (`mother`, `father`, `legal_guardian`, `foster_parent`, `other`), **Einsicht** und **Kontakt** (beide anfangs ja, unabhängig), Gültigkeitszeitraum wie bei den anderen Zuordnungen (erster Tag, exklusive Obergrenze), aber ohne Schuljahr. Kein Feld „sorgeberechtigt“, keine Begründung als Freitext.
- **Keine Überschneidung** derselben Person zum selben Kind (geprüft unter der Sperre des Kindes); niemand ist sein eigenes Elternteil (CHECK in der Datenbank).
- **Historie:** Löschen nur am Tag der Anlage (`created_on`, Zeitzone der Schule), danach beenden oder befristen, nie rückwirkend. Mit 18 endet nichts automatisch. Eine Person oder Schüler/in mit gespeicherter Zuordnung lässt sich nicht löschen.
- **Einsicht** prüft der Server bei jeder Anfrage gegen die Datenbank (`GuardianAccess`): Schalter, Zeitraum und Austritt des Kindes (ab dem Folgetag des Stichtags keine Einsicht, nach der Rückkehr wieder). So wirken Änderungen ohne neue Anmeldung. Konten werden dabei nie deaktiviert. Für ein Konto gilt ADR 0009: Rolle und Verknüpfung sind unabhängig.
- **Rechte:** `guardians.view` und `guardians.manage` (auch Kontaktdaten und Notfallkontakte); von Anfang an nur über die Wildcard von Admin und Schuladmin. Wer verwaltet, sieht auch. Niemand ändert eine Zuordnung, in der er oder sie selbst das Elternteil ist, auch nicht als Admin.
- **Audit** je Änderung mit Kennungen, Schaltern und Tagen; nie Namen, Telefonnummern oder Adressen.
- **Weitere Notfallkontakte** (`student_emergency_contacts`) sind keine Personen: genau Name, Beziehung, Nummer, nur für ein Kind.

## Considered Options

- **Eigene Tabelle `guardians` mit Kontaktdaten (Source of Truth, Abschnitt Datenmodell):** zweite Identität neben `persons`; eine Lehrkraft, die zugleich Elternteil ist, wäre doppelt. Abgelehnt.
- **Einsicht in das Token schreiben:** wirkte erst nach neuer Anmeldung und widerspräche 17.9 (sofortige Wirkung). Abgelehnt.

## Consequences

- Die Sicht der Lehrkräfte auf Erziehungsberechtigte, das Elternportal und die Einladung der Eltern (#29) bauen auf `GuardianAccess` und den Rechten dieses Tickets auf.
- Offen vor dem Echtbetrieb: Einsicht bei volljährigen Schüler/innen (17.13, 18), Aufbewahrung und Löschung der Kontaktdaten (17.13), Benachrichtigung der Eltern bei Rechteänderungen (17.9, mit dem Nachrichtenmodul; bis dahin nur Audit).
