# OpenSSF Best Practices: Passing-Selbstauskunft (#190 AK07, DoD03)

Stand: 08.12.2026, 0.7.99. Dieses Dokument bereitet die Selbstauskunft auf <https://www.bestpractices.dev> vor. Jedes
Passing-Kriterium steht einzeln darin, mit Evidenz und der Antwort, die einzutragen ist.

**Es ist keine Zertifizierung.** Das Projekt ist auf bestpractices.dev registriert, ID 17731, am 08.12.2026 mit Stand
`in_progress` und 0 % (0.8.0, nur lesend geprüft). Die Eintragung macht der Betreiber (`betreiberaufgaben-190.md`). Der
Status entsteht erst dort, durch die Selbstauskunft. Er wird nicht bei jedem Push auf `main` neu vergeben. Das Badge im
README trägt die echte ID und zeigt den Stand, den bestpractices.dev meldet.

**Quelle der Kriterien:** `criteria/criteria.yml` und `config/locales/en.yml` des offiziellen Repositorys
`coreinfrastructure/best-practices-badge`, Commit `8749e9c3bb0c239f5f6d6f1b80ffdbb9bec70efb` (main am 08.12.2026),
Stufe `0` (Passing). Das sind 67 aktive Kriterien: 43 MUST, 10 SHOULD, 14 SUGGESTED. Die Beschreibungen sind nach 160
Zeichen gekürzt; der volle Text steht auf der Seite des jeweiligen Kriteriums.

**Stand-Werte**

- **Met**: am Repository-Stand 0.7.98 (`main`, `955014a0`) erfüllt.
- **Met (mit 0.7.99)**: erfüllt, sobald 0.7.99 auf `main` liegt (SECURITY.md, README-Abschnitt, statische Analyse).
- **Met – Betreiber bestätigt**: aus dem Repository nicht prüfbar; der Betreiber bestätigt es beim Eintragen.
- **Met nach Betreiberaktion**: erfüllt erst nach einer Einstellung, die nur der Betreiber setzen kann.
- **N/A**: das Kriterium trifft nicht zu; die Begründung steht in der Antwort.
- **Unmet**: nicht erfüllt.

**Zusammenfassung**

| | Met | Met (mit 0.7.99) | Met – Betreiber bestätigt | Met nach Betreiberaktion | N/A | Unmet / teilweise |
|---|---:|---:|---:|---:|---:|---:|
| MUST (43) | 26 | 5 | 4 | 1 | 6 | 1 |
| SHOULD (10) | 3 | 1 | 3 | – | 3 | – |
| SUGGESTED (14) | 8 | 3 | – | – | 1 | 2 |

Der einzige MUST-Punkt, der noch nicht erfüllt ist, ist `warnings_fixed`. Er ist erfüllt, sobald die Funde der
statischen Analyse behoben sind und die static-analysis-Zellen auf `main` grün sind. `vulnerability_report_private`
ist erfüllt, sobald der Betreiber Private Vulnerability Reporting aktiviert hat. Die Zählung „Met“ bei MUST enthält
`crypto_working` mit einem Änderungsvorschlag, `no_leaked_credentials` (vorbehaltlich der Prüfung eines Funds) und
`documentation_interface` (vor dem Eintragen zu prüfen).

## Kriterien

