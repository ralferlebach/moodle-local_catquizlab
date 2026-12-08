# #190: Restaufgaben, die nur der Betreiber erledigen kann

Stand: 08.12.2026, 22:10, 0.8.0. Hier steht nur, was Rechte am Repository oder Konten bei externen Diensten braucht.
Alles Technische ist in der Entwicklung erledigt: Workflows, Skripte, Pins, Doku, SECURITY.md und die vorbereitete
Selbstauskunft.

**Bereits erledigt** (am 08.12.2026 nur lesend geprüft, nicht erneut einzufordern):
- Private vulnerability reporting ist aktiv (`GET /repos/…/private-vulnerability-reporting`: `enabled: true`).
- Das Projekt ist auf bestpractices.dev registriert: ID **17731**, Stand `in_progress`, 0 % am 08.12.2026, 21:09 UTC.
  Das Badge im README trägt die echte ID und zeigt diesen Stand.
- Für `main` ist Ruleset 29006012 aktiv (#188); die Pflicht-Checks werden nach dem ersten tatsächlichen PR-Lauf
  benannt (`analyse/pflichtchecks.md`).

**Offen:**

| # | Aufgabe | Wo | Wozu | Danach |
|---|---|---|---|---|
| 2 | **Coveralls: nur bei nachgewiesenem Blocker** | – | Zuerst läuft der reguläre Upload von `coverage-publish.yml` (GITHUB_TOKEN, ohne Secret) nach der ersten grünen Release-CI auf `main`. `coveralls.io/github/ralferlebach/moodle-local_catquizlab.json` antwortete am 08.12.2026 mit 200 und `null` (noch kein Build). | Erst wenn der Lauf „Coverage publication“ mit einer Ablehnung durch Coveralls rot ist, wird das Repository dort hinzugefügt (<https://coveralls.io> → „Add repos“). Das Gate betrifft das nicht. |
| 3 | **Selbstauskunft für Projekt 17731 ausfüllen** | <https://www.bestpractices.dev/projects/17731/edit> | Passing-Kriterien eintragen. Die Antworten je Kriterium stehen in `openssf-best-practices.md`; bei 8 Kriterien muss der Betreiber selbst bestätigen (Spalte „Stand“). Heute 0 % (135 Kriterien „?“). | Das Badge im README folgt dem Stand von selbst. Es ist keine automatische Zertifizierung. |
| 4 | **Releases taggen** | Bei jedem Release auf `main`: `git tag v0.8.0 <commit>` und pushen (oder ein GitHub Release anlegen) | OpenSSF `version_tags` (heute keine Tags im Repository) | – |
| 6 | **Code Scanning sichtbar lassen** | Settings → Code security: Code scanning ist für öffentliche Repositories verfügbar; nichts einzuschalten, solange es nicht deaktiviert ist | `scorecard.yml` lädt SARIF hoch (`security-events: write`) | Nach dem ersten Lauf: Security → Code scanning zeigt die Scorecard-Alerts. Das Scorecard-Badge im README aus dem Kommentar nehmen, sobald `api.scorecard.dev/projects/github.com/ralferlebach/moodle-local_catquizlab` keine 404 mehr liefert. |
| 7 | **MDL Shield (optional)** | <https://mdlshield.com>: Konto anlegen, Maintainer-Schaft bestätigen, Review starten | KI-gestütztes Sicherheits-Review mit Badge nach Veröffentlichung. Kostenlos nur für nicht-kommerzielle Plugins **im Moodle-Plugin-Verzeichnis/Marketplace**; sonst 25 USD je Review (Stand der Seite 08.12.2026). Scans laufen nicht automatisch, Ergebnisse sind standardmäßig privat. | Entscheidung des Betreibers. Es gibt keine automatische Zertifizierung, und im README steht kein Badge, solange kein veröffentlichtes Review existiert. |

Bestätigungen in der Best-Practices-Selbstauskunft, die nur der Betreiber geben kann (Spalte „Met – Betreiber
bestätigt“): `english`, `report_responses`, `enhancement_responses`, `vulnerability_report_response`,
`vulnerabilities_fixed_60_days`, `vulnerabilities_critical_fixed`, `know_secure_design`, `know_common_errors`.

Entwicklung, erledigt (der Vollständigkeit halber): Funde der statischen Analyse behoben (`warnings_fixed`),
`tests/coverage.php` mit vollem Nenner, `scatter_chart::pdf_cache_key()` auf SHA-256, Semgrep-Ausnahmeliste umgesetzt und
in 0.8.0 kontextbezogen geprüft, `generic-api-key` in `docs/` ist der Platzhalter `<token>`, kein Geheimnis.
