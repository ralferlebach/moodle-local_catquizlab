# Vertrauensgrenzen: wer darf was, und was verlässt die Website (#204, #205, #222, #223)

[English](vertrauensgrenzen.en.md)

## Rechte

Alle Rechte gelten für die ganze Website. Die Rolle Manager hat sie von Anfang an, ausgenommen die beiden für Dienste.

| Recht `local/catquizlab:…` | Erlaubt |
|---|---|
| `view` | Seiten lesen |
| `edit` | Versuchspläne anlegen und ändern |
| `execute` | Versuchsdurchläufe starten, anhalten, abbrechen, wiederholen; einzelne Betriebswerte |
| `export` | Daten herunterladen, auch das Reproduzierbarkeitspaket |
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
- Gesendet wird nur, wenn das Zertifikat der Gegenseite gültig ist und von einer bekannten Stelle stammt (`http_client`; Moodles
  `\curl` prüft das von sich aus nicht). Eine eigene Zertifizierungsstelle gehört in `moodleorgca.crt` im Datenverzeichnis, in
  `curl.cainfo` der `php.ini` oder in die Liste des Systems. Dasselbe gilt für den Schlüssel des Hubs.
- Der Schlüssel steht in keiner Seite, in keinem Protokoll und auf keiner Kommandozeile.

## Was ein Worker-Aufruf erreicht (#222)

Das Konto und sein Schlüssel sagen nur, dass der Aufrufer ein Worker ist. Welche Testbearbeitung er lesen oder ändern darf, sagt
erst der Aufruf: Worker-ID, Ausführung (`executionid` der Übernahme) und Generation des laufenden Prozesses. `lease_fence::caller()`
prüft alle drei gegen die Datenbank, dazu den Status und die Frist der Lease. Fehlt etwas oder passt es nicht, wird der Aufruf abgelehnt.

| Dienst `local_catquizlab_…` | Gebunden an | Bei fremdem oder abgelaufenem Aufruf |
|---|---|---|
| `job_claim` | Worker-ID und Generation; die Zulassung des Prozesses steht in der Registrierung | kein Auftrag |
| `worker_heartbeat` | Worker-ID und Generation; verlängert nur die Lease der eigenen Ausführung | `known: false` oder `leaselost` |
| `sitting_state` | Worker-ID, Ausführung, Generation, gültige Lease | `not-lease-holder`, für vorhandene und nicht vorhandene Testbearbeitungen gleich |
| `sitting_bind` | dasselbe, geprüft unter der Sperre der Testbearbeitung | keine Bindung |
| `oracle_answer` | dasselbe, dazu Lauf, Engine-Versuch und Frage | keine Antwort |
| `diagnose_attempt` | dasselbe, vor und nach dem Nachspielen | `not-lease-holder`, nichts wird nachgespielt |
| `job_complete` | dasselbe, geprüft unter der Sperre der Testbearbeitung | nicht übernommen |

- **Diagnose:** Je Ausführung wird die Frageauswahl höchstens einmal nachgespielt, auf der ganzen Website immer nur eine zugleich, und
  alles wird zurückgerollt. Der Worker erfährt einen Grund als Code und die Klasse des Fehlers. Meldung, Datei, Zeile und Aufrufliste
  bleiben in der Historie auf dem Server. PHP-Code des Plugins ruft `engine_dryrun` direkt auf und ist davon nicht betroffen.
- **Berichte:** Die Meldung ist auf 4000 Zeichen begrenzt, die Diagnose auf 60 000 Bytes und auf die Felder, die ein Worker kennt.
  Jedes Feld hat seine Form (`worker_report`): Was eine andere hat, fehlt, beim Speichern und beim Lesen älterer Zeilen.
  Das gilt auch innerhalb dessen, was der Browser sah: `browser.statuses` ist eine Liste von Antworten (`status`, `url`, `at`),
  `browser.submits` enthält Zähler nach Namen und die letzten Absendungen.
  Was nur der Server feststellt, kann ein Worker nicht setzen. Ein verspäteter Bericht wird je Ausführung und Grund einmal vermerkt,
  ein Bericht zu einer fremden Testbearbeitung gar nicht.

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

## Namen und Texte aus Dateien

Ein importierter Versuchsplan kann jeden Text enthalten. Gespeichert wird er, wie er ist; jede Seite gibt ihn als Text aus.
`html_writer::select()` maskiert seine Einträge nicht, deshalb nehmen die Seiten `output\menu::select()`. Die statische Analyse
lehnt beides ab, was daran vorbeigeht (`moodle-select-unescaped-labels`, `moodle-curl-unverified-tls`).

## Dateien neben den Seiten

Moodle wird als ganzes Verzeichnis ausgeliefert. Jede PHP-Datei, die keine Seite ist, bricht über das Web sofort ab oder
deklariert nur Klassen und Funktionen (`tests/web_reach_test.php`). Tests und Entwicklungswerkzeuge fehlen im Archiv
(`tools/release_archive.py`).

## Browser ohne Sandbox

Der Worker startet Chrome mit `--no-sandbox`, weil Webserver-Konten die nötigen Namensräume meist nicht anlegen dürfen. Der
Browser öffnet nur die eigene Website. Einzelheiten und Restrisiko: [worker-runtime.md](worker-runtime.md).

## Prüfungen

`tests/service_contract_test.php` (jeder Webservice verweigert ohne Recht), `tests/worker_lease_scope_test.php` (jeder Dienst des
Workers über die echte Registrierung, eigener und fremder Aufruf), `tests/worker_report_test.php`, `tests/http_client_test.php`, `tests/menu_test.php`, `tests/site_authority_test.php`,
`tests/simulated_account_test.php`, `tools/coverage/http_parts.py` (`refused`: jede Aktion jeder Seite ohne Recht, ohne
Schlüssel und als Link ändert keine Zeile der Datenbank; `elsewhere`: jede andere Datei über das Web).
