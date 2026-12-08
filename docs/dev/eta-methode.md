# Zeitangaben im Fortschritt: eigene Restarbeit, Fertigstellung, Start, Ende (#125, #142, #160)

Code: `classes/local/eta.php` (Schätzung), `classes/local/run_figures.php` (eine Lesung aller Zahlen),
aufgerufen von `live_progress::snapshot()`: einmal je Poll-Zyklus (2 s) und beim Seitenaufbau, aus derselben Lesung
wie Fortschrittsbalken und Fragenzähler. Ausgeliefert über `local_catquizlab_live_status` (`progress.time`), angezeigt
im Fortschrittskasten (`data-region="catquizlab-eta"`) und in der Lauftabelle.

## Zwei Fragen, getrennt beantwortet (#160)

Bis 0.7.59 stand in der Spalte „Remaining“ eines Laufs die Restarbeit **aller Läufe mit kleinerer ID plus seiner
eigenen**, geteilt durch die Kapazität. So bekam ein Lauf bei 997/1000 die 2 h 35 min der beiden Läufe vor ihm
(Screenshot 14.11.2026, Läufe #84–#87). Die Reihenfolge war dazu falsch: Worker übernehmen nicht nach Lauf-ID.
Seit 0.7.60 sind es zwei Größen mit eigener Überschrift.

| Größe | Spalte | Woraus | Ändert sich durch andere Läufe? |
|---|---|---|---|
| **Eigene Restarbeit** | „Eigene Restarbeit“ | offene Testbearbeitungen und Fragen *dieses* Laufs × *seine* mittlere Dauer | nein |
| **Eigene Bearbeitungszeit** | darunter | eigene Restarbeit / Worker, die den Lauf gerade bearbeiten | nein (leer ohne Worker) |
| **Fertig bis (inkl. Warten)** | „Fertig bis“ | Warteschlange der Installation in Claim-Reihenfolge über die genutzte Kapazität | ja: Arbeit davor |

Oben im Kasten: **Verbleibend (inkl. Warten)** und **Voraussichtliches Ende (alle Läufe)** = bis der *letzte* Lauf
des Experiments fertig ist; dazu die eigene Restarbeit des ganzen Experiments.

## Eigene Restarbeit eines Laufs

- **Testbearbeitungen:** geplant − gesammelt − endgültig gescheitert. Gescheiterte zählen weder als erledigt noch als
  offen.
- **Fragen:** aus `question_progress` (#141), mit Art der Angabe:
  - genau (fester Test: der ganze Pool),
  - geschätzt (Mittel der gesammelten Testbearbeitungen),
  - höchstens (globales Maximum, solange nichts gesammelt ist),
  - unbekannt.

  Eine laufende Testbearbeitung zählt mit ihren schon gespeicherten Antworten, nie doppelt (die neueste
  Engine-Versuchszeile der Person).
- **Arbeitszeit eines Workers** = Einheiten × mittlere Dauer je Testbearbeitung.
  - **Einheiten:** wartende Testbearbeitungen ganz. Laufende nach Fragen anteilig (600 von 625 Fragen = 1/25), wo
    die Fragenzahl bekannt ist; sonst nach Laufzeit gegen die mittlere Dauer. Mindestens 10 %, nach Fragen mindestens
    eine Frage.
  - **Dauer:**
    1. die eigene des Laufs (≥ 3 beendete Ausführungen, `runtimems` der Historie);
    2. sonst die seiner Strategie *im selben Experiment*;
    3. sonst das Tempo der laufenden Testbearbeitungen dieses Laufs (Sekunden je Frage × Fragen je
       Testbearbeitung), wenn die Fragenzahl genau oder geschätzt ist;
    4. sonst die des Experiments, aber als Zeit je Frage aller seiner beendeten Testbearbeitungen × Fragen je
       Testbearbeitung dieses Laufs; ist die Fragenzahl nur eine Obergrenze, höchstens das, und höchstens die
       Dauer je Testbearbeitung der anderen;
    5. sonst das Tempo mit der Obergrenze.

    Bis zur Messreihe unten kam das Experimentmittel je Testbearbeitung vor dem eigenen Tempo. Ein Lauf mit FASTEST
    (20 Fragen) bekam so die Dauer der CLASSIC-Testbearbeitungen (36 bis 120 Fragen) und eine bis fünffach zu lange
    Prognose.
  - **Ab fünf beendeten:** Liegen mehr als fünf vor, ist das Mittel der letzten fünf die Schätzung, der Abstand zum
    Mittel aller bleibt als Unsicherheit (Drift, unten). Die ersten Testbearbeitungen eines Laufs, neben denen eines
    anderen Laufs gespielt, dauerten bis zu anderthalbmal so lange wie seine späteren.

    Die Pools sind je Experiment: Derselbe Lauf bekommt auf jeder Seite dieselbe Dauer.

## Fertigstellung: die Warteschlange durchgespielt

1. **Claim-Reihenfolge** wie `job_claim::claim_next()` seit 0.7.65 (#163, `docs/dev/claim-reihenfolge.md`):
   über alle übernehmbaren Läufe der Installation (bereit oder laufend, weder pausiert noch angehalten), auch die
   anderer Experimente, aber in der Reihenfolge der Ausführungswarteschlange. Zuerst der Halter (Rang 0), dann jedes
   Experiment dahinter (Rang 1, 2, …); Experimente außerhalb der Reihe danach, so wie die Reihe sie aufnimmt.
   Die wartenden Testbearbeitungen werden je Lauf und Fälligkeit gruppiert: Die frischen eines Laufs sind eine Gruppe,
   jeder Retry mit eigener Fälligkeit eine weitere.
   - Innerhalb eines Rangs ordnet die früheste Anlagezeit, dann die kleinste ID. Eine Gruppe, deren Fälligkeit noch
     nicht erreicht ist, wird übersprungen, bis sie es ist: Ein Retry behält seinen Platz, wird aber nicht vor Ende
     seines Backoffs vergeben. Sind die Testbearbeitungen zweier Läufe verschränkt angelegt, ist das eine Näherung.
   - **Populations-Wächter (seit 0.7.90, #181 AK11):** Ein Lauf bekommt nur, solange in seinem Wächter-Bereich
     (Läufe mit gemeinsamem Engine-Kontext) weniger als die Schwelle der Engine (50 in beiden Linien) gespielt werden.
     Ist der Bereich voll, nimmt der nächste Lauf der Reihe die freien Slots, wie `job_claim::hands_out_work()`.
     Kann der Wächter Schwelle oder Kontext nicht feststellen, gibt der Lauf nichts aus: keine Prognose
     (`unreliable`, `eta:whyguard`), ebenso nicht für Läufe hinter ihm in der Reihe. Nicht vorhergesehen: zulässige
     Fähigkeitswerte, die auf ihr Einsammeln warten; sie senken die Grenze, solange sie warten.
   - Das nächste Experiment beginnt erst, wenn das vorige nichts mehr wartend und nichts mehr auf den Slots hat.
   - Eine Testbearbeitung mit abgelaufenem Lease gilt als nach dem Backoff (`RETRY_BACKOFF`) wieder eingereiht,
     also am Ende ihres Experiments.
   - Bis 0.7.64 galt `nextruntime`, dann `timecreated`, dann `id` über alle Experimente: Das war die Reihenfolge des
     Claims, aber nicht die der Ausführungswarteschlange (#163).
   - Seit 0.7.85 (#180) behält eine wartende Testbearbeitung ihren gebundenen Engine-Versuch und setzt ihn fort.
     - Ihre behaltenen Antworten zählen in Einheiten von Testbearbeitungen von ihrer Gruppe ab
       (`eta::queued_credit()` = behaltene Antworten / Fragen je Testbearbeitung).
     - Das gilt ebenso für die eigene Arbeit und für die Arbeit, die vor einem Lauf liegt.
     - Die Antworten kommen aus `question_progress` (gebundene Versuche, Eimer `queued`). Es gibt keinen zweiten
       Zähler.
2. **Kapazität** = Belegzeit im Messfenster / Fensterlänge, höchstens so viele Slots, wie Worker laufen (#160 AK07).
   - **Fenster:** max(10 min, 3 × mittlere Dauer), höchstens seit Beginn der Belegung im Fenster.
   - **Belegzeit:** Von einer Ausführung, die vor dem Fenster begann, zählt nur der Teil im Fenster. Laufende
     Testbearbeitungen zählen bis jetzt. Bis 0.7.59 zählte die ganze Dauer einer langen Testbearbeitung, die im
     Fenster endete. Das ergab mehr Slots, als Worker existierten.
   - **Ohne Messung:** Ist nichts gemessen, aber Testbearbeitungen laufen, sind diese die Kapazität.
3. **Durchspielen (seit 0.7.90, `queue_simulation`):** Testbearbeitung für Testbearbeitung, wie die Worker sie
   bekommen. Kapazität gerundet auf ganze Slots.
   - Die laufenden Testbearbeitungen halten ihre Slots: die zuletzt begonnene mit dem, was sie noch hat (mindestens
     mittlere Dauer − Zeit seit ihrem Beginn), die anderen teilen sich den Rest ihres Laufs.
   - Jeder frei werdende Slot nimmt sofort die nächste Testbearbeitung, die `job_claim` jetzt ausgäbe: Rang, dann
     Claim-Reihenfolge, nur fällige, nur aus einem Lauf, dessen Wächter-Bereich nicht voll ist. Eine wartende
     Testbearbeitung dauert die mittlere Dauer ihres Laufs, abzüglich behaltener Antworten (Gutschrift).
   - Testbearbeitungen eines Laufs, die zusammen beginnen, enden zusammen: Die Simulation geht von Ende zu Ende mit
     Anzahlen, nicht Bearbeitung für Bearbeitung. `queue_simulation_test` vergleicht sie mit einer Referenz, die jedem
     freien Slot einzeln die nächste Testbearbeitung gibt (300 Fälle mit Rängen, Bereichen, Fälligkeiten, Gutschrift).
   - Ein Lauf ist fertig, wenn seine letzte Testbearbeitung endet („slotgebunden“).
   - **Bis 0.7.89:** Erst wurde alle laufende Arbeit über alle Slots verteilt, dann jede Gruppe nacheinander auf allen
     Slots. Den Wächter kannte das Modell nicht. In Experiment 27 (100 Worker, Schwelle 50) bekam der CLASSIC-Lauf alle
     100 Slots, und die kurzen Läufe warteten hinter seiner ganzen Arbeit, statt auf den anderen 50 Slots zu laufen:
     fastest 143 759 s statt 2 280 s, highestsub 148 500 s statt 11 880 s (`eta_schedule_test`, Negativkontrolle).
     Seriell mit 30 Workern lag der CLASSIC-Lauf bei 494 500 s statt 480 000 s, weil die laufende Arbeit über alle
     Slots verteilt wurde.
   - **Der letzte Lauf der Installation:** Wird nach seiner letzten Testbearbeitung keine mehr ausgegeben, leert sich die
     Installation mit seinem Ende. Ist sie durch die Prozessoren begrenzt, werden seine letzten Testbearbeitungen dann
     schneller, weil weniger sich die Prozessoren teilen; ist sie durch die Slots begrenzt, nicht. Die Prognose nimmt
     die Mitte zwischen „prozessorgebunden“ (alle Arbeit bis zu seiner letzten Testbearbeitung über die Slots verteilt,
     in der Reihenfolge der Ausgabe und keine Testbearbeitung vor ihrer Fälligkeit) und „slotgebunden“; die Spanne
     enthält beide. Eine Wiederholung, die erst in einer Stunde fällig ist, endet auch prozessorgebunden nicht vorher
     (der erste Entwurf von 0.7.90 verteilte die Arbeit ab jetzt; `eta_test` hat es gefunden). Gemessen auf diesem Rechner (2 CPUs, Moodle und vier Browser auf einer
     Maschine) lag das Ende des letzten Laufs vorher bis zur Hälfte zu spät. Beide Enden stehen in der Prognose
     (`completion.slotbound`, `completion.processorbound`).
   - Arbeit anderer Läufe vor ihm: was vor seiner letzten Testbearbeitung ausgegeben wurde oder jetzt läuft, als
     Worker-Zeit; über die Slots als Kalenderzeit (#181 AK09).
4. **Spanne** = ± 1,96 Standardfehler der Arbeit bis zu diesem Lauf, mindestens ± 10 %, höchstens ± 100 %.
   - **Kleine Stichprobe:** Aus drei oder fünf Testbearbeitungen ist die Streuung selbst unsicher. Statt 1,96 gilt das
     95-%-Quantil der t-Verteilung mit n − 1 Freiheitsgraden (4,303 bei 3, 2,776 bei 5, 2,228 bei 11 beendeten); es
     wird in die Streuung eingerechnet (`eta::t975()`).
   - **Drift:** Die mittlere Dauer der letzten fünf beendeten Ausführungen (`run_figures::RECENT`) gegen die aller.
     Der Abstand geht quadratisch in den Standardfehler ein: Wird die Installation langsamer oder schneller, als es
     die ganze Stichprobe sagt, wird die Spanne breiter, statt falsch eng zu bleiben.
   - **Last:** Eine Testbearbeitung dauert so lange, wie die Installation sie lässt. Über die gesehene Streuung
     hinaus mindestens 30 % einer Testbearbeitung / √n (`eta::LOAD_SE`).
   - **Geliehen je Frage:** ± 35 % (`eta::BORROWED_SE`), bei einer bloßen Obergrenze ± 25 % der gekappten Dauer.
   - **Geliehene Dauer** (Experimentmittel): mindestens die Streuung einzelner Testbearbeitungen und 25 % des
     Mittels.
   - **Tempo:** Aus k Fragen ist es umso sicherer, je mehr es sind: relativer Standardfehler 0,5 · √(5 / k),
     mindestens 30 % (`eta::MIN_PACE_SE`). Die Engine schätzt nach jeder Antwort über alle bisherigen neu, spätere
     Fragen dauern länger als die ersten; gemessen lag das Tempo bei einem festen Test mit 120 Fragen, solange keine
     Testbearbeitung beendet war, 22 bis 51 % zu kurz. Bei einer bloßen Obergrenze der Fragen ± 50 %.
5. **Experiment** = sein spätester Lauf. **„Wartet hinter …“** nennt die Arbeit anderer Läufe vor der letzten
   Testbearbeitung des Laufs.

## Kalibrierung (Messreihe 15.11.2026)

`cli/smoke.php --strategies=classic,fastest --eta-probe=FILE [--watch-page=FILE]` auf diesem Rechner (2 CPUs, Moodle,
PostgreSQL und vier Worker-Browser auf einer Maschine), lokal, ohne andere Last. Alle 5 s ein Stand; am Ende jede
Prognose eines noch offenen Laufs gegen sein tatsächliches Ende. „In der Spanne“: |Prognose − tatsächlich| ≤ Spanne.
Auswertung je Phase: Start (nichts Eigenes beendet), Mitte, Ende (nur noch laufende Testbearbeitungen).

| Lauf | Code | Testbearbeitungen je Lauf | Prognosen | Median relativer Fehler | 90. Perzentil | in der Spanne |
|---|---|---|---|---|---|---|
| 7 | vorher | 3 | 68 | 0,48 | 2,18 | 96 % (Spannen meist ± 84–100 %) |
| 11 | vorher | 12 | 234 | 0,33 | 0,94 | 59 % |
| 14 | jetzt | 3 (wie im Worker-CI) | 63 | 0,34 | 0,97 | 100 % |
| 16 | jetzt, mit angemeldetem Browser daneben | 3 | 66 | 0,44 | 0,95 | 96 % |
| 15 | jetzt | 12 | 238 | 0,18 | 0,71 | 80 % |

Lauf 15 nach Phasen: Start 98 % in der Spanne (Median-Fehler 0,15, mittlere Spanne ± 34 %); Mitte, vorläufig (Tempo
oder geliehene Dauer), 100 %; Mitte mit eigener Dauer 44 % (Median-Fehler 0,33, Spanne ± 22 %); Ende 76 %
(Median-Fehler 0,09).

**Bekannte Grenze:** Die Verfehlungen der Mitte sind fast alle der FASTEST-Lauf, der nach dem CLASSIC-Lauf allein
ausläuft: Seine Prognose liegt dann bis zum Doppelten zu spät, nie zu früh. Seine ersten Testbearbeitungen liefen
neben denen des CLASSIC-Laufs und dauerten länger als die späteren; die Dauer einer Testbearbeitung hängt hier stark
davon ab, wie viel gleichzeitig läuft. Die Drift- und Lastkomponente und die Mitte für den letzten Lauf mildern das,
heben es nicht auf. Auf einer Installation, deren Worker die Prozessoren nicht mit Moodle teilen, ist der Effekt
kleiner zu erwarten; gemessen ist das nicht.

## Zuverlässigkeit (`reliability`)

| Wert | Wann | Anzeige |
|---|---|---|
| `none` | nichts geplant | „Nichts zu schätzen“, alle Werte „—“ |
| `calculating` | noch kein Start; keine Dauer (< 3 beendet, kein Tempo); Lauf nicht gestartet; Worker da, aber noch kein Durchsatz | „Wird berechnet …“ mit Grund |
| `provisional` | eigene Dauer fehlt (Experimentmittel oder Tempo) bei diesem Lauf oder bei Arbeit vor ihm; oder die Prognose weicht unerklärt von der beobachteten Fragenrate ab (0.7.90) | Schätzung, als vorläufig markiert, mit Grund |
| `estimate` | eigene oder Strategie-Dauer bei ihm und allem davor | „≈ …“ mit Spanne |
| `unreliable` | angehalten (Circuit Breaker/Fehler), pausiert, keine Kapazität (kein Worker, nichts läuft), oder der Populations-Wächter gibt für ihn oder einen Lauf vor ihm nichts aus (0.7.90) | keine Prognose, Grund; zählt nicht von selbst herunter |
| `recoverable` | nichts mehr zu spielen, aber Bearbeitungen angehalten (Disposition `held`) | „… angehalten: fortsetzbar, sobald die Ursache behoben ist“, keine Prognose |
| `final` | nichts mehr offen | tatsächliches Ende, Rest 0 |

## Aufwand

Je Poll eine feste Zahl von Abfragen, unabhängig von der Zahl der Läufe (#160 AK12), alles `GROUP BY`:
- Testbearbeitungen je Lauf und Status;
- beendete Ausführungen je Lauf;
- die letzten fünf beendeten Ausführungen je Lauf (`ROW_NUMBER() OVER (PARTITION BY runid …)`, PostgreSQL und
  MariaDB/MySQL 8);
- erste Starts;
- Belegzeit im Fenster;
- laufende Testbearbeitungen mit ihren Starts (Summe und spätester);
- Gruppen der Warteschlange;
- Fragen über `question_progress` (zwei Abfragen plus Vorladen der Grenzen).
- Wächter-Bereiche der übernehmbaren Läufe: eine Abfrage der Scale-Maps (seit 0.7.90). Nur ein Lauf ohne Scale-Map
  (nicht materialisiert) wird einzeln über seinen Test gelesen, wie `population_guard::state()` es tut.

`eta_test::test_the_query_count_does_not_grow_with_runs` prüft 1, 10 und 40 Läufe.

## Aktualität

Jeder Snapshot trägt seinen Zeitpunkt („Stand …“). Schlägt ein Poll fehl, markiert die Seite die Angaben sofort als
möglicherweise veraltet (`eta:stale`), bevor nach drei Fehlern das Aktualisieren stoppt.

## Tests

- **`tests/eta_test.php`** (gestellte Uhr, echte Zeilen):
  - Screenshot #84–#88: Die alte Methode gibt #86 über 2 h; die neue gibt ihm 3 Testbearbeitungen, ≈ 75 Fragen und
    3 min Worker-Zeit und Fertigstellung in Minuten.
  - Umnummerieren und Hinzufügen anderer Läufe lässt die eigene Restarbeit unverändert.
  - Claim-Reihenfolge statt Lauf-ID; Retry mit Backoff zuletzt (bis 0.7.64) bzw. an seinem Platz, sobald fällig
    (seit 0.7.65, `tests/claim_order_test.php`).
  - konkurrierendes Experiment;
  - lange Testbearbeitungen ohne Schein-Slots;
  - keine Kapazität ohne Countdown;
  - pausiert und angehalten;
  - Kalibrierung: t-Quantile gegen Tabellenwerte, Streuung aus drei Testbearbeitungen, Drift der letzten fünf;
    Ende der zuletzt begonnenen laufenden Testbearbeitung; nur laufende leihen nichts;
  - abgeschlossen; abgelaufenes Lease;
  - Abfragezahl 1/10/40 Läufe.
- **`tests/question_progress_test.php`:** 625 Fragen bei 0/1/100/624/625, 20 gegen 625, Retry, früher Stopp,
  unbekannt.
- **`cli/smoke.php --strategies=… --eta-probe=…`** (Worker-CI): mindestens zwei Läufe mit echten Workern.
  - Während des Laufs alle 5 s ein Snapshot, geprüft auf innere Widerspruchsfreiheit.
  - Am Ende die Prognosen gegen die tatsächlichen Enden: mittlerer absoluter Fehler, Median des relativen Fehlers,
    Anteil Enden in der Spanne.
- **`tests/playwright/progress_time.spec.js`:** die getrennten Spalten, die Hilfe zu den Zeitbegriffen, Tastatur,
  kleiner Bildschirm. Poll und Seite zeigen dieselben Werte.

## Stichproben, Tempo und beendete Läufe (#181, 0.7.85)

Ausgangslage: CLARA, Run 121.
- Die Seite zeigte bei 0 von 50 eingesammelten Bearbeitungen eine Schätzung „aus seinen eigenen 20 beendeten
  Testbearbeitungen“. Diese 20 waren Ausführungen, die nach einem Verbindungs-Timeout abgebrochen waren.
- Der Balken des Runs stand bei 0 %, obwohl schon etwa die Hälfte der Fragen beantwortet war.
- Beendete Runs zeigten „Nichts mehr übrig“ auch dann, wenn eine Bearbeitung angehalten war.

Was jetzt gilt:

- **Dauer-Stichprobe** (`run_figures`, `sample`/`recent`): Sie besteht nur aus ganzen Bearbeitungen. Gemeint sind
  Bearbeitungen, die
  - in einer Ausführung regulär eingesammelt wurden, also höchstens einen Start in der Historie haben,
  - eine Laufzeit haben,
  - und deren Abschluss weder technisch noch unvollständig ist (Abschlussvertrag, #179).

  Fehlgeschlagene oder abgebrochene Ausführungen und der letzte Teil einer wiederholten Bearbeitung sind keine
  Stichprobe. Sie werden als `partial` gezählt.
- **Tempo** (`pace_of`): Es misst die Antworten der laufenden Ausführungen seit ihrer Bindung, also die Antworten
  abzüglich des Serverstands beim Binden (`flyingbaseline` aus dem Server-Snapshot der `bound`-Zeile), geteilt durch
  ihre Laufzeit. Eine fortgesetzte Bearbeitung zählt ihre früheren Antworten nicht als jetzt gegebene. Fehlt einer
  laufenden Bearbeitung der Snapshot, gibt es kein Tempo.
- **Warteschlange:** Behaltene Antworten wartender Bearbeitungen werden abgezogen (#180, oben).
- **Beendeter Lauf** (`FINAL`):
  - Das Ende ist das `run_finished` des Run-Logs, sonst das Ende der letzten Ausführung. Die aktuelle Uhrzeit wird
    nie eingesetzt, und ein unbekanntes Ende bleibt unbekannt.
  - Die Dauer ist eingefroren: Ende minus erster Start.
  - Es gibt keine Restzeit, kein Band und keine Grundlage.
  - Endgültig fehlgeschlagene Bearbeitungen werden genannt („… ohne Ergebnis“).
- **Angehaltene Bearbeitungen** (`RECOVERABLE`, neu): Es ist nichts mehr zu spielen, aber Bearbeitungen sind
  angehalten (seit 0.7.90 nach persistierter Disposition, nicht nach offenem Engine-Versuch). Dann zeigt die Seite „wartet auf eine Entscheidung“ statt „Nichts mehr
  übrig“. Es gibt keine Prognose und kein Ende, für den Run wie für das Experiment.
- **Balken des Runs:** Er zeigt die Fragen, wo ihre Gesamtzahl bekannt oder geschätzt ist (`barpercent`, `barkind`).
  Wert-Text und Beschriftung nennen Fragen und die Art der Gesamtzahl. Die Bearbeitungen stehen daneben
  („3 / 50 Bearbeitungen“). Seite und Poll verwenden dieselben Felder.

## Einheiten, Bindung und Plausibilität (#181, 0.7.90)

Nacharbeitsauftrag vom 30.11.2026.

- **Stichprobe:** Nur Bearbeitungen, die der Abschlussvertrag ausdrücklich als regulär eingestuft hat
  (`completionjson` mit `class: regular`). Ein unbekanntes Urteil oder keines ist keine Stichprobe. Bearbeitungen,
  die vor dem Abschlussvertrag (0.7.85) eingesammelt wurden, werden als `legacy` getrennt gezählt.
- **Tempo ab Bindung:** Die Zeit zählt ab der `bound`-Zeile der laufenden Ausführung (`flyingbound`), nicht ab dem
  Claim. Startseite, Login und Versuchsstart liegen vor der ersten Antwort.
- **Unbekannt ist kein Wert:** Fehlt einer laufenden Bearbeitung der Serverstand bei der Bindung oder die Bindezeit,
  gibt es kein Tempo. Bis 0.7.89 wurde ein unbekannter Stand als 0 gelesen (`?? 0` vor dem Vergleich mit `null`), und
  die früheren Antworten einer fortgesetzten Bearbeitung zählten als jetzt gegebene.
- **Getrennte Einheiten:** Die Arbeit anderer Läufe vor diesem Lauf (`ahead`) ist Worker-Zeit, die Summe ihrer
  Bearbeitungszeiten. Die Kalenderzeit ist diese Arbeit geteilt durch die Slots, die sie abarbeiten
  (`aheadcalendar`, `aheadslots`). Die Seite nennt beides mit Einheit: „≈ 3 Tage Kalenderzeit (158 Tage Worker-Zeit auf
  50 Slots)“, nie 158 Worker-Tage als Wartezeit.
- **Plausibilität** (`plausibility`, je Lauf):
  - Referenz ist das lineare Modell der beobachteten Fragenrate: offene Fragen (exakt oder geschätzt, keine
    Obergrenze) mal Tempo seit Bindung, geteilt durch die Bearbeitungen im Flug.
  - Verglichen wird der eigene Teil der Prognose, also die Restzeit ohne die Kalenderzeit hinter anderen Läufen.
  - Erklärbar ist das Ende der letzten Bearbeitung auf einem Slot (bis eine Bearbeitung zum beobachteten Tempo, mindestens
    die halbe Referenz) und die Zeit bis zur spätesten noch nicht fälligen Wiederholung.
  - `consistent` (innerhalb des Endes einer Bearbeitung), `explained` (durch fällige Wiederholungen), `deviates`
    (darüber hinaus: Die Prognose wird `provisional` mit Grund `eta:whydeviates`), `unknown` (kein Tempo oder keine
    bekannte Fragenzahl: keine Referenz, nichts abgeleitet).
- **Grundwahrheit im Test** (`question_progress_test::test_the_clara_case_of_181_has_no_samples_from_broken_off_executions`):
  - Aufbau: CLASSIC mit 2500 Items, 50 Bearbeitungen, davon 48 laufend und 2 wartend, 20 vorher abgebrochene
    Ausführungen, 6 s je Frage seit der Bindung.
  - Stichprobe: keine; die 20 Ausführungen zählen als `partial`.
  - Restarbeit: 119 200 Fragen.
  - Tempo: 6,0 s. Version 0.7.89 hätte ab Claim gerechnet und 7,2 s ergeben (Negativkontrolle).
  - Prognose: 22 088 s, die Mitte zwischen prozessorgebundenem Ende (14 900 s) und slotgebundenem Ende (29 274,89 s).
    Das Band enthält beide wahren Enden, 14 900 s und 29 100 s.
  - Slotgebunden seit 0.7.90: Die laufenden Bearbeitungen kennt die Prognose nur in Summe (45,68 Sitzungen). Die
    zuletzt geclaimte hat mindestens 1 − 720/15 000 = 0,952 Sitzung offen (14 280 s), die übrigen 47 je 14 274,89 s;
    danach die zwei wartenden mit je 15 000 s. Bis 0.7.89: 29 587,5 s, Mitte 22 244 s.
  - Bekannte Grenze: Die Mindestrestzeit der zuletzt geclaimten Bearbeitung zählt ab dem Claim, nicht ab der Bindung.
    Kommt die Dauer aus dem Antworttempo (ab Bindung), ist sie damit um die Zeit zwischen Claim und Bindung zu kurz,
    hier 120 s (wahr: 14 400 s). Nicht geändert, weil die Dauer aus vollständigen Bearbeitungen ab Claim gemessen
    wird; offen für #181.


## Seit 0.7.93 (Abschlussauftrag vom 01.12.2026, §4.3)

- **Retry-Credit je Gruppe:**
  - `run_figures` liest zu jeder Gruppe der Warteschlange (Run, Fälligkeit) die Antworten, die ihre Bearbeitungen
    behalten (`kept`). Gezählt wird nach der Regel von question_progress „queued“: Engine-Versuch des Kontos auf der
    Aktivität des Runs, nicht ausgemustert.
  - Die Simulation kürzt genau diese Gruppe: die Wiederholung zu ihrer Fälligkeit. Bis 0.7.92 ging das Guthaben des
    ganzen Runs an die ersten Gruppen in Claim-Reihenfolge, also an die frischen Bearbeitungen.
- **Pace aus denselben Bearbeitungen:**
  - Zähler sind die Antworten jetzt (`flyinganswered`), Subtrahend sind die Baselines (`flyingbaseline`). Beide stammen
    aus denselben Bearbeitungen mit lebendem Lease und Bindung derselben Ausführung.
  - Ist eine davon unbekannt, gibt es keine Pace.
  - Bis 0.7.92 kam der Zähler aus allen laufenden Bearbeitungen, auch abgelaufenen.
- **Ground Truth:** `queue_ground_truth_test` spielt Experiment 27 einmal mit `queue_simulation` (Kohorten) und einmal
  mit einer im Test geschriebenen Referenz, Bearbeitung für Bearbeitung und Slot für Slot.
  - Ausgangslage: 6 × 1000, CLASSIC mit 2500 Fragen und 7500 s, 100 Slots, Wächter bei 50 bzw. aus, 50
    CLASSIC-Bearbeitungen in Arbeit, verschachtelte Claim-Reihenfolge, späte Wiederholungen mit Guthaben.
  - Beide müssen auf die Sekunde übereinstimmen.
  - Überlappend ist schneller als strikt seriell. Den Schluss bestimmt der CLASSIC-Schwanz: 3000 s + 19 Wellen ×
    7500 s.
- **Nicht hier:** Prognosefehler im echten Langlauf (T3/T5) folgt in R2.

## Stichprobe in einem Durchgang (0.7.98, #181)

Welche Ausführung eine ganze Bearbeitung ist (genau ein Start, genau ein Einsammeln, und zwar dieser Ausführung), liest
`run_figures::read()` jetzt in einem gruppierten Durchgang über die Historien der Läufe. Bis 0.7.97 waren es drei
korrelierte Unterabfragen je Historienzeile, im Statement zweimal (ganz und Altbestand). Die Bedingung ist dieselbe.
Gemessen auf PostgreSQL 16 mit 18 000 Historienzeilen von 6000 Bearbeitungen: 208–278 ms vorher, 12,5–13,6 ms nachher,
gleiche Ergebnisse (Nachweis `181-run-figures-queryplan.txt`).

Nicht angelegte Soll-Läufe (#186 AK05): Ihre Bearbeitungen stehen nicht in der Prognose. Die Restzeit heißt dann
„vorläufig“ und nennt sie. Ohne laufende Arbeit gilt „wiederaufnehmbar“, nie „abgeschlossen“.
