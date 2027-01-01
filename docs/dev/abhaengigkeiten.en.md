# Dependencies, licences and security review (#204, #190)

[Deutsch](abhaengigkeiten.md)

## What is delivered

The release archive holds only the project's own code under GPL-3.0-or-later. No foreign package is in it. When the worker is set
up, `npm ci` fetches exactly the versions of `worker/package-lock.json`, each with its checksum.

Beside the archive, `tools/release_archive.py` writes a manifest (commit, every file with SHA-256 and mode) and a bill of materials,
`sbom.cdx.json` (CycloneDX), with all worker packages and their licences. A licence that is not on the script's list stops the
build.

| Part | Scope | Licences |
|---|---|---|
| Plugin | own code | GPL-3.0-or-later |
| Worker, at run time | 27 npm packages: Puppeteer 26.1.0 and what it needs | MIT, Apache-2.0, ISC, BSD-3-Clause |
| Browser | Chrome for Testing in the version Puppeteer names | not delivered; Google's terms |
| Engine | `local_catquiz`, `mod_adaptivequiz`, `catmodel_*` | installed separately, GPL |

## For development only

Playwright, axe-core and the analysis tools (PHPStan, Psalm, Semgrep) are not delivered. Their versions are fixed: GitHub Actions
by commit, npm packages by their lock files, analysis tools in `static-analysis-tools.sh`.

## Known vulnerabilities, 31 December 2026

| Scope | Tool | Result |
|---|---|---|
| Worker (27 packages) | `npm audit` | none known; `ws` raised to 8.23.4 for it (GHSA-8862-65x6-997w, GHSA-25qv-j4h4-x525) |
| Playwright tests (5 packages) | `npm audit` | none known |

Puppeteer 26.3.0 exists by now. 26.1.0 stays: a change also exchanges the browser and needs the worker runs of both engine lines.

## What remains

- `npm audit` knows reported vulnerabilities only. It runs again before each release.
- Depending on the environment the browser starts without a sandbox of its own. The reason and the risk are in
  [worker-runtime.md](worker-runtime.md).
- The engine is not reviewed here. Tests run against the fixed commits in `.github/engine-pins*`.
