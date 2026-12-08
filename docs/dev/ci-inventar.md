# CI-Inventar, Pflicht und Abbestellungen (#188)

Stand: 0.7.98 (2026120502). Dieses Dokument gehört zu #188 AK01/AK06 und DoD01. Es führt jeden Job und Teiltest mit
seinem Issue, seinem Zweck, seiner Frequenz, seiner gemessenen Laufzeit und dem vorhandenen Nachweis auf. Es zeigt auch,
was seit 0.7.98 nicht mehr automatisch läuft und warum.

Die Laufzeiten stammen aus den vorhandenen GitHub-Logs. Gemessen ist jeweils die Zeit von der ersten bis zur letzten
Zeitmarke eines Job-Logs. Die Rohdaten liegen im Nachweis-ZIP unter `188-laufzeiten-aus-ci-logs.txt`. Einen neuen
Messlauf gab es dafür nicht. Die Runs sind:

| Run | Inhalt | Jobs | Runner-Zeit |
|---|---|---|---|
| Acceptance 128446668069 (0.7.96) | alle Kampagnen auf Push | 40 | 90 261 s = 25,1 h |
| Acceptance 121884525226 (0.7.9x) | alle Kampagnen auf Push | 27 | 37 998 s = 10,6 h |
| Interface 128446668045 (0.7.96) | 3 Stacks + NVDA ×3 + VoiceOver | 7 | 8 517 s = 2,4 h, davon Reader 2 221 s |
| Interface 118873379866 | 3 Stacks + Reader | 7 | 9 856 s = 2,7 h |

