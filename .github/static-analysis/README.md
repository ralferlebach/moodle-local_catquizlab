# Statische Analyse von local_catquizlab (#190)

Dieses Verzeichnis ist das Gate „statische Analyse“. Es enthält PHPStan Level 8, Psalm Error-Level 2, einen eigenen
Psalm-Taint-Lauf und Semgrep. Die Werkzeuge prüfen sich vorher selbst an Fixtures. Die CI ruft alles über `run.sh` auf
(Job `static-analysis` in `moodle-release.yml` und `moodle-ci.yml`), das lokale Gate genauso. Es liegt unter `.github/`
und kommt deshalb nicht ins Release-Paket (`.gitattributes`: `/.github export-ignore`).

## Dateien

| Datei | Zweck |
|---|---|
| `run.sh` | `run.sh fixtures\|phpstan\|psalm\|taint\|semgrep\|all`. Endet ungleich 0 bei jedem Fund im Plugin und jedem Werkzeugfehler. |
| `phpstan.neon` | PHPStan Level 8, `phpVersion` 8.1 (die älteste PHP-Version, auf der das Plugin läuft, Moodle 4.5). Analysiert wird das Plugin ohne `tests/`, `worker/`, `amd/`, `node_modules/` und `.github/`. Moodle ist die Typreferenz über phpstan-moodle. |
| `autoload-phpstan-moodle.php` | PSR-4-Lader für phpstan-moodle aus seinem gepinnten Checkout, ohne Composer. |
| `psalm.xml` | Vorlage für Psalm Error-Level 2 mit `phpVersion` 8.1, gleicher Scope. `run.sh` setzt die `@…@`-Pfade ein; im Taint-Lauf kommen das Taint-Modell und das Plugin dazu. |
| `psalm-autoload.php` | Moodles Klassenlader für Psalm, über phpstan-moodle. Psalm findet Klassen über registrierte Composer-Lader; Moodles Klassen-Map hat mehrere Namen je Datei und wird deshalb von einem Lader mit `require_once` bedient. |
| `gen-psalm-stubs.php` | Erzeugt die Stubs aus Moodle: alle Klassen-Aliase, außerdem die Liste der Moodle-Funktionsbibliotheken, die das Plugin über `$CFG->libdir`/`$CFG->dirroot` einbindet. |
| `psalm-report.php` | Wertet den Psalm-Bericht aus. Funde in Plugin-Dateien führen zu Exit 1; ein fehlender Bericht ebenfalls. Funde in Moodle-Core-Dateien, die Psalm über ein CLI-Skript mitanalysiert, werden nur gelistet. |
| `moodle-taint.phpstub` | Das Taint-Modell der Moodle-APIs, siehe unten. |
| `MoodleParamTaintPlugin.php` | Psalm-Plugin für Regeln, die ein Stub nicht ausdrücken kann, siehe unten. |
| `semgrep-moodle.yml` | Die eigenen Semgrep-Regeln für Moodle (4 Regeln, siehe unten). |
| `fixtures/taint/*.php`, `fixtures/semgrep/*` | Je Fall eine sichere und eine unsichere Variante. Jede Datei nennt in der Zeile `Expected:` ihren erwarteten Fund oder `no finding`. |
| `fixture-check.php` | Vergleicht die tatsächlichen Funde mit `Expected:`. Ein fehlender Fund, ein Fund in einer sicheren Datei, ein Fund außerhalb der Fixtures und ein fehlender Bericht führen jeweils zu Exit 1. |

Die Werkzeugversionen sind in `../static-analysis-pins.env` gepinnt, mit SHA-256 der PHARs und Commit von
phpstan-moodle und semgrep-rules. Semgrep und seine Python-Pakete sind in `../static-analysis-semgrep.txt` mit Hashes
gepinnt. Installiert und geprüft werden sie von `../scripts/static-analysis-tools.sh`. Gegen ein Schein-PASS prüft der
Selbsttest `../scripts/test_static_analysis_gate.sh`.

## Lokal ausführen

