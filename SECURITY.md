# Security policy

## Reporting a vulnerability

Please report security problems **privately** through GitHub's private vulnerability reporting:

1. Open <https://github.com/ralferlebach/moodle-local_catquizlab/security/advisories/new>
   (or: the repository's **Security** tab → **Report a vulnerability**).
2. Describe the problem, the affected version (`$plugin->release` in `version.php`, or the commit), the Moodle and
   PHP versions, and the steps to reproduce it. A proof of concept helps; please do not include real personal data.

Only the maintainers of this repository can read a private report. Please do **not** open a public issue, pull request
or discussion with details of a vulnerability before it is fixed.

If the **Report a vulnerability** button is not shown, private reporting is not enabled at the moment. In that case
open a public issue that says only that you have a security report and asks for a private channel — without any
details — and the maintainer will answer there with one.

## What happens with a report

- The maintainer confirms the report in the private advisory, assesses it, and works out a fix there; a reporter who
  wants to can be asked to check the fix.
- The fix is released as a new plugin version on `main`; the advisory is then published with the affected and fixed
  versions, and a CVE is requested through GitHub where the problem warrants one.
- Credit is given in the advisory, unless the reporter asks not to be named.

This is a project maintained by one person. There are no guaranteed response or fix times; reports are handled as
soon as possible, security reports before other work.

## Supported versions

Security fixes are made for the **latest release** on `main` only (the current version is in `version.php` and in
[CHANGELOG.md](CHANGELOG.md)). Older releases do not receive backported fixes; please update.

The supported platforms are those of the latest release: Moodle 4.5 to 5.3 (`$plugin->supported` in `version.php`),
the PHP versions and databases tested in CI (see [README.md](README.md#requirements)).

## Scope

In scope: the code of this repository — the Moodle plugin `local_catquizlab` and its Puppeteer worker (`worker/`).

Out of scope here (please report to the respective project): Moodle core, the CAT engine `local_catquiz`,
`mod_adaptivequiz` and its catmodel, `local_wunderbyte_table`, and third-party packages (for example Puppeteer).

The plugin is a research tool for simulation experiments; it creates test users, courses and activities. Run it on a
test or research Moodle site, not on a production site with real learners.
