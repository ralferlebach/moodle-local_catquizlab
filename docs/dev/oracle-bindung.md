# Orakel: gezielter Fragezugriff und Bindungsprüfung (#183, #173 AK09; seit 0.7.89)

## Vorher (bis 0.7.88)

Pro Antwort hat das Orakel die komplette Question Usage geladen (`question_engine::load_questions_usage_by_activity`),
um die Frage-ID eines einzigen Slots zu lesen. Gemessen am Code von 0.7.88 (PHPUnit, echte gespeicherte Usage):

| Slots | Queries | PHP-Peak des Aufrufs |
|---:|---:|---:|
| 1 | 7 | 1,05 MB |
| 100 | 7 | 1,31 MB |
| 625 | 7 | 2,70 MB |
| 2500 | 7 | 7,64 MB |

Die Zahl der Queries bleibt gleich, weil eine einzige große Abfrage alle Slots lädt. Der Speicher wächst mit den
schon gegebenen Antworten.

## Jetzt

`local\oracle_binding::presented()` liest genau den Question-Attempt des gezeigten Slots, über den eindeutigen
Schlüssel `question_attempts (questionusageid, slot)`. Ergebnis ist die tatsächlich gespielte Frageversion. Gemessen
mit 0.7.89: 12 Queries bei 1, 100, 625 und 2500 Slots, kein Speicherwachstum (Toleranz 1 MB). Es sind mehr Queries als
vorher, weil vor der Antwort geprüft wird.

### Prüfungen vor jeder Antwort

Bei jeder Abweichung antwortet das Orakel nicht, nennt den Grund und schreibt nichts.

1. Die Usage und der Slot sind genannt (`no-slot`).
2. Der Durchgang gehört zu diesem Run (`sitting-not-found`).
3. Die Lease liegt bei genau diesem Worker und dieser Ausführung (`lease_fence`: `no-identity`, `not-running`,
   `other-owner`, `other-execution`, `lease-expired`). Der Worker schickt dafür `workerid` und `executionid` mit.
4. Der Engine-Versuch hinter der gezeigten Usage ist der des Durchgangs (`engine_identity::resolve`):
   - Konto und Aktivität stimmen (`foreign-user`, `foreign-instance`);
   - der Versuch existiert (`engine-attempt-missing`);
   - seine Usage existiert (`quba-missing`);
   - es ist dieselbe Usage (`quba-mismatch`);
   - die Datenbank ist erreichbar (`lookup-failed`, transient).
5. Der Durchgang ist gebunden (`not-bound`), der Versuch ist in Bearbeitung (`not-in-progress`).
6. Der Slot existiert (`slot-not-found`) und ist der neueste der Usage (`not-current-slot`).
7. Eine mitgeschickte `questionid` gehört zum Slot (`question-mismatch`). Sie wird nie stattdessen verwendet.

Die Entscheidung selbst (`twin_response`, Seeds, Ground Truth) ist unverändert. Den Run liest das Orakel jetzt nur
einmal je Aufruf.

## Messung im Lauf

Request-Traces tragen seit 0.7.89 den Namen der Web-Service-Funktion. `cli/request_report.php` weist jede Funktion
getrennt aus (`/webservice/rest/server.php#local_catquizlab_oracle_answer`), auch in der Roh-CSV (`--raw`).

## Kosten je Phase (`cli/phase_profile.php`)

Das Skript misst an echten Sitzungen verschiedener Länge (`smoke.php --keep`), ob die Arbeit des Orakels mit der Historie wächst.

- **Zeiten:** Binden, Konfiguration und Rechnen liegen in derselben Stichprobe. Die Teile des REST-Aufrufs (Einrichten, Token,
  Rechte, Orakel, Antwort) werden im selben Request gemessen (`cli/phase_request.php`) und ergeben zusammen den Aufruf. Kein Wert
  ist eine Differenz zweier Mediane.
- **Zeilen:** *fetched* = über einen Index gelesen; *scanned* = beim Lesen einer ganzen Tabelle angetroffen, sagt etwas über die
  Größe der Tabelle; *returned* = an PHP geliefert.
- **Ganze Tabellen:** Eine Tabelle bis 12 Seiten liest der Planer oft ganz, auch mit Index. Das steht mit Zeilen und Seiten im
  Bericht, dazu eine Gegenprobe über den Index. Größere Tabellen und solche mit der Historie (`question_attempts` und andere)
  sind ein Fehler.
- **Urteil:** PASS nur, wenn Abfragen, Index-Zeilen, gelieferte Zeilen und Scans bei keiner Länge zunehmen, alles gemessen ist
  und die Negativkontrolle (ganze Historie laden) als wachsend erkannt wurde. Fehlt ein Wert, ist es kein PASS. PostgreSQL
  braucht dafür `pg_stat_statements`.

## Tests

- `tests/oracle_binding_test.php`:
  - Kosten bei 1/100/625/2500 Slots;
  - gespielte Version gegenüber neuerer Version;
  - 16 Ablehnungsfälle ohne Schreibzugriff;
  - der Web Service ohne bestätigte Bindung.
- Negativkontrolle: derselbe Kostentest gegen den Orakel-Code von 0.7.88, rot (Nachweise
  `negativkontrolle/183-oracle-kosten-0.7.88.txt`).