```bash
export MOODLE_ROOT=/pfad/zu/moodle             # Moodle-Checkout mit vendor/ (composer install); bei 5.x die Wurzel über public/
export PLUGIN_DIR=$MOODLE_ROOT/local/catquizlab  # bei Moodle 5.x: $MOODLE_ROOT/public/local/catquizlab
eval "$(bash .github/scripts/static-analysis-tools.sh /tmp/sa-tools /tmp/sa-pins.json | sed 's/^/export /')"
export SA_OUT=/tmp/sa-out
bash .github/static-analysis/run.sh all
```

Die Engine (local_catquiz, mod_adaptivequiz) muss in Moodle installiert sein, sonst kennt die Analyse ihre Klassen
nicht. Die CI nimmt dafür das gepinnte Set (`fetch-engine.sh`).

## Entscheidungen der Konfiguration

- **Keine Baseline, kein abgesenktes Level.** Ausnahmen werden einzeln und eng begrenzt in den Konfigurationsdateien
  eingetragen, jede mit Begründung. Die einzige Ausnahme auf Konfigurationsebene: Psalm `UnresolvableInclude` ist
  unterdrückt. Moodle bindet über `$CFG->libdir` und `$CFG->dirroot` ein, und das kann Psalm nicht auflösen. Die
  betroffenen Dateien bekommt Psalm stattdessen als Stubs.
- **`RedundantCastGivenDocblockType` und `RedundantConditionGivenDocblockType`** sind in `psalm.xml` unterdrückt. Die
  Begründung steht dort: Das Plugin behält Casts und Prüfungen absichtlich, wo ein Wert aus der Datenbank, einem
  Request, JSON oder Moodle-Core kommt und nur ein Docblock seinen Typ behauptet. PHP erzwingt solche Docblocks nicht;
  numerische Spalten kommen bei manchen Treibern als String, und Core-Docblocks sind nicht genau. Ein Cast oder eine
  Prüfung, die ein nativer Typ überflüssig macht, wird weiter gemeldet (`RedundantCast`, `RedundantCondition`).
  Auf dem Stand vom 08.12.2026 betraf die erste Regel 288 Stellen, die zweite 15.
- **Moodle-Aliase für Psalm.** Psalm folgt Moodles `class_alias()` zur Laufzeit nicht. `gen-psalm-stubs.php` schreibt
  deshalb jedes Alias als Stub. Ein alter Name in Elternposition (`extends \moodle_exception`) wird als Unterklasse
  deklariert, weil Psalm 5 dort ein Alias nicht auflöst. Die Folge: Ein Wert der neuen Klasse gilt dort nicht als Wert
  des alten Namens. Psalm würde das melden, es bleibt also sichtbar.
- **`lib.php`-Funktionen sind nicht global** (`allFunctionsGlobal` aus). Moodle lädt `lib.php` nur für Callbacks. Code,
  der sich anderswo darauf verlässt, ist ein Fund. So hat Psalm einen echten Defekt gefunden: Der Kapazitäts-Callback
  lief beim Speichern der Einstellungen bei warmem Cache nicht.
- **Psalm 5.26.1, nicht 6.** Psalm 6 braucht PHP 8.3.16 oder neuer. Die 4.5-Zelle analysiert mit PHP 8.2.
- **Zwei API-Kontexte** in der CI: Moodle 4.5 (die älteste unterstützte API) und Moodle 5.3 (die neueste, mit
  `public/`-Layout). Moodle 5.2 hat die API von 5.3 bis auf Entferntes und läuft nicht als eigene Zelle.
  phpstan-moodle v1.1.0 erkennt `public/` selbst (Wurzel = Checkout mit `lib/components.json` und `vendor/`).

## Das Taint-Modell (Psalm `--taint-analysis`)

**Quellen**
- `optional_param`, `required_param`, `optional_param_array`, `required_param_array`: je Aufruf eine Quelle, abhängig
  vom PARAM-Typ (Plugin).
- `data_submitted()`.
- `moodleform::get_data()` und `get_submitted_data()`.
- `core_external\external_api::validate_parameters()`: Web-Service-Parameter, nach Typ validiert, aber weiterhin
  Eingabe.
- Psalms eigene Quellen: `$_GET`, `$_POST`, `$_COOKIE`, `$_REQUEST` und andere.

