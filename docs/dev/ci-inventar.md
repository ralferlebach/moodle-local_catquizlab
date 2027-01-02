# CI-Inventar: Pflichtzellen, Teiltests, Ressourcen und Release-Bericht (#188)

Stand: 0.7.99. Dieses Dokument gehört zu #188 AK01 bis AK05 und DoD01 bis DoD03. Es führt jede Pflichtzelle der drei
Gate-Workflows und ihre Teiltests auf: Issue und Kriterium, Zweck, Frequenz, gemessene Laufzeit, Speicher und
Artefakte, Abhängigkeit und Nachweis. Es beschreibt außerdem den Release-Bericht, die Ressourcen- und
Aufräumregeln und den Branch-Schutz. Die Abbestellungen stehen in `ci-abbestellungen.md`.

## 0. Quellen der Zahlen

Für dieses Inventar wurde kein Messlauf gestartet. Alle Laufzeiten stammen aus vorhandenen Läufen:

| Quelle | Was | Gelesen |
|---|---|---|
| GitHub-Runs von 0.7.98 (`955014a0`): Release-CI 47981998325, Worker-CI 47981998276, Interface 47981998268 | Start und Ende jedes Jobs aus der Jobs-API (`started_at`, `completed_at`) | 08.12.2026, ca. 04:47 UTC. Die Worker-CI lief da noch: legacy-release, moodle53-release und legacy-candidate waren nicht fertig. |
| GitHub-Runs von 0.7.97 (`b5b9846f`): Release-CI 47519877539 (Versuch 2), Worker-CI 47519877541 (Versuch 2), Interface 47519877591, Acceptance 47519877490 | dto. | dto. |
| `188-laufzeiten-aus-ci-logs.txt` (0.7.98-Nachweise) | Abnahme- und Interface-Läufe von 0.7.9x, erste bis letzte Zeitmarke je Job-Log | vorhanden |
| `gate/` von 0.7.98 (lokales Pflicht-Gate) | Schrittzeiten der Worker- und UI-E2E-Beine, PHPUnit-, Behat- und Upgrade-Zeiten lokal | vorhanden |

„CI“ bedeutet in den Tabellen GitHub-Runner, „lokal“ das gespiegelte Gate. Lokale Zeiten sind nicht mit CI-Zeiten
gleichzusetzen.

## 1. Die erwarteten Pflichtzellen

Der Release-Bericht zählt nicht die Jobs, die er findet. Er berechnet die erwarteten Zellen aus den Workflow-Dateien
(Matrix-Regeln von GitHub: Produkt, `exclude`, `include`). Wo die Matrix erst zur Laufzeit entsteht, nimmt er die
Zellen aus `.github/release-policy.json` (§3). Der Test `test_the_static_matrices_have_their_exact_cells` hält die
Zahlen fest. `test_every_manifest_name_of_the_0797_runs_is_an_expected_cell_and_back` und
`test_the_release_check_names_are_kept` gleichen sie mit den Namen der echten 0.7.97-Läufe ab.

### 1.1 Release-CI (`moodle-release.yml`, Push/PR auf `main`): 28 Pflichtzellen (26 bis 0.7.98, +2 statische Analyse #190)

