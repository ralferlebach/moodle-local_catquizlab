# Statische Analyse, Coverage und Scorecard: Inventar (#190 DoD01)

Stand: 08.12.2026, 0.7.99. Dieses Inventar gehört zu #190 AK01 bis AK07 und DoD01. Es führt auf:

- die Prüfungen vor #190 und die neuen,
- welcher Dateityp von welchem Werkzeug geprüft wird,
- die Kompatibilität der Werkzeuge mit Moodle, PHP und Datenbank,
- Trigger und Rechte,
- Zeitkosten, Ausnahmen und Grenzen.

Wie der Gate-Job abläuft, steht in `release-gate.md` §8. Konfiguration und Grenzen des Taint-Modells stehen in
`.github/static-analysis/README.md`. Die Pflichtzellen stehen in `ci-inventar.md`.

**Für dieses Inventar wurde kein CI-Lauf gestartet.** Zeiten mit „lokal“ stammen aus Läufen in der Entwicklungsumgebung
vom 08.12.2026. Zeiten mit „CI“ stammen aus `ci-inventar.md`. Alles andere ist als „nicht gemessen“ markiert.

## 1. Prüfungen: vorher und nachher

| Prüfung | Werkzeug | Branch-CI (`moodle-ci.yml`) | Release-CI (`moodle-release.yml`) | bis 0.7.98 | seit 0.7.99 |
|---|---|---|---|---|---|
| Coding Style | moodle-plugin-ci phpcs (moodle-cs), `--max-warnings 0` | ja | ja | ja | unverändert |
| PHPDoc | moodle-plugin-ci phpdoc, `--max-warnings 0` | ja | ja | ja | unverändert |
| PHP Mess Detector | moodle-plugin-ci phpmd | ja, **nur informativ** (`|| true`) | nein | ja | unverändert; zählt nicht als Gate |
| Mustache | moodle-plugin-ci mustache (HTML-Validierung der Beispielkontexte) | ja | **neu** | nur Branch-CI | beide |
| Grunt: ESLint und AMD-Build (`amd`), YUI, Gherkin, stylelint | moodle-plugin-ci grunt `--max-lint-warnings 0` | **alle Tasks** (bisher nur `gherkinlint`) | **neu** | nur Gherkin | beide, alle Tasks; ungetestet bis zum ersten CI-Lauf |
| Struktur, Savepoints | moodle-plugin-ci validate, savepoints | ja | ja | ja | unverändert |
| PHPStan Level 8 | phpstan.phar 2.4.0 + phpstan-moodle v1.1.0 | **neu** | **neu** | – | Job `static-analysis`, 2 Zellen |
| Psalm Error-Level 2 | psalm.phar 5.26.1 | **neu** | **neu** | – | dito |
| Psalm-Taint | psalm `--taint-analysis` + Moodle-Taint-Modell | **neu** | **neu** | – | dito |
| Semgrep | semgrep 1.97.0, Registry `php`, `javascript`, `python`, `generic/secrets` + `semgrep-moodle.yml` | **neu** | **neu** | – | dito |
| Regeltests der Analysatoren | `run.sh fixtures` (15 Psalm-, 15 Semgrep-Fixtures) | **neu** | **neu** | – | dito, vor den Analysen |
| Selbsttest des Gates | `test_static_analysis_gate.sh`, `test_coverage_check.py` | **neu** | **neu** | – | im Job gate-selftest |
| PHP-Coverage | pcov in PHPUnit, `coverage_check.py report` | – | **neu**, eine Zelle | – | Artefakt `coverage-php` |
| Worker-JS-Coverage | Node-Testrunner (V8), LCOV | – (Worker-CI) | Worker-CI `toolchain` | – | Artefakt `coverage-js-worker`, getrennt |
| Coveralls | coverallsapp/github-action v2.3.8 | – | `coverage-publish.yml` nach grüner Release-CI auf `main` | – | nicht im Gate |
| OpenSSF Scorecard | ossf/scorecard-action v2.6.0 | – | `scorecard.yml` (Push `main`, wöchentlich, Branch-Schutz-Änderung) | – | nicht im Gate |

## 2. Dateitypen und wer sie prüft

