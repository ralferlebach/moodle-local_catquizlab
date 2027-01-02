# Kurssperre, Kapazitätsanteile und Pakete (#217, #218, #219)

Drei Bausteine regeln, was die Suite gleichzeitig tut. Sie werden immer in dieser Reihenfolge genommen: Laufsperre
(`local_catquizlab_setup`), Kapazitätsanteil (`work_budget`), Kurssperre (`course_gate`), Kettenzeile (`mass_chain`),
Zeilen der Versuche. Kein Baustein wartet auf einen, der vor ihm steht.

## 1 Kurssperre (`course_gate`)

Solange ein Kurs umgebaut wird, ist keine simulierte Person darin. Die Sperre gilt je Kurs, nicht je Installation.

| Zustand | Bedeutung | Neue Versuche des Kurses | Laufende Versuche des Kurses | Andere Kurse |
|---|---|---|---|---|
| `open` | Normalbetrieb | ja | spielen | unberührt |
| `closing` | Umbau angemeldet, es wird gewartet | nein | halten beim nächsten Abruf einer Antwort | unberührt |
| `changing` | Umbau in einer Transaktion | nein | halten | unberührt |
| `checking` | geschrieben, die Sicht des Kurses wird geprüft | nein | halten | unberührt |

Ein Versuch hält dort, wo der Worker keine Seite offen hat: beim Abruf der Antwort (`oracle_answer`, Antwort `hold`). Das
Halten wird je Versuch und Ausführung in `local_catquizlab_gatehold` vermerkt; erst wenn jeder laufende Versuch des Kurses
hält oder beendet ist, beginnt der Umbau. Ein Versuch, dessen Lease abgelaufen ist, zählt noch 5 s mit: Ein Lebenszeichen des
Workers kann in der letzten Sekunde unterwegs sein. Danach lässt sich die Lease nicht mehr verlängern. Hält einer
binnen 45 s nicht, wird nichts geändert und die Einrichtung später wiederholt.

Die Zeile der Kurssperre wird überall über ihre Nummer gefunden, auch dort, wo zugleich ihr Zustand verglichen wird
(`COALESCE(state, '')`). MariaDB nahm sonst den Index auf dem Zustand und sperrte dort zuerst; von zwei Einrichtungen im selben
Moment endete eine mit einem Deadlock. Dasselbe gilt für jedes andere „vergleichen und setzen“ über eine Nummer und eine Spalte,
die in einem Index steht.

### Was gleichzeitig laufen darf

| | Einrichtung im selben Kurs | Umbau im selben Kurs | Versuche im selben Kurs | Einsammeln, Auswerten | Alles in anderen Kursen |
|---|---|---|---|---|---|
| Aktivität oder Abschnitt anlegen, Sichtbarkeit ändern, Aktivität löschen | nacheinander | nacheinander | halten an | ja | ja |
| Materialisieren, Personen anlegen, Versuche planen | ja | ja | ja | ja | ja |
| Versuch spielen | ja | hält an | ja | ja | ja |
| Einsammeln, Auswerten, Exportieren, Snapshots | ja | ja | ja | ja | ja |
| Zurücksetzen und Löschen eines Laufs | Laufsperre | Löschen der Aktivität über die Sperre | Lauf vorher gestoppt | Laufsperre | ja |

Früher angelegte Kurse je Lauf werden als Ganzes gelöscht; darin gibt es niemanden mehr, der etwas sehen könnte. Dafür
braucht es keine Sperre.

### Wenn der Prozess stirbt

- `closing`: Es wurde nichts geändert. Nach 120 s ohne Fortschritt wird der Kurs wieder geöffnet; der alte Besitzer kommt
  nicht mehr weiter, weil jeder Schritt Besitzer und Generation vergleicht.
- `changing`, `checking`: Beweis ist die Datenbanksperre `local_catquizlab_section`, die an der Verbindung des Besitzers
  hängt. Ist sie zu haben, hat die Datenbank die Änderung verworfen oder bestätigt. Der Minutentakt prüft dann die Sicht
  des Kurses und öffnet. Kein Zeitablauf entscheidet das.
- Der Umbau erscheint mit Wartezeit, Dauer, Prüfzeit und Zahl der haltenden Versuche im Laufprotokoll, ohne Personen.

### Wenn Moodle seinen Strukturcache nicht sperren kann