| Job (Checkname) | Zellen | Issue / Kriterium | Zweck | Laufzeit CI 0.7.98 (0.7.97) | Speicher, Artefakte | Abhängigkeit | Nachweis |
|---|---|---|---|---|---|---|---|
| Worker syntax check | 1 | Worker | `node --check` aller Worker-Dateien | 7 s (6 s) | – | – | Job-Log |
| Issue 170 — benchmark gate: negative matrix, reference replay | 1 | #170; #188 DoD02/03 | Benchmark-Gate gegen die Negativmatrix, Replay des Referenzdatensatzes; **#188-Policy-Tests und Preflight-Smoke** | 24 s (12 s) | Artefakt `catquizlab-gate-selftest` (`ci-policy.txt`, `preflight-smoke.txt`), 90 Tage | – | `188-policy-tests.txt`, `188-preflight-smoke.txt` |
| Static analysis (Moodle / PHP) | 2: 4.5/8.2, 5.3/8.3 | #190 AK01–AK04, DoD01/02 | Fixtures, PHPStan 8, Psalm 2, Psalm-Taint, Semgrep; fail closed (`release-gate.md` §8) | noch kein CI-Lauf; lokal: PHPStan ~67 s, Psalm ~60 s, Taint ~100 s, Semgrep ~57 s, Fixtures ~5–6 min, dazu Installation wie Lint (~90 s) | Artefakt `static-analysis-<Moodle>` (Reports, `static-analysis-pins.json`), 90 Tage | – (PHPUnit, Behat, Upgrade warten darauf) | Artefakt |
| Lint / structure (PHP 8.2 \| 8.3) | 2 | Codequalität | moodle-plugin-ci: PHPCS, PHPDoc, Validate, Savepoints, Mustache, Grunt | 93–105 s (88–103 s) | – | – | Job-Log |
| PHPUnit (Moodle / PHP / DB) | 10 (5.3/8.3/pgsql zusätzlich mit der Testabdeckung und der eigenen Site dafür, #190/#205: Artefakt `coverage-php`, [testabdeckung.md](testabdeckung.md)): 4.5 × 8.2/8.3, 5.2 × 8.3, 5.3 × 8.3/8.4, je mariadb/pgsql | alle Issues mit PHPUnit-Fällen; #167 (`release_version_test`) | 1 444 Tests mit Engine und R, `--fail-on-incomplete`, Skip-Liste | 650–1 043 s (672–1 008 s) | Manifest `manifest-release-phpunit-…` mit `phpunit-skips-….json`, 90 Tage | `lint`, `static-analysis` | Job-Log, Manifest |
| Behat (Moodle / PHP / Chrome) | 3: 4.5/8.2, 5.2/8.3, 5.3/8.3 | alle Issues mit Behat-Szenarien (zuletzt #182 AK06) | 56 Szenarien | 293–454 s (419–451 s) | Manifest `manifest-release-behat-…` | `lint`, `static-analysis` | Job-Log, Manifest |
| Upgrade 0.7.60 → this commit (Moodle / DB) | 6: 4.5/5.2/5.3 × mariadb/pgsql | #167, #173 DoD05 | Upgrade vom CLARA-Stand, Run 103/120 nach dem Upgrade | 130–227 s (159–231 s) | – | `lint`, `static-analysis` | Job-Log; lokal `upgrade-matrix-ergebnisse.txt` 8/8 |
| Moodle 5.2 → 5.3 in place, this commit (DB) | 2: mariadb, pgsql | #136 | Kern-Upgrade in derselben Installation | 197–259 s (196–200 s) | – | `lint`, `static-analysis` | Job-Log |
| CI complete (release) | 1 | #188 | rot, sobald ein Job oben nicht `success` ist | 4 s (3 s) | – | alle oben | Job-Log |

Lokal (0.7.98-Gate) dauerten PHPUnit 712–733 s, Behat 192–212 s und Upgrade 355–577 s je Zelle.

### 1.2 Worker-CI (`worker-e2e.yml`, Push/PR auf `main`; `toolchain` auf jedem Push)

| Job (Checkname) | Zellen | Issue / Kriterium | Zweck | Laufzeit CI 0.7.98 (0.7.97) | Speicher, Artefakte | Abhängigkeit | Nachweis |
|---|---|---|---|---|---|---|---|
| Worker toolchain and unit tests | 1 | Worker | Node-Tests, auch die Langlauf-Tests (`CATQUIZLAB_LONG_RUN=1`) | 1 011 s (745 s) | – | – | Job-Log |
| Engine sets of this run | Helfer | #188 AK03 | Release-Beine immer, Candidate-Beine nur bei abweichenden Heads | 8 s | `engine-sets.json` | – | Artefakt |
| Worker end-to-end (Stack, release engine set) | 3 Pflichtzellen: legacy, moodle5, moodle53 | siehe 1.4 | ein Worker gegen echtes Moodle mit gepinnter Engine | moodle5 2 624 s; legacy und moodle53 beim Lesen nicht fertig (3 968–4 698 s) | Preflight ≥ 3 072 MiB, ≥ 6 144 MiB Platte, ≥ 2 CPUs; Webserver `memory_limit` 512M; Evidenz `catquizlab-worker-e2e-…` 14 Tage, Manifest 90 Tage | `toolchain`, `engine-sets` | Manifest, Evidenz; lokal 2 425–3 290 s |
| Worker end-to-end (Stack, candidate engine set) | 0–3, nur bei abweichenden Heads | #136, #188 AK03 | Frühwarnung neuer Engine-Stände | 2 202–2 935 s (3 614–4 304 s) | wie oben | wie oben | WARN, blockiert nicht |

### 1.3 Interface-E2E (`ui-e2e.yml`, Push/PR auf `main`, von Hand)

| Job (Checkname) | Zellen | Issue / Kriterium | Zweck | Laufzeit CI 0.7.98 (0.7.97) | Speicher, Artefakte | Abhängigkeit | Nachweis |
|---|---|---|---|---|---|---|---|
| Interface end-to-end (Stack, release engine set) | 3 Pflichtzellen: legacy, moodle5, moodle53 | siehe 1.5 | alle 32 Playwright-Specs, danach tiefes Löschen (#161) | 1 673–1 932 s (2 218–2 496 s) | Preflight wie oben; Webserver 512M; Evidenz `catquizlab-ui-e2e-…` 14 Tage, Snapshot für die Reader, Manifest 90 Tage | – | Manifest, Evidenz; lokal 88/88 je Stack |
| Screen reader (nvda, Stack) | 0, 1 oder 3, nur auf Anforderung | #122 DoD3 | NVDA unter Windows | 200–227 s (0.7.97) | `catquizlab-screenreader-nvda-…` | `ui-e2e` | NOT_REQUESTED, wenn nicht angefordert |
| Screen reader (voiceover, reader_stack) | 0 oder 1, nur auf Anforderung | #122 DoD3 | VoiceOver unter macOS | 1 157 s (0.7.97), früher 520–1 581 s | `catquizlab-screenreader-voiceover-…` | `ui-e2e` | wie oben |

### 1.4 Teiltests der Worker-E2E-Zelle

Reihenfolge wie im Workflow. Die Grenze ist das `timeout-minutes` des Schritts, „–“ heißt ohne eigene Grenze (die
Job-Grenze von 180 min gilt). Lokale Zeiten aus dem 0.7.98-Gate (legacy/moodle5/moodle53) sind nur für Schritte ab 60 s
angegeben.

| Teiltest (Schritt) | Issue / Kriterium | Grenze | lokal |
|---|---|---|---|
| Resource preflight | #188 AK04 | – | < 1 s |
| Play one attempt through the real UI; Verify the queue reports the attempt as finished | Worker-Grundfall | – | < 60 s |
| Claims are exclusive — eight claimers at once | Claim-Exklusivität | 10 | < 60 s |
| R2-P0-1/P0-2/P1-2 and Issue 178 — binding, claims, hygiene, start barrier, rolled-back start | #178 | 10 | < 60 s |
| Issue 163 — claims follow the execution line, under a backlog, four claimers | #163 (kleine Regression) | 15 | < 60 s |
| Issue 163 — historical backlog measurement, 11 and 25 claimers | #163, **nur von Hand** | 15 | – |
| Issue 163 — two experiments, real workers, the holder first | #163 | 20 | 73–93 s |
| Play one experiment per strategy, definition to results | Strategien | – | 116–117 s |
| Issue 138 — collection under concurrency, a late trace, a reader | #138 | 15 | 127–148 s |
| Issue 161 — deep deletion against the real engine | #161 | 10 | < 60 s |
| Issue 151 — one start, then nobody until finished | #151 | 40 | 619–1 206 s |
| Issues 165/166 — stopped while played, resumed, finished by cron | #165/#166 | 40 | 192–227 s |
| Issue 110 — one long attempt, 120 questions | #110 (funktional) | 15 | bis 63 s |
| Issues 141/142/160/180 — two strategies in parallel, long classic sittings resumed after a retry | #141/#142/#160/#180 | 30 | 245–716 s |
| AK 6 — one long ALLSUBS sitting at the production memory limit | AK 6 (512M) | 25 | < 60 s |
| Issues 134/155/110 — lost response, lost request, response too late | #134/#155/#110 | 18 | 159–168 s |
| Issue 187 — a server error on an answer is reconciled | #187 | 22 | 228–239 s |
| Issue 179 — the host's time limit closes an attempt; recovery plays a new generation | #179 | 25 | 186–459 s |
| Issue 100 — load test, 300 sittings | #100, **nur von Hand** | 90 | – |
| Issue 102 / Issue 104 — ability range, effective parameters | #102, #104 | – | < 60 s |
| Issue 149 — no secret in any log; AK 6 — no 5xx, no fatal, PHP peak | #149, AK 6 | – | < 60 s |
| **Neu:** Issue 188 — stall watch; process and lock dump of a failed or hanging step; owned cleanup | #188 AK04 | – | Sekunden |

### 1.5 Teiltests der Interface-E2E-Zelle

Ein Schritt („Play one experiment through the interface“, jetzt mit 100 min Grenze) führt alle 32 Specs aus
`tests/playwright/` aus: `a11y`, `chart_layout`, `deep_delete`, `downloads`, `engine_migration`, `engine_session`,
`experiment`, `experiment_form`, `experiments_continue`, `experiments_resume`, `filters`, `library`, `logs`, `logs_ux`,
`mode_single_subscale`, `names_order`, `order_keyboard`, `plot_semantics`, `plots`, `progress_overview`,
`progress_rows`, `progress_time`, `recovery`, `restart_changed`, `results_scope`, `results_ux`, `screenreader_snapshot`,
`statistics`, `status_bar`, `stopped_runs`, `sweep_levels`, `trace_progress`. Mit `CATQUIZLAB_E2E_STRICT=1` scheitert
ein fehlendes Fixture, statt übersprungen zu werden (`release-gate.md` §3). Davor legen Seed-Schritte die Fixtures an
(#98, #105, #121, #132, #165, #186). Danach folgen das tiefe Löschen (#161, 15 min Grenze) und die Serverzahlen
(`request_report.php`, AK 6).

## 2. Abnahmekampagnen (`acceptance.yml`, nur von Hand)

Seit 0.7.98 nur `workflow_dispatch`, eine Kampagne je Lauf. Es gibt kein „alles“. Der Default `release-report` misst
nichts. Je Kampagne gibt es eine Concurrency-Gruppe, die nie im Lauf abgebrochen wird. Die Laufzeiten stammen aus
`188-laufzeiten-aus-ci-logs.txt`, sofern nicht anders vermerkt.

| Kampagne (Dispatch-Wert) | erwartete Zellen | Issue / Kriterium | Zweck | Laufzeit je Zelle | Stand |
|---|---|---|---|---|---|
| `scheduler` | 4 (db × 11/25 Worker) | #163 DoD03/06/08 | 11/25 echte Worker, Rückstau, 30 min Polling | 605–837 s | abbestellt |
| `load` | 4 Modi | #110 DoD-LOG | 1/5/12/25/50 Worker | 579–5 282 s | abbestellt |
| `long-run-2500` | 1 je Linie (`line`) | #172 DoD02/03 | eine Sitzung mit 2 502 Items | 2 690–3 766 s | Single abbestellt (0.7.97 grün) |
| `long-run-twenty` | 3 Segmente je Linie | #172 DoD02/03 | 20 × 2 502 gleichzeitig | Segment 1: 13 307 s | Rest offen (0.7.97 Segmente 2/3 rot), nur gezielt |
| `long-run-retry` | 1 je Linie | #173/#176 | Retry über 1 000 Antworten | 3 481–4 040 s | abbestellt |
| `worker-admission` | 1 je Linie | #184 AK03/DoD01 | Zulassung mit echten Workern | 809–911 s | abbestellt |
| `long-run-paired` | 1 je Linie | #174 | gepaarter Vergleich | 2 022–2 623 s | abbestellt |
| `long-run-failure` | 1 je Linie | #175 DoD02 | 20 Fault-Sittings | 1 326–1 360 s | abbestellt |
| `readiness-adapters` | 1 | #182 | 5 DB-Adapter | 339 s | abbestellt |
| `setup-recovery` | 1 je Linie | #186 | 6 Runs × 111 Skalen | 5 144–5 395 s | abbestellt |
| `trace` | 2 (kalt/warm) | #164 | 2×2-Trace | 1 522–2 110 s | abbestellt |
| `engine-session` | 6 (Stack × release/candidate) | #136/#137 | Sitzungen, Caches | 932–1 343 s | abbestellt |
| `engine-migration` | 3 (Engine-Satz im Manifest: `previous`) | #136 AK7 | Versuche über das Engine-Upgrade | 305–779 s | abbestellt |
| `engine-bench` | 4 (Stack × previous/release) | #136 DoD3 | Kosten nach Länge und Pool | 1 210–1 965 s | abbestellt |
| `clara-bench` | 2 (after/before) + Report | #110, #170 | CLARA-ähnlich vorher/nachher | 654–3 396 s | abbestellt; #170-Gate-Selbsttest bleibt |

Die 0.7.97-Kampagnenläufe (Run 47519877490, 46 Jobs) haben jede dieser Zellen mit genau dem Namen und Manifest-Namen,
den der Bericht heute erwartet (Test oben). Der Test `test_every_campaign_of_the_policy_is_a_choice_and_starts_exactly_its_jobs`
belegt mit synthetischen Dispatch-Ereignissen, dass jede Kampagne auswählbar ist und genau ihre Jobs startet (AK02).

## 3. Der Release-Bericht (AK05)

Er wird gestartet mit `acceptance.yml`, `campaign=release-report`. Optionale Eingaben:

- `release_runs`: Run-IDs, z. B. `moodle-release.yml=… worker-e2e.yml=… ui-e2e.yml=…`. Leer bedeutet: der letzte
  abgeschlossene Lauf jedes Workflows auf dem Commit, egal ob Push, PR oder Dispatch.
- `screenreader` und `reader_stack`: so, wie der bewertete `ui-e2e`-Lauf gestartet wurde.
- `line`: für eine Kampagne.

Das Skript ist `.github/scripts/release_policy.py`, die Regeln stehen in `.github/release-policy.json`:

- **Erwartete Zellen** (§1). Laufzeit-Matrizen kommen aus `dynamic`:
  - E2E-Release-Beine: legacy, moodle5 und moodle53 mit `pins=release`.
  - Candidate-Beine: optional, ein rotes Bein ergibt WARN.
  - Linien der Kampagnen: nach `line`.
  - NVDA-Stacks: nach `reader_stack`.

  `requested` macht einen Reader zur Pflicht, wenn er angefordert wurde. `sets` nennt Zellen, deren Manifest einen
  anderen Engine-Satz als `release` tragen muss (`engine-migration`: `previous`). `pins` sind alle sieben Pin-Schlüssel.
- **Je Zelle genau eine Instanz**, mit exakt dem erwarteten Anzeigenamen:
  - keine Instanz: MISSING, auch wenn die anderen Beine grün sind;
  - zwei Instanzen: FAIL;
  - `skipped`: SKIPPED;
  - rot, abgebrochen oder Timeout: FAIL;
  - nicht fertig: MISSING mit dem Grund „not finished“ (es wird nicht gewartet).
- **Je bestandener Zelle mit Manifest genau ein Manifest.** Es muss passen bei: `githubjob`, Run-ID und `job` (der
  gerenderte `JOB_NAME`), Versuch des Jobs (`runattempt`, neu in 0.7.99), Workflow-Name, Plugin-Commit, Moodle-Zweig
  der Zelle und Engine-Satz. Ein Release-Bein muss `local_catquiz` und alle vier Komponenten mit den Pins seiner Linie
  nennen. Ein fehlendes `local_catquiz` oder ein anderer Satz ist FAIL, nicht „nicht prüfbar“. Ein Manifest, das zu
  keiner erwarteten Zelle passt (andere Kampagne, anderer Job, anderer Lauf, Duplikat, unlesbar), ist FAIL.
- **Pins:** keine, nur ein Teil oder ein Wert, der kein 40-stelliger Commit ist: FAIL.
- **Run-Identität** jedes bewerteten Laufs, über die Runs-API gelesen und nicht aus der übergebenen ID angenommen:
  - Workflow-Datei und -Name, Commit, ID und Versuch;
  - jeder Job aus einem Versuch 1 bis N (ein später nachgeholter Job hat einen eigenen Versuch, siehe §4);
  - Status `completed`;
  - Conclusion `success`, oder `failure` nur dann, wenn ausschließlich Candidate-Beine rot sind.

  Eine ID, die keine Zahl ist, wird verworfen. Eine ID, die die API nicht kennt, ergibt FAIL.
- **NOT_REQUESTED** heißt nicht angefordert: eine nicht gewählte Kampagne, ein nicht angeforderter Reader, ein
  Candidate-Bein, das `engine-sets` weggelassen hat. NOT_REQUESTED ist nie PASS. Ein angeforderter und fehlender Reader
  oder Stack ist MISSING.
- **Unbekannte Instanzen** (ein Bein, das keine Zelle erwartet) sind FAIL. Rote Hilfsjobs (`engine-sets`, `select`)
  sind ebenfalls FAIL.
- **Fail closed bis zum Exitstatus:**
  - Ausdrücke im Jobnamen, die das Skript nicht auswerten kann, und unbekannte Eingaben sind Fehler (Exit 2).
  - Der Schritt läuft mit `shell: bash`, `set -o pipefail` und prüft `PIPESTATUS` hinter `tee`.
  - Der Job ist auf 20 min begrenzt, jeder `gh`-Aufruf mit `timeout`.
  - Manifeste werden je Artefakt in ein eigenes Verzeichnis geladen. Zwei Manifeste einer Zelle bleiben deshalb zwei
    Dateien.
- Die **Checknamen** sind unverändert (`test_the_release_check_names_are_kept`, 36 Namen der 0.7.97-Läufe).

**Trockenlauf mit echten Daten** (`188-policy-real-0798.txt`): Bewertet wurden die drei 0.7.98-Läufe mit ihren 19
Manifesten.

- Wie geladen: FAIL, denn den Manifesten von 0.7.98 fehlt `runattempt`.
- Mit dem neuen Feld: 33 Zellen PASS, alle Namen und Manifeste exakt zugeordnet. FAIL bzw. MISSING allein, weil die
  Worker-CI beim Lesen noch lief.

## 4. Ressourcen, Prozessgrenzen, Wiederaufnahme und Belegsicherung (AK04)

### Zeitverluste des 0.7.98-Gates (`gate/UEBERSICHT.md`), ausgewertet, nicht reproduziert

| Verlust | Ursache | Maßnahme |
|---|---|---|
| Worker-E2E legacy zweimal abgebrochen | Platte voll, danach Preflight (6 GiB) | Preflight bricht vor jeder Installation ab, Code 71, Bericht vorher. Jedes Ergebnis wird an `preflight-history.jsonl` angehängt, sodass ein wiederaufgenommener Job den gescheiterten und den bestandenen Versuch zeigt. |
| UI-E2E moodle53 Lauf 1: 88/88 grün, Lauf trotzdem wiederholt | Platte voll beim Kopieren der Nachweise | `evidence-rescue.sh` kopiert Datei für Datei mit Platzprüfung. Was nicht passt, wird mit Größe, SHA-256 und letzten Zeilen in `PENDING.tsv` festgehalten. Der nächste Aufruf kopiert nur das Fehlende. `owned-cleanup.sh` lässt das temporäre Verzeichnis stehen, solange Belege ausstehen (Exit 3). |
| UI-E2E moodle5 Lauf 1, `restart_changed` 29 min | ein synchroner php-CLI-Aufruf kam nicht zurück, Ursache unbekannt | Stall-Wächter in beiden E2E-Workflows (`hang-watch.sh`): CLI-Aufruf über 60 s (Worker-E2E 20 min) oder Webserver-Log still über 120 s (5 min) → einmal `hang-dump.sh`. Erfasst werden Prozesse mit Zustand, Wait-Channel und Syscall, Sockets, `pg_stat_activity`, Blocker sowie Advisory- und nicht gewährte Locks. Bei Fehler, Timeout oder Abbruch folgt ein zweiter Dump vor dem Packen der Evidenz (`hang/` im Evidenz-Artefakt). Der Wächter stoppt nichts und endet von selbst. Bei Wiederauftreten liegt die Diagnose damit vor. Es gibt keinen künstlichen Volltest. |
| Container-Neustart, laufender Job verloren | lokale Umgebung | Job vollständig wiederholt, keine CI-Maßnahme |

### Regeln

- **Preflight** (`preflight.sh`, Exit 70–75) vor jeder Installation in beiden E2E-Workflows. Geprüft werden Speicher
  (cgroup-Limit und verfügbar), CPUs, Platz, Inodes, Browser und Datenbankclient.
  - **Parallele Last:** Mit `--ledger` (`PREFLIGHT_LEDGER`) hält jeder bestandene Job seinen Anspruch unter PID und
    Startzeit fest. Der nächste Job zieht die Ansprüche noch laufender Jobs ab. Ansprüche beendeter Jobs zählen nicht
    und werden entfernt. Die Rechnung ist konservativ: Was ein laufender Job schon belegt, ist zusätzlich im gemessenen
    Wert enthalten.
  - Auf GitHub-Runnern (ein Job je Maschine) ist kein Ledger gesetzt. Gedacht ist es für das lokale Gate und für
    selbst gehostete Runner.
- **Prozessgrenzen:**
  - `own-process.sh` und `owned-cleanup.sh` stoppen nur selbst gestartete Prozesse. Dabei müssen PID, Startzeit und
    Benutzer übereinstimmen. Es gibt kein `pkill -f` und keine Suche nach Namen.
  - Erst kommt TERM, nach 5 s KILL für denselben Prozess.
  - Läuft ein eigener Prozess beim Aufräumen noch (ein hängender Schritt), entsteht vorher ein Dump (`OWNED_HANG_DUMP`).
- **Reihenfolge am Jobende:**
  1. Dump bei Fehler oder Abbruch;
  2. Evidenz packen und hochladen;
  3. Manifest;
  4. Logs bei Fehler;
  5. `Issue 188 — owned cleanup`.
- **Grenzen:**
  - `ui-e2e` hat eine Job-Grenze von 150 min; CI-Jobs dauerten 28–53 min.
  - Der Playwright-Schritt hat 100 min.
  - `e2e` hat 180 min; CI-Beine dauerten bis 82 min (0.7.96: 4 920 s; 0.7.97: bis 4 698 s).
  - Bisher galt die Voreinstellung von 360 min.
- **Wiederaufnahme nach Preflight- oder Artefaktfehler:** „Re-run failed jobs“ startet nur die roten Zellen neu. Jedes
  `upload-artifact` hat jetzt `overwrite: true`.
  - Das Manifest und die Evidenz des Neuversuchs ersetzen die des roten Versuchs. Ohne `overwrite` scheiterte der
    Neuversuch am gleichnamigen Artefakt.
  - Der Bericht erkennt den Versuch je Job: Grüne Jobs behalten Versuch 1, der nachgeholte Job hat Versuch 2 und
    braucht das Manifest von Versuch 2. Ein älteres Manifest derselben Zelle wird nicht gezählt.
  - Eine Vollmatrix ist dafür nicht nötig, und es wird nichts doppelt installiert.
  - Ein Test verlangt, dass jede Manifest-Zelle unter einem eigenen Artefaktnamen hochlädt. Ein Überschreiben kann
    deshalb kein Duplikat verdecken.
- **Unnötige Reinstallationen:** Der Preflight läuft vor Checkout von Moodle, Engine und Installation. Ein Neuversuch
  nach Preflight-Fehler hat noch nichts installiert.
- Der Worker startet seinen Browser erst mit einem Job (#184).

## 5. Pflichtregressionen, Kampagnen und Pin-Freeze (AK02, AK03)

### AK02

- Die drei Gate-Workflows laufen weiter auf Push und PR (`test_the_regular_gate_still_runs_on_push_and_pull_request`).
- Die kleinen funktionalen Regressionen der historischen Kampagnen stehen in den Pflichtzellen (§1.4). Dazu gehören:
  - #163-Claim-Reihenfolge mit 4 Claimern,
  - #178-Barriere und Rollback,
  - #151 und #165/#166 Stopp und Fortsetzen,
  - #179 und #180 Recovery und Resume,
  - #187 5xx-Abgleich,
  - #134/#155 verlorene Antworten,
  - #110 lange Sitzung,
  - Upgrade und Identity (#167, #173 DoD05),
  - Querybudget in PHPUnit.
- Nur die Langmessungen sind abbestellt.
- Die historische 300er-Last (#100) und die Reader bleiben opt-in.
- Jede Kampagne bleibt dispatchbar (§2).
- Die Zuordnung von `worker-unit.txt` (105/106) zu einem finalen Rohbeleg ist nicht Teil dieser CI-Änderung.

### AK03

- **Eine Pin-Freeze je Runde:**
  - `engine-pins.env` ändert nur ein Mensch, in einem Commit.
  - Kein Workflow schreibt eine Pin-Datei, committet oder pusht; `contents: write` hat allein der Job `publish` von
    `release-artefact.yml`, der das GitHub-Release anlegt
    (`test_no_workflow_promotes_pins_or_writes_to_the_repository`).
- **Candidate-Beine:**
  - Sie laufen nur, wenn die Heads ihrer Linie abweichen (`engine-sets.py`, Tests `EngineSets`).
  - Ein Candidate-Bein ist nur Warnung.
  - Das tatsächlich gestartete Bein und die aufgelöste Pin-Konfiguration stehen in `engine-sets.json` und in jedem
    Manifest. Der Bericht gleicht sie Zelle für Zelle mit den Pins ab.
- **Keine erneute Vollmatrix**, wenn sich nur der CHANGELOG ändert oder die Pins unverändert bleiben. Ein
  nachgeholter einzelner Job reicht (§4).

## 6. Branch-Schutz (read-only)

Erster Stand, gelesen am 08.12.2026 um 05:03 UTC (`188-branch-protection.txt`): `main` nicht geschützt, keine
Pflicht-Checks, kein Ruleset.

Seit dem 08.12.2026 ist das Ruleset 29006012 „Protect main“ aktiv (Betreiber; read-only über die öffentliche API
gelesen, `ruleset-29006012-readonly.json`): Ziel der Standardzweig, kein Löschen, kein Force-Push, Änderungen nur per
Pull Request, „Require status checks to pass“ mit „strict“, die Liste der Checks noch leer. Die einzutragenden Namen
stehen in `.github/required-checks.json` und in `release-gate.md` §1; sie einzutragen ist eine Repository-Einstellung
des Betreibers.

Am 02.01.2027 ist die Liste noch leer (#234). Die Befehle zum Eintragen und Prüfen stehen in `release-gate.md` §1.

## 7. Nachweise (DoD01–DoD03)

- **DoD02:** `test_release_policy.py`, 62 Fälle, in `gate-selftest` (Release-CI und `moodle-ci.yml`), Ausgabe
  `188-policy-tests.txt`. Ergänzt sind:
  - Erwartete Zellen: Matrixregeln, 10/2/3/6/2-Zellen, Abgleich mit den 0.7.97-Namen, Laufzeit-Matrizen,
    unbekannte Ausdrücke.
  - Fehlende Beine trotz grüner Beine (Worker moodle53, PHPUnit 5.3/8.4/pgsql, UI moodle5, Lint 8.3), ein ersetztes
    Bein, eine doppelte Zelle, eine nicht fertige Zelle.
  - Manifeste: fehlend, doppelt, eines für die falsche Zelle; falscher Job, `githubjob`, Lauf, Commit, Versuch,
    Workflow oder Moodle-Zweig; unlesbar.
  - Pins: keine, teilweise, kein Commit, falscher Pin, falsches Wunderbyte; Release-Bein ohne `local_catquiz` oder mit
    `candidate`, `heads` oder ohne Satz; Satz `previous` statt `release`.
  - Lauf: anderer Workflow (Pfad, Name), anderer Commit, andere ID, Job aus späterem Versuch, kein Versuch, nicht
    fertig, `cancelled`, `failure`, nicht lesbar; Wiederaufnahme mit Versuch je Job.
  - Angeforderter Reader oder Stack fehlt (nvda moodle53 bei `all`, voiceover, nvda moodle5); unbekannter
    Reader-Wert.
  - Kampagne: falsche Kampagne, falsche Linie, Kampagnen-Manifest ohne Kampagne, unbekannte Kampagne.
  - Pipeline-Exit: Der Schritt aus `acceptance.yml` wird mit `bash -e` und mit `bash -eo pipefail` ausgeführt; der
    alte Schritt ohne pipefail ergab nachweislich Exit 0 bei FAIL.
  - Der Berichtsjob end-to-end mit einem `gh`-Ersatz: übergebene ID eines anderen Workflows, unbekannte und
    unzulässige ID, kein Lauf, Manifest doppelt geladen.
  - Wiederaufnahme: `overwrite` überall, eindeutige Manifest-Artefaktnamen.
  - Kein Workflow schreibt Pins.
- **DoD03:** `test_preflight.sh`, Ausgabe `188-preflight-smoke.txt`.
  - Die bereits grünen Teile aus `gate/github-scripts-tests.txt` (OOM, ENOSPC, Inodes, CPU, Browser, eigener gegen
    fremden Prozess, Belege, Temp-Verzeichnis) laufen unverändert weiter.
  - Neu: parallele Last (Ledger); Wiederaufnahme nach Preflight-Fehler (Historie 71 → 0); Belegrettung bei vollem
    Datenträger (simuliert): ausstehend statt verloren, Prüfsumme, letzte Zeilen, Temp-Verzeichnis bleibt, danach
    Fortsetzung ohne Doppelkopie; Dump eines hängenden eigenen Prozesses vor dem Stopp, auch bei ignoriertem TERM;
    Stall-Wächter auf einen nicht zurückkehrenden CLI-Aufruf, begrenzt.
  - Es gibt keinen künstlichen OOM eines Pflichtgates.
- **DoD01** (abgenommen): `188-laufzeiten-aus-ci-logs.txt` und dieses Inventar.
- **actionlint** 1.7.12 über alle Workflows ohne Befund. shellcheck (`-S warning`) über alle geänderten Skripte ohne
  Befund.