**Sicher**
- Nur PARAM-Typen, deren bereinigter Wert eine Zahl, ein Boolean oder ein eingeschränkter Bezeichner ist:
  `PARAM_INT`, `INTEGER`, `FLOAT`, `NUMBER`, `LOCALISEDFLOAT`, `BOOL`, `ALPHA`, `ALPHAEXT`, `ALPHANUM`,
  `ALPHANUMEXT`, `SEQUENCE`, `SAFEDIR`, `PLUGIN`, `COMPONENT`, `AREA`, `ACTION`, `FORMAT`, `THEME`.
- Der Typ muss als Konstante im Aufruf stehen.
- `PARAM_RAW`, `PARAM_TEXT`, `PARAM_NOTAGS`, `PARAM_CLEANHTML`, die URL- und Pfadtypen und ein Typ in einer Variablen
  bleiben für jede Senke belastet.
- `clean_param()` und `clean_param_array()` geben den Wert durch und verlieren die Belastung nur für dieselben Typen.

**Senken**
- **SQL:** jedes SQL- und Fragment-Argument der DML-API von `moodle_database`, 93 Annotationen, erzeugt aus Moodles
  Signaturen. Dazu gehören `sql`, `select`, `sort`, `fields`, `table`, `field`, `return`, `newfield`, `countitem`,
  `subquery`, `alias`, `column`, `fullcountcolumn`.
  - Gebundene Parameter und Bedingungswerte sind keine Senken.
  - Die `sql_*()`-Bauer geben ihre Bezeichner durch.
- **HTML:** `echo` und `print` (Psalm), `html_writer::script()`, `$PAGE->requires->js_init_code()`, `js_amd_inline()`
  und der Funktionsname von `js_init_call()`.
- **Header:** `redirect()`.
- **Shell:** Psalm (`exec`, `shell_exec`, `system`, `proc_open` …).

**Escapes**
- `s()`, `format_string()` und `format_text()` (HTML).
- `html_writer::tag`, `nonempty_tag`, `link`, `div`, `span` und `label` geben ihren Inhalt durch, die Attribute
  escapen sie selbst.
- `get_string()` gibt `$a` durch.
- Jede durchreichende Funktion ist je Aufruf spezialisiert (`@psalm-taint-specialize`).

**Plugin** (`MoodleParamTaintPlugin.php`)
1. Die Request-Parameter als Quelle je Aufruf nach PARAM-Typ (siehe oben).
2. Eine dynamische Eigenschaft eines belasteten Objekts ist belastet (`$data = $form->get_data(); echo $data->name;`).
   Psalm trägt die Belastung sonst nur zu deklarierten Eigenschaften.

Das Plugin liest den Syntaxbaum über `getType()`-Namen statt über Klassennamen. Das PHAR enthält PHP-Parser unter
einem präfixierten Namensraum.

**Fixtures:** 15 (10 unsicher, 5 sicher). Jedes läuft in einer eigenen Psalm-Instanz. Psalm meldet einen Taint-Pfad
nur einmal je Senke, und Fixtures mit gemeinsamer Senke würden sich sonst gegenseitig verdecken. Lokales Ergebnis am
08.12.2026: 15/15.

### Grenzen des Modells (geprüft, nicht behoben)

- **`format_text()`** gilt immer als Escape, auch mit der Option `noclean`. Ein Aufruf mit `noclean` muss im Review
  auffallen.
- **Schlüssel von `$conditions`** (Spaltennamen in `get_records($table, $conditions)`) sind keine Senke. Bei
  Bedingungswerten bindet Moodle selbst.
- **Arrays sind nicht schlüsselgenau.** Ein belasteter Schlüssel belastet das ganze Array. Das ist eine
  Überschätzung, die zu Fehlalarmen führen kann. So war es bei `results.php`: Die Filterwerte waren über
  `PARAM_ALPHANUMEXT` sicher, aber `results_page` gab einen unbekannten Wert ungeescaped aus. Das wurde behoben.
- **Eigene Funktionen des Plugins** sammeln alle Aufrufe in einem Knoten. Belastung aus einem Aufruf erscheint auch an
  anderen. Auch das ist eine Überschätzung.