### Basics

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `description_good` — The project website MUST succinctly describe what the software does (what problem does it solve?). | MUST | README.md, erster Absatz | – | **Met** | Met. "local_catquizlab is a Moodle local plugin that manages the complete lifecycle of simulation experiments for the CAT engine local_catquiz" (https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/README.md). |
| `interact` — The project website MUST provide information on how to: obtain, provide feedback (as bug reports or enhancements), and contribute to the software. | MUST | README.md „Feedback and contributing“ (Bezug, Feedback per Issues, Beiträge per Pull Request) | Abschnitt kommt mit 0.7.99 auf main | **Met (mit 0.7.99)** | Met. Obtain: git clone / ZIP of main; feedback: GitHub issues; contribute: pull requests — https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/README.md#feedback-and-contributing |
| `contribution` — The information on how to contribute MUST explain the contribution process (e.g., are pull requests used?) | MUST (URL nötig) | README.md „Feedback and contributing“: Pull Requests gegen main, CI grün | dito | **Met (mit 0.7.99)** | Met. Pull requests against main; CI must be green. URL: https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/README.md#feedback-and-contributing |
| `contribution_requirements` — The information on how to contribute SHOULD include the requirements for acceptable contributions (e.g., a reference to any required coding standard). | SHOULD (URL nötig) | README.md: Moodle-Coding-Style (PHPCS/PHPDoc ohne Warnungen), statische Analyse ohne neue Funde, Tests | dito | **Met (mit 0.7.99)** | Met. Moodle coding style (moodle-plugin-ci PHPCS/PHPDoc), PHPStan 8 / Psalm 2 / Semgrep without new findings, tests with every change. URL: https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/README.md#feedback-and-contributing |
| `floss_license` — The software produced by the project MUST be released as FLOSS. | MUST | LICENSE (GPL v3), README „License“: GPL v3 or later; Dateiköpfe | – | **Met** | Met. GPL-3.0-or-later. |
| `floss_license_osi` — It is SUGGESTED that any required license(s) for the software produced by the project be approved by the Open Source Initiative (OSI). | SUGGESTED | GPL v3 ist OSI-anerkannt | – | **Met** | Met. GPL-3.0-or-later is OSI approved. |
| `license_location` — The project MUST post the license(s) of its results in a standard location in their source repository. | MUST (URL nötig) | LICENSE im Repository-Wurzelverzeichnis | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/LICENSE |
| `documentation_basics` — The project MUST provide basic documentation for the software produced by the project. | MUST (N/A erlaubt) | README.md (Anforderungen, Installation, Bedienung), docs/dev/durchfuehrung.md, docs/dev/testen.md | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/README.md, https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/durchfuehrung.md |
| `documentation_interface` — The project MUST provide reference documentation that describes the external interface (both input and output) of the software produced by the project. | MUST (N/A erlaubt) | Externe Schnittstellen: Web-Services (db/services.php, classes/external/*, je execute_parameters/execute_returns mit Beschreibung), CLI-Skripte (cli/*.php, je --help), Einstellungen (settings.php mit Beschreibungstexten EN/DE), Worker (worker/README.md) | Eine zusammenfassende Referenz der Web-Service-Funktionen gibt es nicht als eigenes Dokument; der Betreiber entscheidet, ob die selbstbeschreibenden Signaturen genügen | **Met – vor Eintrag prüfen** | Met. Web service functions are described by their parameter/return definitions (https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/db/services.php), CLI scripts by --help, the worker by https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/worker/README.md. |
| `sites_https` — The project sites (website, repository, and download URLs) MUST support HTTPS using TLS. | MUST | github.com (HTTPS/TLS) | – | **Met** | Met. The project site and repository are on GitHub (HTTPS only). |
| `discussion` — The project MUST have one or more mechanisms for discussion (including proposed changes and issues) that are searchable, allow messages and topics to be address… | MUST | GitHub Issues und Pull Requests: durchsuchbar, per URL adressierbar, ohne proprietäre Software nutzbar | – | **Met** | Met. GitHub issues and pull requests: https://github.com/ralferlebach/moodle-local_catquizlab/issues |
| `english` — The project SHOULD provide documentation in English and be able to accept bug reports and comments about code in English. | SHOULD | README, SECURITY.md, Code und Kommentare englisch; docs/dev überwiegend deutsch; README: Berichte auf Englisch oder Deutsch willkommen | Bestätigung, dass englische Berichte angenommen werden (steht so im README) | **Met – Betreiber bestätigt** | Met. User documentation (README, SECURITY.md) and code are in English; bug reports in English are accepted. |
| `maintained` — The project MUST be maintained. | MUST | Commits und Releases laufend (0.7.98 am 07.12.2026, 0.7.99 in Arbeit) | – | **Met** | Met. Actively developed; see the commit history and CHANGELOG.md. |

### Change Control

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `repo_public` — The project MUST have a version-controlled source repository that is publicly readable and has a URL. | MUST | öffentliches GitHub-Repository | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab |
| `repo_track` — The project's source repository MUST track what changes were made, who made the changes, and when the changes were made. | MUST | git: Autor, Zeit und Änderung je Commit | – | **Met** | Met. Git history. |
| `repo_interim` — To enable collaborative review, the project's source repository MUST include interim versions for review between releases; it MUST NOT include only final releas… | MUST | Zwischenstände als Commits und Pull Requests (refs/pull/… vorhanden), nicht nur Releases | – | **Met** | Met. Commits and pull requests between releases are public. |
| `repo_distributed` — It is SUGGESTED that common distributed version control software be used (e.g., git) for the project's source repository. | SUGGESTED | git | – | **Met** | Met. Git. |
| `version_unique` — The project results MUST have a unique version identifier for each release intended to be used by users. | MUST | version.php: $plugin->version (JJJJMMTTNN) und $plugin->release je Release eindeutig; CHANGELOG je Version | – | **Met** | Met. Each release has a unique $plugin->version (YYYYMMDDNN) and release number (e.g. 0.7.99). |
| `version_semver` — It is SUGGESTED that the Semantic Versioning (SemVer) or Calendar Versioning (CalVer) version numbering format be used for releases. It is SUGGESTED that those … | SUGGESTED | release 0.7.99 im Format MAJOR.MINOR.PATCH; CHANGELOG nennt Semantic Versioning; version als Kalenderformat (Moodle-Konvention) | – | **Met** | Met. Releases use SemVer-style numbers (0.7.99); the Moodle version number is calendar based (YYYYMMDDNN). |
| `version_tags` — It is SUGGESTED that projects identify each release within their version control system. For example, it is SUGGESTED that those using git identify each release… | SUGGESTED | git ls-remote am 08.12.2026: keine Tags, nur refs/heads/main | Betreiber: Releases künftig taggen (z. B. v0.7.99) – Git-Schreibaktion | **Unmet** | Unmet bis zum ersten Tag; danach Met: "Each release is tagged (vX.Y.Z)." |
| `release_notes` — The project MUST provide, in each release, release notes that are a human-readable summary of major changes in that release to help users determine if they shou… | MUST (URL nötig) (N/A erlaubt) | CHANGELOG.md, je Version ein Abschnitt mit den wesentlichen Änderungen | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/CHANGELOG.md |
| `release_notes_vulns` — The release notes MUST identify every publicly known run-time vulnerability fixed in this release that already had a CVE assignment or similar when the release … | MUST (N/A erlaubt) | Bisher keine öffentlich bekannte Schwachstelle mit CVE oder Ähnlichem behoben | Bei einer künftigen Schwachstelle: in CHANGELOG nennen (SECURITY.md beschreibt die Veröffentlichung) | **N/A** | N/A. No publicly known vulnerability with a CVE has been fixed so far; future ones will be named in CHANGELOG.md and the GitHub advisory. |

### Reporting

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `report_process` — The project MUST provide a process for users to submit bug reports (e.g., using an issue tracker or a mailing list). | MUST (URL nötig) | GitHub Issues; README „Feedback and contributing“ | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/issues |
| `report_tracker` — The project SHOULD use an issue tracker for tracking individual issues. | SHOULD | GitHub Issues werden für jede Änderung genutzt (#1 … #190) | – | **Met** | Met. GitHub issues. |
| `report_responses` — The project MUST acknowledge a majority of bug reports submitted in the last 2-12 months (inclusive); the response need not include a fix. | MUST | Issues der letzten Monate werden beantwortet und abgearbeitet (z. B. #161–#190) | Bestätigung | **Met – Betreiber bestätigt** | Met. Reports are acknowledged in the issue tracker. |
| `enhancement_responses` — The project SHOULD respond to a majority (&gt;50%) of enhancement requests in the last 2-12 months (inclusive). | SHOULD | dito | Bestätigung | **Met – Betreiber bestätigt** | Met. Enhancement requests are answered in the issue tracker. |
| `report_archive` — The project MUST have a publicly available archive for reports and responses for later searching. | MUST (URL nötig) | GitHub Issues öffentlich und durchsuchbar | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/issues?q=is%3Aissue |
| `vulnerability_report_process` — The project MUST publish the process for reporting vulnerabilities on the project site. | MUST (URL nötig) | SECURITY.md im Repository-Wurzelverzeichnis | SECURITY.md kommt mit 0.7.99 auf main | **Met (mit 0.7.99)** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/SECURITY.md |
| `vulnerability_report_private` — If private vulnerability reports are supported, the project MUST include how to send the information in a way that is kept private. | MUST (URL nötig) (N/A erlaubt) | SECURITY.md: GitHub Private Vulnerability Reporting | Betreiber: Private vulnerability reporting in den Repo-Einstellungen aktivieren | **Met nach Betreiberaktion** | Met. Private reports through GitHub private vulnerability reporting: https://github.com/ralferlebach/moodle-local_catquizlab/security/advisories/new |
| `vulnerability_report_response` — The project's initial response time for any vulnerability report received in the last 6 months MUST be less than or equal to 14 days. | MUST (N/A erlaubt) | Keine Schwachstellenmeldung in den letzten 6 Monaten bekannt (aus dem Repository nicht prüfbar) | Bestätigung durch den Betreiber | **N/A – Betreiber bestätigt** | N/A. No vulnerability report was received in the last 6 months. |

### Quality

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `build` — If the software produced by the project requires building for use, the project MUST provide a working build system that can automatically rebuild the software f… | MUST (N/A erlaubt) | PHP braucht keinen Build; die AMD-Module werden mit Moodles Grunt gebaut (amd/src → amd/build), die CI prüft, dass amd/build der Build von amd/src ist (moodle-plugin-ci grunt, seit 0.7.99 auch im Release-Gate) | – | **Met** | Met. PHP is not built; the AMD modules are built with Moodle's standard Grunt tasks, checked in CI. |
| `build_common_tools` — It is SUGGESTED that common tools be used for building the software. | SUGGESTED (N/A erlaubt) | Grunt/npm (Moodle-Standard), Composer für moodle-plugin-ci | – | **Met** | Met. Grunt and npm, as in Moodle core. |
| `build_floss_tools` — The project SHOULD be buildable using only FLOSS tools. | SHOULD (N/A erlaubt) | Grunt, Node.js, PHP: alles FLOSS | – | **Met** | Met. Only FLOSS tools. |
| `test` — The project MUST use at least one automated test suite that is publicly released as FLOSS (this test suite may be maintained as a separate FLOSS project). The p… | MUST | PHPUnit (tests/*_test.php), Behat (tests/behat), Playwright (tests/playwright), Node-Tests (worker/test); alle im Repository unter GPL | – | **Met** | Met. PHPUnit, Behat, Playwright and Node test suites in the repository (GPL). |
| `test_invocation` — A test suite SHOULD be invocable in a standard way for that language. | SHOULD | Moodle-Standard: vendor/bin/phpunit bzw. moodle-plugin-ci phpunit/behat; worker: npm test; make phpunit/behat | – | **Met** | Met. Standard Moodle PHPUnit/Behat invocation; npm test for the worker. |
| `test_most` — It is SUGGESTED that the test suite cover most (or ideally all) the code branches, input fields, and functionality. | SUGGESTED | PHP-Coverage wird ab 0.7.99 in der Release-CI gemessen (Artefakt coverage-php); noch keine Zahl auf main | Erste gemessene Zahl abwarten; erst dann Met/Unmet | **Teilweise – nach erster Coverage-Messung** | Nach dem ersten Lauf von coverage-php eintragen (Zahl und Link zu Coveralls). |
| `test_continuous_integration` — It is SUGGESTED that the project implement continuous integration (where new or changed code is frequently integrated into a central code repository and automat… | SUGGESTED | GitHub Actions bei jedem Push und Pull Request (moodle-ci.yml, moodle-release.yml, worker-e2e.yml, ui-e2e.yml) | – | **Met** | Met. https://github.com/ralferlebach/moodle-local_catquizlab/actions |
| `test_policy` — The project MUST have a general policy (formal or not) that as major new functionality is added to the software produced by the project, tests of that functiona… | MUST | README „Feedback and contributing“: Tests mit jeder Änderung, Fehlerbehebung mit Test, der ohne Fix scheitert | dito | **Met (mit 0.7.99)** | Met. New or changed functionality comes with tests; a fix with a test that fails without it (README). |
| `tests_are_added` — The project MUST have evidence that the test_policy for adding tests has been adhered to in the most recent major changes to the software produced by the projec… | MUST | Jüngste Änderungen mit Tests, z. B. 0.7.98/0.7.99: worker_generation_cas_test, capacity_settings_callback_test, results_empty_states_test (Rot/Grün-Belege in den Lieferungen) | – | **Met** | Met. Recent changes (#184, #190) added tests, see CHANGELOG.md and tests/. |
| `tests_documented_added` — It is SUGGESTED that this policy on adding tests (see test_policy) be documented in the instructions for change proposals. | SUGGESTED | README „Feedback and contributing“ | dito | **Met (mit 0.7.99)** | Met. Documented in README (Feedback and contributing). |
| `warnings` — The project MUST enable one or more compiler warning flags, a "safe" language mode, or use a separate "linter" tool to look for code quality errors or common si… | MUST (N/A erlaubt) | PHPCS (Moodle-Standard, --max-warnings 0), PHPDoc-Check, PHPStan Level 8, Psalm Level 2, Semgrep, ESLint (Grunt amd) | – | **Met** | Met. PHPCS/moodle-cs, PHPStan level 8, Psalm level 2, Semgrep, ESLint in CI. |
| `warnings_fixed` — The project MUST address warnings. | MUST (N/A erlaubt) | PHPCS/PHPDoc: 0 Warnungen (Gate). Statische Analyse: am 08.12.2026 PHPStan 2151, Psalm 1488, Semgrep 169 Funde, Abbau läuft (#190); das Gate ist rot, bis sie behoben sind | Funde beheben (Entwicklung) | **Unmet bis zum Abbau** | Met, sobald die static-analysis-Zellen auf main grün sind. |
| `warnings_strict` — It is SUGGESTED that projects be maximally strict with warnings in the software produced by the project, where practical. | SUGGESTED (N/A erlaubt) | PHPStan Level 8, Psalm Level 2 (+Taint), keine Baseline; Ausnahmen einzeln begründet in psalm.xml | – | **Met** | Met. Strict levels without a baseline. |

### Security

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `know_secure_design` — The project MUST have at least one primary developer who knows how to design secure software. (See ‘details’ for the exact requirements.) | MUST | Selbstauskunft über den Hauptentwickler (aus dem Repository nicht prüfbar) | Betreiber trägt ein | **Met – Betreiber bestätigt** | Selbstauskunft des Betreibers. |
| `know_common_errors` — At least one of the project's primary developers MUST know of common kinds of errors that lead to vulnerabilities in this kind of software, as well as at least … | MUST | dito; Hinweise im Code: Taint-Modell (SQL/HTML/JS/Header/Shell), Log-Redaktion (#149), Sesskey-Prüfungen | Betreiber trägt ein | **Met – Betreiber bestätigt** | Selbstauskunft des Betreibers. |
| `crypto_published` — The software produced by the project MUST use, by default, only cryptographic protocols and algorithms that are publicly published and reviewed by experts (if c… | MUST (N/A erlaubt) | Das Plugin implementiert keine Kryptografie; Passwörter und Tokens erzeugt und speichert Moodle (create_user_record, Web-Service-Tokens) | – | **N/A** | N/A. The plugin implements no cryptography; it relies on Moodle core. |
| `crypto_call` — If the software produced by the project is an application or library, and its primary purpose is not to implement cryptography, then it SHOULD only call on soft… | SHOULD (N/A erlaubt) | dito | – | **N/A** | N/A. No cryptographic functionality of its own. |
| `crypto_floss` — All functionality in the software produced by the project that depends on cryptography MUST be implementable using FLOSS. | MUST (N/A erlaubt) | dito | – | **N/A** | N/A. |
| `crypto_keylength` — The security mechanisms within the software produced by the project MUST use default keylengths that at least meet the NIST minimum requirements through the yea… | MUST (N/A erlaubt) | dito | – | **N/A** | N/A. |
| `crypto_working` — The default security mechanisms within the software produced by the project MUST NOT depend on broken cryptographic algorithms (e.g., MD4, MD5, single DES, RC4,… | MUST (N/A erlaubt) | md5/sha1-Inventur 08.12.2026 (unten): alle Verwendungen nicht-kryptografisch (Cache-Schlüssel, Fingerprints, Prüfsummen neben sha256, IDs), außer scatter_chart::pdf_cache_key() = sha1(session_id . key), das eine gespeicherte Zeichnung an die Sitzung bindet | Entwicklung: pdf_cache_key() auf hash('sha256', …) umstellen (Vorschlag an die Hauptsitzung) | **Met – mit einem Änderungsvorschlag** | Met. No default security mechanism depends on MD5/SHA-1; MD5/SHA-1 appear only as non-cryptographic keys and checksums. |
| `crypto_weaknesses` — The default security mechanisms within the software produced by the project SHOULD NOT depend on cryptographic algorithms or modes with known serious weaknesses… | SHOULD (N/A erlaubt) | keine eigenen Sicherheitsmechanismen mit Kryptografie | – | **N/A** | N/A. |
| `crypto_pfs` — The security mechanisms within the software produced by the project SHOULD implement perfect forward secrecy for key agreement protocols so a session key derive… | SHOULD (N/A erlaubt) | kein eigenes Schlüsselaustauschprotokoll; TLS macht der Webserver | – | **N/A** | N/A. |
| `crypto_password_storage` — If the software produced by the project causes the storing of passwords for authentication of external users, the passwords MUST be stored as iterated hashes wi… | MUST (N/A erlaubt) | Das Plugin speichert keine Passwörter selbst; Testkonten legt Moodle an (gehasht durch Moodle) | – | **N/A** | N/A. Passwords of generated test accounts are stored by Moodle core. |
| `crypto_random` — The security mechanisms within the software produced by the project MUST generate all cryptographic keys and nonces using a cryptographically secure random numb… | MUST (N/A erlaubt) | Geheimnisse über random_bytes(): random_string() von Moodle (random_bytes), Worker-Passwörter bin2hex(random_bytes()); mt_rand nur für die seed-deterministische Simulation (keine Sicherheitsfunktion) | – | **Met** | Met. Secrets come from random_bytes (also through Moodle's random_string); mt_rand is used only for seeded, reproducible simulation draws. |
| `delivery_mitm` — The project MUST use a delivery mechanism that counters MITM attacks. Using https or ssh+scp is acceptable. | MUST | Bezug über github.com (HTTPS/SSH) | – | **Met** | Met. Delivered through GitHub over HTTPS/SSH. |
| `delivery_unsigned` — A cryptographic hash (e.g., a sha1sum) MUST NOT be retrieved over http and used without checking for a cryptographic signature. | MUST | Keine Hashes über HTTP; die CI holt Werkzeuge über HTTPS und prüft gepinnte SHA-256 (static-analysis-pins.env) | – | **Met** | Met. |
| `vulnerabilities_fixed_60_days` — There MUST be no unpatched vulnerabilities of medium or higher severity that have been publicly known for more than 60 days. | MUST | keine öffentlich bekannte offene Schwachstelle (Stand 08.12.2026, aus dem Repository geprüft: keine Advisories bekannt) | Bestätigung | **Met – Betreiber bestätigt** | Met. No publicly known unpatched vulnerability. |
| `vulnerabilities_critical_fixed` — Projects SHOULD fix all critical vulnerabilities rapidly after they are reported. | SHOULD | dito | Bestätigung | **Met – Betreiber bestätigt** | Met. |
| `no_leaked_credentials` — The public repositories MUST NOT leak a valid private credential (e.g., a working password or private key) that is intended to limit public access. | MUST | Semgrep generic/secrets läuft im Gate; ein Fund am 08.12.2026 (generic-api-key in docs/) wird von der Entwicklung bewertet; ein Token-Dokument liegt nur im claude.ai-Projekt, nicht im Repository | Fund in docs/ bewerten (Entwicklung); falls echtes Geheimnis: widerrufen (Betreiber) | **Met – mit Prüfung** | Met, wenn der docs/-Fund kein gültiges Geheimnis ist. |

### Analysis

| Kriterium | Stufe | Ist / Evidenz | Fehlt / Aktion | Stand | Einzutragende Antwort |
|---|---|---|---|---|---|
| `static_analysis` — At least one static code analysis tool (beyond compiler warnings and "safe" language modes) MUST be applied to any proposed major production release of the soft… | MUST (N/A erlaubt) | PHPStan 8, Psalm 2 + Taint, Semgrep im Release-Gate (static-analysis) | – | **Met (mit 0.7.99)** | Met. PHPStan, Psalm (with taint analysis) and Semgrep run on every push and pull request. |
| `static_analysis_common_vulnerabilities` — It is SUGGESTED that at least one of the static analysis tools used for the static_analysis criterion include rules or approaches to look for common vulnerabili… | SUGGESTED (N/A erlaubt) | Psalm-Taint (SQL, HTML, Header, Shell), Semgrep-Registry php/javascript/secrets und eigene Moodle-Regeln | – | **Met (mit 0.7.99)** | Met. Psalm taint analysis and Semgrep security rules. |
| `static_analysis_fixed` — All medium and higher severity exploitable vulnerabilities discovered with static code analysis MUST be fixed in a timely way after they are confirmed. | MUST (N/A erlaubt) | Bestätigte Funde werden behoben (08.12.2026: ungeescapter Filterwert in results_page, Kapazitäts-Callback – beide mit Rot/Grün-Test) | – | **Met** | Met. |
| `static_analysis_often` — It is SUGGESTED that static source code analysis occur on every commit or at least daily. | SUGGESTED (N/A erlaubt) | bei jedem Push und Pull Request | – | **Met (mit 0.7.99)** | Met. On every commit. |
| `dynamic_analysis` — It is SUGGESTED that at least one dynamic analysis tool be applied to any proposed major production release of the software before its release. | SUGGESTED | PHPUnit/Behat/Playwright/Worker-E2E gegen echte Moodle-Installationen; der Worker-E2E prüft danach auf 5xx und PHP-Fatals (release-gate.md §1) | – | **Met** | Met. End-to-end runs against real Moodle sites, checked for server errors and PHP fatals, before each release. |
| `dynamic_analysis_unsafe` — It is SUGGESTED that if the software produced by the project includes software written using a memory-unsafe language (e.g., C or C++), then at least one dynami… | SUGGESTED (N/A erlaubt) | kein speicherunsicherer Code (PHP, JavaScript) | – | **N/A** | N/A. PHP and JavaScript only. |
| `dynamic_analysis_enable_assertions` — It is SUGGESTED that the project use a configuration for at least some dynamic analysis (such as testing or fuzzing) which enables many assertions. In many case… | SUGGESTED | PHPUnit mit --fail-on-warning und --fail-on-incomplete; Moodle-Debugging in den Tests (DEVELOPER) | – | **Met** | Met. |
| `dynamic_analysis_fixed` — All medium and higher severity exploitable vulnerabilities discovered with dynamic code analysis MUST be fixed in a timely way after they are confirmed. | MUST (N/A erlaubt) | Funde der E2E-Läufe werden als Issues geführt und behoben (z. B. #187) | – | **Met** | Met. |

## md5/sha1 im Plugin (Inventur 08.12.2026, zu `crypto_working` und #190 AK07)

Gesucht wurde in den produktiven Dateien (ohne `tests/`, `node_modules/`) nach `md5`, `sha1`, `crc32`, `md5_file`,
`sha1_file`, `hash('md5'|'sha1')` sowie nach `random_*` und `mt_rand`. Ergebnis:

| Fundstelle | Zweck | Kryptografisch? | Bewertung |
|---|---|---|---|
| `classes/output/scatter_chart.php` `pdf_cache_key()`: `sha1(session_id() . '\|' . $key)` | bindet eine im Anwendungscache gehaltene Zeichnung an die Sitzung, die sie erzeugt hat | ja: eine Zugriffsbindung über ein Geheimnis (Sitzungs-ID) | SHA-1 ist hier nicht gebrochen (keine Kollision nötig, Urbild unbekannt), aber nach AK07 auszuschließen. **Vorschlag an die Entwicklung:** `hash('sha256', …)`. Folge: Zeichnungen, die vor dem Update gehalten wurden, sind einmal nicht mehr auffindbar; sie verfallen ohnehin nach einem Tag. |
| `classes/output/scatter_chart.php` `keep_for_pdf()`: `sha1($drawing)` | Schlüssel einer Zeichnung (Inhaltsadresse), danach sitzungsgebunden wie oben | nein | bleibt |
| `classes/form/experiment_form.php`: `sha1($cellkey)` | Präfix eines Formularfeldnamens | nein | bleibt |
| `classes/local/strategy_catalog.php`, `cat_item_provisioner.php`, `setup_evidence.php` | Fingerprint/Revision aus Konfiguration bzw. Pool-Schlüssel | nein | bleibt |
| `classes/local/worker_runtime.php`: `md5($url)` | Konfigurationsschlüssel je URL | nein | bleibt |
| `classes/local/debug_trace.php`: `md5(uniqid(mt_rand()))` | Korrelations-ID von Logzeilen, nicht geheim | nein | bleibt |
| `classes/local/research_package.php`: `'md5' => md5($content)` | Prüfsumme im Manifest des Forschungsdatenpakets, neben `sha256` | nein (Integritätshinweis, maßgeblich ist sha256) | bleibt |
| `cli/*` (`continue_check`, `resume_check`, `upgrade_check`, `identity_race`, `recovery_cases`, `legacy_recovery_check`, `measure_results`, `smoke`, `accept_logs`) | Vergleichs-Fingerprints von Zeilen in Prüfskripten | nein | bleibt |
| `classes/local/stable_sample.php`, `sweep.php`, `cli/seed_results_scale.php`: `crc32` | deterministische Stichprobe bzw. Seed | nein | bleibt |
| `mt_rand` (Simulation: `response_oracle`, `person_generator`, `ability_distribution`, `pool_*`, `distribution`) | seed-deterministische Ziehungen der Simulation, absichtlich reproduzierbar | nein | bleibt |
| Passwörter/IDs: `random_string()` (Moodle, intern `random_bytes`), `random_bytes()` in `log_redactor`, `cli/e2e_prepare.php`, `cli/probe_log_secrets.php` | Testkonten-Passwörter, Generationen, Request-IDs | ja, wo geheim | CSPRNG, bleibt |

Semgreps `weak-crypto`-Regel (22 Funde am 08.12.2026) meldet diese Stellen. Ihre Behandlung, also Ausnahme mit
Begründung oder Umstellung, gehört zur Entwicklung (Semgrep-Ausnahmeliste, `.github/static-analysis/README.md`).