| Dateityp (Anzahl im Plugin) | Ort | Prüfungen |
|---|---|---|
| PHP (539) | `classes/`, `cli/`, `db/`, oberste Ebene, `lang/`, `tests/`, `tools/` | PHPCS, PHPDoc, PHPStan 8, Psalm 2, Psalm-Taint, Semgrep `php` + Moodle-Regeln. Ausgenommen von PHPStan und Psalm sind `tests/`, `worker/`, `amd/`, `node_modules/` und `.github/`. Testcode zählt nicht als Produktionscode. Semgrep lässt `tests/` aus (Standard-Ignore von Semgrep; bis 0.7.99 stand hier irrtümlich „prüft `tests/` mit“); `semgrep-report.php` prüft seit 0.8.0, dass jede Produktionsdatei (PHP, JavaScript, Mustache) gescannt wurde. |
| JavaScript, AMD (`amd/src` 4, `amd/build` 4 + Maps) | Browser | ESLint und Build-Gleichheit (Grunt `amd`), Semgrep `javascript` + `js-dom-html-from-value` |
| JavaScript, Worker (`worker/*.js` 4, Tests 15, Testhilfen 2) | Node | `node --check`, Node-Tests mit Coverage, Semgrep `javascript` |
| JavaScript, Playwright (`tests/playwright`) | Test | keine (Semgreps Standard-Ignore lässt `tests/` und `worker/test/` aus; 0.8.0 berichtigt) |
| Mustache (10) | `templates/` | moodle-plugin-ci mustache, Semgrep `mustache-unescaped-output` (auch Unterverzeichnisse) |
| CSS | `styles.css` | stylelint (Grunt) |
| XML | `db/install.xml` | validate, savepoints, Upgrade-Jobs (0.7.60 → Commit, 5.2 → 5.3) |
| Gherkin (5) | `tests/behat` | gherkinlint |
| Python (6 in `cli/`, 7 in `.github/scripts`) | Gate-Werkzeuge und Auswertungen | eigene Selbsttests (`--self-test`, `test_*.py`). **Semgrep `python`** (seit 0.7.99 in `run.sh`; 0.8.0 berichtigt), keine Typprüfung. Vorschlag war: `python` zu den Regelverzeichnissen nehmen. |
| R (8) | `research/` | R-Reanalyse läuft in PHPUnit (`research_package_test`); kein Linter |
| Shell (6 im Plugin, `.github/scripts/*.sh`) | | `bash -n`; shellcheck nur lokal, nicht in der CI |
| JSX/React | – | nicht vorhanden |

## 3. Kompatibilität

| Werkzeug | Version (gepinnt) | Läuft auf | Analyseziel | Moodle-Layouts | Datenbank |
|---|---|---|---|---|---|
| PHPStan | 2.4.0, SHA-256 `1c11abdb…57b76` | PHP 8.2 (4.5-Zelle), 8.3 (5.3-Zelle) | `phpVersion: 80100` (PHP 8.1, Minimum von Moodle 4.5) | 4.5 klassisch; 5.x mit `public/` (phpstan-moodle erkennt es) | keine (keine DB-Verbindung; der MariaDB-Dienst des Jobs dient nur der moodle-plugin-ci-Installation) |
| phpstan-moodle | v1.1.0, Commit `95df7a32…` | dito | – | Wurzel = Checkout mit `lib/components.json` und `vendor/` | – |
| Psalm | 5.26.1, SHA-256 `7d68a927…59d1a` | PHP 8.2/8.3. Psalm 6 bräuchte PHP ≥ 8.3.16, also nicht für die 4.5-Zelle | `phpVersion="8.1"` | dito über `psalm-autoload.php`. **Offen:** `gen-psalm-stubs.php` muss bei 5.x `public/` berücksichtigen (siehe README). | – |
| Semgrep | 1.97.0, pip `--require-hashes` (`static-analysis-semgrep.txt`) | Python der Runner (3.12); lokal mit 3.13 geprüft | Quelltext | layoutunabhängig | – |
| semgrep-rules | Commit `8eb1ac1e…` (`php`, `javascript`, `python`, `generic/secrets`) | – | – | – | – |
| pcov | über setup-php in der Coverage-Zelle | PHP 8.3, Moodle 5.3 (PHPUnit ≥ 10) | – | `public/` | PostgreSQL 17 |
| Node-Coverage | Node 22 (`--experimental-test-coverage`, `--test-coverage-exclude` ab 22.5) | Node 22 | – | – | – |

Die zwei Analysezellen sind 4.5/PHP 8.2 und 5.3/PHP 8.3. Moodle 4.5 ist die älteste unterstützte API, 5.3 die
neueste. Nutzt das Plugin eine API, die erst nach 4.5 kam, meldet das die 4.5-Zelle. Nutzt es eine API, die bis 5.3
entfernt wurde, meldet das die 5.3-Zelle. Ungeprüft bleibt nur eine API, die in 4.5 und 5.3 vorhanden ist, in 5.2 aber
fehlt. Das ist praktisch ausgeschlossen, und PHPUnit auf 5.2 deckt den Rest. PHP 8.4 ist nicht Analyseziel: Die
Analyse prüft gegen die älteste PHP-Version (8.1), und PHPUnit läuft auf 8.4.

