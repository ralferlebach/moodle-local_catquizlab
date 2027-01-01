# Einmalaufrufe C (#185) und D (#181) auf einer isolierten Entwicklungsumgebung

Stand: 0.8.0 (Build 2026120901; Skripte seit Build 2026120900). Freigabe des Betreibers vom 08.12.2026: C und D auf CLARA als Host, ausschließlich in isolierten
Entwicklungsumgebungen. Diese haben eigene DB, eigenen Prefix, eigenes Dataroot, eigene URL, eigene Worker und eigene
Tasks. Sie sind nie die Forschungsinstanz. Es gibt keine SQL-UPDATEs der Live-Plugin-Einstellungen und keine PHPUnit
gegen die Forschungsdatenbank. Der Critical Friend installiert nichts und ändert nichts am Server.

Beide Skripte prüfen vor dem ersten Schreibzugriff, ob die Umgebung isoliert ist. Fehlt etwas oder überschneidet sich
etwas mit der Forschungsinstanz, brechen sie mit Exit 3 ab, ohne etwas zu verändern. Mit `--preflight-only` laufen nur
diese Prüfungen.

## Was auf CLARA vorhanden sein muss (Einrichtung durch den Betreiber)

### C (#185)

- **Moodle-Baum:** ein eigener Moodle-5.3-Codebaum (MOODLE_503_STABLE).
  - Darin local_catquizlab auf dem finalen SHA.
  - Dazu die Engine nach `.github/engine-pins.env`, Moodle-5-Linie: local_catquiz `df008129…`, mod_adaptivequiz
    `06b68d6f…`, adaptivequizcatmodel_catquiz `bdb34b5b…`, local_wunderbyte_table `4f17efd3…`.
  - Composer-Abhängigkeiten installiert.
  - Eine installierte Site braucht der Baum nicht.
- **Zwei PostgreSQL-Server:** 16.x und genau 17.12. Auf jedem eine leere, eigene Datenbank und ein eigener Benutzer.
  Root- oder Superuser-Rechte sind nicht nötig.
- **Datenroots:** je Ziel ein eigenes PHPUnit-Dataroot, außerhalb des Forschungs-Dataroots.
- **config.php des Baums:** liest PHPUnits Datenbank aus der Umgebung. Das Skript setzt diese Variablen je Ziel und
  prüft durch Rücklesen, ob config.php sie wirklich übernimmt:

```php
if (getenv('CQL_C_PGHOST')) {
    $CFG->phpunit_dbtype = 'pgsql';
    $CFG->phpunit_dblibrary = 'native';
    $CFG->phpunit_dbhost = getenv('CQL_C_PGHOST');
    $CFG->phpunit_dbname = getenv('CQL_C_PGDB');
    $CFG->phpunit_dbuser = getenv('CQL_C_PGUSER');
    $CFG->phpunit_dbpass = getenv('CQL_C_PGPASS');
    $CFG->phpunit_dboptions = ['dbport' => (int) getenv('CQL_C_PGPORT')];
    $CFG->phpunit_dataroot = getenv('CQL_C_DATAROOT');
}
$CFG->phpunit_prefix = 'phpu_';
```

- **Software:**
  - `psql` (Client) für die Versionsabfrage
  - PHP 8.3 wie in der CI-Zelle `MOODLE_503_STABLE / PHP 8.3 / pgsql`
  - die Locale `en_AU.UTF-8`
  - `max_input_vars` ≥ 5000

### D (#181)

- **Isolierte Moodle-Site** (4.5 oder 5.3, gepinnte Engine), mit eigener Datenbank. Ein eigener Prefix in der
  Forschungsdatenbank genügt nicht; das Skript verweigert das. Dazu eigenes Dataroot und eigene URL (VHost), über die
  Worker und Fortschrittsseite die Site erreichen.
- **config.php** erklärt die Site zur Testsite:
  - `$CFG->local_catquizlab_testfaults = 1;` (das Skript injiziert Execution-Enden)
  - auf der Forschungsinstanz ist dieser Wert nie gesetzt
- **Worker:**
  - Node 22
  - Laufzeitverzeichnis des Plugins mit Playwright und Chromium
  - `worker_node_path` gesetzt
  - Worker-Token wie für einen normalen Lauf auf dieser Site
- **Ausgangszustand:** kein laufendes Experiment auf der Site.
- **Cron:** nicht erforderlich. `smoke.php` stößt Cron selbst an.

