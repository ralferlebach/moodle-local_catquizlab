# #190: Restaufgaben, die nur der Betreiber erledigen kann

Stand: 02.01.2027, 0.8.0. Hier steht nur, was Rechte am Repository oder Konten bei externen Diensten braucht.
Alles Technische ist in der Entwicklung erledigt: Workflows, Skripte, Pins, Doku, SECURITY.md und die vorbereitete
Selbstauskunft.

**Bereits erledigt** (am 08.12.2026 nur lesend geprüft, nicht erneut einzufordern):
- Private vulnerability reporting ist aktiv (`GET /repos/…/private-vulnerability-reporting`: `enabled: true`).
- Das Projekt ist auf bestpractices.dev registriert: ID **17731**, Stand `in_progress`, 0 % am 08.12.2026, 21:09 UTC.
  Das Badge im README trägt die echte ID und zeigt diesen Stand.
- Für `main` ist Ruleset 29006012 aktiv (#188).
- Beide Workflows liegen seit dem 01.01.2027 auf `main` (`7c4a319`).

**Stand der Veröffentlichungen (AK05, AK06), gelesen am 02.01.2027:**

| | Lauf auf `main` | Ergebnis |
|---|---|---|
| OpenSSF Scorecard | 53203265813 | grün. Ob `api.scorecard.dev` das Ergebnis zeigt, ließ sich aus der Entwicklungsumgebung nicht abrufen. |
| Coveralls | 53225926837 | rot, **Fehler im eigenen Workflow**: Der Bericht war da, lag aber ein Verzeichnis höher als dort, wo er geprüft wird. Zu Coveralls ging nichts. |

Ursache: `actions/download-artifact` legt bei `pattern` ein einzelnes Artefakt ohne eigenes Verzeichnis ab. Der Workflow holt den
Bericht jetzt beim Namen in das Verzeichnis, in dem er geprüft wird; `test_coverage_check.py` hält beides zusammen. Der Upload läuft
damit nach der nächsten grünen Release-CI auf `main`. Die Messung selbst ist davon nicht betroffen: Die Release-CI auf `7c4a319`
maß 92,86 % der ausgelieferten Zeilen (49.691 von 53.507) und hätte unter 90 % abgebrochen.

**Offen:**

| # | Aufgabe | Wo | Wozu | Danach |
|---|---|---|---|---|
| 1 | **Pflicht-Checks für `main` eintragen (#234)** | `release-gate.md` §1, vier Befehle | Die Liste ist leer: GitHub hält keinen Pull Request mit roter CI auf. | `ruleset_check.py check` meldet „10 checks required“; danach die Gegenprobe dort. |
| 2 | **Coveralls: nur bei nachgewiesenem Blocker** | – | Zuerst läuft der reguläre Upload von `coverage-publish.yml` (GITHUB_TOKEN, ohne Secret) nach der nächsten grünen Release-CI auf `main`. `coveralls.io/github/ralferlebach/moodle-local_catquizlab.json` antwortete am 08.12.2026 mit 200 und `null` (noch kein Build). | Erst wenn der Lauf „Coverage publication“ mit einer Ablehnung durch Coveralls rot ist, wird das Repository dort hinzugefügt (<https://coveralls.io> → „Add repos“). Das Gate betrifft das nicht. |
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