## 4. Trigger und Rechte

| Workflow / Job | Trigger | Rechte | Secrets | Code aus Forks |
|---|---|---|---|---|
| `static-analysis` (Branch-CI) | Push/PR auf Zweige außer `main` | Workflow-Standard (nur lesend genutzt) | keine | läuft wie die übrige CI |
| `static-analysis` (Release-CI) | Push/PR auf `main` | dito | keine | dito |
| `coverage-publish.yml` | `workflow_run` der Release-CI, nur `push` auf `main` mit Erfolg | `actions: read`, `contents: read`; Workflow `permissions: {}` | keine (GITHUB_TOKEN) | nein: läuft aus dem Default-Branch, liest das Artefakt als Daten |
| `scorecard.yml` | Push `main`, Montag 04:37 UTC, `branch_protection_rule` | Workflow `read-all`; Job `analysis`: `security-events: write`, `id-token: write`, `contents: read`, `actions: read`; Job `report`: keine | keine | Scorecard läuft nicht auf Forks |

Keine der Änderungen schreibt ins Repository, pusht oder ändert Einstellungen; der Test
`test_no_workflow_promotes_pins_or_writes_to_the_repository` prüft das für alle Workflows. Auch Branch-Schutz und
Pflicht-Checks werden nicht geändert. Die Empfehlung dazu steht in `betreiberaufgaben-190.md`.

## 5. Zeitkosten

| Schritt | Lokal gemessen (08.12.2026) | CI |
|---|---|---|
| Werkzeuge installieren und prüfen (`static-analysis-tools.sh`) | 9 s, mit warmem pip-Cache | nicht gemessen |
| Fixtures (15 Psalm-Instanzen je ~22 s, Semgrep-Fixtures) | ~5–6 min | nicht gemessen |
| PHPStan Level 8 | ~67 s | nicht gemessen |
| Psalm Level 2 | ~60 s (2 Threads) | nicht gemessen |
| Psalm-Taint | ~100 s (1 Thread) | nicht gemessen |
| Semgrep (Registry + Moodle-Regeln) | ~57 s | nicht gemessen |
| Moodle, Engine und Plugin installieren (moodle-plugin-ci, ohne Init) | – | wie die Lint-Zelle: 93–105 s insgesamt einschließlich PHPCS (0.7.98, `ci-inventar.md`) |
| pcov in der Coverage-Zelle | nicht gemessen | Mehrkosten gegenüber 650–1 043 s ohne Coverage: nicht gemessen |

Geschätzt kostet eine Analysezelle damit etwa 10 bis 12 Minuten. Die Schätzung ergibt sich aus der Summe der lokalen
Zeiten plus der Installation. Sie läuft vor PHPUnit, Behat und Upgrade und verlängert den kritischen Pfad der
Release-CI um diese Zeit abzüglich der Lint-Zeit (~1,5 min), die parallel liegt. Das #188-Ziel (≤ 2 h für das Gate)
bleibt erreichbar: Die längste Zelle war 0.7.98 der Worker-E2E mit bis zu 4 698 s, und der liegt in einem anderen
Workflow.

## 6. Ausnahmen