Für die Worker-CI gibt es aus Freeze 4 von 0.7.96 drei Release-Beine mit 3 914, 4 275 und 4 920 s (Arbeitsprotokoll
#188). Das lokale Pflicht-Gate dauerte jeweils rund 100 Minuten.

## 1. Vorher/Nachher: Trigger und Jobs

| Workflow / Job | bis 0.7.97 | ab 0.7.98 |
|---|---|---|
| `moodle-release.yml` (Lint, PHPUnit-Matrix, Behat, Upgrade ×2, `ci-complete`) | Push/PR `main` | unverändert. **Neu** im Job `gate-selftest`: die Policy-Tests aus §4 und der Preflight-Smoke. |
| `moodle-ci.yml` | Push/PR andere Zweige | unverändert, ebenfalls mit den neuen `gate-selftest`-Schritten |
| `worker-e2e.yml` `toolchain` (Node-Tests inkl. `CATQUIZLAB_LONG_RUN=1`) | jeder Push/PR | unverändert |
| `worker-e2e.yml` `e2e` | 3 Stacks × release/candidate = 6 Beine, Push/PR `main` | Release-Beine immer. Candidate-Beine laufen nur, wenn die Branch-Heads ihrer Linie von den Release-Pins abweichen (Job `engine-sets`, §3); ein ausgelassenes Bein heißt „identical“, nicht PASS. Ein Lauf auf `main` wird vom nächsten Push nicht abgebrochen. |
| ↳ Schritt „Issue 100 — 300 Sittings“ | in jedem E2E-Bein, etwa 55 min | **nur von Hand** (`historical: true`) |
| ↳ Schritt „Issue 163 — Rückstau 20×2000, 11/25 Claimer“ | in jedem E2E-Bein | Regression klein: 4×200 Sittings, 4 Claimer, dieselben Zusicherungen. Die historische Messung läuft **nur von Hand**. |
| `ui-e2e.yml` `ui-e2e` (3 Stacks, alle Playwright-Specs inklusive Tastatur, Fokus und Name/Rolle/Wert) | Push/PR `main` | unverändert, dazu ein Preflight. Ein Lauf auf `main` wird nicht abgebrochen. |
| `ui-e2e.yml` `screen-reader` (NVDA ×3), `screen-reader-voiceover` | nach **jedem** UI-Lauf | **nur von Hand**: `screenreader` = nvda / voiceover / both (Default `none`) und `reader_stack` (Default `legacy`) |
| `acceptance.yml` (alle Kampagnen) | jeder Push/PR auf `main`, `cancel-in-progress` | **nur `workflow_dispatch`**, eine Kampagne je Lauf (§2), kein „alles“. Der Default `release-report` misst nichts. Gruppe je Kampagne, nie im Lauf abgebrochen. |
| `acceptance.yml` `manifest` | wartete je Workflow bis 90 min, `worker-admission` fehlte in `needs`, zählte nur Manifeste | Release-Bericht: Zelle für Zelle, fail closed (§4); er wartet auf nichts und berücksichtigt Push-, PR- und Dispatch-Läufe. |

Die Pflicht-Checknamen des Branch-Schutzes bleiben unverändert: „CI complete (release)“,
„Interface end-to-end (legacy|moodle5|moodle53, release engine set)“ und
„Worker end-to-end (legacy|moodle5, release engine set)“. An den GitHub-Einstellungen wurde nichts geändert.

## 2. Inventar der Abnahmekampagnen (`acceptance.yml`, nur von Hand)

| Kampagne (Dispatch-Wert) | Jobs | Issue / Kriterium | Zweck | Laufzeit je Zelle (Log) | Stand / Nachweis |
|---|---|---|---|---|---|
| `scheduler` | scheduler ×4 | #163 DoD03/06/08 | 11/25 echte Worker, Rückstau, 30 min Polling | 605–837 s | abgenommen, **abbestellt**. FIFO, Claim und Lease bleiben in PHPUnit (`claim_order_test`, `worker_admission_test`) und im E2E-Schritt (4 Claimer). |
| `load` | load ×4 | #110 DoD-LOG | 1/5/12/25/50 Worker × Modus | 579–5 282 s | geschlossen, **abbestellt** |
| `long-run-2500` | ×2 Linien | #172 DoD02/03 | eine Sitzung mit 2502 Items | 2 690–3 766 s | Nachweis aus 0.7.96 liegt vor (beide Linien PASS); Abschluss des Issues ausstehend, kein Neustart |
| `long-run-twenty` | Segment 1–3 ×2 | #172 DoD02/03 | 20 × 2502 gleichzeitig | Segment 1: 13 307 s | laufender Nachweis, **nicht neu bestellt** |
| `long-run-retry` | ×2 | #173/#176 | Retry über 1000 Antworten | 3 481–4 040 s | 0.7.96-Nachweis f5 beide Linien PASS; >1000er-Wiederholung **abbestellt** |
| `worker-admission` | ×2 | #184 AK03/DoD01 | Zulassung mit echten Workern | 809–911 s | abgenommen (je Linie 4 Worker); **abbestellt**. Neue Generationen-Barriere: PHPUnit/Node (§5) |
| `long-run-paired` | ×2 | #174 AK04/10, DoD02/06 | gepaarter Vergleich, 6 Strategien | 2 022–2 623 s | 18/18 je Linie, **abbestellt** |
| `long-run-failure` | ×2 | #175 DoD02 | 20 Fault-Sittings | 1 326–1 360 s | **abbestellt**; kurze #187-Regression in `start_resume_contract.test.js` |
| `readiness-adapters` | ×1 | #182 AK01/02/03/07, DoD01 | 5 DB-Adapter | 339 s | 5/5, **abbestellt**; Adaptertests bleiben in PHPUnit |
| `setup-recovery` | ×2 | #186 AK04, DoD01/03 | 6 Runs × 111 Skalen/2500 Items | 5 144–5 395 s | Teilbeleg akzeptiert, **abbestellt** |
| `trace` | ×2 | #164 DoD01/02 | 2×2 warm/kalt | 1 522–2 110 s | geschlossen, **abbestellt** |
| `engine-session` | ×6 | #136/#137 | Sitzungen, Caches | 932–1 343 s | geschlossen, **abbestellt** |
| `engine-migration` | ×3 | #136 AK7 | Versuche über das Engine-Upgrade | 305–779 s | geschlossen, **abbestellt**; Upgrade bleibt in der Release-CI |
| `engine-bench` | ×4 | #136 DoD3 | Kosten nach Länge/Pool | 1 210–1 965 s | geschlossen, **abbestellt** |
| `clara-bench` | Bench ×2 + Report | #110, #170 | CLARA-ähnlich vorher/nachher | 654–3 396 s | geschlossen; der #170-Referenzdatensatz bleibt Gate-Selbsttest (`gate-selftest`) |

## 3. Abbestellt (AK06)

Die folgenden Nachweise laufen weder automatisch noch in der lokalen Arbeitsliste. Sie bleiben im Workflow
reproduzierbar und werden nur auf neuen sachlichen Auftrag ausgeführt.

- #110: historische CLARA- und Lastmatrix (`load`, `clara-bench`).
- #163: 11/25-Last- und 30-min-Monitoringkampagne (`scheduler`) sowie Rückstau 20×2000 im Worker-E2E (`historical`).
- #164: 2×2-Trace-Benchmark warm/kalt (`trace`).
- #136: historischer #146-Vorher/Nachher-Vergleich und 512M-Messvergleich (`engine-bench`, `engine-session`,
  `engine-migration`).
