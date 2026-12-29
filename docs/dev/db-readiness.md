# Datenbank-Bereitschaft (#182, seit 0.7.93, überarbeitet in 0.7.94 / R2-P1-1)

`local_catquizlab\local\db_readiness` liest nur. Es setzt nichts, macht kein DDL, liest kein fremdes Schema und braucht
keine Rechte über die Moodle-Verbindung hinaus (kein PROCESS, kein SUPER, kein `pg_read_all_stats`). Die einzige
Schreibaktion der Klasse ist der Schnappschuss in der Plugin-Konfiguration (`dbreadiness_facts`, 300 s gültig).

## Quellen

| Backend | Werte | Abfrage |
|---|---|---|
| MariaDB/MySQL | innodb_buffer_pool_size, …_max, …_auto_min, innodb_log_file_size, max_connections, innodb_lock_wait_timeout, innodb_flush_log_at_trx_commit, performance_schema, thread_handling, version | `SHOW GLOBAL VARIABLES WHERE Variable_name IN (…)` |
| MariaDB/MySQL | Threads_connected, Max_used_connections, Innodb_buffer_pool_reads/_read_requests, Innodb_log_waits, Innodb_row_lock_waits, Aborted_connects, Uptime | `SHOW GLOBAL STATUS WHERE Variable_name IN (…)` |
| MariaDB/MySQL | Daten- und Index-Byte, Zeilenschätzung und Engine aller Tabellen des aktuellen Schemas | `information_schema.TABLES` (`TABLE_SCHEMA = DATABASE()`) |
| PostgreSQL | shared_buffers, max_connections, effective_cache_size, server_version (in Byte umgerechnet) | `pg_settings` |
| PostgreSQL | Verbindungen und Größe der eigenen Datenbank | `pg_stat_activity`, `pg_database_size(current_database())` |
| PostgreSQL | `pg_table_size`, `pg_indexes_size`, `reltuples` der Tabellen des aktuellen Schemas | `pg_class` |
| alle | Trace-Byte der gesammelten Bearbeitungen des Labs | eine Aggregation über `local_catquizlab_attempt` |

`SHOW GLOBAL …` statt `information_schema.GLOBAL_VARIABLES`: MySQL 8 hat diese Sicht nicht mehr (dort
`performance_schema.global_variables`, das ein Recht braucht); `SHOW GLOBAL` funktioniert auf MariaDB und MySQL ohne
Zusatzrecht.

Höchstens acht Abfragen je Lesen (gemessen: `cli/readiness_adapters.php`), jede durch die Zahl der Tabellen
begrenzt; keine Tabelle wird gescannt. Eine Abfrage, die scheitert, macht nur ihre Werte unbekannt und wird in
`errors` mit `denied` (Recht fehlt) oder `failed` (anderer Fehler) genannt.

### Server und Version

- Hersteller: der Treiber (`get_dbvendor()`), korrigiert durch die Versionszeichenkette (`MariaDB` darin → mariadb;
  sonst bei der Familie mysql → mysql).
- Variablen, die die Version nicht hat, stehen in `absent` und werden nicht mit „fehlgeschlagen“ verwechselt.
- `innodb_buffer_pool_size_max` und `_auto_min` gibt es ab MariaDB 10.11.12, 11.4.6 und 11.8.2
  (`POOL_LIMIT_VERSIONS`); eine spätere Linie als 11.8 hat sie, eine frühere bzw. ältere Unterversion nicht. MySQL hat
  sie nie.

### Größen

- `sizes.total` / `data` / `index`: nur die Tabellen mit dem Präfix der Website. `schema`: alle Tabellen des Schemas
  (eine geteilte Datenbank ist größer als die Website). `schemainnodb`: davon auf InnoDB (bzw. Heap bei PostgreSQL).
- `groups`: lab, engine, quba (question_attempt*, question_usages), host (adaptivequiz*).
- `noninnodb`: Tabellen der Website, die nicht auf InnoDB liegen oder deren Engine der Server nicht nennt.
- `null` heißt: nicht gelesen. 0 heißt: gelesen, nichts da.

### Deltas

Zähler (`DELTAS`: log_waits, row_lock_waits, buffer_pool_reads/_read_requests, aborted_connects) werden gegen den
vorigen Schnappschuss verglichen, wenn dieser mindestens 10 s und höchstens 24 h alt ist und der Zähler nicht kleiner
geworden ist und dieselbe Zählerbasis hat (sonst Neustart oder Reset, siehe unten): `since = snapshot`. Ohne passenden Schnappschuss gilt der Wert seit Serverstart
(`since = start`, mit Uptime). Eine Rate wird nie behauptet.

## Befunde und Formeln