## Aufruf

Beide Skripte laufen als Webserver-Benutzer aus einem Verzeichnis, das er betreten darf (z.B. `cd /tmp`):

```sh
# C
MOODLE_ROOT=/srv/cql-dev53/moodle OUT=/srv/cql-dev53/c-run-1 \
RESEARCH_DBHOST=… RESEARCH_DBPORT=… RESEARCH_DBNAME=… RESEARCH_PREFIX=… RESEARCH_DATAROOT=… \
C_PG16_HOST=… C_PG16_PORT=… C_PG16_DB=… C_PG16_USER=… C_PG16_PASS=… C_PG16_DATAROOT=… \
C_PG17_HOST=… C_PG17_PORT=… C_PG17_DB=… C_PG17_USER=… C_PG17_PASS=… C_PG17_DATAROOT=… \
bash /srv/cql-dev53/moodle/local/catquizlab/cli/oneshot_c_suite.sh        # erst --preflight-only, dann ohne

# D
MOODLE_ROOT=/srv/cql-dev/moodle OUT=/srv/cql-dev/d-run-1 \
RESEARCH_DBHOST=… RESEARCH_DBPORT=… RESEARCH_DBNAME=… RESEARCH_PREFIX=… RESEARCH_DATAROOT=… RESEARCH_WWWROOT=… \
bash /srv/cql-dev/moodle/local/catquizlab/cli/oneshot_d_eta.sh            # erst --preflight-only, dann ohne
```

**`RESEARCH_*`:** die Kennung der Forschungsinstanz (Host, Port, Datenbank, Prefix, Dataroot, URL). Die Skripte lesen
sie nicht aus, sie vergleichen nur. Fehlt eine Angabe, starten sie nicht.

## Was die Skripte tun

### C

**Preflight**, je Ziel unter dessen Umgebung über `cli/isolation_check.php` (liest nur config.php, ohne Datenbank).
Rot ist jeder Fall, in dem:
- PHPUnits Host, Port oder Datenbank nicht die des Ziels sind,
- die Datenbank die der Forschungsinstanz oder die der Site ist,
- das PHPUnit-Dataroot nicht das des Ziels ist, sich mit dem Forschungs-Dataroot überschneidet oder beide Ziele
  dasselbe Dataroot nennen,
- der Server nicht PostgreSQL 16.x bzw. genau 17.12 ist,
- es an Platz fehlt (unter 10 GB frei in OUT oder je Dataroot), an Speicher (unter 3 GB verfügbar) oder die Last nicht
  unter der CPU-Zahl liegt.

**Lauf:**
- `init.php` je Ziel.
- Sechs vollständige Suite-Läufe mit `CATQUIZLAB_D2_ANALYZE=0`, abwechselnd: pg16 #1, pg17 #1, pg16 #2, pg17 #2,
  pg16 #3, pg17 #3. So fällt eine Drift des Hosts nicht einseitig auf einen Server.
- Je Lauf:
  - Rohlog und JUnit-Bericht
  - Exitcode, Start, Ende, Laufzeit, Last vorher und nachher (`order.txt`)
  - die beiden Budgetzellen 9 000 und 50 000 Sittings mit Zustand und Zeit
- Laufend alle 30 s: `resources.log` (Last, verfügbarer Speicher, PHP- und PostgreSQL-Prozesse).
- Am Ende `versions.txt` (PHP, Moodle, Plugin, Engine, Commit, Hashes), `summary.txt` und `SHA256SUMS`.

**Exitcode:**
- 0: alle sechs Läufe endeten mit 0
- 1: mindestens einer nicht
- 3: der Preflight hat verweigert

**Was das Skript verändert:** Außer den beiden PHPUnit-Datenbanken, ihren Dataroots und OUT nichts. Es setzt keine
Einstellung und ändert keine Datei. Eine Wiederherstellung ist daher nicht nötig. Die PHPUnit-Tabellen bleiben in den
isolierten Datenbanken liegen und können mit diesen verworfen werden.

### D