- #170: der alte Referenzdatensatz wird nicht neu erzeugt. Er bleibt Fixture des Gate-Selbsttests.
- #174: gepaarter Vergleich 18/18 (`long-run-paired`).
- #175: 20-Fault-Messung (`long-run-failure`).
- #173/#176: >1000er-Fault- und Retry-Einmalreihe (`long-run-retry`).
- #182: 5-Adapter-Messung (`readiness-adapters`).
- #186: Materialisierungs-A/B und False-Complete-RED (`setup-recovery`).
- #178: historische Inventuren und 100er-Testclock als Einmalpaket.
- #100: 300-Sitting-Last im Worker-E2E (`historical`).
- NVDA und VoiceOver: nur von Hand (`screenreader`).

Ausgenommen sind die gezielten neuen Nachweise offener Kriterien. Die bereits laufenden #172-, D1- und D2-Messungen
werden nicht neu bestellt und nicht dupliziert.

## 4. Der Release-Bericht und seine Policy (AK05)

`acceptance.yml` → `manifest`, gestartet mit `campaign=release-report`. Optional lassen sich mit `release_runs` die
Run-IDs angeben. Das Skript `.github/scripts/release_policy.py` bewertet anhand von `.github/release-policy.json` jede
Zelle:

- **Pflichtzellen**: alle Jobs von `moodle-release.yml`, `worker-e2e.yml` (`toolchain` und Release-Beine von `e2e`)
  und `ui-e2e.yml` (`ui-e2e`). Eine Zelle zählt nur bei `success` und nur, wenn sie ihr Manifest dieses Commits mit
  den Release-Pins hinterlassen hat.
- Fehlt eine Zelle, ist sie rot, übersprungen, abgebrochen oder in ein Timeout gelaufen, gilt sie als **nicht
  bestanden**. Ein Manifest eines roten Jobs macht ihn nicht grün.
- **NOT_REQUESTED**: eine nicht angeforderte Kampagne und ein nicht angeforderter Screenreader. Beides ist nie PASS.
- **WARN**: ein rotes Candidate-Bein. Es wird gemeldet, blockiert aber nicht.
- Zellen werden über das ganze Namensmuster des Jobs zugeordnet, nicht über ein Präfix.
- Der Bericht wartet auf nichts. Fehlt ein abgeschlossener Lauf auf dem Commit, gilt er als MISSING.

## 5. Ressourcen (AK04)

- `.github/scripts/preflight.sh` am Anfang jedes E2E-Beins prüft cgroup-/verfügbaren Speicher, CPUs, Platz und Inodes
  sowie den Datenbankclient. Ist etwas zu knapp, endet der Job sofort mit Code 70 bis 75 und schreibt vorher den Bericht.
  Er wird nicht blind wiederholt.
- `.github/scripts/owned-cleanup.sh` und `own-process.sh` beenden nur Prozesse, die der Job selbst gestartet hat, und
  prüfen dabei PID und Startzeit. Belege werden vor dem Aufräumen gesichert. Fremde Prozesse werden nicht angefasst.
- Der Worker startet seinen Browser erst, wenn er einen Job erhalten hat (#184). Ein abgewiesener oder wartender
  Worker belegt also keinen Browser.

## 6. Nachweise der Prozessänderung (DoD02/DoD03)

- `test_release_policy.py`, 25 Fälle, läuft in `gate-selftest`. Geprüft wird die Policy mit vollständigen, fehlenden,
  roten, übersprungenen und optional nicht gestarteten Jobs, mit fremdem Commit, Pin-Wechsel und Namenskollision.
  Geprüft werden auch die Trigger mit synthetischen Push-, PR-, Default-Dispatch-, Kampagnen- und Reader-Dispatch-
  Ereignissen, Concurrency und die historischen Schritte. Dazu kommen die Candidate-Dedup-Fälle identisch,
  abweichend und unlesbar.
- `test_preflight.sh`: Preflight und Cleanup mit simuliertem ENOSPC, OOM, Inode- und CPU-Mangel und fehlendem Browser,
  eigener gegen fremden Prozess und gesicherte Belege.
- Ein echter mehrstündiger Benchmark oder ein NVDA-/VoiceOver-Volltest ist für diese Triggeränderung nicht nötig und
  wurde nicht gefahren.