| Schlüssel | Regel | Status |
|---|---|---|
| coverage (MariaDB/MySQL) | Pool / (Daten + Indizes der Website) < Schwelle | `warn`, sonst `ok`; Pool oder Größen nicht gelesen → `unknown` |
| coverage (PostgreSQL) | shared_buffers / (Daten + Indizes der Website) < Schwelle | `warn`, sonst `na` (`na_postgres`): PostgreSQL nutzt den Cache des Betriebssystems, shared_buffers allein ist kein Maß — also nie `ok` |
| poolrelation | MySQL | `na_mysql` |
| poolrelation | MariaDB vor 10.11.12 / 11.4.6 / 11.8.2 | `na_olderversion` |
| poolrelation | Version sollte die Variablen haben, sie fehlen oder die Version ist nicht erkennbar | `unknown` |
| poolrelation | aktuell > Maximum | `warn` (`currentabovemax`) |
| poolrelation | auto_min = 0 zur Laufzeit | `unknown` (`autominzero`, siehe unten) |
| poolrelation | auto_min ≥ Maximum | `warn` (`autominatmax`): keine Verkleinerung unter Druck |
| poolrelation | auto_min > aktuell | `warn` (`autominabovecurrent`) |
| poolrelation | sonst | `ok` (`ordered`) |
| durability | innodb_flush_log_at_trx_commit ≠ 1 | `warn`, 1 empfohlen, nichts geändert |
| redo | Innodb_log_waits zwischen zwei Messungen bekannten Abstands > 0 | `warn` (`snapshot`, mit Sekunden); 0 → `ok` (`snapshot` bzw. `start`) |
| redo | Innodb_log_waits > 0 nur seit dem Serverstart gezählt (eine Messung, oder der Zähler fiel durch einen Neustart) | `unknown`: ohne Zeitbezug zu diesem Experiment keine Beurteilung, keine Rate aus einer Messung (0.7.96, Re-Audit 03.12.2026 §3.12) |
| redo | Zähler oder Log-Größe fehlt | `unknown` |
| connections | Modell (0.7.96): jetzt offene Verbindungen + noch kommende Worker (geplant − aktive) + Reserve > max_connections (`short`); Max_used_connections ≥ max_connections (`reached`, nur MariaDB/MySQL) | `warn` |
| connections | Threads_connected (bzw. PostgreSQL: offene Backends) oder Max_used_connections (MariaDB/MySQL) fehlt | `unknown`, nie `ok` ohne Zähler |
| connections | — | Ein Modell, keine Messung: Die aktiven Worker stecken in den jetzt offenen Verbindungen schon drin, es wird kein Worker mit einer Verbindung gleichgesetzt, die er schon hält. `wanted` ist der modellierte Bedarf |
| lockwait, perfschema, threads | berichtet | nie ein Fehlerkriterium; fehlend → `unknown` |
| noninnodb | Tabellen der Website ohne InnoDB | `warn`; nicht gelesen → `unknown` |
| hostmemory | Pool bzw. shared_buffers / Speicher des DB-Hosts > 80 % | `warn`; nur wenn der Betreiber den Speicher angibt (`dbreadiness_hostmemory`), sonst `unknown` |
| growth | siehe Bedarf | `ok` (Schätzung), `unknown_partial`, `unknown` |

Gesamtstatus (`overall()`): `warn` vor `unknown` vor `ok`; nur `na` ergibt `na`. Ein „nicht gelesen“ ist nie „in
Ordnung“.

### Einstellungen

| Einstellung | Bedeutung | Vorgabe |
|---|---|---|
| `dbreadiness_coverage` | Schwelle für coverage in Prozent | 25 |
| `dbreadiness_reserve` | Verbindungen über die Worker-Plätze hinaus (Cron, Oberfläche, andere Clients) | 20 |
| `dbreadiness_hostmemory` | Speicher des DB-Hosts in Byte (der Webserver ist nicht der DB-Server) | leer → `unknown` |
| `dbreadiness_profile` | Referenzprofil dieser Installation, „Pool/Maximum/auto_min“ in GiB (z. B. `8/16/4`; `-` für eine Variable, die nicht verglichen wird) | leer → Befund `profile` = `na` (nicht beurteilt) |