Eine Kursänderung leert den Strukturcache des Kurses. Der erste Aufruf danach baut ihn neu auf und nimmt dafür eine Sperre von
Moodle. Mit Dateisperren legt Moodle dabei einen Unterordner an. Legen zwei Prozesse denselben Ordner im selben Moment an,
bekommt einer `ex_unabletolock`, obwohl niemand die Sperre hält und ohne zu warten. Das betrifft nur den kalten Cache; mit
warmem Cache nimmt Moodle keine Sperre.

| Wer den Fehler bekommt | Was geschieht |
|---|---|
| Prüfung des Kurses in der Kurssperre, Einrichtung | `course_structure` sieht nach 50, 200 und 800 ms noch einmal nach. Andere Fehler gehen sofort weiter. |
| Kursänderung, die danach noch immer nicht prüfen kann | Der Kurs bleibt zu, mit dem Grund `structure-locked`. Der nächste Minutentakt prüft und öffnet; die Sperren anderer Kurse warten nicht darauf. |
| Einrichtung eines Laufs | gilt als vorübergehend: höchstens 3 Wiederholungen, kein Fehlschlag, Grund `course-structure-locked` |
| Worker | öffnet die Seite erneut. Moodle antwortet mit HTTP 404, der Worker erkennt den Fehlercode. Jede andere 404 bleibt endgültig. |

Die Laufprotokollzeile der Änderung nennt, wie oft und wie lange nachgesehen wurde (`missed`, `missedms`, `missedcold`).

`tests/course_gate_test.php` spielt zwei Versuche und eine Kursänderung in getrennten Prozessen, mit kaltem und warmem Cache, mit
Bestätigung und mit Zurückrollen, und gibt je Durchgang eine Zeitachse aus: Versuche ohne Personen (`A`, `B`), Wartezeit auf die
Sperre, Dauer, Datenbankabfragen, Freigabe.

`tests/course_race_test.php` hält die Änderung vor dem Commit, nach dem Commit und nach dem Zurückrollen an. Währenddessen
geschieht in eigenen Prozessen alles andere: ein Lauf wird angehalten und fortgesetzt, alles wird pausiert und fortgesetzt, ein
Lebenszeichen verlängert eine Lease, eine abgelaufene bleibt verloren, zwei Personen bestätigen dieselbe Wiederaufnahme, und ein
verspäteter Bericht trifft ein. Zwei Läufe im Kurs und einer in einem anderen werden dabei gespielt; jeder öffnet die Seite seiner
eigenen Aktivität. Beide Tests laufen in der CI auf MariaDB und PostgreSQL.

**Was das nicht erklärt:** Im Labor wurde genau dieser Fehler erzeugt. Dass er hinter den HTTP 500 auf CLARA steckt, ist nicht
belegt. Moodle beantwortet ihn mit 404, und CLARA hat eigene Protokolle, die hier nicht vorliegen. Beides bleibt getrennt.

„Ungültige Kursmodul-ID“ beendet eine Ausführung, nicht den Versuch: Person, Engine-Versuch und Antworten bleiben, der Versuch
wird fortgesetzt. Nur eine Aktivität, die nachweislich fehlt oder zu etwas anderem gehört, gilt als endgültiger Fehler.

## 2 Kapazitätsanteile (`work_budget`)

| Arbeit | Braucht | Grenze | Braucht nicht |
|---|---|---|---|
| Einrichtung eines Laufs | Cron-Prozess, Schreiblast, Kurs | `setup` | Worker |
| Massenarbeit: Planen, Auswerten, Snapshots, Export | Cron-Prozess, Lese- und Schreiblast | `bulk` | Worker |
| Versuch | Worker-Platz mit Browser, Webanfragen | `worker_capacity`, `worker_registry` | Cron-Prozess |
| Abschluss, Aufräumen, Steuerung (Stopp, Einsammeln, Löschen) | Cron-Prozess | keine: dafür ist die Reserve | |

Alle Anteile zusammen sind einer weniger als `task_adhoc_concurrency_limit` (Standard 3, also 2 Anteile). Bei nur einem
Prozess gibt es einen Anteil und keine Reserve; dann verhindern die Pakete, dass Steuerung lange wartet. Die Einstellung
„Gleichzeitig eingerichtete Läufe“ (`setup_slots`, 0 = automatisch, höchstens 2) kann die Reserve nicht aufbrauchen.