**Preflight.** Aus config.php (`cli/isolation_check.php`) und der Site (`cli/isolation_site.php`, nur lesend).
Rot ist jeder Fall, in dem:
- die Site-Datenbank die der Forschungsinstanz ist (auch mit eigenem Prefix),
- sich die Dataroots überschneiden,
- die URL die der Forschungsinstanz ist,
- das Testsite-Flag fehlt,
- Plugin oder Engine nicht installiert sind,
- der Node-Pfad fehlt oder nicht ausführbar ist,
- ein Experiment läuft,
- es an Platz fehlt (unter 10 GB frei in OUT oder im Site-Dataroot), an Speicher (unter 4 GB verfügbar) oder die Last
  nicht unter der CPU-Zahl liegt.

**Lauf:** `cli/eta_load_compare.sh` mit den freigegebenen, im Skript festen Parametern:
- PLANNED=100 (nur geplant)
- CAPS='0:6 600:3 1200:6' (höchstens 6 reale Slots)
- GUARD=3, PERSONS=40, POOL=300, MINUTES=240

`resources.log` alle 30 s mit Last, Speicher sowie PHP-, Node- und Chromium-Prozessen.

**Am Ende:**
- Abgabe-Dateien geprüft: report.txt, report.json, eta-probe.jsonl, watch-page.jsonl, smoke.log, caps.log.
- Geprüft, ob das Experiment innerhalb des Zeitlimits vollständig endete: `experimentend` und sechs Run-Enden in
  report.json.
- Geprüft, ob die Einstellungen zurückgesetzt sind.
- `summary.txt` und `SHA256SUMS`.

**Exitcode:**
- Normalfall: der von eta_load_compare.sh. 0 heißt, smoke.php und der Bericht bestanden.
- 5: eine Abgabe fehlt oder das Experiment endete nicht.
- 3: der Preflight hat verweigert.

**Unterbrechung** (kill, Neustart): `eta_load_compare.sh` schreibt die vier Einstellungen vor der ersten Änderung nach
`OUT/settings-before.env` und entfernt die Datei erst, wenn die Werte zurückgesetzt sind. Ein zweiter Start mit dieser
Datei wird verweigert (Exit 4), denn er würde die geänderten Werte für die ursprünglichen halten.

`oneshot_d_eta.sh --restore` (mit denselben Variablen) macht dann Folgendes:
- setzt die Einstellungen aus der Datei zurück,
- beendet den Slot-Wechsler und `smoke.php`, je über die gespeicherte PID und nur, solange diese PID noch dasselbe
  Programm ist,
- stoppt das in `smoke.log` genannte Experiment und löscht es. Mit `KEEP_EXPERIMENT=1` wird es nur gestoppt.

Lokal an einer Stub-Umgebung geprüft: harter Abbruch, verweigerter Zweitstart, Wiederherstellung sowie Wiederherstellung
am normalen Ende (`nachweise/181/081-eta-restore-test.txt`).

## Tatsächlicher Ressourcenbedarf (vorhandene Messungen)

- **C:**
  - Die vollständige Suite brauchte im CI-Lauf 48176487119 (0.8.0) auf GitHub-Runnern mit 2 vCPU und 7 GB:
    - 691 s mit Moodle 5.3, PHP 8.3, PostgreSQL
    - 687 s mit Moodle 5.3, PHP 8.4, PostgreSQL
    - Hinzu kommt je Ziel einmal die PHPUnit-Initialisierung von 1–2 min.
  - Sechs Läufe mit zwei Initialisierungen ergeben auf vergleichbarer Hardware etwa 75–90 min. Auf CLARA hängt das vom
    Host ab.
  - Speicher: PHPUnit läuft mit `memory_limit` der CLI. Das Budget der 50 000er-Zelle selbst liegt bei 64 MB
    Zuwachs.
- **D:**
  - Teil 1 und Teil 2 (0.7.99) liefen mit 6 realen Slots auf einem Container mit 2 vCPU und 7,8 GiB ohne Abbruch durch
    Speichermangel. Last und Speicher wurden dabei nicht mitgeschrieben; das holt `resources.log` jetzt nach.
- **Laufzeitrisiko D:**
  - Zum Zeitlimit von Teil 2 (100 min) sagte die eigene Prognose für das Experimentende weitere 8 694 s voraus
    (Bereich 2 645–14 743 s). Das ergibt insgesamt rund 4,0 h, Bereich 2,4–5,7 h.
  - MINUTES=240 kann deshalb knapp nicht reichen. Das Skript meldet das (Exit 5, „experiment ended: no“). Die
    Parameter bleiben die freigegebenen.
