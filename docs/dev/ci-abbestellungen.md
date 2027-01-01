# Abbestellte Tests und Nachweislieferungen in der CI (#188, Auftrag vom 08.12.2026, §5)

Stand: 0.7.99. Diese Liste setzt §5 des Nacharbeitsauftrags in der CI um. Ein akzeptierter Einmalnachweis wird nicht
erneut ausgeführt und nicht erneut als eigenes Paket geliefert. Die wiederkehrende funktionale QS bleibt in Entwicklung
und CI. Die Workflows halten jede abbestellte Messung reproduzierbar. Sie startet aber weder auf Push noch auf PR noch
nach Zeitplan, sondern nur nach einem neuen sachlichen Auftrag von Hand. Die Liste gilt auch für Ergebnisse, die im
0.7.98-Paket erneut enthalten waren, und für bereits geschlossene Issues.

Ob ein Nachweis noch gefordert ist, steht im Auftrag. Wie die CI ihn ausschließt und was als Regression bleibt, steht
hier. Laufzeiten und Pflichtzellen: `ci-inventar.md`.

| Issue / Kriterium | Vorhandener Beleg | In der CI abbestellt | Wie ausgeschlossen | Was weiterläuft |
|---|---|---|---|---|
| #110 historische CLARA-/Lastmatrix | frühere Abnahme, 0.7.97 Acceptance, `188-laufzeiten-aus-ci-logs.txt` | Kampagnen `load`, `clara-bench` | `acceptance.yml` nur `workflow_dispatch`, je Kampagne eine Auswahl, Default `release-report` | Worker-E2E: lange Sitzung (120 Fragen), verlorene Antworten (#134/#155/#110), AK 6 (512M, keine 5xx) |
| #163 11/25er- und 30-min-Messung | dto. | Kampagne `scheduler`; Worker-E2E-Schritt „historical backlog measurement, 11 and 25 claimers“ | Kampagne wie oben; der Schritt nur bei `workflow_dispatch` mit `historical` | Worker-E2E: Claim-Reihenfolge mit 4 Claimern, zwei Experimente mit echten Workern; PHPUnit `claim_order_test`, `worker_admission_test` |
| #164 2×2-Trace warm/kalt | dto. | Kampagne `trace` | wie oben | Trace-Regressionen in PHPUnit und UI (`trace_progress.spec.js`) |
| #136 #146 vorher/nachher, 512M-Messvergleich | frühere Belege, 0.7.97 Logs | Kampagnen `engine-bench`, `engine-session`, `engine-migration` | wie oben | Release-CI: Upgrade (6 Zellen), Moodle 5.2 → 5.3 in place; UI `engine_session.spec.js`, `engine_migration.spec.js` |
| #170 Referenzdatensatz | dto. | Neuerzeugung des Referenzpakets | – (es gibt keinen Job, der ihn erzeugt) | Gate-Selbsttest `Issue 170 — benchmark gate` in der Release-CI (Pflicht) |
| #100 historische 300-Sitting-Last | frühere Abnahme, opt-in-Schritt | Worker-E2E-Schritt „Issue 100 — load test, 300 sittings“ | nur `workflow_dispatch` mit `historical` | kleine funktionale Regressionen im Worker-E2E |
| #174 Paired 18/18 | akzeptierte Artefakte; 0.7.97 beide Linien grün | Kampagne `long-run-paired` | Kampagne | Golden und Node-Tests im `toolchain`-Job |
| #175 20-Fault | frühere Belege; 0.7.97 beide grün | Kampagne `long-run-failure` | Kampagne | kleine Fehlerregression (`start_resume_contract.test.js`, Worker-E2E #187) |
| #173/#176 >1000 Fault/Retry | vorheriger Langlauf, 0.7.97 Jobs | Kampagne `long-run-retry` | Kampagne | Worker-E2E „Issues 141/142/160/180 … resumed after a retry“; #176 DoD04 nur gezieltes Interleaving |
| #173 DoD05 Upgrade/Recovery | `173-dod05-upgrade-405-pgsql-vorlauf.txt`, `upgrade-matrix-ergebnisse.txt` 8/8 | separate Upgrade- und Run-103/120-Lieferung | kein eigener Job | Release-CI „Upgrade 0.7.60 → this commit“ (6 Zellen, Run 103/120) und `upgrade-moodle` (Pflicht) |
| #161 DoD3 Callbackfehler/Retry | `green-161.txt`, PHPUnit-Gate, `engine_footprint_test.php` | separate Einmallieferung | – | PHPUnit; Worker-E2E und UI „deep deletion“ |
| #178 Inventuren / 100er-Testclock; Teilbeleg Barriere/Rollback | frühere Abnahme, `178-r2-e2e-legacy-vorlauf.txt` | alte Kampagne, erneute Lieferung der Teilbelege | – | Worker-E2E „R2-P0-1/P0-2/P1-2 and Issue 178 — … start barrier and a rolled-back start“ |
| #179 DoD03 Timeout-/Recovery-E2E | `179-dod03-e2e-legacy-vorlauf.txt` | separate Wiederholung, Nachweispaket | – | Worker-E2E „Issue 179 — the host's time limit …“ (Pflicht, je Stack) |
| #180 DoD03 realer Resume/ETA | `180-dod03-e2e-legacy-vorlauf.txt` | separate erneute Lieferung | – | Worker-E2E „Issues 141/142/160/180 …“; rote Vorläufe bleiben rot |
| #181 Queryplan-A/B | `181-run-figures-queryplan.txt` | Einmal-A/B-Messung | – | Querybudget-Regression in PHPUnit |
| #181 AK07 UI-Fixture | `red/green-181-ak07-ui-seeds-ohne-worker.txt` | separate Paketlieferung | – | UI-E2E (Pflicht) |
| #182 5-Adapter-Messung, AK06 Refresh | frühere Adapter-Belege, `red/green-182-ak06-…`, 56/56 | Kampagne `readiness-adapters`, separate Refresh-Rohbelege | Kampagne | Behat (3 Zellen) und Adapter-Tests in PHPUnit |
| #184 AK03/DoD01 100/400/500-Testclock | frühere Abnahme | Kampagne `worker-admission`, Testclock-Reihen | Kampagne | nur fehlende Guard-/Generations-/real-≤30-Fälle (PHPUnit/Node) |
| #186 Materialisierungs-A/B, False-Complete-RED, 1/6-Teilfixture | akzeptierte Belege, `green-186-ak05.txt` | Kampagne `setup-recovery`, erneute 1/6-Lieferung | Kampagne | UI-Seed „Issue 186 — six runs …“; Null-von-sechs gezielt ergänzen |
| #187 4er-5xx/Resume-Teile | `187-dod02-e2e-legacy-vorlauf.txt` | erneute separate Paketlieferung | – | Worker-E2E „Issue 187 — a server error on an answer is reconciled …“ |
| #188 AK06/DoD01 Zeit-/Inventar-Nachweis | `188-laufzeiten-aus-ci-logs.txt`, `ci-inventar.md` | historische Inventur- und Zeitmessung, Kopie akzeptierter Logs | – | `test_release_policy.py` und `test_preflight.sh` in `gate-selftest` (Pflicht), erweitert um die offenen Fälle (DoD02/03) |
| #172 DoD02 Single 2502 legacy/m53, Segment-1-Rohbelege | 0.7.97 Acceptance 47519877490, Jobs 145673839952/…010/…914/…938 | Kampagne `long-run-2500`, Kopie der Segment-1-Belege | Kampagne | **nicht abbestellt:** der konkret fehlende Rest der 20er-Serie (`long-run-twenty`) auf kompatiblem Stand, gezielt; rote Segmente bleiben rot |
| NVDA und VoiceOver (#122 DoD3) | 0.7.97 Interface 47519877591 | Lauf nach jedem UI-Lauf | nur mit `screenreader` = nvda, voiceover oder both | automatische Tastatur-, Fokus- und Name/Rolle/Wert-Prüfungen der UI-E2E (Pflicht) |

## Was die CI dabei sicherstellt

- Kein Push, kein PR und kein Zeitplan startet eine Messung (`test_no_push_pull_request_or_schedule_starts_a_measurement`).
- Ein Dispatch ohne Auswahl misst nichts (`test_a_plain_dispatch_reports_and_measures_nothing`).
- Jede Kampagne startet genau ihre Jobs (`test_every_campaign_of_the_policy_is_a_choice_and_starts_exactly_its_jobs`).
- Die historischen Schritte laufen nur mit `historical` (`test_historical_load_steps_run_only_when_asked_for`).
- Die Reader laufen nur auf Anforderung (`test_screen_readers_run_only_when_asked_for`).
- Für den Release-Bericht ist eine abbestellte Kampagne NOT_REQUESTED, nie PASS. Ein Manifest einer nicht gewählten
  Kampagne lässt den Bericht scheitern (`test_a_campaigns_manifest_without_a_campaign_fails`).

Neue Nachweise nach einem relevanten Code- oder Pin-Delta werden einzeln begründet und gezielt bestellt. Dafür wird
keine Vollkampagne gestartet.
