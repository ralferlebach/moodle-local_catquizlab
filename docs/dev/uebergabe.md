# Übergabe: Der gepushte Stand ist der geprüfte Export (#210)

[English](uebergabe.en.md)

Eine Lieferung ist ein vollständiger Export aller versionierten Dateien als ZIP. Er wird über einen vorhandenen Checkout kopiert.
Kopieren löscht nichts, und auf dem Weg durch ein ZIP können Ausführungsrechte verloren gehen. Am 29.12.2026 blieben so vier
gelöschte Dateien liegen, und drei Skripte verloren ihr Ausführungsrecht. Die lokale Prüfung war grün, der gepushte Stand war ein
anderer.

## Was die Übergabe festhält

`.github/handover.json` entsteht beim Einfrieren und wird mitgeliefert. Darin stehen:

| Angabe | Bedeutung |
|---|---|
| `files` | jede versionierte Datei mit Modus und Git-Blob-ID |
| `content` | SHA-256 über alle diese Zeilen. Eine von Hand geänderte Liste fällt auf |
| `version` | `$plugin->version` |
| `base` | der Commit, auf dem die Arbeit aufsetzt |
| `deleted`, `modes` | was gegenüber `base` gelöscht wurde, welche Modi sich änderten |
| `executable` | alle Dateien mit Ausführungsrecht |

Die Liste selbst ist die einzige Datei, die nicht in ihr steht.

## Beim Einspielen

1. Auf dem Commit aufsetzen, der als `base` genannt ist.
2. Den Export darüber kopieren und `git add -A` ausführen.
3. `python3 .github/scripts/handover.py steps` nennt die Befehle für Löschungen und Rechte. Sie lassen sich unverändert ausführen:
   `python3 .github/scripts/handover.py steps | sh`
4. Committen und prüfen: `python3 .github/scripts/handover.py check --history`

Die Befehle stehen auch in der Nachricht zur Lieferung.

## Was geprüft wird

`handover.py check` vergleicht in beide Richtungen. Rot sind: fehlende, zusätzliche und geänderte Dateien, ein falscher Modus,
eine andere Version, ein anderer Commit als der erwartete (`--sha`), eine Basis, die nicht zu den Vorfahren gehört (`--history`),
und eine fehlende, unlesbare oder geänderte Liste. Zu jeder Abweichung nennt die Ausgabe den Befehl, der sie behebt. Das Skript
ändert selbst nichts.

| Wo | Was |
|---|---|
| Lokales Gate (`tools/qs.sh`, Zeile `handover`) | der eingefrorene Commit und die Kopie, an der geprüft wird |
| Moodle Plugin CI, jeder Push auf einen Entwicklungszweig | der gepushte Commit, mit Basis |
| Release-CI, jeder Pull Request nach `main` und jeder Push auf `main` | der Commit, ohne Basis: nach einem Squash-Merge gibt es sie dort nicht |
| `check --zip=…` | das ZIP vor der Auslieferung |

`test_handover.py` prüft die Gegenfälle an einem eigenen kleinen Repository: Jede Abweichung ist rot, derselbe Stand ist grün.

## Eine Änderung ohne Lieferung

Wer im Repository direkt etwas ändert, erneuert die Liste im selben Zug:

```
git commit …
python3 .github/scripts/handover.py write --base=$(git rev-parse HEAD~1)
git add .github/handover.json && git commit -m "Handover list"
```

Damit sagt er ausdrücklich, dass dieser Stand der gewollte ist. Ohne diesen Schritt wird die CI rot.

## Abgrenzung

Das installierbare Archiv (`tools/release_archive.py`, #204) ist etwas anderes: Es enthält nur, was auf einen Server gehört, und
hat ein eigenes Manifest.