| Wo | Was | Begründung |
|---|---|---|
| `psalm.xml` | `UnresolvableInclude` unterdrückt | Moodle bindet über `$CFG->libdir`/`dirroot` ein; Psalm kann das nicht auflösen. Die Dateien bekommt es als Stubs. |
| `psalm.xml` | `RedundantCastGivenDocblockType` unterdrückt | Absichtliche Casts von Werten aus Datenbank, Request, JSON oder Core, deren Typ nur ein Docblock behauptet. Numerische Spalten kommen bei manchen Treibern als String, Core-Docblocks sind nicht genau. Redundant zu nativen Typen bleibt gemeldet (`RedundantCast`). 288 Stellen am 08.12.2026. |
| `psalm.xml` | `RedundantConditionGivenDocblockType` unterdrückt | Gleiche Begründung für Prüfungen. Redundant zu nativen Typen bleibt gemeldet (`RedundantCondition`). 15 Stellen am 08.12.2026. |
| `psalm-report.php` | Funde in Moodle-Core-Dateien nur gelistet | Psalm analysiert die Core-Dateien mit, die ein CLI-Skript einbindet (`config.php`, `lib/setup.php`); sie gehören nicht zum Plugin. |
| `psalm.xml` | `InvalidGlobal` in `settings.php`, `cli/`, `classes/form/settings_form.php` | Moodle lädt diese Dateien im Dateiscope und erwartet `global $DB, $CFG` dort; Psalm hält `global` im Dateiscope für ungültig. |
| `psalm.xml` | `PossiblyUndefinedGlobalVariable` in `lang/` | Eine Sprachdatei füllt `$string`, das `get_string()` vor dem Einbinden anlegt; Psalm liest die Datei allein. |
| `psalm.xml` | `ImplementedParamTypeMismatch` in `classes/privacy/provider.php` | Der Core-Docblock nennt `context` relativ zu seinem Namespace. |
| `psalm.xml` | `TypeDoesNotContainType` in `classes/local/environment.php` | Prüfung auf eine Klasse von Moodle 5.0, die es auf 4.5 nicht gibt. |
| `psalm.xml` | `PropertyNotSetInConstructor` in `classes/event/`, `classes/admin/course_setting.php` | Eigenschaften der Core-Basisklassen, die Core setzt. |
| Semgrep | Ausnahmeliste je Fundstelle (`semgrep-exceptions.json`, 77 Einträge mit Datei, Regel, Textstelle und Begründung; `semgrep-report.php` wendet sie an) | Vor allem `exec`/`proc_open` des Worker-Starts mit escapten Argumenten und `sha1`/`md5` als nicht kryptografische Identitäts- und Cache-Schlüssel. Eine Ausnahme, deren Textstelle nicht mehr passt, gilt nicht mehr: Der Fund ist wieder offen. |
| PHPStan | 7 Einträge in `ignoreErrors`, je mit Pfad und Begründung (`phpstan.neon`) | Versionsweichen auf Klassen und Methoden der Engine oder von Moodle 5.x (`method_exists`/`is_callable` auf Klassen, die es in einer Linie gibt und in der anderen nicht), dazu `$hassiteconfig` in `settings.php`. |
| PHPStan (0.8.0) | Kern-API-Weichen in `core_compat.php` und `environment.php` je Analysekontext: unter 4.5 „impossible/undefined“, unter 5.3 „always true“; `reportUnmatched: false` nur auf diesen Einträgen | Die Analyse läuft in zwei API-Kontexten (Moodle 4.5 und 5.3); jede Weiche trifft nur in einem zu. Dazu `vendor/*/*/tests/*` vom Scan ausgenommen: eine Testdatei eines Composer-Pakets deklarierte unter 5.3 ein globales `s()`. |
| `psalm.xml` (0.8.0) | `DeprecatedFunction` für `user_create_user`, `user_get_users_by_id`, `course_delete_module` | Die Rückfälle in `core_compat` für ältere Moodle-Versionen, hinter `method_exists`; unter 5.3 als veraltet markiert. Psalm kann die Unterdrückung nicht auf eine Datei begrenzen; die drei Funktionen werden sonst nirgends aufgerufen. |
| `gen-psalm-stubs.php` (0.8.0) | Aliasse, die `psalm.xml` als Typ eines Globals nennt (`$ADMIN`: `admin_root`), als Unterklasse deklariert; Teile von `lib/ddllib.php` als Stubs | Unter 5.3 ist `admin_root` nur noch ein `class_alias`, an dem Psalm abbrach; `adminlib.php` bindet `ddllib.php` nicht mehr ein. |

Es gibt keine Baseline, keine abgesenkten Level und keine `nosemgrep`-Kommentare.

**Befunde am 08.12.2026, abends** (`run.sh`, ganzes Plugin):
- PHPStan Level 8: 0 (vorher 2151)
- Psalm Level 2: 0 Plugin-Funde (vorher 1488)
- Psalm-Taint: 0
- Semgrep: 0 offen, 110 Funde mit Ausnahme (0.8.0: zwei neue Regeln, `moodle-format-text-noclean` und `moodle-json-into-html`; Kontextprüfung aller Ausnahmen in `analyse/190-ak03-ausnahmen-review.md`)
- Fixtures: Psalm 15/15, Semgrep 15/15

Behoben wurden die Ursachen, nicht die Meldungen. 17 davon waren echte Defekte (`analyse/190-sa-defekte.md`).

## 7. Coverage: Nenner, Aggregation und Vorschlag für Schwellen

