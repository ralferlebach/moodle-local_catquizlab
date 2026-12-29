# Personenbezogene Daten im Plugin (#206)

[English](datenschutz.en.md)

Im Plugin kommen zwei Arten von Konten vor. Der Privacy-Provider (`classes/privacy/provider.php`) trennt sie:

- **Bedienende Personen** haben ein Experiment angelegt, einen Lauf gestartet, etwas importiert, pausiert, exportiert oder begründet. Das sind personenbezogene Daten.
- **Simulierte Personen** sind Konten, die das Plugin für eine Messung anlegt, erkennbar an der reservierten Adresse `@catlab.invalid`. Hinter ihnen steht niemand. Keine Anfrage findet sie, und keine löscht mit ihnen Ergebnisse.

## Was eine Löschung tut

| Daten | Auskunft | Löschung | Grund |
|---|---|---|---|
| Wer etwas getan hat: `experiment`, `run`, `preset`, `exportlog` (`usermodified`); `runlog`, `execqueue`, `provenance`, `retired`, `globalop`, `importlog` (`userid`); `classicref` (`usercreated`, `userrevoked`) | ja | Konto wird 0, die Zeile bleibt | Eine Messung muss erklärbar bleiben: dass pausiert, importiert oder ausgeschlossen wurde. Wer es war, gehört nicht dazu. |
| Freitext dazu: `provenance.note`, `retired.note`, `globalop.reason`, `classicref.note`, `classicref.revokereason` | nur der eigene | geleert | Kann Angaben zur Person enthalten. |
| Einträge in JSON: `runlog.detail`, `attemptlog.diagnosis` (und die lesbare Zeile `attemptlog.detail`) | ja | Konto 0, Notiz entfernt, Rest unverändert | wie oben |
| Aktionsspur `debug` | ja | Zeilen gelöscht | Dient nur der Fehlersuche und wird ohnehin nach Tagen gelöscht. |
| Dateien des Plugins (`files.userid`) | über Moodles Dateiverwaltung | Konto entfernt, Datei bleibt | Enthält Messdaten, keine Angaben zur Person. |
| Löschprotokolle `moodledata/local_catquizlab/deletions/experiment-*.jsonl` | – | Konto 0, Notiz entfernt | Der Nachweis der Löschung bleibt. |
| `person.moodleuserid` mit **echtem** Konto (von Hand verknüpft) | ja | Verknüpfung gelöst. Offene Testbearbeitungen werden abgebrochen, mit Grund in der Historie. Abgeleitete Ergebnis-Snapshots des Laufs werden verworfen. | Der Datensatz bleibt, weil Testbearbeitungen, Zwillingspaare und Ergebnisse auf ihn verweisen. Die Fähigkeit darin ist simuliert und war nie die der Person. |
| `person.moodleuserid` mit simuliertem Konto | nein | unverändert | Niemandes Daten. |

Jedes Konto wird in einer Transaktion bearbeitet. Das Löschprotokoll folgt nach dem Commit, damit eine abgebrochene Anfrage keine Datei ändert. Seeds, Antworten, Schätzungen und eingefrorene Ergebnisse ändern sich nicht.

## Was die Website verlässt

- **Zentrale Installation (Hub):** nur wenn Adresse und Schlüssel eingetragen sind und jemand einen Lauf sendet. Übertragen werden Versuchsplan, Seed, simulierte Personen und Ergebnisse, keine Konten, Namen oder Adressen bedienender Personen.
- **Exporte und Forschungspakete** enthalten keine Konten bedienender Personen.

## Aufbewahrung

- Aktionsspur und Logs: siehe [log-datenschutz.md](log-datenschutz.md).
- Alles andere bleibt, bis das Experiment oder der Lauf gelöscht wird, siehe [loeschen.md](loeschen.md).

## Neue Spalte mit einem Konto

Sie gehört in `provider::ACTORS`. `tests/privacy/provider_test.php` liest das tatsächliche Schema und schlägt fehl, wenn eine Spalte `userid`, `usermodified`, `usercreated`, `userrevoked` oder `moodleuserid` nicht angegeben ist.
