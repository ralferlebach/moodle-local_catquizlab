# Abhängigkeiten, Lizenzen und Sicherheitsprüfung (#204, #190)

[English](abhaengigkeiten.en.md)

## Was ausgeliefert wird

Das Release-Archiv enthält nur eigenen Code unter GPL-3.0-or-later. Fremde Pakete liegen nicht darin. Beim Einrichten des
Workers lädt `npm ci` genau die Fassungen aus `worker/package-lock.json`, jede mit Prüfsumme.

`tools/release_archive.py` schreibt neben dem Archiv ein Manifest (Commit, jede Datei mit SHA-256 und Rechten) und eine Stückliste
`sbom.cdx.json` (CycloneDX) mit allen Worker-Paketen und Lizenzen. Eine Lizenz, die nicht auf der Liste im Skript steht, bricht den
Bau ab.

| Teil | Umfang | Lizenzen |
|---|---|---|
| Plugin | eigener Code | GPL-3.0-or-later |
| Worker, zur Laufzeit | 27 npm-Pakete: Puppeteer 26.1.0 und was es braucht | MIT, Apache-2.0, ISC, BSD-3-Clause |
| Browser | Chrome for Testing in der Fassung, die Puppeteer vorgibt | nicht ausgeliefert; Bedingungen von Google |
| Engine | `local_catquiz`, `mod_adaptivequiz`, `catmodel_*` | getrennt installiert, GPL |

## Nur für die Entwicklung

Playwright, axe-core und die Analysewerkzeuge (PHPStan, Psalm, Semgrep) werden nicht ausgeliefert. Ihre Fassungen sind festgelegt:
GitHub-Actions auf den Commit, npm-Pakete über die Lockfiles, Analysewerkzeuge in `static-analysis-tools.sh`.

## Prüfung auf bekannte Lücken, 31.12.2026

| Bestand | Werkzeug | Ergebnis |
|---|---|---|
| Worker (27 Pakete) | `npm audit` | keine bekannte Lücke; `ws` dafür auf 8.23.4 angehoben (GHSA-8862-65x6-997w, GHSA-25qv-j4h4-x525) |
| Playwright-Tests (5 Pakete) | `npm audit` | keine bekannte Lücke |

Puppeteer gibt es inzwischen in 26.3.0. Die Fassung 26.1.0 bleibt: Ein Wechsel tauscht auch den Browser und braucht die
Worker-Läufe beider Engine-Linien.

## Was bleibt

- `npm audit` kennt nur gemeldete Lücken. Vor jedem Release läuft es erneut.
- Der Browser startet je nach Umgebung ohne eigene Sandbox. Warum und mit welchem Risiko, steht in
  [worker-runtime.md](worker-runtime.md).
- Die Engine wird hier nicht geprüft. Getestet wird gegen die festen Commits in `.github/engine-pins*`.
