# Lease, Wiederholung, Circuit Breaker (#133)

## Befund zu Lauf 51

Die Lease einer Testbearbeitung wurde beim Abholen für 300 s gesetzt und nie
verlängert – der Heartbeat (alle 20 s) aktualisierte nur den Worker. Dauerte
eine Bearbeitung unter Last länger, lief die Lease ab, während der Worker noch
antwortete: `reclaim_stale()` stellte sie zurück, die Person wurde wieder
abholbar (die Abholung schließt Personen nur mit *gültiger* Lease aus), und ein
zweiter Worker meldete sich als dieselbe Person im selben Versuch an. Daher die
303 `lease_expired`-Rückstellungen in Lauf 51 und plausibel ein Teil der
404/303-Antwort-POSTs aus #134 (zwei Browser in einem Versuch).

## Jetzt (0.7.38)

| Fall | Verhalten |
|---|---|
| Worker spielt | Jeder Heartbeat mit Bearbeitung verlängert deren Lease – nur, solange dieser Worker sie hält (`attempt_scheduler::renew_lease`). |
| Lease verloren | Der Heartbeat meldet `leaselost`; der Worker antwortet nicht mehr und endet mit `[lease:lost]` (Code `lease_lost`). |
| Lease abgelaufen | Vor dem Zurückstellen fragt der Server die Engine: abgeschlossener Versuch → eingesammelt, nicht neu gespielt; sonst zurückgestellt, mit Worker, Engine-Zustand, beantworteten/gestellten Fragen im Verlauf. |
| Späte Meldung | Meldung eines Workers, der die Bearbeitung nicht mehr hält: als „verspätete Meldung, nicht übernommen“ im Verlauf, Zustand unverändert. Ausnahme: abgeschlossener Engine-Versuch einer wartenden Bearbeitung → als Ergebnis übernommen. |
| Lease-Messung | Jede Meldung trägt `lease.heldseconds` (seit Abholung) und `lease.leftseconds`. |
| Circuit Breaker | Pausiert den Lauf (Status bleibt, nicht `failed`), Grund `circuit_breaker:<Code>` nach dem häufigsten Reason-Code der Serie; Kategorie Kapazität/deterministisch im Lauf-Log. |
| Fortsetzen | Idempotent; mit Readiness-Prüfung des bereitgestellten Tests; fehlgeschlagene Bearbeitungen zurück in die Warteschlange mit je einer Verlaufszeile; Fehlerverlauf bleibt. Gilt für „Fortsetzen“ wie für „Zurücksetzen und weiter“. |
| Anzeige | Warteschlange: abholbar, in Arbeit, gesammelt, endgültig fehlgeschlagen, wiederholbar (wartend), zurückgehalten – mit Grund je Lauf. Seit 0.7.64 auch „nicht abholbar, weil der Lauf keine Arbeit ausgibt“ mit Zustand und Fehlergrund je Lauf. Laufstatus „Pausiert durch den Circuit Breaker: <Grund>“, „Beendet, N endgültig fehlgeschlagen“. |
| Audit | Pause/Fortsetzen als `run_autopaused`/`run_resumed` mit Grund, Zählern, Auslöser im Lauf-Log; Statuswechsel wie bisher; Bearbeitungsverlauf append-only. |

## Migration

Upgrade 2026101301: Läufe im Status `failed`, deren letzter Statuswechsel
`circuit_breaker_tripped` war, gehen in ihren vorherigen Status zurück
(bereit/laufend) und werden pausiert, mit dem Grund, den der Breaker heute
nennen würde (`circuit_breaker::migrate_failed_held`). Gelöscht oder
zurückgesetzt wird nichts; fehlgeschlagene Bearbeitungen bleiben es bis zum
Fortsetzen.

## Tests

`tests/run_recovery_test.php`: Lauf 51 als Regression (210 wartend + 40
fehlgeschlagen, als `failed` gehalten → migriert, pausiert, fortgesetzt, Verlauf
erhalten, zweites Fortsetzen ohne Wirkung), Pause nach Ursache,
Lease-Verlängerung und -Verlust über den Heartbeat, Rückstellung mit
Serverzustand, späte Meldung. `tests/external_test.php`: zehn Fehlschläge über
`job_complete` pausieren den Lauf.

