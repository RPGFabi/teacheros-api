---
status: accepted
date: 2026-12-12
---

# Jedes Konto gehört zu einer Person, außer dem Schuladmin

Für #99 verknüpfen wir jedes **Konto** mit genau einer **Person** (`accounts.person_id`, eindeutig und mit Fremdschlüssel auf `persons`). Eine Person hat höchstens ein Konto, ein Konto höchstens eine Person; die Datenbank erzwingt beides. Nur das Schuladmin-Konto bleibt ohne Person (ADR 0002, Nachtrag #98). So haben Konten einen Namen, und die API kann prüfen, welche Schüler/in oder welches Elternteil hinter einem Konto steht; das ist die Grundlage für #30 und #29. Die Person ist dieselbe Tabelle wie bei den Schüler/innen (ADR 0008); eine zweite Identität für Kontoinhaber entsteht nicht.

## Regeln

- **Pflicht beim Einladen:** Jede Einladung im Web nennt eine Person, eine vorhandene oder eine, die im selben Schritt entsteht. Person und Konto entstehen in einer Transaktion nach dem Aufruf des Anmeldedienstes; fällt er aus, bleibt weder Person noch Konto zurück. Beim Einladen genügt das Einladungsrecht.
- **Kein Altbestand, kein Namensabgleich:** Es wird nie automatisch über den Namen verknüpft.
- **Umhängen statt Lösen:** Eine falsche Verknüpfung wird ausdrücklich auf eine andere Person umgehängt (Recht `accounts.link_person`, nie am eigenen Konto, Admin-Konten nur durch den Schuladmin, das Schuladmin-Konto gar nicht). Dabei enden sofort alle Sitzungen des Kontos, und der Audit-Eintrag `account.person_changed` nennt beide Personen-Kennungen. Ein Lösen ohne neue Person gibt es nicht.
- **Rolle und Verknüpfung sind unabhängig:** Die Verknüpfung vergibt keine Rolle. Zugriff auf die Daten der eigenen Person braucht das Recht aus der Rolle **und** die Verknüpfung (`PersonAccess`).
- **Dubletten:** Gibt es beim Anlegen schon eine Person mit demselben Namen, kommt ein Hinweis mit ihren Daten; man nimmt die vorhandene Person oder legt ausdrücklich eine neue an. Nichts wird still zusammengeführt. Geburtsdatum und Klasse sieht nur, wer Schüler/innen sehen darf.
- **Löschen:** Eine Person mit Konto lässt sich nicht löschen.

## Considered Options

- **Person optional am Konto:** einfacher, lässt aber Konten ohne Namen zu und hält #30 offen. Abgelehnt.
- **Konto an der Schülerschaft oder an einer eigenen Lehrkraft-Identität:** widerspricht ADR 0008 (eine Identität für alle Menschen an der Schule).

## Consequences

- Lehrkräfte bekommen eine Person und damit einen Namen. Lehrkraft-Zuordnungen und Klassenleitungen bleiben vorerst am Konto (ADR 0007); das Umhängen auf die Person ist ein späteres Ticket, eine Datenmigration ohne neue fachliche Regeln.
- ADR 0008 sah die Verknüpfung Konto ↔ Person mit #29 vor; sie kommt mit #99 vorher.
- Erziehungsberechtigte und ihre Zuordnung zu Kindern sind mit #100 umgesetzt (ADR 0010); das Zusammenführen doppelter Personen folgt in einem eigenen Ticket.
