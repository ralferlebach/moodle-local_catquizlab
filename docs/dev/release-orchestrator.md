# Release-Orchestrator: ein Start für ein Release

Ein Start mit dem Tag, sonst nichts. Der Orchestrator stellt sicher, dass alle Gate-Workflows auf genau dem Commit des Tags grün
sind, lässt den Release-Bericht erstellen und startet erst danach den Bau des ZIP. Vorlage ist der Orchestrator von
`local_stackmatheditor` (dort #185). Eigene Prüflogik hat er nicht: Was grün heißt, entscheiden weiterhin die Workflows und
`release_policy.py` ([release-gate.md](release-gate.md)).

## Starten

1. Den Stand nach `main` mergen und dort die CI abwarten. Das ist nicht zwingend, spart aber die Zeit: der Orchestrator nimmt
   grüne Läufe desselben Commits.
2. Den Tag setzen. Er heißt `v` und dann genau `$plugin->release`, zurzeit also `v0.8.0`:
   `git tag v0.8.0 <Commit> && git push origin v0.8.0`
3. Actions → **Release orchestrator** → *Run workflow* → den Tag eintragen.

Der Workflow erscheint unter Actions erst, wenn seine Datei auf `main` liegt. Er geht nur für Tags, deren Commit ihn schon enthält.

## Was er tut

1. **Tag prüfen:** Form, vorhanden, und `version.php` nennt dieselbe Release-Bezeichnung. Ab da gilt nur der eine Commit.
2. **Gate-Workflows:** `moodle-release.yml`, `worker-e2e.yml` und `ui-e2e.yml`. Je Workflow zählt der neueste Lauf auf dem Commit.
   Ein grüner wird übernommen, ein laufender abgewartet. Fehlt er oder ist er rot, wird der Workflow auf dem Tag gestartet,
   höchstens einmal je Start.
3. **Release-Bericht:** `acceptance.yml`, Kampagne `release-report`, mit genau den Lauf-IDs aus Schritt 2.
4. **Artefakt:** `release-artefact.yml` stellt dieselbe Gate-Frage noch einmal selbst, baut das ZIP mit
   `tools/release_archive.py`, installiert genau dieses ZIP auf neuen Sites mit Moodle 4.5 und 5.3 und veröffentlicht es.
5. **Nachlesen:** Das Release muss ZIP, Stückliste (`.cdx.json`) und zu beiden die SHA-256-Datei tragen, und die Stückliste muss
   diesen Commit nennen.

Solange `version.php` nicht `MATURITY_STABLE` sagt, wird das Release als Vorabversion markiert.

## Was nicht als Nachweis zählt

- ein Lauf auf einem anderen Commit, auch bei gleichem Inhalt;
- ein Lauf eines Pull Requests: er prüft den Merge, nicht den Commit;
- ein grüner Lauf, der die nötigen Jobs ausgelassen hat. Das betrifft die Worker-CI beim Push eines Tags oder auf
  `development`: dort laufen nur die Unit-Tests;
- ein älterer grüner Lauf, wenn ein neuerer rot ist;
- eine Antwort, die GitHub schuldig bleibt.

Ein Candidate-Bein der Worker-CI entscheidet nicht, wie im Release-Bericht.

## Wenn er anhält

Die Zusammenfassung des Laufs nennt je Workflow Ergebnis und Link. Veröffentlicht ist dann nichts.

| Meldung | Was zu tun ist |
|---|---|
| ein Workflow ist `failed` | Link öffnen, Ursache beheben. War es der Runner, den Orchestrator neu starten: Grünes wird übernommen. Eine Änderung am Code braucht einen neuen Commit und damit einen neuen Tag. |
| `not finished in time` | Neu starten; er wartet auf die laufenden Läufe weiter. Die Grenze liegt bei 340 Minuten. |
| `version.php … declares release …` | Der Tag passt nicht zu `$plugin->release`. |
| `… of another commit` | Der Tag wurde nach der Veröffentlichung verschoben. Das Release wird nicht überschrieben. |

Ein zweiter Start nach einem fertigen Release baut nichts.

## Dauer

Geschätzt aus den Laufzeiten in [ci-inventar.md](ci-inventar.md), noch nicht gemessen: ohne vorhandene Läufe rund 1,5 bis 2
Stunden, bestimmt von der Worker-CI. Sind die Gate-Läufe schon grün, bleiben Bericht und Artefakt, etwa 20 Minuten.

## Rechte

Der Orchestrator darf Workflows starten (`actions: write`), sonst nur lesen. In das Repository schreiben darf allein der Job
`publish` von `release-artefact.yml` (`contents: write`); er checkt nichts aus und führt keinen Code des Repositories aus. Ein
eigenes Token gibt es nicht. Auf einem Zweig gestartet, ist `release-artefact.yml` eine Probe: gebaut und installiert, nicht
veröffentlicht.

## Dateien und Tests

`.github/release-orchestrator.json` nennt Workflows, Jobs, Eingaben und Dateien des Releases, `.github/scripts/release_orchestrator.py`
ist für alle Plugins gleich. `.github/scripts/test_release_orchestrator.py` läuft im Job „Issue 170 — benchmark gate …“ und in der
lokalen QS. Der Test vergleicht auch die Konfiguration mit den Workflow-Dateien: Ein umbenannter Job fällt dort auf.
