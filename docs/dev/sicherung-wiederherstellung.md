# Sicherung, Wiederherstellung und Rückkehr zur alten Version (#204)

[English](sicherung-wiederherstellung.en.md)

**Eine Moodle-Kurssicherung reicht nicht.** Experimente, Läufe, simulierte Personen, Traces und Ergebnisse gehören zur Website, nicht zu einem Kurs. Gesichert wird immer die ganze Website.

## Was zusammengehört

| Teil | Enthält | Ohne diesen Teil |
|---|---|---|
| Datenbank | alle Daten der Suite, der Engine und Moodles, auch Einstellungen und Dienstschlüssel | nichts wiederherstellbar |
| `moodledata` (ohne `cache`, `localcache`, `temp`, `sessions`) | Exporte, Forschungspakete, Artefakte, Löschprotokolle, Laufzeitumgebung der Simulationsprozesse | Dateien fehlen; die Laufzeitumgebung lässt sich neu einrichten |
| Programmcode: Moodle, dieses Plugin, die drei Engine-Plugins | genau die Versionen, mit denen gemessen wurde | Upgrade nötig, Vergleichbarkeit der Messung nicht gesichert |
| `config.php` | Zugang zur Datenbank, Adresse | |

## Sichern

1. Hauptschalter der Suite ausschalten (*Einstellungen > Experimentläufe aktivieren*). Es werden keine neuen Testbearbeitungen mehr ausgegeben.
2. Warten, bis die laufenden zu Ende sind (Seite *Betrieb*). Muss sofort gesichert werden, gilt der Abschnitt „Sitzungen, die beim Sichern liefen“.
3. Wartungsmodus einschalten: `php admin/cli/maintenance.php --enable`
4. Datenbank, `moodledata`, Code und `config.php` sichern:

```bash
pg_dump -Fc -f site.dump moodle                                       # PostgreSQL, pg_dump der Serverversion
mariadb-dump --single-transaction --default-character-set=utf8mb4 moodle > site.sql   # MariaDB/MySQL
tar --exclude=moodledata/cache --exclude=moodledata/localcache --exclude=moodledata/temp \
    --exclude=moodledata/sessions -cf data.tar moodledata
```

5. Prüfsummen notieren (`sha256sum`), Wartungsmodus und Hauptschalter zurückstellen.

Die Sicherung enthält Dienstschlüssel. Bewahren Sie sie wie ein Passwort auf.

## Wiederherstellen

1. Code, `config.php` und `moodledata` an ihren Platz, Datenbank einspielen.
2. `php admin/cli/purge_caches.php`, dann `php admin/cli/upgrade.php`. Erwartet: keine Aktualisierung nötig.
3. Vor dem Einschalten der Suite prüfen:
   - *Betrieb*: Zugang und Laufzeitumgebung in Ordnung. Auf einem anderen Server die Laufzeitumgebung neu einrichten lassen.
   - Hat sich die Adresse der Website geändert, die Adresse der Simulationsprozesse anpassen.
   - **Läuft die alte Website noch, den Dienstschlüssel erneuern:** *Website-Administration > Server > Webservices > Token verwalten*, Schlüssel von `catquizlab_worker` löschen, dann *Betrieb > Zugang einrichten*. Sonst gilt derselbe Schlüssel auf beiden.
4. Hauptschalter einschalten.

### Sitzungen, die beim Sichern liefen

Ihr Simulationsprozess existiert auf der wiederhergestellten Website nicht. Die Wartung nimmt die Testbearbeitung nach Ablauf der Frist zurück, schließt das Konto und lässt sie neu ausgeben. Eine späte Meldung des alten Prozesses wird abgelehnt. Doppelte Ergebnisse entstehen nicht.

## Zurück zur vorherigen Version

**Moodle kann eine Datenbank nicht herabstufen.** Der Weg zurück ist die Sicherung von vor dem Upgrade, vollständig: Datenbank, `moodledata` und Code zusammen. Nur den alten Code einzuspielen, führt zu einem Fehler von Moodle, nicht zu einer laufenden Website.

Was nach der Sicherung gemessen wurde, geht dabei verloren. Exportieren Sie es vorher als Forschungspaket.

## Nachweis

`tools/artifact_drill.sh` macht das auf einer eigenen Website: Auslieferung installieren, arbeiten, sichern, auf einer zweiten Website wiederherstellen, jede Tabelle und Datei vergleichen, die unterbrochene Testbearbeitung wieder aufnehmen. Er läuft auf PostgreSQL und MariaDB, lokal und in der CI, und fasst keine vorhandene Website an.
