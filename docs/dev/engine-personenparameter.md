# Personenparameter der Engine bei Fehlschlag und Fortsetzung (#174, 0.7.84)

Leseanalyse der gepinnten Engine-Stände und die daraus folgende Entscheidung. Gelesen wurde der Code, nichts wurde
an der Engine geändert.

| Linie | Branch | Commit (Release-Pins 0.7.84) | Version | gelesen auch |
|---|---|---|---|---|
| Moodle 4.5 | `ALiSe-v-1.2.0-legacy` | `53b809e2fdecfece88a9eb202ef14648e42eb501` | 1.2.1, 2026112700 | `2b39e3c0` (Pins bis 0.7.83) |
| Moodle 5.x | `migration-zu-moodle-5.x` | `e7d07d785cfa846aa9b1d7794894598f1a58cb6b` | 1.3.0, 2026112701 | `6be68525` (Pins bis 0.7.83) |

**Gleichheit der Dateien:**
- `personability_loader.php` und `updatepersonability.php` sind in beiden Linien byte-gleich.
- `personparam_repository.php` unterscheidet sich nur in einem Kommentar.
- `attempt_finalizer.php` unterscheidet sich nur im Aufruf `progress::get_cat_attempt_id`.

**Änderungen zwischen alten und neuen Pins, so weit sie hier zählen:**
- Messpunkte (`timeline::span`).
- `debug_info` wird erst am Ende geschrieben.
- Der Fortschritt besteht aus Kopf und Ereignissen (Engine-Issue #177, gelesen über `progress::stored_structure()`).
- `updatepersonability` setzt die laufende Schätzung einer Subskala auch im Kontext des Schritts. Der Kommentar dort
  bestätigt: „The next step read the new ability anyway, from the person parameters below.“
- Das Fortsetzen aus den eigenen Zwischenschätzungen ist unverändert.

## Was die Engine in `local_catquiz_personparams` hält, und wer es liest

**Zwischenschätzung eines laufenden Versuchs.**
- Geschrieben wird sie nach jeder Antwort von
  `updatepersonability::update_person_param()`, und zwar über `personparam_repository::save_provisional()` mit
  `validationstatus = provisional`, `isvalid = 0` und `attemptid` = CAT-Versuch.
- Gelesen wird sie nur vom selben Versuch: `personability_loader::load_saved_personparams()` ruft
  `get_provisional(laufender CAT-Versuch, Nutzer, Kontext, Skalen)` auf (Engine-Issue #164).

**Ergebnis eines beendeten Versuchs.**
- Geschrieben wird es vom Finalisierer (`attempt_finalizer`), der danach die Zwischenschätzungen mit
  `discard_provisional()` verwirft.
- Es ist zulässig im Sinne von `personparam_repository::admissible_sql()`: gültig oder nur zur Anzeige, und
  Referenzwert.
- Gelesen wird es auf zwei Wegen:
  - als Startwert des nächsten Versuchs derselben Person (`get_latest_valid_by_scale()`);
  - als Population für den Prior anderer Personen (`catquiz::get_person_abilities()`).

## Die Reihenfolge beim Laden einer Fähigkeit

So geht `personability_loader::load_saved_personparams()` vor:

1. Die eigene Zwischenschätzung des laufenden Versuchs.
2. Sonst der letzte zulässige Wert der Person (Übertrag).
3. Sonst der neueste zulässige Wert aus `get_person_abilities`.
4. Sonst die Standardfähigkeit 0.

`updatepersonability` schätzt danach aus allen Antworten des Versuchs neu (`catcalc::estimate_person_ability`):

- **Startwert:** die geladene Fähigkeit.
- **Prior-Mittel (`get_initial_ability()`):**
  - die geladene Fähigkeit, sobald der Versuch genug eigene Antworten hat;
  - sonst das Mittel der zulässigen Werte im Kontext, wenn es mindestens `NUM_ESTIMATION_THRESHOLD` = 50 sind;
  - sonst 0.
- **Prior-Streuung (`set_initial_standarderror()`):** entsprechend.

## Was CatQuizLab bis 0.7.83 tat

`job_complete` rief `user_provisioner::forget_engine_person_params()` auf:

- **nach jedem gemeldeten Fehlschlag:** nach `retry_or_fail()`, ohne dessen Ergebnis zu prüfen;
- **nach jedem beendeten Bericht:** nach `collect_or_hold()`, auch wenn die Bearbeitung nur auf ihren Trace wartete.

Gelöscht wurden alle Zeilen der Person in den Kontexten des Laufs, die Zwischenschätzungen eingeschlossen.

Ein neuer Versuch derselben Bearbeitung setzt aber denselben Engine-Versuch fort (die Aktivität bietet „Fortsetzen“).
Nach der Löschung fand der Lader keine eigene Zwischenschätzung mehr. Eine simulierte Person hat außer diesem
keinen Versuch, also auch keinen Übertrag. Damit begann der erste Schritt nach der Fortsetzung mit Fähigkeit 0 als
Startwert und als Prior-Mittel statt mit der letzten eigenen Schätzung. Jeder weitere Schritt baut auf diesem auf.

- **Klassischer Test:** Die Itemfolge ist davon unberührt, weil die Strategie alle Items der Reihe nach spielt. Der
  Schätzpfad θ/SE ist es nicht.
- **Adaptive Strategien:** Ab diesem Schritt kann sich auch die Itemauswahl ändern.

Ob und wie stark sich ein Endergebnis verschoben hat, lässt sich aus den Tabellen nicht mehr ablesen, weil die
gelöschten Zeilen fehlen. Belegt ist das Risiko auf Code-Ebene, kein Schaden in einem bestimmten Lauf.

Zweiter Befund: Im TRACE_PENDING-Pfad löschte `job_complete` die Zeilen vor der Collection.
`attempt_collector::read_scale_standarderrors()` und `final_standarderror()` lesen die Standardfehler aber genau
dort.

## Entscheidung (0.7.84)

- **Fehlschlag:** `job_complete` löscht nichts mehr. Das gilt für alle Ausgänge:
  - **erneuter Versuch (QUEUED):** Er setzt mit den eigenen Zwischenschätzungen fort.
  - **endgültig fehlgeschlagen (FAILED) oder angehalten (#175):** Eine Person kann die Bearbeitung zurückgeben
    (`run_lifecycle::requeue_failed()`, Wiederaufnahme nach dem Breaker).
  - **abgebrochen (CANCELLED):** Die Wiederaufnahme des Experiments stellt die Bearbeitung wieder in die
    Warteschlange (`experiment_resume`).
- **Beendet:** `job_complete` löscht ebenfalls nichts. Gelöscht wird an genau einer Stelle, wie schon zuvor: in
  `attempt_collector::collect()`, nachdem Trace und Status COLLECTED in einem Update gespeichert sind. Wartet die
  Bearbeitung auf ihren Trace (TRACE_PENDING), bleiben die Zeilen erhalten, bis die Collection gelingt. Ein zweiter
  Aufruf löscht nichts mehr (`delete_records_select` mit derselben Bedingung), ist also idempotent.
- **Unabhängigkeit der Personen:** Sie bleibt gewahrt, und das ohne Löschung.
  - Zwischenschätzungen sind nach `admissible_sql()` nicht zulässig. Sie fließen weder in den Prior anderer
    Personen noch in deren Übertrag ein. Der Test `retry_integrity_test` prüft das gegen die installierte Engine.
  - Zulässig werden Werte erst durch den Finalisierer. Sie werden gelöscht, sobald die Bearbeitung eingesammelt
    ist, wie bisher. Die Zahl der gleichzeitig zulässigen Werte im Kontext eines Laufs bleibt damit durch die Zahl
    der Bearbeitungen begrenzt, die gerade zwischen Engine-Ende und Collection stehen.
- **Kontexte:** Die Bereinigung beim Neuaufsetzen eines Laufs (`remove_seeded_parameters`) und beim Löschen
  (`purger`) ist unverändert. Sie betrifft nur die Kontexte dieses Laufs.

## Historische Daten

`cli/resume_integrity.php --runid=N` listet die gefährdeten Bearbeitungen eines Laufs, nur lesend:

- **at-risk:** mit mehr als einer Ausführung, nach einem Fehlschlag fortgesetzt, und dieser Fehlschlag liegt vor
  dem ersten Upgrade auf 2026112700 (laut `upgrade_log`);
- **after-fix:** der Fehlschlag liegt nach diesem Upgrade, es wurde nichts gelöscht;
- **new-attempt:** Der Engine-Versuch wurde erst nach der Fortsetzung angelegt.
- **no-engine-attempt:** Die Bearbeitung hat keinen Engine-Versuch, weil die Fehlschläge vor seinem Start lagen
  (Anmeldung, Start). Es wurde nichts fortgesetzt.

Mit `--mark` bekommt jede gefährdete Bearbeitung genau eine Historienzeile (`audited`, Grund
`resume_after_param_deletion`). Ergebnis, Trace und Status bleiben unverändert. Die Zeile erscheint in der Historie,
in den Logs und im Export auf Ausführungsebene.

Ob die gekennzeichneten Bearbeitungen wiederholt werden, ist eine fachliche Entscheidung und wird nicht automatisch
getroffen.

## Standardfehler: Wurzel derselben Bearbeitung, Herkunft je Wert (Re-Audit rev2 16.12.2026, seit 2026121700, #197)

**Befund.** `attempt_collector::final_standarderror()` nahm den jüngsten Personenparameter irgendeiner Skala der
Bearbeitung: Werden Wurzel und lokale Skalen mit demselben Zeitstempel finalisiert, gewann die lokale mit der höchsten
ID (Beispiel Lauf 275/24: Wurzel 0,6508, gespeichert wäre 2,1329). `read_scale_standarderrors()` las über die
Host-Attempt-ID statt der internen CAT-ID. Danach ersetzte die Sammlung `finalse` durch die Fisher-Kontrolle des Labs,
wenn der Engine-Wert fehlte.

**Jetzt.**

- Global: genau die Wurzel (`scaleid` der Engine-Bearbeitung) derselben internen CAT-ID, desselben Benutzers und
  Kontexts. Keine Zeile → `missing`; mehrere verschiedene Werte → `ambiguous` (keiner gewählt); 0, negativ, nicht
  endlich → `missing`. Nie der Wert einer lokalen Skala, kein Rückgriff über Benutzer/Kontext.
- Je Skala: über die interne CAT-ID mit Benutzer (und Kontext); eine Skala ohne brauchbaren Wert ist `missing`, nicht 0.
- `finalse` ist nur noch der Engine-Wert; `finalsesource` sagt die Herkunft. Die Fisher-Kontrolle des Labs steht getrennt
  in `finalsemodel`/`scalestandarderrorsmodel` (Quelle `lab-fisher-true-params[-partial]`): produktive Items der Engine
  (beantwortet und in `playedquestionsbyscale`), die Information einer Elternskala über ihren Teilbaum, wahre Parameter,
  2PL-Formel; polytome Items ausgelassen und als `-partial` gekennzeichnet.
- Ältere Traces (`se_source`, Regel `serule` = 2): der gespeicherte Wert wird nicht überschrieben. Gelesen wird er gegen
  die Engine-Evidenz derselben Bearbeitung (`enginevalidity.scales[root].se`): gleich → `verified-root`, abweichend →
  `corrected-root` (die Sicht zeigt den Wurzelwert, `sestored` den alten), ohne Evidenz → `stored-unverified`.
  Ergebnisseiten, CSV/JSON-Export und Forschungsdatenpaket tragen `se`, `sestored`, `sesource`, `serule`; die
  Ergebnisseite nennt nicht reine Herkünfte als Hinweis.
- **Prüfwerkzeug** (nur lesend): `php cli/se_audit.php --runid=N | --experimentid=E [--json]` — je Lauf Herkunft,
  Quantile gespeichert/korrigiert und Differenz, Abdeckung durch 1/2 SE, RMSE, SE-max-Erfüllung. Belege
  `197/dod03-audit-*.txt`; die Regression mit echtem 2PL-Worker und Fisher-Referenz `197/dod02-2pl-*.txt`.

### Nacharbeit Re-Audit 2026121700 (Build 2026121701, `serule` = 3)

- **Die CAT-Bearbeitung ist eindeutig die der Sitzung.** `local_catquiz_attempts` wird über die Host-Attempt-ID
  gelesen und muss Benutzer und Instanz der adaptivequiz-Bearbeitung tragen; keine solche Zeile → `missing`, mehrere →
  `ambiguous` (`engineattemptsource`). Die Engine sichert die Eindeutigkeit selbst ab (Unique-Index auf `attemptid`).
- **Ein Messtupel je Skala.** Aus `local_catquiz_personparams` derselben internen CAT-ID, desselben Benutzers und
  Kontexts zählen nur finale Zeilen (`resultsource` leer oder `current`, nicht `validationstatus = provisional`); je
  Skala θ, SE, N, Gültigkeit und Statuscodes (`rootresult`, `scaleresults`). Abweichende finale Zeilen einer Skala →
  `ambiguous`, keine wird gewählt.
- **θ in voller Genauigkeit.** Die Engine speichert die Ergebniszeile auf zwei Nachkommastellen
  (`attempt_result_validator`); `finaltheta` ist deshalb der Wert der Bearbeitungszeile (`personability_after_attempt`),
  die Ergebniszeile seine Prüfung: Abweichung ≤ 0,005 → `finalthetasource = engine-root`, sonst `engine-conflict`, ohne
  Zeile `engine-attempt`. (Gefunden durch `cli/se_check.php` an einem Zwischenstand, der θ aus der Zeile nahm.)
- **Ungeprüfte gespeicherte Werte werden gezeigt, nicht benutzt.** `stored-unverified` liefert `se = null`; Ergebnis-
  und Gültigkeitslogik, Streudiagramme und Exporte rechnen nur mit `engine-root`, `verified-root`, `corrected-root`
  (`se_source::usable_statuses()`). Ein Engine-Wert, der der Validitätsevidenz derselben Bearbeitung widerspricht, ist
  `engine-conflict` (`se = null`).
- **Wurzel der Sitzung, nicht des Laufs.** `se_source::root_of()` nimmt `trace.rootscaleid`, sonst die einzige
  elternlose Skala der Trace-Skalen nach `local_catquizlab_scalemap` (alle Generationen) bzw. dem Engine-Skalenbaum;
  sonst 0 = unbekannt. Die jüngste Generation eines Laufs wird nie als historische Wurzel unterstellt. Die
  Gültigkeitsschwellen der Ergebnisseite benutzen diese Wurzel.
- **Explizite Herkunft gewinnt.** Eine aufgezeichnete `scalesesource` (`missing`, `ambiguous`) wird nicht durch die
  Engine-Validität überschrieben; diese füllt nur ungenannte Skalen.
- **Pilotfragen.** Die Abspiellisten der Engine (`playedquestionsbyscale`) enthalten Pilotfragen; ihren
  Standardfehler rechnet die Engine ohne sie. Die Pilotfragen einer Bearbeitung liest die Sammlung aus dem
  Frage-Protokoll der Engine (`graphicalsummary_data[].pilot`) in `trace.pilots`; die Fisher-Kontrolle des Labs lässt
  sie aus. Ohne dieses Protokoll ist die Kontrolle `partial` (`no-pilot-record`), ebenso ohne Abspielliste,
  bei fehlenden Parametern und polytomen Items; wahre (`finalsemodel`) und an die Engine gegebene Parameter
  (`finalsemodelstored`) stehen getrennt.
- **Regression (DoD02).** `cli/se_paired.sh` (Worker-E2E-CI, beide Engine-Sätze): CLASSIC, CAT (fastest) und ALLSUBS
  auf denselben Personen und demselben gesäten Pool, vier Pilotfragen je Lauf vor jedem Worker gesetzt, echte Worker;
  danach `cli/se_check.php` je Sitzung: Engine-θ/SE gegen Trace, Ergebniszeile (Seiten), Bearbeitungs-CSV und
  Forschungsdatenpaket, dazu 1/√I bei Engine-θ über die produktiven Wurzelitems (Piloten und Unbeantwortetes
  ausgenommen) mit gespeicherten Parametern; Abweichung > 2 % oder ein Wert ≠ Engine → Exit 1, ebenso wenn kein Pilot
  als Pilot gespielt wurde. Unbeantwortete Fragen entstehen in Laborsitzungen nicht (jede vorgelegte Frage wird
  beantwortet); ihr Ausschluss ist im Unit-Test `se_check_test` belegt.
- **Audit (DoD03).** `cli/se_audit.php` liest über `results_query` mit allen Gültigkeitsstufen: je Lauf Manifest-Pins,
  die Wurzeln der Sitzungen (unbekannt getrennt), Neu-Provisionierung, Herkunft je Sitzung; Kennzahlen getrennt für
  gespeichert/verifiziert und jeweils alle/gültig (der Gültigkeitsfilter der Ergebnisseite); ein SHA-256 über die
  Rohzeilen vor und nach dem Lauf belegt, dass das Audit nichts schreibt.

### Nacharbeit Re-Audit 2026121701 (Build 2026121702): alle Verbraucher, eine Entscheidung (#197 AK03)

- **Gültigkeitsregeln:** `engine_validity::judge_attempt()` liest den globalen SE ausschließlich aus der Entscheidung von
  `se_source::global()` (Wurzel, Status, Wert), die `results_query` über `result_validity` weiterreicht. Der rohe
  Wurzelwert der Engine-Messung (`enginevalidity.scales[root].se`) springt nicht mehr ein. Widersprüchlich, mehrdeutig
  oder ungeprüft → `se_unverified`; Wurzel unbekannt → `root_unknown`. Beides gilt als *unbekannt* (nicht gültig,
  nicht ungültig, nicht in den gültigen Kennzahlen). Ohne SE-Grenze (feste Form) wird nichts beurteilt.
- **Keine Ersatzwurzel:** Ist die Wurzel der Sitzung unbekannt, erhalten die Regeln Wurzel 0, nicht die aktuelle des Laufs.
- **θ:** `se_source::theta()` liefert kein θ, wenn `finalthetasource = engine-conflict`; Ergebniszeile, Exporte und
  die globale Referenz der Subskalenauswertung lesen es dort; Grund `theta_conflict` (unbekannt).
- **Regression:** `tests/se_consumers_test.php` (sechs Sitzungsarten durch Zeilen, Zählungen, Filter und Export;
  die Regel selbst einschließlich fester Form).

### Nacharbeit Re-Audit 2026121702 (Build 2026121703): lokale Verbraucher (#197 AK03)

- Ohne bekannte globale Referenz der Sitzung (`finalthetasource = engine-conflict` oder kein finales θ) haben ihre
  Subskalenzeilen keine Abweichung, keinen Fehler und keine SE-Abdeckung (`estdelta`/`error`/`within*` leer,
  `referencereason`). Eigene Schätzung und Engine-Urteil bleiben. Solche Zeilen sind in keiner Zusammenfassung,
  Streuung, Rangfolge, Grafik und keinem gültigen Kennwert (Lab- und Engine-Regel), im Filter *unbekannt*, gezählt als
  `unknownreference` (Ergebnisseite, Forschungsdatenpaket, R).
- Die Defizitauswertung lässt solche Sitzungen aus (`dpf_unknownreference`); das Mittel der Subskalenschätzungen bleibt
  nur Referenz älterer Traces ohne finales θ (`dpf_meanreference`).

### Nacharbeit Re-Audit 2026121703 (Build 2026121800): leere Gruppen (#197 DoD02)

- Hat eine Strategie ausschließlich Skalenergebnisse ohne globale Referenz, steht sie im Dashboard als leere
  Streuungsgruppe (n 0, keine Kennzahl), wie in der R-Reanalyse. Vorher fehlte sie im Dashboard, R zeigte sie, und der
  Vergleich schlug fehl. Regression: `research_package_test::test_a_strategy_without_any_global_reference_is_an_empty_group_on_both_sides`.
