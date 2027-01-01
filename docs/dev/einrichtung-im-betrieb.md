# Läufe einrichten, während andere gespielt werden

[English](einrichtung-im-betrieb.en.md)

Befund vom 29.12.2026 auf CLARA: Ein Experiment mit fünf Läufen wurde gestartet. Zwei Läufe hielten nach HTTP 500 an, mit der
Meldung „Das Kursmodul der Aktivität ist nicht vorhanden“, und 14 Einrichtungen scheiterten. Es fehlte kein Kursmodul. Behoben mit
Build 2026123000.

## Ursache

Alle Läufe legen ihre Aktivität im selben Kurs an. Moodle tut das in einer Transaktion und rechnet darin sämtliche Bewertungen des
Kurses neu. Der Kurs enthält alle simulierten Personen, die je einen Test beendet haben. Auf CLARA dauerte eine Einrichtung deshalb
400 bis 575 s und brauchte rund 720.000 Datenbankabfragen. In dieser Zeit geschah zweierlei:

1. **Jede Seite des Kurses antwortete mit HTTP 500.** Die Neuberechnung liest die Kursstruktur und legt sie im gemeinsamen Cache ab,
   samt der neuen Aktivität, die bis zum Ende der Transaktion nur diese selbst sieht. Wurde die Transaktion zurückgerollt, blieb der
   Fehler, bis sich am Kurs wieder etwas änderte.
2. **Andere Einrichtungen scheiterten.** Die Zeile des Kurses war so lange gesperrt; sie warteten 50 s darauf („Lock wait timeout
   exceeded“) und wurden später gemeinsam wiederholt.

Dazu kam eine falsche Einordnung: Moodles „Ungültige Kursmodul-ID“ galt als dauerhaft. Die Testbearbeitungen wurden sofort
angehalten, der Lauf nach der dritten.

## Behebung

| Wo | Was |
|---|---|
| `test_provisioner::add_activity()` | Die Bewertungen werden beim Anlegen nicht neu berechnet, so wie Moodles eigenes Formular es bei vielen Bewertungen aufschiebt. Die Einrichtungen legen ihre Aktivität nacheinander an (Sperre `local_catquizlab_section`, 60 s; belegt: Wiederholung). Eine gescheiterte wird sofort zurückgerollt. |
| `core_compat::forget_course_structure()` | Nach einem Rollback wird die Kursstruktur neu aus der Datenbank gelesen, nicht mehr aus dem gemeinsamen Cache. |
| `reason_catalog::confirmed()` | „Kursmodul nicht vorhanden“ gilt nur, wenn die Aktivität des Laufs wirklich fehlt. Sonst ist es ein Serverfehler, und die Testbearbeitung wird wiederholt. |
| `worker/run_attempt.js`, `gotoSettle()` | Antwortet eine Seite mit HTTP 5xx, öffnet der Worker sie nach 2, 5, 10 und 20 s erneut, bevor er einen Fehlschlag meldet. Geklickt wurde bis dahin nichts. |

## Nachgestellt

MariaDB 10.11, Moodle 4.5, ein Kurs mit 5.000 bewerteten Personen und rund 35 Aktivitäten. Vier Cron-Prozesse richten fünf Läufe ein,
vier Personen öffnen währenddessen die Aktivität eines anderen Laufs:

| | vorher | nachher |
|---|---|---|
| Seitenaufrufe mit HTTP 500 | 420 von 567 | 0 von 2.255 (drei Durchgänge) |
| Gescheiterte Einrichtungen | 1 von 5 | 0 von 16 |
| Dauer einer Einrichtung | 21 bis 55 s | 1,6 bis 6,3 s |

## Was bleibt

- **Notenbuch des Laborkurses:** Die Gesamtbewertungen sind nach einer Einrichtung veraltet. Moodle berechnet sie, sobald jemand das
  Notenbuch öffnet, unter Moodle 5.2 und 5.3 auch im Hintergrund. Bei vielen Personen dauert das Minuten. Das Labor liest seine Ergebnisse nicht von dort.
- **Kurse mit höchstens 100 Bewertungen:** Hier rechnet Moodle weiter beim Anlegen, in Sekundenbruchteilen. Eine Seite, die genau
  dann geöffnet wird, kann noch scheitern; der Worker öffnet sie erneut.
