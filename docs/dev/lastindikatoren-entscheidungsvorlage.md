# Native Lastindikatoren und präventiver Admission-Schutz — Entscheidungsvorlage (#189)

Stand 0.7.99, 08.12.2026. **Diagnostisch, kein neuer Regler.** Die Vorlage beschreibt eine Option. Eingeschaltet wird
nichts, und keine produktive Einstellung ändert sich automatisch. Eine automatische Regelung braucht eine gesonderte
Freigabe (Betreiberpräzisierung 06.12.2026).

## 1. Was gemessen wird (AK01, AK02, AK04)

Die Messung steckt in `classes/local/native_telemetry.php`. Sie liest keine OS-Datei, führt keinen Befehl aus und
braucht keine zusätzliche Bibliothek.

| Indikator | Quelle | Einheit / Bedeutung | Scope | Fehlt / Fehler |
|---|---|---|---|---|
| Load average 1/5/15 min | `sys_getloadavg()` | lauffähige Prozesse, **keine** CPU-Prozent | unbekannt (Host oder Container, wie die Plattform zählt) | `unsupported` (z. B. Windows), `error` bei `false`, negativen oder nicht endlichen Werten; nie 0 |
| PHP-CPU-Zeit | `getrusage()`, Differenz innerhalb eines Requests oder Tasks | ms User und System dieses PHP-Prozesses | dieser Prozess | `unsupported`, `error`; geht der Zähler zurück: `reset` statt negativer Werte oder 0 |
| Wall-Zeit | `hrtime(true)` monoton | ms Wanduhr, nicht CPU- und nicht DB-Zeit | dieser Request | `unknown` |
| PHP-Speicher | `memory_get_usage(true)`, `memory_get_peak_usage(true)` | Bytes, die PHP vom System genommen hat | `php-process`: **nicht** Host-RAM, nicht RSS | `null` |
| DB dieses Requests | Moodle-DML `perf_get_queries/reads/writes/queries_time` | Anzahl; Sekunden Wanduhr der Queries, nicht DB-CPU | dieser Request | `unsupported`, `error` |
| DB-Verbindungen | DB-Check #182 (`db_readiness::facts()`, eigener TTL) | offene Verbindungen aller Clients und `max_connections` | `local`/`remote` laut `$CFG->dbhost`; andere Webserver sieht diese Messung nicht | `unknown`, `error` |

Erhoben wird zentral, höchstens alle 60 s (`native_telemetry::TTL`), und nur von einem Leser (`get_lock(…, 0)`). Wer
das Lock nicht bekommt, wartet nicht und erhält den letzten Stand mit Alter (`age`), Messzeit (`measured`) und Quelle
(`source`). Es gibt keinen Poll je Worker, keine Messung je Antwort oder Heartbeat, keine History und keinen Vollscan.
Gespeichert wird ein einziger Konfigurationswert `nativetelemetry` ohne Zugangsdaten und ohne Personen. Guard und Claim
lesen ihn nicht. Fehlt die Telemetrie, wirkt die bestehende Schutzlogik unverändert.

Eine CPU-Anzahl wird weder ermittelt noch konfiguriert noch angenommen. Der Load wird nie normiert und ist nie allein
Grundlage einer Entscheidung.

## 2. Zählweise des Load-Guards (AK03)

Der Guard (`worker_capacity::evaluate()`) zählt **Ereignisse** der Historie im Fenster:

- `failures` sind die Kapazitätsereignisse, also `failed` und `recovered` mit einer Ursache aus `CAPACITY_CAUSES`.
- `executions` sind die beendeten Einträge, also `collected` und `failed`.
- Der Anteil ist `failures / (executions + failures)`.

Diese Semantik bleibt. Die Schwellen sind unverändert. `classes/local/guard_metrics.php` stellt sie beschriftet neben die
Ausführungssicht:

| Größe | Ereignisse (Guard) | Ausführungen (Vergleich) |
|---|---|---|
| Kapazitätsprobleme | jedes `failed`/`recovered`-Ereignis | jede Ausführung (Sitting, Versuch, Ausführungs-ID) einmal |
| `failed` mit Kapazitätsursache | im Zähler **und** im Nenner | einmal |
| mehrere `recovered` einer Ausführung | mehrfach | einmal (`recoveredonly`, wenn sie nicht scheiterte) |
| Anteil | `F / (E + F)` | Ausführungen mit Problem / beendete oder betroffene Ausführungen |

**Folgen:**
- Bei 8 gesammelten und 2 gescheiterten Ausführungen zeigt der Guard 2/12 = 17 %. Je Ausführung sind es 2/10 = 20 %.
- Drei `recovered` einer am Ende gesammelten Ausführung zählen beim Guard dreimal, in der Ausführungssicht einmal.

Der Guard ist bei überlappenden Mengen also **etwas zurückhaltender**: Ein gescheitertes Ereignis vergrößert auch den
Nenner. Bei wiederholten Wiederherstellungen ist er **empfindlicher**: Er zählt Ereignisse, nicht Ausführungen. Beides
ist jetzt sichtbar und wird nicht als zwei unabhängige Stichproben ausgegeben.

**Nicht gezählt, aber ausgewiesen:**
- `open`: Sittings im Spiel ohne irgendein Ereignis im Fenster, auch stundenlang offene.
- `small`: weniger beendete Ausführungen als `loadguard_minfailures`, also ein kleiner Nenner. Bei 1/1 unter dem Minimum
  löst der Guard schon wegen `minfailures` nicht aus.
- `answers`: eindeutige persistierte Antworten stehen nicht in der Historie des Labs. Sie bleiben `unknown` und werden
  nicht geschätzt.