- **Moodle-Funktionen ohne Annotation** geben keine Belastung weiter, etwa `moodle_url`, `json_decode` von
  Eingaben über Moodle-Hilfen oder `userdate`. Das ist eine Unterschätzung. Abgedeckt sind die oben genannten
  Durchreicher und Psalms eigene PHP-Funktionen.
- **Nicht modelliert als Quelle:** `php://input`, `$_SERVER`, hochgeladene Dateien, Argumente von CLI-Skripten
  (`cli_get_params`) und Datenbankinhalte. CLI-Ausgabe ist kein HTML.
- **Templates und JavaScript** werden nicht taint-analysiert; dafür ist Semgrep da (unten).

## Semgrep

Semgrep läuft mit den Registry-Regeln `php`, `javascript` und `generic/secrets` aus `semgrep-rules` zum gepinnten
Commit und mit `semgrep-moodle.yml`:

| Regel | Was | Fixtures |
|---|---|---|
| `moodle-sql-from-request` | Taint (intraprozedural) von Request, Formular und `$_GET`/`$_POST` in SQL-Text, `_select`-Fragmente und `sort` der DML-API; sicher sind Casts, `intval`/`floatval` und `clean_param` mit sicherem Typ | 3 unsicher (Verkettung über Variablen, `_select`, `sort`), 1 sicher (gebunden, `get_in_or_equal`, `PARAM_INT`, Allowlist) |
| `moodle-html-from-request` | Taint von Request in `echo`/`print`/`html_writer`; sicher sind `s()`, `format_string`, `format_text`, `htmlspecialchars`, `(int)` und `json_encode` | 1 unsicher (`PARAM_NOTAGS`), 1 sicher |
| `moodle-select-unescaped-labels` | `html_writer::select()` außerhalb von `classes/output/menu.php`: die Einträge werden nicht maskiert | 1 unsicher, 1 sicher |
| `moodle-curl-unverified-tls` | `new \curl()` und `download_file_content()` außerhalb von `classes/local/http_client.php`: das Zertifikat der Gegenseite wird nicht geprüft | 1 unsicher, 1 sicher |
| `mustache-unescaped-output` | `{{{ }}}` und `{{& }}` in allen `*.mustache`, auch in Unterverzeichnissen | 1 unsicher, 1 sicher |
| `js-dom-html-from-value` | `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write` und jQuery `.html()` mit Nicht-Literal | 1 unsicher, 1 sicher |

Lokales Ergebnis am 08.12.2026: 10/10.

Ungeescapte Mustache-Ausgabe ist nicht kategorisch verboten. Erlaubt ist sie bei HTML, das ein Renderer oder ein
Moodle-Formular selbst erzeugt und escaped hat. Solche Stellen stehen einzeln mit Begründung in einer Ausnahmeliste.
Laut Kopf von `semgrep-moodle.yml` ist das `semgrep-exceptions.json`, ausgewertet von `semgrep-report.php`. **Offen
(Stand dieses Dokuments): Diese Ausnahmeliste und ihre Auswertung gibt es noch nicht.** `run.sh semgrep` endet heute
bei jedem Fund ungleich 0.

## Offene Punkte am Werkzeug (Stand 08.12.2026)

- `run.sh phpstan` prüft nicht, ob ein Bericht vorliegt. Eine PHPStan-Instanz, die mit 0 endet und nichts schreibt,
  wäre ein Schein-PASS. Der Selbsttest hält den Fall fest.
- `run.sh semgrep` wertet Semgrep-Fehler nicht aus. Ein Regel-Timeout endet ohne `--strict` mit 0; lokal liefen zwei
  Timeouts in `lang/*/local_catquizlab.php`. Auch diesen Fall hält der Selbsttest fest.
- `run.sh semgrep` schließt `.github/` nicht aus. Kopiert moodle-plugin-ci `.github/` mit ins Plugin-Verzeichnis,
  würden die unsicheren Fixtures als Funde zählen.
- `gen-psalm-stubs.php` setzt `lib/upgradelib.php`, `lib/authlib.php` und `$CFG->libdir` unter `MOODLE_ROOT` an. Bei
  Moodle 5.x liegen sie unter `public/`. Die 5.3-Zelle braucht dort `public/`, wenn es existiert.