Referenzprofil (#182 AK01, 0.7.96): Was der Betreiber für diese Installation festgelegt hat, wird Variable für Variable
mit den gelesenen Laufzeitwerten verglichen. Zugeordnet werden Pool → `innodb_buffer_pool_size`, Maximum →
`innodb_buffer_pool_size_max`, auto_min → `innodb_buffer_pool_size_auto_min`. Abweichungen und nicht gelesene Variablen
werden einzeln genannt. Es gibt keine allgemeine Mindestanforderung, und ohne Profil wird nichts beurteilt. Das
CLARA-Profil vom 29.11.2026 (8 GiB Pool, 16 GiB Maximum, 4 GiB auto_min) ist ein Beispiel und das Testprofil, kein
Mindestwert. Unter PostgreSQL ist der Befund `na`.

### Plan und Bedarf (#182 AK04)

`plan($experimentid | $runid)`: je eine Abfrage der Bearbeitungen je Run, der bereits gespeicherten Antworten
(`adaptivequiz_attempt.questionsattempted`), doppelt gebundener Engine-Versuche und der Pools; je Run das Design.
`plan_for()` liest dasselbe einmal für alle Experimente der Warteschlange
([Ladezeit der Einstellungsseite](ladezeit-seiten.md)).

- je Run: `max` = maximale Items des Designs, sonst die Poolgröße; `min` = minimale Items, höchstens `max`
- `budget` = Σ offene Bearbeitungen × max
- `answers` = Σ max(0, offene × max − gespeichert); `answersmin` entsprechend mit `min`
- `live` = Worker mit Status starting/running und frischem Heartbeat

`need($plan, …, $facts)`:

- Byte je Antwort, auf dieser Website kalibriert (0.7.99, Re-Audit 08.12.2026): `perquba` = Σ Byte der Tabellen, in
  die eine Antwort schreibt (`ANSWER_TABLES`: question_attempts, question_attempt_steps, question_attempt_step_data
  und, wo die Engine sie führt, local_catquiz_progress_steps), geteilt durch die Zeilen von question_attempts. Die
  Schritte und Daten je Antwort gehen so mit, wie viele es hier wirklich sind. Bis 0.7.98 waren zwei Schritte und zwei
  Datenzeilen angenommen. Byte = Daten + Indizes; Zeilen = Schätzung des Servers. Der Indexanteil steht getrennt
  daneben (`perindex`, `qubaindex`). Fehlt eine der drei Tabellen der Question Engine, ist die Schätzung `partial`.
  Fehlende Fortschrittsereignisse sind kein Mangel, denn eine Engine ohne sie schreibt keine.
- `quba` = answers × perquba (davon `qubaindex` = answers × perindex), `qubamin` = answersmin × perquba
- `traces` = offene Bearbeitungen × (Trace-Byte / gesammelte Bearbeitungen mit Trace)
- `bytes` = quba + traces, `reserve` = 20 % von bytes (Freiraum, Wachstum der Indizes), getrennt ausgewiesen
- `basis`: `none` (keine gespeicherten Antworten zum Messen), `partial` (keine Traces), `estimate`

Der Bedarf ist Platte, nicht RAM. Die Bestätigungsseite „Fortsetzen“ ruft `need($plan, 0, $facts)` mit dem Plan des
Runs; nach einer Kapazitätsänderung (`worker_capacity::settings_updated()`, ein Klassen-Callback, weil Moodle lib.php beim Speichern der Einstellungen nicht lädt) wird bei Warnungen `dbready:capacitywarn`
angezeigt.

## auto_min = 0 — beobachtet, nicht angenommen (#182 AK02)

`werkzeug/automin_isolated.sh` (Auslieferung 0.7.94) startet je Fall eine Wegwerf-Instanz (eigenes Datenverzeichnis,
eigener Port, nie ein geteilter Server) mit Pool 128 MiB, Maximum 256 MiB:

| Version | Start | auto_min zur Laufzeit | SET GLOBAL 0 | SET GLOBAL 96 MiB |
|---|---|---|---|---|
| 10.11.14 | nicht gesetzt | 256 MiB (= Maximum) | angenommen → 0 | angenommen → 96 MiB |
| 10.11.14 | `=0` | 256 MiB (= Maximum) | angenommen → 0 | angenommen → 96 MiB |
| 10.11.14 | `=64M` | 64 MiB | angenommen → 0 | angenommen → 96 MiB |
| 11.4.13 | nicht gesetzt | 256 MiB (= Maximum) | angenommen → 0 | angenommen → 96 MiB |
| 11.4.13 | `=0` | 256 MiB (= Maximum) | angenommen → 0 | angenommen → 96 MiB |
| 11.4.13 | `=64M` | 64 MiB | angenommen → 0 | angenommen → 96 MiB |

Rohdaten: `nachweise-lokal/automin-isoliert.txt`. Folgerung für die Prüfung: Steht zur Laufzeit 0, wurde es per SET
GLOBAL gesetzt; ein Start mit 0 oder ohne Wert ergibt das Maximum und damit `autominatmax` (`warn`). Was der Server
mit 0 unter Speicherdruck tut, ist **nicht beobachtet** (Druck wurde nicht erzeugt): deshalb bleibt `autominzero`
`unknown`.

## Adapter und eingeschränkte Rechte (#182 AK07, DoD03)

`cli/readiness_adapters.php --targets=… --report=…` verbindet sich mit Moodles eigenem DML-Treiber (mariadb, mysqli,
pgsql) als Benutzer `rdy`, der nur Rechte auf sein Schema hat, und führt `read()` und `evaluate()` aus. Geprüft: kein
Lesen verweigert, Hersteller/Version erkannt, die versionsabhängigen Variablen gelesen bzw. als `absent` genannt,
nur die Tabellen mit Präfix `m_` gezählt, das Schema daneben größer, Nicht-InnoDB-Tabellen gezählt, Traces gelesen,
Befunde coverage/connections/hostmemory vorhanden, keine Schreibaktion, höchstens 8 Abfragen.

Lokal grün gegen MariaDB 10.11.14, MariaDB 11.4.13, MySQL 8.0.46, PostgreSQL 16 und PostgreSQL 17
(`nachweise-lokal/readiness-adapters.json`). In CI: Job `readiness-adapters` in `acceptance.yml` mit denselben fünf
Servern als Services.

## Wo sichtbar

- Moodle-Leistungsprüfungen: `local_catquizlab_performance_checks()`, Check `local_catquizlab\check\db_readiness`.
- Bestätigungsseite „Fortsetzen“ mit Bedarf und „Neu lesen“.
- Meldung nach dem Start eines Runs und nach einer Kapazitätsänderung, nur bei Warnungen.

Ein Befund ist nie eine Sperre. Für Lock-Contention bleibt #177 zuständig: Der Check ersetzt weder Lock-Graph noch
Benchmark.

## Grenzen

- Verhalten von auto_min = 0 unter Speicherdruck: nicht beobachtet (`unknown`).
- RAM, cgroup und Swap des DB-Hosts werden nicht gelesen; nur die Angabe des Betreibers zählt.
- Zeilenzahlen sind Schätzungen des Servers (`TABLE_ROWS`, `reltuples`); auf einer frischen oder nie analysierten
  Datenbank können sie 0 sein → `growth` `unknown`.
- Die Bedarfsrechnung schätzt Platte für Question-Engine-Zeilen und Traces; Engine-Tabellen (local_catquiz_*) sind
  nicht eingerechnet.
- CLARA selbst wurde nicht gelesen (keine CLARA-Läufe ohne Freigabe).

## Raten nur innerhalb eines Serverlaufs (0.7.98, #182 AK05)

Ein Zähler wird nur dann als Differenz zweier Messungen bewertet, wenn beide Messungen vom selben Lauf desselben
Servers stammen (`db_readiness::comparable()`): dieselbe Familie, dieselbe Version und derselbe Startzeitpunkt
(`bootepoch`, auf `EPOCH_TOLERANCE` = 120 s genau). Den Start liefert unter MariaDB/MySQL `Uptime`
(`time − Uptime`), unter PostgreSQL `pg_postmaster_start_time()`; daraus wird unter PostgreSQL auch `uptime`
abgeleitet. Fehlt der Start auf einer Seite, gab es dazwischen einen Neustart (auch wenn der Zähler danach schon über
dem alten Wert liegt, wie am 29.11.2026 auf CLARA) oder eine andere Version, gilt der Zähler als „seit Start“: genannt,
nicht bewertet.

**Zähler-Resets ohne Neustart (0.7.99, Re-Audit 08.12.2026):** Zum selben Serverlauf gehört auch dieselbe Zählerbasis
(`db_readiness::counter_base()`).
- **PostgreSQL:** `stats_reset` von `pg_stat_checkpointer` bzw. `pg_stat_bgwriter`.
- **MariaDB/MySQL:** der Zeitpunkt des letzten `FLUSH STATUS` aus `Uptime_since_flush_status`.
- **Sonst:** der Serverstart.

Ein Reset zwischen zwei Messungen ergibt keine Differenz. Der Wert gilt dann „seit Start“, und als Zeit zählt die seit
dem Reset, nicht die Uptime.

Fällt ein Zähler innerhalb eines Laufs unter den alten Wert, wurde er von Hand zurückgesetzt, ohne dass der Server es
ausweist. Der Befund ist dann `unknown`, weder eine Rate noch ein Wert „seit Start“. Bis 0.7.98 wurde ein solcher Wert
als „seit Start“ gezählt.

Test: `db_readiness_test::test_a_counter_reset_is_no_delta`, rot mit 0.7.98.

Neu lesen nur mit Sitzungsschlüssel: Der Link „Erneut lesen“ auf der Einstellungsseite trägt `sesskey`; ohne ihn liefert
`dbrefresh=1` die gespeicherten Werte. Die Befunde sieht nur, wer Experimente ausführen darf
(`local/catquizlab:execute`); Behat: `db_readiness.feature`.
