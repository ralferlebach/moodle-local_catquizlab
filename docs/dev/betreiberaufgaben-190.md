# #190: Restaufgaben, die nur der Betreiber erledigen kann

Stand: 08.12.2026, 0.7.99. Hier steht nur, was Rechte am Repository oder Konten bei externen Diensten braucht. Alles
Technische ist in der Entwicklung erledigt: Workflows, Skripte, Pins, Doku, SECURITY.md und die vorbereitete
Selbstauskunft. Reihenfolge: 1 bis 3 vor oder mit dem Merge von 0.7.99 auf `main`, 4 bis 7 danach.

| # | Aufgabe | Wo | Wozu | Danach |
|---|---|---|---|---|
| 1 | **Private vulnerability reporting aktivieren** | GitHub → Repository → Settings → Code security (Security) → „Private vulnerability reporting“ → Enable | Der Meldeweg in `SECURITY.md` funktioniert erst damit; OpenSSF `vulnerability_report_private` | Prüfen: Im Tab „Security“ gibt es „Report a vulnerability“. |
| 2 | **Repository bei Coveralls hinzufügen** | <https://coveralls.io> mit dem GitHub-Konto anmelden → „Add repos“ → `ralferlebach/moodle-local_catquizlab` einschalten | `coverage-publish.yml` lädt ohne Secret hoch (GITHUB_TOKEN); dafür muss das Repository dort bekannt sein | Nach der ersten grünen Release-CI auf `main` ist der Lauf „Coverage publication“ grün. Dann das Coveralls-Badge im README aus dem Kommentar nehmen. Ist das Repository nicht hinzugefügt, ist dieser Lauf rot; das Gate betrifft das nicht. |
| 3 | **Projekt bei OpenSSF Best Practices registrieren und eintragen** | <https://www.bestpractices.dev> → mit GitHub anmelden → „Add project“ → Repository-URL | Selbstauskunft Passing. Die Antworten je Kriterium stehen in `openssf-best-practices.md`. Bei 8 Kriterien muss der Betreiber bestätigen (Spalte „Stand“). | Die Projekt-ID ins README-Badge statt `PROJECT_ID` eintragen und den Kommentar auflösen. Der Status entsteht erst durch die Eintragung; er ist keine automatische Zertifizierung. |
| 4 | **Releases taggen** | Bei jedem Release auf `main`: `git tag v0.7.99 <commit>` und pushen (oder ein GitHub Release anlegen) | OpenSSF `version_tags` (heute keine Tags im Repository) | – |
| 5 | **Pflicht-Checks für `main` setzen** (Empfehlung, keine Pflicht aus #190) | Settings → Rules → Rulesets (oder Branch protection) für `main` | Der Branch hat heute keinen Schutz (#188, `188-branch-protection.txt`). Empfohlene Checks: wie in `release-gate.md` §1, dazu „Static analysis (MOODLE_405_STABLE / PHP 8.2)“ und „Static analysis (MOODLE_503_STABLE / PHP 8.3)“; alternativ nur „CI complete (release)“, das beide enthält. | Rulesets kann Scorecard mit dem GITHUB_TOKEN lesen; klassischer Branch-Schutz bräuchte ein Admin-Token für die Scorecard-Prüfung „Branch-Protection“. |
| 6 | **Code Scanning sichtbar lassen** | Settings → Code security: Code scanning ist für öffentliche Repositories verfügbar; nichts einzuschalten, solange es nicht deaktiviert ist | `scorecard.yml` lädt SARIF hoch (`security-events: write`) | Nach dem ersten Lauf: Security → Code scanning zeigt die Scorecard-Alerts. Das Scorecard-Badge im README aus dem Kommentar nehmen, sobald `api.scorecard.dev/projects/github.com/ralferlebach/moodle-local_catquizlab` keine 404 mehr liefert. |
| 7 | **MDL Shield (optional)** | <https://mdlshield.com>: Konto anlegen, Maintainer-Schaft bestätigen, Review starten | KI-gestütztes Sicherheits-Review mit Badge nach Veröffentlichung. Kostenlos nur für nicht-kommerzielle Plugins **im Moodle-Plugin-Verzeichnis/Marketplace**; sonst 25 USD je Review (Stand der Seite 08.12.2026). Scans laufen nicht automatisch, Ergebnisse sind standardmäßig privat. | Entscheidung des Betreibers. Es gibt keine automatische Zertifizierung, und im README steht kein Badge, solange kein veröffentlichtes Review existiert. |

Bestätigungen in der Best-Practices-Selbstauskunft, die nur der Betreiber geben kann (Spalte „Met – Betreiber
bestätigt“): `english`, `report_responses`, `enhancement_responses`, `vulnerability_report_response`,
`vulnerabilities_fixed_60_days`, `vulnerabilities_critical_fixed`, `know_secure_design`, `know_common_errors`.

Nicht Betreiberaufgabe, sondern Entwicklung (der Vollständigkeit halber):

- Funde der statischen Analyse beheben (`warnings_fixed`).
- `tests/coverage.php` auf den vollen Nenner bringen.
- `scatter_chart::pdf_cache_key()` auf SHA-256 umstellen.
- Die Semgrep-Ausnahmeliste umsetzen.
- Den Semgrep-Fund `generic-api-key` in `docs/` bewerten. Ist es ein gültiges Geheimnis, widerruft es der Betreiber.
