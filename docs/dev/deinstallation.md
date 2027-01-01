# Deinstallation und Neuinstallation (#204)

[English](deinstallation.en.md)

## Vorher

1. Laufende Experimente beenden oder pausieren und warten, bis kein Simulationsprozess mehr arbeitet.
2. Ergebnisse exportieren, die bleiben sollen. **Die Deinstallation löscht alle Experimente, Läufe, Traces und Ergebnisse der Suite.**
3. Die Website sichern, siehe [sicherung-wiederherstellung.md](sicherung-wiederherstellung.md).
4. Experimente, deren Spuren auch aus der Engine verschwinden sollen, vorher mit „Vollständig löschen“ entfernen. Nach der Deinstallation weiß niemand mehr, welche Skalen und Items zu welchem Lauf gehörten.

## Was die Deinstallation tut

| | |
|---|---|
| Konten simulierter Personen (`@catlab.invalid`) | gesperrt, Passwort entfernt, Sitzungen beendet. Nicht gelöscht, weil Testversuche und Fragen auf sie verweisen. |
| Technisches Konto `catquizlab_worker`, seine Schlüssel und seine Rolle | gelöscht |
| Dienste, Fähigkeiten, Aufgaben, Einstellungen, Tabellen und Dateien des Plugins | gelöscht |
| `moodledata/local_catquizlab`, `moodledata/catquizlab` (Laufzeitumgebung, Protokolle, Artefakte) | gelöscht |

## Was bleibt

- Kurs, Aktivitäten, Fragen und Skalen von Experimenten, die vorher nicht vollständig gelöscht wurden
- die gesperrten Konten
- Einstellungen der Website, die die Einrichtung eingeschaltet hat: Webservices, REST und die Anmeldeart „Webservice“. Andere Dienste können sie brauchen. Schalten Sie sie nur ab, wenn das nicht der Fall ist.

Die Konten lassen sich später über *Nutzer/innen > Bulk* löschen, Filter E-Mail-Adresse `@catlab.invalid`.

## Neu installieren

Eine neue Installation legt eigene Konten an. Die alten bleiben gesperrt. Frühere Ergebnisse kommen nur über eine Wiederherstellung der Sicherung zurück.

Geprüft auf PostgreSQL und MariaDB mit `tools/artifact_drill.sh`: installiert, gearbeitet, deinstalliert, neu installiert. Fremde Konten, Rollen, Dienste, Schlüssel, Einstellungen und Dateien blieben unverändert.