**Nenner.** Er umfasst jede `*.php` auf oberster Ebene des Plugins und jede `*.php` unter `classes/`, `cli/` und
`db/`, auch wenn sie ungetestet ist. Nicht dazu gehören `lang/`, `tests/` (auch `tests/generator/`), Fixtures,
`tools/`, `worker/`, `amd/` und Moodle-Core. `coverage_check.py report` prüft beide Richtungen: keine fehlende Datei,
keine fremde Datei. Außerdem prüft es, dass jede gemessene Datei byteweise der Datei des Commits entspricht.

**Voraussetzung, umgesetzt (0.7.99).** Moodle bestimmt den Nenner über `tests/coverage.php` des Plugins. Die Datei
nimmt `classes`, `cli`, `db` und jede `*.php` der obersten Ebene auf. Die Liste der obersten Ebene liest sie im
Konstruktor aus dem Verzeichnis, sodass eine neue Seite ohne Änderung im Nenner steht. `tests/generator` schließt sie
aus. Weicht der Nenner von `coverage_check.py` ab, endet die Coverage-Zelle rot: fail closed.

**Aggregation.** Die Summe der Statements und der überdeckten Statements über alle Dateien, kein Mittel von
Prozentwerten. Die Aufteilung je Verzeichnis steht in `coverage-summary.json` und `.md`.

**Vorschlag für Schwellen (nicht eingestellt).** Es gibt noch keine gemessene Zahl, also auch keine erfundene
Mindestquote. Vorschlag nach dem ersten grünen Lauf auf `main`:

1. Die erste Zahl wird Basis.
2. Eine Pull-Request-Prüfung schlägt Alarm, wenn die Gesamtquote um mehr als 0,5 Prozentpunkte unter die Basis fällt.
3. Neue Dateien unter `classes/` haben 0 überdeckte Statements nicht ohne Begründung.

Coveralls zeigt dazu den Trend je Build. Die Entscheidung trifft der Betreiber.

**JavaScript.** Die Worker-Coverage wird getrennt gemessen (Node, LCOV) und getrennt ausgewiesen. Ein Skript, das kein
Test lädt, wird genannt, nicht gezählt. Für die AMD-Module (`amd/src`) gibt es keine JS-Coverage: Unit-Tests für sie
gibt es keine, und die Playwright-Tests laufen ohne Instrumentierung. Das ist offen.

## 8. Pin-Manifest

Jede Analysezelle schreibt `static-analysis-pins.json` ins Artefakt `static-analysis-<Moodle>`. Es enthält die
Versionen und SHA-256 der PHARs, so wie sie gefunden wurden, die Commits von phpstan-moodle und semgrep-rules, die
Semgrep-Version und den SHA-256 der Requirements-Datei, PHP, Level, Scopes, Commit, Lauf und Versuch, dazu
`moodle-commit.txt`. Die Coverage-Zelle schreibt `coverage-summary.json` mit dem Commit.

## 9. Lokales Pflicht-Gate

Das interne Gate vor einer eingefrorenen Lieferung ruft dieselben Skripte auf, mit denselben Pins: zuerst
`static-analysis-tools.sh`, dann `run.sh all` gegen den Dev-Baum (Moodle 4.5) und, sobald `gen-psalm-stubs.php` es kann,
gegen einen Moodle-5.3-Baum. Dazu kommen `test_static_analysis_gate.sh` und `test_coverage_check.py`.

## 10. Belege (`/home/claude/release/0.7.99/nachweise/`)

| Datei | Was |
|---|---|
| `190-static-analysis-tools.txt` | Installer positiv (Manifest), negativ: falscher Digest, falscher Regel-Commit |
| `190-gate-selftest-vorher.txt` | Selbsttest gegen `run.sh` vom 08.12.: 22 Fälle, 2 falsch (PHPStan ohne Bericht, Semgrep-Fehler mit Exit 0) |
| `190-coverage-check-tests.txt` | 18 Tests von `coverage_check.py` |
| `190-release-policy-tests.txt` | 62 #188-Policy-Tests mit der neuen Zelle |
| `190-actionlint.txt` | actionlint aller Workflows, shellcheck der neuen Skripte |
| `190-worker-js-coverage-probe.txt` | Funktionsprobe der Node-Coverage-Flags (2 Testdateien) |
| `190-release-paket.txt` | `git archive` mit `export-ignore`: kein `.github/`, kein `tools/`, kein `docs/` im Release |
| `190-badge-urls.txt` | Badge- und Dienst-URLs, lesend geprüft |
