# Release-Gate: was vor einem Release grün sein muss

Stand: 0.7.99 (Release-Bericht fail closed nach #188 AK05; vorher 0.7.98). Das Gate sind **drei** Workflows, grün auf demselben Commit: Release-CI, Worker-CI und
Interface-E2E; der Release-Bericht (`acceptance.yml`, Kampagne `release-report`, von Hand) bewertet ihre Pflichtzellen
(#188, `ci-inventar.md`). Die Abnahmemessungen (#110/#136/#137/#149/#163/#164/#172–#176/#184/#186) laufen seit 0.7.98
nur noch auf ausdrücklichen Auftrag. Dazu je
Job ein Release-Manifest aller Komponenten (Abschnitt 6), die geprüften Skips (Abschnitt 3) und die eine lesende
SQL-Inventur (Abschnitt 7). Welche Abnahme welches Issue belegt: `abnahme-messungen.md`.

Ein Release entsteht mit einem Start: der Release-Orchestrator ([release-orchestrator.md](release-orchestrator.md)) stellt diese
Läufe auf dem Commit des Tags sicher, lässt den Release-Bericht erstellen und veröffentlicht danach das geprüfte ZIP.

## 1. Die Prüfungen und wann sie laufen

| Workflow | Jobs | Push/PR auf `main` | Push auf andere Zweige | von Hand |
|---|---|---|---|---|
| Moodle Plugin Release CI (`moodle-release.yml`; von Hand auf einem Tag, für den Orchestrator) | **Statische Analyse** (#190, vor PHPUnit/Behat/Upgrade; Moodle 4.5/PHP 8.2 und 5.3/PHP 8.3): Fixtures, PHPStan 8, Psalm 2, Psalm-Taint, Semgrep, fail closed (Abschnitt 8); Lint/PHPDoc/Struktur (PHP 8.2, 8.3); PHPUnit in 10 Zellen (4.5 mit PHP 8.2/8.3, 5.2 mit 8.3, 5.3 mit 8.3/8.4, je PostgreSQL und MariaDB); Behat (4.5, 5.2, 5.3); Upgrade 0.7.60 → dieser Commit in 6 Zellen (4.5/5.2/5.3 × PostgreSQL/MariaDB); alles **mit der gepinnten Engine** und mit R | ja | – | – |
| Moodle Plugin CI (`moodle-ci.yml`) | dasselbe plus informative Linter | – | ja | – |
| Interface end-to-end (`ui-e2e.yml`) | je Stack (4.5, 5.2, 5.3) ein Experiment über die Oberfläche, **alle** Playwright-Specs, danach das tiefe Löschen (#161); Webserver mit `memory_limit=512M` | ja | – | ja |
| Interface end-to-end (`ui-e2e.yml`), Jobs `screen-reader` (NVDA) und `screen-reader-voiceover` | NVDA (Windows) und VoiceOver (macOS), siehe `screenreader-ci.md` | – (seit 0.7.98, #188) | – | nur mit `screenreader` = nvda/voiceover/both |
| Acceptance measurements (`acceptance.yml`) | Seit 0.7.98 (#188) **nur von Hand**, eine Kampagne je Lauf (`campaign`); Default `release-report`: der Release-Bericht über alle Pflichtzellen der drei Gate-Workflows, Zelle für Zelle, fail closed. Kampagnen und Abbestellungen: `ci-inventar.md` | – | – | ja |
| Worker CI (`worker-e2e.yml`) | Werkzeugkette und Node-Tests | ja | ja | ja |
| Worker CI (`worker-e2e.yml`) | End-to-end je Stack (4.5 Legacy, 5.2, 5.3): Reihenfolge der Ausführungsreihe (#163), Sittings je Strategie, Trace unter Gleichzeitigkeit (#138), Löschen (#161), Ein-Klick-Start (#151), Stopp/Fortsetzen (#165/#166), langer CLASSIC- und ALLSUBS-Lauf, Log-Redaktion (#149); 300 Sittings Last (#100) und der Rückstau 20×2000 (#163) nur von Hand (`historical`); Candidate-Beine nur bei abweichenden Heads; danach **keine** 5xx und **kein** PHP-Fatal | ja | – | ja |

Außerhalb des Gates, aber im regulären Releaseprozess (#190): **OpenSSF Scorecard** (`scorecard.yml`) läuft bei jedem
Push auf `main`, wöchentlich und bei Änderungen an Branch-Schutzregeln; **Coverage-Veröffentlichung** (`coverage-publish.yml`)
lädt nach jeder grünen Release-CI eines Pushs auf `main` die PHP-Coverage zu Coveralls. Beide entscheiden nicht über die
Freigabe; ihr Ausfall ist in ihrem eigenen Workflow rot sichtbar (Abschnitt 8).

Ruleset für `main` (29006012, vom Betreiber aktiviert am 08.12.2026): kein direkter Push, kein Force-Push, kein Löschen,
Änderungen nur per Pull Request, „Require status checks to pass“. **Die Liste der Checks ist leer (gelesen am 02.01.2027, #234):
Solange das so ist, hält GitHub keinen Pull Request mit roter CI auf.** Eintragen kann sie nur der Betreiber, siehe „Die Checks zur
Pflicht machen“. Die Namen stehen in `.github/required-checks.json`, jeweils mit Quelle „GitHub Actions“:
„CI complete (release)“, „Static analysis (MOODLE_405_STABLE / PHP 8.2)“, „Static analysis (MOODLE_503_STABLE / PHP 8.3)“,
„Worker toolchain and unit tests“, „Worker end-to-end (legacy, release engine set)“, „Worker end-to-end (moodle5, release
engine set)“, „Worker end-to-end (moodle53, release engine set)“, „Interface end-to-end (legacy, release engine set)“,
„Interface end-to-end (moodle5, release engine set)“ und „Interface end-to-end (moodle53, release engine set)“.
Jeder Name ist eine Pflichtzelle von `release-policy.json`, und sein Workflow läuft bei jedem Pull Request nach `main`
ohne Pfadfilter (`test_release_policy.py`, `test_the_required_checks_of_main_run_on_every_pull_request`). Candidate-Beine,
Screen Reader, Scorecard, Coveralls und die Acceptance-Kampagnen sind bewusst keine Pflicht-Checks: sie entstehen nicht
bei jedem Pull Request. `moodle-ci.yml` läuft auf Pull Requests nach `main` nicht (`branches-ignore: [main]`); denselben
Umfang prüft dort `moodle-release.yml`. Über die Freigabe eines Releases entscheidet weiterhin der Release-Bericht
(Abschnitt 6).

### Die Checks zur Pflicht machen (#234, nur der Betreiber)

Im Verzeichnis des Repositories, mit einer `gh`-Anmeldung, die das Repository verwalten darf:

```bash
R=repos/ralferlebach/moodle-local_catquizlab/rulesets/29006012
gh api $R > /tmp/ruleset-vorher.json                                                  # Stand sichern
python3 .github/scripts/ruleset_check.py body < /tmp/ruleset-vorher.json > /tmp/body.json
gh api -X PUT $R --input /tmp/body.json > /dev/null                                   # ändert die Einstellung
gh api $R | python3 .github/scripts/ruleset_check.py check                            # „ruleset: 10 checks required“
```

`body` ändert allein die Regel der Checks; Ziel, Ausnahmen und die übrigen Regeln bleiben, wie sie sind. Zurück geht es mit
`python3 -c "import json;d=json.load(open('/tmp/ruleset-vorher.json'));print(json.dumps({k:d[k] for k in ('name','target','enforcement','bypass_actors','conditions','rules')}))" | gh api -X PUT $R --input -`.

Gegenprobe, einmal nach dem Eintragen: einen Pull Request nach `main` öffnen, dessen Zweig einen Syntaxfehler in einer PHP-Datei hat.
„CI complete (release)“ wird rot, und `gh api repos/ralferlebach/moodle-local_catquizlab/pulls/<Nummer> --jq .mergeable_state` muss
`blocked` melden. Danach den Pull Request schließen und den Zweig löschen, ohne ihn zu mergen.

`ruleset_check.py check` liest nur. Es meldet fehlende und zusätzliche Namen, eine andere Quelle als GitHub Actions, Ausnahmen
(„bypass“) und ein Ruleset, das nicht für `main` gilt oder nicht aktiv ist. Seine Tests laufen in `gate-selftest`.

## 2. Engine-Set: Zweig und Commit

Drei Sätze, drei Dateien (seit 0.7.73, 20.11.2026):

| Satz | Datei | Was | Wo gespielt |
|---|---|---|---|
| `release` | `.github/engine-pins.env` | gepinnt, Zweig **und** Commit — der Satz, auf dem ein Release abgenommen wird | Release-CI, Worker-E2E (release), Interface-E2E, Abnahme (Last, Tracing, Scheduler, Session, Ziel der Migration, Kosten) |
| `candidate` | `.github/engine-pins-candidate.env` | **nicht gepinnt**: die Zweig-Heads im Moment des Laufs | Worker-E2E (candidate), Abnahme `engine-session` (candidate) |
| `previous` | `.github/engine-pins-previous.env` | der Release-Satz davor (bis 0.7.72) | Abnahme `engine-migration` (Start), `engine-bench` (Vergleich) |

Warum gepinnt (Re-Audit 16.10.2026, AK 5): Die Engine-Zweige bewegen sich mehrmals am Tag (19.11.: 07:18 und 23:22;
20.11.: 09:37–09:45). Ein Job, der den jeweiligen Head nimmt, testet ein anderes Engine-Programm als der Job davor, ohne
dass sich am Plugin etwas geändert hat; zwei Läufe desselben Commits wären nicht mehr vergleichbar, ein Rot nicht mehr
dem Plugin oder der Engine zuzuordnen. Der Kandidatensatz nimmt die Heads trotzdem mit — als Frühwarnung, nicht als Gate:
er sagt am selben Tag, dass ein neuer Engine-Stand das Labor bricht, und sein Manifest nennt die Commits, die er fand.
Passen die Heads nicht zueinander (ein Teil verlangt eine Version des anderen, die noch nicht gepusht ist), bricht
`fetch-engine.sh` mit Exit 3 und beiden Versionen ab, statt Moodle mit `pluginrequirementsnotmet` scheitern zu lassen.
Ein Submodul, dessen eingetragener Commit auf seinem Remote fehlt (local_catquiz ab 2026111706: Hub-Host `ec77e605`),
wird ausgelassen — Warnung im Log, Zeile im Manifest.

Jeder Job mit Engine schreibt „engine set …“ mit den drei Commits und `engine_set release|candidate|previous|heads`
ins Manifest. Der Release-Bericht der Abnahme prüft jede Release-Zelle gegen die Pins ihrer Linie, auch
local_wunderbyte_table. Er scheitert bei einer Abweichung, bei einem fehlenden local_catquiz und bei einem anderen
Satz als `release`.

`.github/engine-pins.env` legt für beide Linien Zweig **und** Commit fest:
local_catquiz, mod_adaptivequiz und adaptivequizcatmodel_catquiz, dazu
local_wunderbyte_table. Alle Jobs, die die Engine installieren, holen sie über
`.github/scripts/fetch-engine.sh`. Dazu gehören PHPUnit, Behat, UI-E2E und
Worker-E2E. Jeder dieser Jobs legt ein Manifest der tatsächlich getesteten
Commits ab, als Artefakt `engine-manifest-…` bzw. in den E2E-Evidenzen.

Vor 0.7.41 holten die beiden E2E-Workflows mod_adaptivequiz und das Catmodel
vom Default-Zweig (`master`/`main`) statt vom Legacy-Zweig. Die Release-CI
installierte gar keine Engine, ihre engine-berührenden Tests liefen dort leer.

Das Set nachziehen:
1. Die neuen Heads gegen catquizlab prüfen. Dazu gehören CHANGELOG der Engine,
   Statuscodes, Progress-Format und Gültigkeitsgründe; lokal installieren, PHPUnit,
   Smoke und den Session-Test (`engine_session.spec.js`) laufen lassen. Die
   Kandidaten-Jobs zeigen dasselbe in der CI.
2. `engine-pins.env` nach `engine-pins-previous.env` kopieren (nur die Variablen,
   neuer Kopf), dann die SHAs in `engine-pins.env` ersetzen — ein Commit.

Zuletzt nachgezogen am 20.11.2026 (0.7.73): legacy local_catquiz `2b39e3c` (2026111707), mod_adaptivequiz `4869fc5`
(2026111704), Catmodel `fee42fd` (2026111707); Moodle 5 local_catquiz `6be6852` (2026111708), mod_adaptivequiz `8488f74`
(2026111706), Catmodel `9a07cca` (2026111708); local_wunderbyte_table `d45e1ea` (2026111600).

## 2a. Moodle 5: drei Wurzeln, und was nach der Installation laufen muss (#135)

Ab Moodle 5.1 liegen Plugins und Web-Einstiegspunkte unter `public/`. Die
Kommandozeilenskripte von Moodle selbst und `config.php` bleiben oben.
`worker-e2e.yml` führt die drei Orte deshalb getrennt:

| Matrix-Feld | Inhalt | Moodle 4.5 | Moodle 5.2 |
|---|---|---|---|
| `coreroot` | `config.php`, `admin/cli/*.php` (Installation, Ad-hoc-Tasks, Cron) | `moodle` | `moodle` |
| `dirroot` | Plugins (`$CFG->dirroot`) und ihre `cli/*.php` | `moodle` | `moodle/public` |
| `webroot` | Was der Webserver ausliefert | `moodle` | `moodle/public` |

Der Schritt „Check the three roots“ prüft vor der Installation, dass jede
Wurzel enthält, was die folgenden Schritte darin suchen. Ein Layoutfehler
scheitert dort mit Namen, nicht drei Schritte später als „Could not open input
file“. Genau so war der Moodle-5.2-Job am 17.10. gescheitert: Er hatte den
Installer aus `moodle/public` gestartet.

Nach der Installation laufen die Ad-hoc-Tasks einmal von `coreroot`
(`php admin/cli/adhoc_task.php --execute`). Moodle 5 stellt bei der
Installation die Übertragung der Fragensammlungen in Fragensammlungs-Aktivitäten
in die Warteschlange. Bis sie gelaufen ist, zeigt mod_adaptivequiz „Item bank
is not configured properly“ statt eines Start-Buttons, und der Worker meldet
nur „No way to start the attempt was found“. Diese Lücke kam erst nach der
Korrektur der Wurzeln zum Vorschein. Seitdem ist sie auch im Plugin abgefangen:
`preflight` blockiert den Start mit Begründung, und `cli/e2e_prepare.php`
bricht mit derselben Begründung ab.

## 2b. Version, Savepoints und Upgrade (#167)

- **Versionsnummer:** `version.php` trägt `JJJJMMTTNN` mit dem Tag der Auslieferung, die Release-Bezeichnung zählt
  `0.7.x`. Die Nummer liegt nie unter dem höchsten Savepoint von `db/upgrade.php`, sonst lehnt Moodle den Code als
  Downgrade ab (so geschehen mit 0.7.64 auf GitHub: `version` 2026111400, eigener Savepoint 2026111500).
- **`tests/release_version_test.php`** prüft das bei jedem PHPUnit-Lauf: Version ≥ höchster Savepoint, jeder Block
  speichert genau die Version, mit der er beginnt (`if ($oldversion < N)` … `savepoint(N)`), die Savepoints steigen in
  der Reihenfolge, in der sie stehen, die installierte Testsite hat die Version des Codes.
- **Upgrade-Job** (Release-CI und `moodle-ci.yml`): Installation von **0.7.60 (2026111400)**, dem Stand von CLARA, mit
  Daten aus dem alten Code (eingerichteter Lauf, beendetes und gestopptes Experiment, technischer Fehler); dann der
  neue Code, Upgrade, `cli/upgrade_check.php` vergleicht das Schema mit `db/install.xml` und liest die alten Daten;
  ein zweites `upgrade.php` muss „No upgrade needed“ melden (STDERR mit `2>&1`). Auf PostgreSQL und MariaDB, Moodle
  4.5/5.2/5.3.
- **Run 103 und Run 120 nach dem Upgrade (seit 0.7.98, #173 DoD05):** Vor dem Upgrade schreibt
  `cli/seed_legacy_recovery.php` (nur Moodle-DML, läuft mit 0.7.60) folgende Zustände auf die echte Aktivität des
  eingerichteten Laufs, alles synthetisch, keine CLARA-Daten:
  - die Form von Run 103: zwei Bearbeitungen mit je zwei Host-Generationen, ohne Bindung, Historie ohne Ausführungs-ID;
  - die Form von Run 120: eine Fragennutzung und ein CAT-Versuch, der einen fehlenden Host-Versuch nennt;
  - Fremddaten: ein Konto außerhalb des Labs mit eigenem Versuch, eigener Fragennutzung und eigenem CAT-Versuch.

  Nach beiden Upgrades prüft `cli/legacy_recovery_check.php`:
  - Run 103 ist `ambiguous-engine-attempt` (Audit und Server), wird angehalten und nicht gespielt oder gebunden;
  - Run 120 ist `engine-attempt-missing`, nicht `foreign-usage`;
  - Hygiene, Stopp und Wiederaufnahme lassen alle Engine-Versuche, Fragennutzungen und CAT-Versuche der Aktivität
    sowie die Fremddaten unverändert. Es gibt keine stille Reparatur.
- **CLARA:** Der Weg ist derselbe wie im Upgrade-Job, weil er vom selben Stand ausgeht. Das Upgrade auf CLARA selbst
  macht der Betrieb; davor und danach `cli/upgrade_check.php` (siehe dort).

## 2c. Moodle 5.2 → 5.3 auf derselben Installation (#136, seit 0.7.69)

Job `upgrade-moodle` der Release-CI, je PostgreSQL 17 und MariaDB 11.4: Moodle 5.2 mit Engine (5.x-Satz) und dem
Plugin dieses Commits installieren, Daten schreiben (bereitgestelltes Experiment, fertig, blockiert, gestoppt wie auf
CLARA, eine technisch gescheiterte Bearbeitung), `cli/upgrade_check.php --phase=before`; dann im selben Verzeichnis
nur den Kern auf `MOODLE_503_STABLE` wechseln (config.php, moodledata, Datenbank, Plugin-Verzeichnisse bleiben),
`admin/cli/upgrade.php`, `upgrade_check.php --phase=after` (Tabellen wie install.xml, keine Zeile verloren oder
verändert, Läufe lesbar) und ein zweites Upgrade ohne Arbeit.

## 3. Keine stillen Skips im Gate

Playwright-Specs prüfen ihre Fixtures mit `needs()` aus
`tests/playwright/support/needs.js`. Lokal überspringt ein fehlendes Fixture
den Test. Mit `CATQUIZLAB_E2E_STRICT=1`, das der UI-E2E-Workflow setzt, lässt
es den Test scheitern, mit Grund. Ein grüner Gate-Lauf hat also jeden Spec
wirklich ausgeführt.

**PHPUnit (seit 0.7.71):** Die Release-CI ruft PHPUnit mit `--fail-on-incomplete --testdox` auf und schreibt das Log
mit. Der Schritt „Skips checked“ (`.github/scripts/phpunit-skips.py`) liest daraus jeden übersprungenen Test mit Namen
und vergleicht ihn mit `.github/phpunit-allowed-skips.txt` (Klasse, Testname, Begründung). Ein Skip, der dort nicht
steht, lässt den Job scheitern; die Liste je Job liegt als `phpunit-skips-….json` im Manifest-Artefakt. Die Liste ist
leer: Die Release-Jobs haben Engine, R, Node und PHP 8.2–8.4, und der letzte Skip des Gates — die R-Reanalyse ohne R,
„Skipped: 1“ in allen zehn Jobs der Release-CI vom 15.11.2026 — scheitert seit `CATQUIZLAB_REQUIRE_R` statt zu
überspringen. Lokal (Moodle 4.5, PostgreSQL 16, PHP 8.3, Engine installiert): 1 199 Tests, kein Skip.

## 4. Speicher: 512M ist die Referenz

Die HTTP-500 aus #110 traten bei `memory_limit=512M` auf. Die E2E-Workflows
starten den Webserver deshalb mit diesem Limit; einstellbar über die Eingabe
„memory_limit“. Die Kommandozeile behält 1024M für die Seed-Skripte.

`cli/request_report.php` liest den Request-Trace des Servers. Es nennt je Seite
die Zahl der Anfragen, den PHP-Peak (MB) und die 5xx sowie insgesamt die
PHP-Fatals. Mit `--max-5xx`, `--max-fatals` und `--max-peak-mb` wird es zum
Gate. Den residenten Speicher der Webserver-Prozesse tastet der Worker-E2E alle
zwei Sekunden ab (`php-rss.csv` in den Evidenzen).

## 5. Lokal

Vor jeder Code-Lieferung läuft die lokale Pflicht-QS `tools/qs.sh` (`make qs`): eine feste Liste der Prüfungen der
CI — PHP-Syntax 8.2/8.3/8.4, PHPCS, PHPDoc, validate, Savepoints, XMLDB, Mustache, Grunt (YUI nur mit `yui/`),
Node-Syntax einschließlich `amd/src`, Worker-Unit-Tests, actionlint/shellcheck, die Selbsttests unter `.github/scripts`,
die statische Analyse in beiden API-Kontexten (4.5 und 5.3), die ganze PHPUnit-Suite je konfigurierter Datenbank und die
Testabdeckung wie in der CI ([testabdeckung.md](testabdeckung.md)). Gesamt-PASS nur, wenn jede erwartete Prüfung PASS oder begründet N/A ist; eine
Teilprüfung (`--only`) ist PARTIAL, nie PASS. Ein früheres Ergebnis wird mit `--reuse` nur übernommen, wenn der
Scope-Hash seiner Dateien und die Werkzeug-/Engine-Umgebung gleich sind. Jede Zeile nennt Werkzeug und Version, bei
PHPUnit den Datenbankserver der Verbindung; dazu Freeze vorher/nachher und der Abgleich mit dem Checkout. Alle Pfade
kommen aus der Umgebung (Kopf von `tools/qs.sh`).

`make check` führt die statischen Prüfungen und PHPUnit aus (schnelle Alltagsschleife, kein Liefernachweis). Ohne
moodle-plugin-ci prüft `make phpdoc` die Regel, an der die Release-CI am
16.10. scheiterte: Parameterliste im Docblock gleich der Signatur
(`tools/phpdoc_params.php`). Die vollständige PHPDoc-Prüfung läuft in der CI.

## 6. Release-Manifest (seit 0.7.71)

Jeder Gate-Job schreibt mit `.github/scripts/release-manifest.sh` eine JSON-Datei: Plugin-Commit, Version und Release;
Moodle-Zweig, -Commit und -Version; das Engine-Set mit local_catquiz, mod_adaptivequiz, adaptivequizcatmodel_catquiz
und local_wunderbyte_table (Zweig und Commit) samt `engine-manifest.txt`; PHP (CLI, FPM, `memory_limit` des Webservers),
Webserver, Datenbank mit Version, Node, npm, die Browser (Chromium, Chrome-Headless-Shell), Betriebssystem, Kerne,
Speicher. Fehlende Teile stehen als `null` darin, nicht weggelassen. Artefakte `manifest-<job>`: Release-CI (PHPUnit,
Behat), Worker-CI (sechs E2E-Jobs), Interface-E2E (drei Stacks), Abnahmemessungen (alle Jobs).

Seit 0.7.99 trägt jedes Manifest auch `runattempt` und `workflowref`: den Versuch des Jobs und die Workflow-Datei.

Der Release-Bericht von `acceptance.yml` (Job „Release report …“, Kampagne `release-report`, seit 0.7.98) ersetzt die
frühere Sammeldatei. Er wartet nicht auf Läufe und bewertet die letzten abgeschlossenen Läufe der drei Gate-Workflows
auf dem Commit oder die in `release_runs` genannten. Bewertet wird jede **erwartete** Matrixzelle. Eine Zelle besteht
nur, wenn alle folgenden Bedingungen erfüllt sind:

- genau eine grüne Instanz;
- genau ein Manifest derselben Zelle, desselben Laufs und desselben Versuchs, mit Commit, Moodle-Zweig und
  Engine-Satz;
- bei Release-Beinen die Pins aller vier Komponenten;
- ein Lauf, dessen Identität passt: Workflow, Commit, Versuch und Conclusion.

Alles andere, auch ein Bericht, der nicht erstellt werden kann, lässt den Job scheitern. Der Exitstatus geht dabei
nicht durch `tee` verloren. Regeln und Tests: `ci-inventar.md` §3. Ergebnis als Artefakt `release-manifest`:
`release-report.json`, `release-report.txt`, `runs.json`, `manifests.json`.

## 7. Die eine SQL-Inventur (seit 0.7.71)

`cli/acceptance_inventory.php` (Klasse `acceptance_inventory`) liest den Bestand einer Installation, ohne zu schreiben,
ohne Cron und ohne Worker: Plugin-Version und Schema, Statussummen von Experimenten, Läufen und Bearbeitungen, fällig
(`nextruntime ≤ jetzt`) getrennt von tatsächlich beanspruchbar, Holder und Reihenfolge der Ausführungsreihe,
Pausegrund des Circuit Breakers aus dem Lauf-Manifest, Widersprüche zwischen Worker-Registry, Claims und Leases,
Waisen und Doppeleinträge, gesammelt/abgebrochen/gescheitert disjunkt, Ergebnis-, Provenienz- und Exportzahlen,
Task-Status und letzte Dispatch-Diagnose. Ausgabe als Text oder `--json`; am Ende die Zahl der Datenbank-Schreibvorgänge
während der Inventur (muss 0 sein). In der CI läuft sie nach jedem Scheduler-Job (Artefakt `inventory.json`); auf
CLARA führt sie der Betrieb einmal aus und legt das JSON zum Release.

## 8. Statische Analyse, Coverage und Scorecard (seit 0.7.99, #190)

**Statische Analyse** (Job `static-analysis` in `moodle-release.yml` und `moodle-ci.yml`, Checkname „Static analysis
(Moodle / PHP)“, zwei Zellen: `MOODLE_405_STABLE` / PHP 8.2 und `MOODLE_503_STABLE` / PHP 8.3). Ablauf:

1. Moodle, die gepinnte Engine und das Plugin werden mit moodle-plugin-ci ohne Test-Init installiert. Sie sind die
   Typreferenz und werden nicht als Plugin analysiert.
2. `.github/scripts/static-analysis-tools.sh` holt die Werkzeuge aus `.github/static-analysis-pins.env` und prüft sie.
   Ein abweichender Digest oder Commit bricht ab. Ins Artefakt schreibt es `static-analysis-pins.json`.
3. `.github/static-analysis/run.sh all` führt aus: Fixtures (unsichere Varianten müssen gefunden werden, sichere sauber
   bleiben), PHPStan Level 8, Psalm Error-Level 2, Psalm `--taint-analysis` mit dem Moodle-Taint-Modell und Semgrep.

Jeder Fund im Plugin und jeder Werkzeugfehler macht den Job rot, ebenso ein fehlender Report und ein abweichendes
Fixture-Ergebnis. Es gibt keine Baseline und kein `continue-on-error`. PHPUnit, Behat und beide Upgrade-Jobs der
Release-CI warten auf diesen Job.

Konfiguration und Grenzen: `.github/static-analysis/README.md`. Werkzeuge, Zeiten und Kompatibilität:
`static-analysis-inventar.md`. Selbsttest gegen Schein-PASS: `.github/scripts/test_static_analysis_gate.sh` im Job
„Issue 170 — benchmark gate …“ (gate-selftest).

**Testabdeckung**: mindestens 90 % je ausgelieferter Schicht und in der Summe, für PHP und JavaScript getrennt; darunter ist
die Release-CI rot. Was gemessen wird und wie, steht in [testabdeckung.md](testabdeckung.md).

**Coveralls**: `coverage-publish.yml` startet nach einer grünen Release-CI eines Pushs auf `main` (`workflow_run`).
Veröffentlicht wird nur, wenn der Bericht vorliegt, zum Commit passt und die 90 % hält (`publish-ready`). Danach folgt
der Upload als paralleler Build mit Abschluss, ohne Carry-forward und ohne Secret (GITHUB_TOKEN). Hochgeladen wird der Bericht
der ausgelieferten PHP-Dateien; das Badge im README zeigt also diese Zahl für den Stand von `main`. Coveralls ist kein Teil
der Gate-Entscheidung.

**OpenSSF Scorecard**: `scorecard.yml` ist die offizielle Action, gepinnt auf ihren Commit, mit minimalen Rechten.
`publish_results` ist an und `fail_on_publish_error` auch. Die Ergebnisse gehen als SARIF an Code Scanning und als
Artefakt. Der Job „Scorecard publication“ ist rot, wenn nicht veröffentlicht wurde. Der Score entscheidet nie über
das Gate.

## Vor einem Mess-Dispatch (#188, seit 0.8.0 / 2026121500)

Jeder manuelle Lauf von `acceptance.yml` beginnt mit dem Job „Pre-dispatch check“ (`precheck`); `select` und damit jede
Messung und der Release-Report laufen nur, wenn er `dispatch=true` meldet. Er liest einmal (begrenzt, ohne Polling) die
Läufe der drei Gate-Workflows (`moodle-release.yml`, `worker-e2e.yml`, `ui-e2e.yml`) dieses Commits und die
`acceptance.yml`-Läufe desselben Commits (Kampagne und Linie aus dem Laufnamen, bei grünen Läufen deren
`release-report.json` aus dem Artefakt `release-manifest`) und entscheidet mit
`release_policy.py --dispatch-check` (`dispatch_check()`):

- **blockiert** (Job rot, nichts läuft): ein Gate-Workflow fehlt (keine Teilmenge), ist von anderem Commit oder
  Workflow-Pfad, ohne Run-Attempt oder ohne gelesene Jobs, läuft noch oder ist nicht grün; die Release-Pins fehlen, sind
  unvollständig oder keine Commits; ein grüner Lauf derselben Messung hat keinen verifizierbaren Report (kein Report,
  anderer Commit, andere Kampagne/Parameter, andere oder fehlende Pins, nicht PASS);
- **Duplikat** (grün, nichts läuft): dieselbe Messung wartet oder läuft;
- **Evidenz vorhanden** (grün, nichts läuft): dieselbe Messung ist grün mit verifiziertem PASS-Report derselben Pins —
  sie wird referenziert, nicht wiederholt.

**Seit 2026121600 (Re-Audit 16.12.2026, #188 AK02/DoD02):**

- **Gate-Art** (Eingabe `gate`): `release` (Standard) beurteilt die drei Gate-Workflows mit der Release-Policy selbst —
  `evaluate()` Zelle für Zelle: jede Pflichtzelle vorhanden und grün, ihr Manifest dieses Laufs und Attempts, die
  Release-Pins, die Laufidentität. Ein insgesamt grüner Lauf mit fehlender Zelle, fehlendem oder falschem Manifest
  blockiert; ohne gelesene Policy, Workflow-Dateien oder Manifeste blockiert er ebenfalls (fail closed). `development`
  wird seit 2026121700 (Re-Audit rev2) **genauso** beurteilt — ein grüner Abschluss allein genügt nicht: Worker-E2E endet
  bei einem Push grün mit übersprungenen E2E-Jobs; eine übersprungene oder fehlende Pflichtzelle, ein fehlendes oder
  fremdes Manifest blockiert, optionale Zellen (Kandidaten-Legs, nicht angeforderte Screenreader) werden genannt, nicht
  verlangt. Der einzige Unterschied: die Messung ist ausdrücklich **keine Release-Evidenz**.
- **Dieselbe Messung** bestimmen alle Eingaben: `campaign`, `line`, `gate`, `load_workers`, `release_runs`,
  `screenreader`, `reader_stack`. Alle stehen im Laufnamen (`run-name`, Werte mit Leerzeichen in Anführungszeichen)
  und werden mit `run_name_inputs()` zurückgelesen; ein Lauf mit anderen Worker-Stufen ist eine andere Messung. Der
  Release-Report hält alle Eingaben fest, damit seine Evidenz später verifizierbar ist.
- **Kein Schein-Nachweis:** der Check schreibt `decision=dispatch|duplicate|evidence|blocked` in sein Artefakt
  `pre-dispatch-check`. Ein grüner Lauf, dessen eigener Check `duplicate` oder `evidence` ergab, hat nichts gemessen: er
  zählt weder als Evidenz noch als Blocker („measured nothing“).
- **Gleichzeitige Starts** derselben Kampagne serialisiert die Concurrency-Gruppe `acceptance-<campaign>-<ref>` (nie
  abgebrochen): der zweite Lauf prüft erst nach dem Ende des ersten und findet dessen Evidenz oder Duplikat. Sehen sich
  zwei Prüfungen dennoch gegenseitig als aktiv (Re-Audit rev2), misst der Lauf mit der kleineren Lauf-ID, der spätere ist
  sein Duplikat — nie beide No-op.
- Tests: `DispatchInputsAndGates` (Release-Gate grün nach Policy; grüner Lauf ohne Zelle/Manifest/Pins blockiert;
  ohne Policy fail closed; Entwicklungs-Gate wie Release-Gate; jede Eingabe unterscheidet; No-op weder Evidenz noch
  Blocker; Laufname mit allen Eingaben; Serialisierung), `DispatchCheck` (übersprungene Pflichtjobs, fehlender Job,
  Manifest eines anderen Commits; zwei gleichzeitige Dispatches: genau einer misst).

Der Release-Report entsteht damit nur nach vollständig grünem Pflichtgate des konkreten Release-SHA (Lauf
131618611503 vom 11.12. war vor Ende der Gate-Läufe beauftragt und fiel zu Recht fail-closed). Der Check beauftragt
und pollt nichts; Auto-Dispatch gibt es nicht. Tests: `.github/scripts/test_release_policy.py` (`DispatchCheck`,
einschließlich Teilgate, fehlender/partieller Pins, nicht verifizierter Artefakte, Exit-Codes der Kommandozeile und
der Einbindung in `acceptance.yml`). Ein PR-Lauf prüft den Merge-Ref, nicht den Kopf von `development`: verbindlich
ist der SHA, auf dem das Gate grün war.