| Messwert | Schwelle | Wirkung | Begründung |
|---|---|---|---|
| Lastschutz der Worker | aktiv | 1 Anteil | Der Server meldet Überlast; Einrichtung erhöht sie. |
| Datenbankverbindungen | 85 % von `max_connections` | 0 Anteile | Der Rest gehört Menschen und Workern. |

Wer keinen Anteil bekommt, scheitert nicht. Er wartet, wird nach 15 bis 180 s mit gestreuten Zeiten erneut gefragt und beim
Freiwerden sofort geweckt. Wer am längsten wartet, kommt zuerst. Ein Anteil gehört der Datenbankverbindung seines
Prozesses: Stirbt er, wird der Anteil zurückgenommen, vorher nicht, egal wie lange die Arbeit dauert. Das gilt auch für
„Jetzt einrichten“ auf der Seite.

Ist der Kurs belegt, wird die Einrichtung bis zu 60-mal im Abstand von 20 bis 120 s wiederholt, ohne als Fehlversuch zu zählen.

Die Lastprobe `cli/capacity_probe.php` misst dieselbe Arbeit ohne und mit Anteilen und endet mit 1, wenn eine der vorher
festgelegten Grenzen verletzt ist.

## 3 Pakete (`mass_chain`)

Eine Zeile in `local_catquizlab_chain` je Gegenstand, Phase und Generation hält Cursor, Ist und Soll. Eine Aufgabe erledigt ein
Paket. Datenänderung und Cursor sind ein Commit, danach wird die nächste Aufgabe eingereiht. Stirbt der Prozess dazwischen,
schließt der Minutentakt die Lücke. Ein Paket, das scheitert, wird nach 30, 60, 120 … Sekunden ab derselben Stelle wiederholt
und nie übersprungen; nach sechs Fehlern bleibt die Kette mit Grund stehen, bis jemand sie fortsetzt.

### Alle Massenvorgänge

| Vorgang | Form | Grenze je Paket |
|---|---|---|
| Sweep anlegen | unteilbar: eine Transaktion, ein Datensatz je Lauf | Laufzahl des Entwurfs |
| Entwürfe starten | Kette `start_drafts` | 25 Läufe |
| Skalen und Fragen anlegen | unteilbar: Die Engine prüft den Pool als Ganzes; bestätigt, nicht wiederholt | ein Lauf, neue Aufgabe nach 90 s |
| Personen ziehen | unteilbar: eine Folge von Zufallszahlen | ein Lauf |
| Konten und Einschreibungen | Pakete der Einrichtung | 200 Personen |
| Versuche planen | unteilbar: eine SQL-Anweisung | ein Lauf |
| Fehlgeschlagene Versuche wieder einreihen | Kette `requeue_failed` | 500 Versuche |
| Unvollständige Versuche wieder einreihen | Kette `requeue_incomplete` | 500 Versuche; höchstens 2.500 je Bestätigung |
| Angehaltene Läufe freigeben | Kette `release_held_runs` | 10 Läufe |
| Versuche eines freigegebenen Laufs | Kette `release_failed` | 500 Versuche |
| Gestoppte Versuche fortsetzen | Kette `resume_cancelled` | 500 Versuche |
| Wartende Versuche nach einem Stopp schließen | Kette `close_queued` | 500 Versuche; der Stopp gilt sofort |
| Einsammeln | Kette `collect_run` | 50 Versuche |
| Auswerten eines Laufs | unteilbar: Verteilungsmaße brauchen alle Versuche; ein Commit | ein Lauf |
| Snapshots | Pakete nach Zeit | nach 60 s ab dem nächsten Lauf |
| Export, Forschungspaket | unteilbar: eine Datei, zeilenweise geschrieben, erst vollständig sichtbar | ein Lauf oder Experiment |
| Trace-Übersichten und Engine-Messwerte nachtragen | Pakete mit Cursor, schon vorher | feste Anzahl je Aufgabe |
| Spurensuche nach fehlenden Traces | je Takt begrenzt, schon vorher | feste Anzahl je Takt |
| Löschen eines Experiments | Pakete | ein Lauf oder 200 Konten |
| Zurücksetzen eines Laufs | unteilbar: Die Engine-Objekte eines Laufs gehören zusammen; der Lauf ist vorher gestoppt | ein Lauf |
| Erneut messen | Kette `remeasure` | 25 Versuche |
| Log-Einträge löschen | Kette `logcleanup` | 20.000 Zeilen oder 5 s |
| Alles stoppen | ein Commit je Versuch, der gerade gespielt wird | so viele, wie Worker laufen; der Stopp gilt sofort |
| Auskunft und Löschung nach DSGVO | unteilbar: ein Konto, ein Commit | ein Konto, 500 Testpersonen je Anweisung |
| Snapshots in Ordnung halten | nach Zeit | 300 s je Durchgang, ein Experiment nach dem anderen |
| Übergebenen Lauf berechnen (zentrale Installation, ab Werk aus) | unteilbar: ein Paket, ein Commit | ein Lauf |