## Angehalten statt wiederholt (0.7.84, #175)

Ein Worker, der eine Invariante verletzt findet, meldet den Grund als Code (`job_complete`, Parameter `reason`).
Gemeint sind drei Fälle:
- eine Antwort über den Pool des Laufs hinaus (`budget_violation`);
- kein Fortschritt, den der Server bestätigt (`no_progress`);
- ein Engine-Versuch, der nicht der der Bearbeitung ist (`identity_mismatch`).

**Reihenfolge:** Die Historie schreibt den Code, bevor die Wiederholungsentscheidung und der Breaker ihn lesen.

**Folgen für die Bearbeitung:**
- Sie wird sofort fehlgeschlagen und *angehalten* (Zeile `held`). Sie wird nicht wiederholt.
- Engine-Versuch und Personenparameter bleiben, wie sie sind (#174).
- Eine Person gibt sie mit „Fehlgeschlagene erneut einreihen“ oder der Wiederaufnahme nach dem Breaker zurück.

**Folgen für den Lauf:**
- Drei angehaltene Bearbeitungen in Folge mit derselben Ursache halten ihn an (`HOLD_THRESHOLD`).
- Eine verlorene Lease, ein Stopp durch eine Person und die eigene Pause des Breakers zählen weder für noch gegen die
  Serie.

`state_unavailable` (der Server war nicht zu befragen) gilt als vorübergehend und wird wie bisher mit Backoff
wiederholt.


## Fehlerklassen, Primärfehler und nächster Schritt (0.7.98, #187 AK01–AK05, #175 AK01/AK03)

**Primärfehler.** Jede Anfrage eines Workers trägt `X-CatQuizLab-Correlation` und `X-CatQuizLab-Attempt`
(`Sitting.Versuch.Ausführung`). Scheitert eine solche Anfrage auf dem Server (HTTP ≥ 500, eine Ausnahme hinter der
Seite, ein PHP-Fatal, ein 4xx einer Seite, nicht einer Datei), hält `request_trace::note_primary()` die erste davon je
Ausführung fest: `moodledata/catquizlab/requests/primary/<sitting>.<versuch>.<ausführung>.json`, redigiert wie die
Tagesdatei (Klasse, Fehlercode, Meldung, kein Stack, keine Debug-Info, kein Token). `job_complete` liest sie beim
Fehlschlag (eine Datei, kein Scan der Tagesdatei) und legt sie als `primary` in die Diagnose der Ausführung. Gelöscht
wird sie mit den Tagesdateien (`purge_older_than()`).

**Code aus Primär- und Folgefehler.** Der Worker meldet, was er auf der Seite sah (`[nav:…]`, der Folgefehler). Für
Navigationsfehler entscheidet der Primärfehler (`reason_catalog::primary_cause()`):

| Primärfehler | Code | Klasse (`circuit_breaker::category()`) | Folge |
|---|---|---|---|
| HTTP 5xx oder PHP-Fatal | `http_error` | `capacity` | Wiederholung mit Backoff |
| 401/403, `nopermissions`, `requireloginerror` … | `permission_denied` | `permission` | sofort angehalten, Lauf nach drei in Folge |
| `invalidcoursemodule`, HTTP 404 der Aktivität, und die Aktivität des Laufs fehlt wirklich (`confirmed()`, seit 2026123000) | `invalid_course_module` | `permission` | sofort angehalten, Lauf nach drei in Folge |
| dasselbe, die Aktivität ist aber da | `http_error` | `capacity` | Wiederholung mit Backoff ([Einrichtung im Betrieb](einrichtung-im-betrieb.md)) |
| keiner | Code des Worker-Tags | wie bisher | wie bisher |

Der Worker unterscheidet Moodles Fehlerseite nach ihrem Fehlercode (`[nav:invalid-cm]`, `[nav:no-permission]`,
sonst `[nav:error-page]`) und die Umleitung zur Anmeldeseite (`[nav:login]` → `login_failed`) von einer anderen
Umleitung. Eine vom Server bestätigte fremde Identität (`[identity:…]`) bleibt `identity_mismatch`, Klasse `identity`;
ein Primärfehler davor ändert daran nichts.

**Anzeige.** Auf der Seite des Laufs nennt jede fehlgeschlagene Ausführung Primärfehler, Folgefehler, Engine-Versuch
und Fragennutzung mit den gespeicherten Antworten, die Ausführung und den nächsten Schritt nach ihrer Klasse
(`attempt_history::failure_parts()`, Strings `failure:next*`). Der Lifecycle-Export trägt `category` und `primary`.

**Nächster Schritt je Klasse:**
- `capacity`: nichts tun; die Bearbeitung wird mit Backoff wiederholt; bei Häufung die Last senken.
- `permission`: Berechtigung bzw. Aktivität reparieren, dann den Lauf freigeben („Fehler zurücksetzen und fortsetzen“).
- `identity`: Engine-Versuch und Fragennutzung prüfen; erst danach freigeben (`sitting_recovery`).
- `deterministic`: Primärfehler und Artefakte ansehen, Ursache beheben, dann freigeben.
- `unknown`: Anfrageprotokoll und Artefakte der Ausführung öffnen, bevor fortgesetzt wird.

**Testfehler.** Nur auf einer Testsite (`$CFG->local_catquizlab_testfaults`) und nur mit dem Header
`X-CatQuizLab-Fault: servererror` beantwortet der Request-Hook die Anfrage mit HTTP 500 und der Ausnahme `testfault`
(`request_trace::test_fault()`). Der Worker setzt den Header mit `CATQUIZLAB_FAULTS=servererror@N` (Antwort-POST N der
ersten Ausführung) bzw. `resumeerror@1` (erster Aufruf der Aktivität in der zweiten Ausführung). `request_report.php`
zählt solche Antworten getrennt (`injected`), nicht als 5xx des Servers.

**Tests:** `primary_error_test` (PHP), `start_resume_contract.test.js` (Fehlerseiten, 403, Anmeldeseite),
Worker-E2E-Schritt „Issue 187“ (vier Bearbeitungen, Server-500 vor dem Speichern einer Antwort und vor der Seite der
fortgesetzten Bearbeitung).

## Globale Steuerung (#194, #175, seit 0.8.1)

Eine globale Pause oder ein globaler Stopp ist ein eigener Haltegrund (`reason_catalog::GLOBAL_HOLDS`: `global_stop`,
`global_paused`), getrennt vom Operator-Stopp eines Experiments, vom Lease, von Navigationsfehlern und vom Breaker:

- Eine durch den globalen Stopp unterbrochene Ausführung (Historie `interrupted`, Grund `global_stop`) ist kein
  Fehlschlag: der Breaker zählt sie nicht, und sie verbraucht keinen der Versuche der Bearbeitung
  (`attempt_scheduler::stopped_executions()` zieht sie wie Operator-Stopps ab). Die Versuchsnummer bleibt die der
  Ausführung in der Historie.
- Das globale Fortsetzen hebt keinen Breaker-HOLD und keine einzeln pausierten Runs auf; Backoff und Streuung bereits
  geplanter Wiederholungen bleiben, wie sie waren.
- Eine unterbrochene Bearbeitung wird erst nach der Host-Abstimmung (`host_reconciliation::before_retry()`) wieder
  ausgegeben; eine vollständige Engine-Ausführung wird eingesammelt statt erneut gespielt.

## Kurssperre und Seitenaufrufe (2026123100, #217, #218)

Während ein Kurs geändert wird, öffnet kein Worker eine Seite darin. Der Versuch hält vor seiner nächsten Frage, behält die
Lease und verbraucht keine Wiederholung. Wie lange höchstens gewartet wird und was bei einem Absturz geschieht, steht in
[kurssperre-kapazitaet-pakete.md](kurssperre-kapazitaet-pakete.md). Eine Seite, die mit einem Serverfehler antwortet, öffnet
der Worker bis zu viermal erneut; das steht als `page_reopened` im Verlauf und zählt nicht als Fehlversuch (#216). Dasselbe gilt für
eine Seite, für die Moodle seinen Strukturcache gerade nicht sperren konnte (`ex_unabletolock`, HTTP 404); der Verlauf nennt den
Fehlercode (#217).
