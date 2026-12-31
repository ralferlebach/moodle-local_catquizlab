# Globale Ausführungssteuerung: Pause, Stopp, Fortsetzen (#194, seit 0.8.1)

Ein Schalter für alle Experimente. Er ersetzt den früheren „Pipeline stoppen“-Notstopp (`killpipeline` führt jetzt hierher)
und ist der einzige globale Notmechanismus. Run-Pausen, Circuit Breaker und `worker_capacity` bleiben eigenständig und
werden von ihm weder gesetzt noch aufgehoben.

## Zustände

| Modus | Neue Arbeit | Laufende Bearbeitungen | Neue Startaufträge |
|---|---|---|---|
| `running` | angenommen | laufen | angenommen und ausgeführt |
| `paused` | keine | laufen zu Ende | **angenommen und eingereiht**, nichts provisioniert oder ausgeführt |
| `stopped` | keine | vor der nächsten Antwort unterbrochen, zurück in die Warteschlange | abgelehnt |
| `resuming` | keine | – | abgelehnt (erst nach dem Abschluss des Fortsetzens wieder `running`) |
| `blocked` | keine | – | abgelehnt; nur ein Administrator klärt den Zustand, ein Fortsetzen allein hebt ihn nicht |

Die Phasen `pausing` und `stopping` zeigen ein noch offenes Vorgangsprotokoll an.

## Vertrag

- **Zaun.** Der Modus steht in `config_plugins` (`local_catquizlab/globalcontrol`, JSON `{mode, seq, opid}`). Jede bindende
  Annahme liest ihn mit einer gemeinsamen Zeilensperre in ihrer eigenen Transaktion (`admit()`); jeder Wechsel mit einer
  exklusiven. Moodle läuft auf PostgreSQL und MySQL/MariaDB in READ COMMITTED; der Konfigurations-Cache wird für die
  bindende Lesung nicht benutzt und nach dem Commit geleert. Lesen ohne Sperre ist nur ein Hinweis (Oberfläche, frühe
  Ablehnung).
- **Vorgänge.** Jeder Pause-, Stopp- oder Fortsetzen-Vorgang ist eine Zeile in `local_catquizlab_globalop` (Wer, Wann,
  Grund, Ergebnis; keine Inhalte), höchstens 500 werden behalten. Der erste Commit schreibt Modus, Vorgang und den Task
  `global_operation` gemeinsam; stirbt die Anfrage danach, führt der Task den Vorgang zu Ende. Ein neuerer Vorgang
  ersetzt einen offenen älteren (`superseded`), nie umgekehrt; der Abschluss ist ein CAS auf den Zustand.
- **Stopp.** Bricht nichts ab und löscht nichts. Jede gespielte Bearbeitung wird unter ihrer Sperre per CAS auf genau ihre
  Ausführung auf `queued` gesetzt, mit Historie `interrupted` (Sequenz und Laufzeit-Fingerabdruck). Ein Worker erfährt
  den Stopp beim nächsten Claim oder bei der nächsten Antwort.
- **Tatsächliche Ruhe.** Eine Unterbrechung ist *angefragt*, bis der Bericht genau dieser Ausführung `STALE` meldet oder
  ihre Worker-Generation beendet ist (*bestätigt*; ein gezäunter Bind `bind_fenced` oder STALE ohne Grund ist kein
  Ende). Bevor die Wartung die Zeile eines beendeten Workers entfernt, schreibt `keep_confirmations()` sein Ende als
  `STALE worker_gone` — seit 2026121700 (Re-Audit rev2) auch dann, wenn schon ein anderes STALE (etwa `bind_fenced`)
  folgt; übersprungen wird nur bei einem schon vorhandenen beendenden STALE. Sonst nahm der Purge den einzigen Beweis
  mit und Fortsetzen blieb dauerhaft abgelehnt. Nach `REQUEST_BOUND` (120 s) ohne Bestätigung gilt sie als
  *ungeklärt*. Ein abgelaufener Lease, ein STALE-Bericht oder ein Prozessende beweist nicht, dass die Moodle-Anfrage
  serverseitig beendet ist: eine unterbrochene Bearbeitung wird nur über `host_reconciliation::before_retry()` beim
  Claim wieder ausgegeben. Fortsetzen wird abgelehnt, solange etwas *angefragt* ist.
- **Gehaltene Tasks.** Setup-, Planungs- und Vorbereitungstasks, die unter einem Halt laufen, parken sich (eine Kopie mit
  `nextruntime` weit in der Zukunft und dem Merkmal `globalparked`, unter dem Zaun in derselben Transaktion geprüft).
  Keine künstlichen Wiederholungszyklen.
- **Fortsetzen.** Erst `resuming` (keine Annahme), dann in **einem** Commit mit `running`: alle geparkten Tasks vorgezogen,
  die Setup-Übergabe jedes geplanten Laufs sichergestellt und das Anstoßen von Warteschlange und Workern als Task
  eingereiht. Ein Absturz zwischen den Commits verliert nichts (der Task `global_operation` führt fort). Einzeln
  gehaltene oder gestoppte Läufe bleiben gehalten.
- **Laufzeitwechsel (#196).** Ein Worker registriert sich mit dem freigegebenen Laufzeit-Fingerabdruck; ein Claim aus einer
  anderen Laufzeit wird mit `runtime` abgelehnt. Eine neue Laufzeit wird erst nach Selbsttest und Ruhe der alten
  Generation freigegeben.
- **Wartung.** „Hängende Vorbereitungsaufgaben verwerfen“ und „Worker-Registrierung leeren“ sind nur bei `stopped`,
  abgeschlossenem Stoppvorgang, ohne gespielte Bearbeitung und ohne angefragte Unterbrechung erlaubt
  (`maintenance_allowed()`), brauchen `local/catquizlab:operateglobal` und gehen nie an der Sperr- und Recovery-Logik
  vorbei: verworfen werden nur nie gestartete, bereits fehlgeschlagene Tasks der Experiment-Pipeline; Worker werden je
  Generation per CAS entfernt und genau ihre gehaltenen Ausführungen freigegeben.

## Bedienung

Ablauf-Seite (`runs.php`), Karte „Ausführungssteuerung (alle Experimente)“. Pause sofort; Stopp und Fortsetzen erst nach
einer Vorschau (Experimente, Läufe, gespielte und wartende Bearbeitungen, Worker, gehaltene Tasks) mit einem zweiten
POST. Wiederholtes Absenden ändert nichts. Recht: `local/catquizlab:operateglobal`.

Seit 2026123100 gibt „Fortsetzen“ nur die Warteschlange frei. Geplante Experimente startet es nicht; das geschieht nur für
ausgewählte unter „Planen“. Ein einzelner Versuch lässt sich für sich stoppen, ohne die übrigen anzuhalten:
[bedienebenen.md](bedienebenen.md).

## Nachweise

`tests/global_control_test.php`, `tests/fence_race_test.php` (zwei Prozesse, PostgreSQL und MariaDB),
`tests/purger_test.php`, `tests/behat/global_control.feature`, `worker/test/global_hold.test.js`.