Seiten nehmen höchstens ein Paket an, der Rest ist Hintergrundarbeit. Kein Paket liest den ganzen Bestand: Jedes beginnt hinter dem
Cursor und liest höchstens so viele Datensätze, wie es bearbeitet. `test_docs_contract.py` prüft, dass jede Kette in dieser
Tabelle und in der englischen steht.

### Gemessen

`tests/mass_reference_test.php` führt dasselbe Experiment zweimal durch. Beim zweiten Mal wird der Prozess dreimal getötet: beim
Anlegen der Konten, beim Wiedereinreihen und beim Einsammeln. Personen, Antworten, Kennzahlen und Export sind danach gleich. Jeder
Lauf der CI schreibt die Prüfsummen und den jeweils größten Aufwand in sein Protokoll („Mass work (#219)“), auf beiden Datenbanken.

Mit 1.000 Personen in Paketen zu 200 (Testrechner, 02.01.2027; Speicher über dem Stand davor):

| Vorgang | PostgreSQL | MariaDB | Abfragen | Speicher |
|---|---|---|---|---|
| Sweep anlegen | 13 ms | 10 ms | 20 | 1 MB |
| Einrichten, größtes Paket | 2,9 s | 2,2 s | 7.227 | 9 MB |
| Vorschau der unvollständigen Versuche | 14 ms | 11 ms | 14 | 1 MB |
| Wieder einreihen, größtes Paket | 19 ms | 34 ms | 26 | unter 1 MB |
| Einsammeln, größtes Paket (200 statt 50 Versuche) | 5,9 s | 2,0 s | 12.210 | 2 MB |
| Auswerten, ganzer Lauf | 0,6 s | 0,4 s | 4.148 | 7 MB |
| Kennzahlen und Export lesen, ganzer Lauf | 2,7 s | 2,1 s | 13.100 | 32 MB |

### Bestätigte Auswahl (`incomplete_recovery`, #221)

„Alle unvollständigen Versuche erneut anstellen“ ändert nur die Versuche, die in der Vorschau standen.

1. Die Vorschau liest höchstens 2.500 Versuche, je 500 auf einmal, und bildet eine Prüfsumme aus Zustand, Ausführung, Lease und
   Konto jedes Versuchs. Was darüber liegt, wird gezählt und für die nächste Bestätigung genannt.
2. Die Bestätigung liest unter einer Sperre je Lauf noch einmal: zuerst, was schon bestätigt ist, dann die Versuche. So gilt keine
   Auswahl ein zweites Mal, die inzwischen erledigt ist. Nur bei gleicher Prüfsumme wird jeder Versuch in
   `local_catquizlab_recovery` eingetragen. Sonst wird nichts geändert und die Vorschau neu gezeigt. Dieselbe Bestätigung ein
   zweites Mal ändert nichts.
3. Jedes Paket liest jeden Versuch unter Sperre noch einmal. Hat sich einer geändert, bleibt er, wie er ist, und seine Zeile
   nennt den Grund. Änderung, Verlauf und Zeile sind ein Commit.

Eine abgelaufene Lease beweist nicht, dass ihr Worker zu Ende ist. Zurückgenommen wird ein solcher Versuch nur, wenn das Ende des
Prozesses feststeht. Die übrigen nennt die Vorschau; um sie kümmert sich die automatische Wiederaufnahme.

Was in ein Paket passt, wird sofort erledigt, wie bisher. Seiten nehmen höchstens ein Paket an; der Rest läuft im Hintergrund.