**Reset und Retry:** Ein Reset legt eine neue Ausführung an, mit neuer Ausführungs-ID und eigener Zählung. Eine
Freigabe durch eine Person verschiebt den Fensteranfang (`since`), wie bisher.

## 3. Option: präventiver Admission-Schutz (AK05)

Diese Stufe wäre getrennt vom harten Safety-Cap (Betreiberlimit, `worker_capacity::cap`) und vom reaktiven Guard. Sie
wirkt nur **unterhalb** des Betreiberlimits und hebt es nie an.

**Signale gemeinsam, in Zeitfenstern und vergleichbaren Gruppen** (Endpoint, Strategie, Itemposition):
- nachhaltiger Durchsatz eindeutiger persistierter Antworten. Voraussetzung ist eine Zählung je Antwort, die heute nicht
  in der Lab-Historie steht (siehe §2). Ohne sie gibt es keine Freigabe.
- Request-Latenz (p50/p95) und Fehlerrate je Gruppe
- PHP-CPU-Zeit und DB-Zeit je Request (nur als Kosten, nicht als Auslastung)
- optional Load und DB-Verbindungen, nur als Rohwerte mit Scope

**Regeln, falls freigegeben:**
1. **Kein Hochregeln aus CPU-Zeit, Wall-Zeit oder Roh-Load allein.** Mehr Slots gibt es nur, wenn der Durchsatz
   eindeutiger Antworten im Fenster steigt und Latenz und Fehlerrate stabil bleiben.
2. **Hysterese und konservativer Ramp-up:** +1 Slot je stabilem Fenster (z. B. 10 min). Zurück auf den vorigen Stand,
   sobald p95 oder Fehlerrate eine Schwelle reißen. Eine erneute Erhöhung gibt es frühestens nach zwei stabilen Fenstern.
3. **Keine Unterbrechung laufender Sittings.** Eine Senkung wirkt nur auf neue Claims, wie der Guard heute.
4. **Kein Churn:** höchstens eine Änderung je Fenster.
5. **Fehlende oder veraltete Daten** (`age` > 2×TTL, `unknown`, `unsupported`, `error`) **frieren den Stand ein oder
   senken ihn**. Sie geben nie frei.
6. **Kapazitätswechsel ohne CPU-Anzahl:** Ein Sprung im Verhältnis von Durchsatz zu Latenz bei gleicher Workload-Gruppe
   ist eine *mögliche* Folge geänderter Zuteilung oder Konkurrenz, keine Diagnose. Danach gilt die Baseline als
   verworfen und wird neu gebildet, nicht fortgeschrieben. Dasselbe gilt bei einem Wechsel der Workload, etwa Strategie,
   Poolgröße oder Länge.
7. **Kein künstlicher Last- oder Sättigungstest im Produktivbetrieb.** Die Baselines entstehen aus dem laufenden
   Betrieb.
8. **Keine automatische Änderung der produktiven Konfiguration.** Vorschläge erscheinen in der Betriebsansicht, und
   eine Person entscheidet.

**Grenzen ohne PSI und ohne Host-CPU- und RAM-Messung:**
- CPU-Sättigung, Steal-Zeit, Speicherdruck und I/O-Wartezeit des Hosts sind nicht direkt sichtbar.
- Sichtbar ist nur ihre Wirkung auf Latenz, Fehler und Durchsatz der Anwendung.
- Der Load ist ohne CPU-Anzahl und Scope nicht als Auslastung lesbar.
- Ein zweiter Webserver oder andere DB-Clients sind in den Request-Messungen nicht enthalten. Die DB-Verbindungen
  zählen sie mit.

## 4. Empfehlung

Die Indikatoren sollen zunächst **nur angezeigt** werden. So ist es in 0.7.99 umgesetzt. Das ergänzt die beschriftete
Guard-Zählung. Ob die Stufe aus §3 aktiviert wird, entscheidet der Betreiber nach der Experimentkampagne anhand der dort
erhobenen Request-Daten (D1/D2). Voraussetzung ist eine Zählung eindeutiger persistierter Antworten je Fenster.

## 5. Nachweise

- `tests/native_telemetry_test.php` (DoD01):
  - vorhanden und fehlend, Windows-Fixture
  - Fehlerwerte
  - Kapazität sinkt oder steigt ohne CPU-Anzahl
  - CPU-Zeit-Differenz und Reset
  - PHP-Speicher im Unterschied zu Host-RAM
  - Moodle-DML-Zähler
  - TTL, Single Flight, Lock nicht erhalten
- `tests/guard_metrics_test.php` (DoD02):
  - 8/2
  - mehrere `recovered` je Ausführung
  - `failed` in beiden Mengen
  - lange offene Sittings
  - 1/1 unter `minfailures`
  - gleitendes Fenster
  - Guard-Entscheidung unverändert

## 6. Oberfläche und Vertrag (Re-Audit 16.12.2026, #189 DoD03)

- Englische Fassung des Vertrags: `load-guard-contract.en.md`.
- `tests/behat/operations_ui.feature`: der Schutz für eine Person, die ausführen darf — native Indikatoren mit
  Datenbank, PHP-Kosten und dem Diagnose-Satz — mit den Barrierefreiheitsregeln (axe, WCAG 2.1 AA); für eine Person
  ohne Ausführungsrecht weder native Angaben noch Freigabeformular; dasselbe auf Deutsch. Der axe-Lauf fand zwei zu
  kleine Ziele (die Zusammenfassungen „Kapazität“ und „Lastschutz“, 19 px übereinander); sie haben jetzt 24 px
  (`styles.css`, WCAG 2.5.8).
