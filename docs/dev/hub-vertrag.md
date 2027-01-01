# Übergabe fertiger Läufe an eine zentrale Installation (#203)

[English](hub-vertrag.en.md)

Eine Installation, die Experimente durchführt (Knoten), kann einen fertigen Lauf an eine zentrale Installation (Hub) übergeben. Der Hub berechnet alle Kennzahlen neu und nennt jede Abweichung. Ab Werk ist beides aus.

## Anbieten oder aus lassen

Der Schalter *Versuchsdurchläufe an eine zentrale Installation übergeben* (`hub_offered`, Website-Administration, Hub-Verbindung) entscheidet für die ganze Installation. Solange er aus ist, lehnen Annahme, Abfrage, Senden und Berechnen ab, mit derselben Begründung. Rolle, Adresse, Schlüssel, Webservice, Token und Fähigkeit ändern daran nichts.

**Nach einem Upgrade** von einer Version vor 2027010100 ist er aus, auch auf einer Installation, die vorher Hub war oder einen hatte. Die alten Einstellungen bleiben stehen und wirken erst wieder, wenn du den Schalter einschaltest. Bereits empfangene Läufe bleiben erhalten. `--list` und `--remove` funktionieren weiter, damit du aufräumen kannst.

## Rollen und Rechte

| | Knoten (Voreinstellung) | Hub |
|---|---|---|
| Schalter `hub_offered` | ein | ein |
| Einstellung *Rolle der Instanz* | `node` | `hub` |
| Nimmt Läufe an | nein, auch nicht mit Token und Fähigkeit | ja |
| Sendet Läufe | nur mit `cli/hub_transfer.php --submit=RUNID` | nein |
| Zusätzlich nötig | Adresse (nur `https://`, mit einem Zertifikat, dem der Server vertraut) und Schlüssel des Hubs | Dienst `local_catquizlab_hub` aktiviert, Konto freigeschaltet, Fähigkeit `local/catquizlab:hubtransfer` |

## Wer hat gesendet?

- **Die Quelle ist das Konto des Aufrufs.** Lege auf dem Hub für jede Installation ein eigenes Konto mit eigenem Token an. Teilen sich zwei Installationen ein Konto, gelten sie als eine Quelle.
- Jedes Konto sieht und wiederholt nur seine eigenen Läufe. Gleiche Zellnamen (`cellkey`) in zwei Installationen stören sich nicht.
- Angaben im Paket über die Herkunft (Name der Installation, Version) werden gespeichert, aber nicht als Nachweis verwendet.
- Die Prüfsumme (SHA-256) zeigt, dass nichts verloren ging. Sie beweist nicht, wer gesendet hat.
- **Vertrauensgrenze:** Der Hub bestätigt, dass die Kennzahlen aus den übergebenen Daten folgen. Er kann nicht bestätigen, dass die Messung so stattgefunden hat.

## Was übergeben wird

Format `catquizlab-run`, Version 2, höchstens 64 MiB. Größere Läufe gibst du als Forschungspaket weiter.

| Teil | Inhalt |
|---|---|
| Versuchsplan | Name, Stufe und Konfiguration des Experiments, Zelle, Replikation |
| Startwerte | Master-Seed und Seed des Laufs |
| Manifest | wie gespeichert: Versionen des Plugins und der Engine, Umgebung. Wurden Bearbeitungen [neu gemessen](nachmessung.md), nennt es welche, wie oft und wie die Messung davor endete |
| Personen | Zwillingskennung und -index, Ausprägung, Stratum, wahre Fähigkeit und Profil |
| Testbearbeitungen | Status, Laufzeit, vollständiger Trace mit den Antworten, Byte für Byte |
| Entscheidungen | je Ergebnis: Ende, Gültigkeit, geschätzte Fähigkeit, Standardfehler |
| Items | wahre und gespeicherte Parameter, Kategorie, Fingerabdruck |
| Skalen | Baum mit Zuordnung zu Kategorie und Subskala |
| Kennzahlen | die des Knotens, zum Vergleich |

**Nicht übergeben** werden Konten, IDs der Testversuche in der Engine und Angaben zu bedienenden Personen.

**Warum die Entscheidungen mitgehen:** Ob eine Testbearbeitung zählt, entscheidet die Engine-Installation, auf der sie stattfand. Der Hub hat diesen Datensatz nicht. Er entscheidet deshalb nicht neu, sondern rechnet von diesen Entscheidungen aus.

**Nicht angeboten:** Übergebene Läufe erscheinen nicht in den Ergebnisseiten des Hubs und werden nicht mit dessen eigenen Läufen verglichen. Dafür fehlt dort die Engine-Seite des Laufs, und ein solcher Vergleich wäre nur scheinbar einer.

## Was der Hub ablehnt

- unvollständige, unbekannte oder falsch typisierte Felder, zu lange Texte, falsche Anzahlen
- Testbearbeitungen ohne Person, Entscheidungen ohne Testbearbeitung, Skalen ohne übergeordnete Skala
- noch offene Testbearbeitungen und Pakete einer anderen Formatversion

Abgelehnt wird immer das ganze Paket. Die Antwort nennt die Stelle, nicht den Wert.

## Wiederholung, Konflikt, Abbruch

| Fall | Ergebnis |
|---|---|
| Dasselbe Paket noch einmal | dieselbe Antwort, kein zweiter Eintrag |
| Anderer Inhalt für denselben Lauf | abgelehnt, der vorhandene Eintrag bleibt unverändert |
| Abbruch beim Speichern | nichts bleibt zurück; erneut senden |
| Abbruch beim Berechnen | Stand *fehlgeschlagen*, Moodle versucht es erneut; bis dahin gibt es keine Kennzahlen |
| Ersetzen | `cli/hub_transfer.php --remove=EINTRAG` auf dem Hub, dann neu senden |

Eintrag, Paket und Rechenauftrag entstehen in einer Transaktion. Fertig ist ein Eintrag erst zusammen mit seinen Kennzahlen.

## Einträge aus älteren Versionen

Bis Version 2026122500 legte der Hub empfangene Läufe als Experiment „Hub-Eingang“ ab. Vorhandene bleiben, wie sie sind. Eine Quelle wird ihnen nicht nachträglich zugeordnet, weil sie nicht aufgezeichnet wurde.
