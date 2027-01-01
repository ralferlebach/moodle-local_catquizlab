# Vertrauensgrenzen: wer darf was, und was verlässt die Website (#204, #205)

[English](vertrauensgrenzen.en.md)

## Rechte

Alle Rechte gelten für die ganze Website. Die Rolle Manager hat sie von Anfang an, ausgenommen die beiden für Dienste.

| Recht `local/catquizlab:…` | Erlaubt |
|---|---|
| `view` | Seiten lesen |
| `edit` | Versuchspläne anlegen und ändern |
| `execute` | Versuchsdurchläufe starten, anhalten, abbrechen, wiederholen; einzelne Betriebswerte |
| `export` | Daten herunterladen |
| `purge` | Experimente und Versuchsdurchläufe löschen, mit Eingabe des Namens |
| `operateglobal` | alle Ausführungen zugleich pausieren, stoppen, fortsetzen |
| `debug` | die Aufzeichnung der Bedienung lesen |
| `manage` | die Suite in der Navigation sehen |
| `worker`, `hubtransfer` | nur für die Konten der Webservices; keine Rolle hat sie von selbst |

**Nur Websiteadministratoren** (`moodle/site:config`) legen fest, welche Programme der Server startet und an welche Adresse der
Dienstschlüssel geht: Pfade zu Node und PHP, Worker-Adresse, Einrichtung des Zugangs und der Laufzeitumgebung. Andere sehen
diese Werte, haben aber kein Eingabefeld dafür.

Was etwas ändert, nimmt der Server nur als POST mit Sitzungsschlüssel an. Ein Link ändert nichts.

## Der Dienstschlüssel des Workers

- Er gehört dem Konto `catquizlab_worker`, das nur den Dienst `local_catquizlab_worker` benutzen darf.
- Er geht nur an die eigene Website, an denselben Rechner oder an eine Adresse aus der `config.php`:

  ```php
  $CFG->local_catquizlab_worker_origins = ['http://moodle-web:8080'];
  ```

- Weiterleitungen werden nicht befolgt, weder von Moodle noch vom Worker. Der Worker meldet sich auf keiner anderen Adresse an.
- Der Schlüssel steht in keiner Seite, in keinem Protokoll und auf keiner Kommandozeile.

## Simulierte Personen

- Sie sind Moodle-Konten mit der Adressendung `@catlab.invalid`. Nur solche Konten ändert das Plugin.
- Außerhalb einer Testbearbeitung sind sie gesperrt. Für jede Ausführung gibt es ein neues Zufallspasswort; danach wird das Konto
  wieder gesperrt, und seine Sitzungen enden.
- Sie können nichts außer dem, was die Kurse erlauben, in denen sie eingeschrieben sind.

## Was die Website verlässt

| Wohin | Was | Voraussetzung |
|---|---|---|
| npm-Registry und Browser-Download | nichts über die Website; geladen werden festgeschriebene Pakete mit Prüfsummen | Einrichtung oder Plugin-Upgrade |
| Zentrale Installation (Hub) | ein fertiger Versuchsdurchlauf, siehe [Hub-Vertrag](hub-vertrag.md) | `cli/hub_transfer.php --submit`, von Hand; ab Werk ausgeschaltet |
| Downloads | CSV, JSON, Forschungsdatenpaket | Recht `export` |

## Dateien neben den Seiten

Moodle wird als ganzes Verzeichnis ausgeliefert. Jede PHP-Datei, die keine Seite ist, bricht über das Web sofort ab oder
deklariert nur Klassen und Funktionen (`tests/web_reach_test.php`). Tests und Entwicklungswerkzeuge fehlen im Archiv
(`tools/release_archive.py`).

## Browser ohne Sandbox

Der Worker startet Chrome mit `--no-sandbox`, weil Webserver-Konten die nötigen Namensräume meist nicht anlegen dürfen. Der
Browser öffnet nur die eigene Website. Einzelheiten und Restrisiko: [worker-runtime.md](worker-runtime.md).

## Prüfungen

`tests/service_contract_test.php` (jeder Webservice verweigert ohne Recht), `tests/site_authority_test.php`,
`tests/simulated_account_test.php`, `tools/coverage/http_parts.py` (`refused`: jede Aktion jeder Seite ohne Recht, ohne
Schlüssel und als Link ändert keine Zeile der Datenbank; `elsewhere`: jede andere Datei über das Web).
