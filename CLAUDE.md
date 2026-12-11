# TeacherOS API

PHP-Backend (modularer Monolith) und zentraler Ort für das übergreifende TeacherOS-Material. Fachlich maßgeblich ist `docs/TeacherOS_Source_of_Truth_2026-11-14_rev1.md`; bei Widersprüchen gilt deren Abschnitt 17. Überblick über alle Repos: `docs/workspace.md`.

## Agent skills

### Issue tracker

GitHub-Issues zentral in `RPGFabi/teacheros-api` für alle drei Repos (API, Web, Auth), zugeordnet über `repo:*`-Labels. See `docs/agents/issue-tracker.md`.

### Triage labels

Standard-Labels (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`). See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `GLOSSARY.md` im Root, ADRs unter `docs/decisions/`. See `docs/agents/domain.md`.

## Tests und CI

- Lokal ausschließlich gezielte Tests für die bearbeitete Änderung ausführen; die vollständige Suite läuft in der CI.
- Die vollständige CI im Projekt höchstens einmal pro Kalendertag (Europe/Berlin) ausführen. Vor dem bewussten Auslösen oder Wiederholen die bisherigen GitHub-Actions-Läufe des Tages prüfen; ein bereits gestarteter Lauf zählt.
- Nach einem heutigen CI-Lauf weitere Commits mit [skip ci] versehen, damit Pushes und PR-Aktualisierungen keinen zusätzlichen Lauf starten. Ein Fehlschlag ist kein automatischer Anlass für einen erneuten vollständigen Lauf am selben Tag.
- Zusätzliche vollständige Läufe am selben Tag nur auf ausdrücklichen Benutzerauftrag. Gezielte lokale Tests und lesende CI-Statusprüfungen bleiben möglich.
