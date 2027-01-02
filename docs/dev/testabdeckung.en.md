# Test coverage (#190, #205)

[Deutsch](testabdeckung.md)

The operator's requirement of 27 December 2026: at least 90 % of the lines in each delivered layer and in all of them together.
No layer makes up for another. Below that, the CI is red.

| Layer | Scope | Measured with |
|---|---|---|
| Pages | `*.php` at the top level | a site of its own through the web server, PHPUnit |
| Classes | `classes/` | PHPUnit, the site |
| Commands | `cli/`, as far as delivered | the site, PHPUnit |
| Installation and upgrade | `db/` | the site: new installation, upgrade from the first version, uninstallation |
| Worker | `worker/*.js` | Node tests, with the code that runs inside the browser's pages |
| Page scripts | `amd/src/` | the same tests in a real browser |

## How it is measured

1. **PHPUnit** in the cell Moodle 5.3 / PHP 8.3 / PostgreSQL, with pcov. The measured copy has no `@covers` tags
   (`tools/coverage/untarget.sh`): what a test executes counts, not only the class it names.
2. **A site of its own** (`tools/coverage/run.sh`): installation, every page with every right, every action without the right and
   without the session key, two runs by the real worker, all commands, uninstallation, upgrade. Each step checks its result; a
   failure turns the measurement red. The script's header explains the call and its variables.
3. **One report** (`tools/coverage/report.sh`) of both. PHPUnit alone decides which lines count.
4. **The check** (`.github/scripts/coverage_check.py`): the report is of exactly this commit, every productive file is in the
   denominator, also one never executed, and each layer reaches 90 %.

JavaScript is measured in the job "Worker toolchain and unit tests" and checked by `tools/coverage/js.py`. It counts lines with code,
no comments.

## What is shown apart

- **Development commands** below `cli/` and `worker/watch_progress.js`: they make test data or measure load, and
  `.gitattributes` keeps them out of the release archive. The report shows them with a figure of their own. They are not part of
  the 90 %.
- **Branches** exist for the worker only; pcov does not measure them for PHP. Decisions that rights, deletion, control or closed
  accounts depend on therefore have tests of their own for both outcomes.

## Publication

After a green release CI on `main`, `coverage-publish.yml` sends the report of the delivered lines to Coveralls; the badge of the
README reads it there. That is publication only: measured and checked is in the release CI, and a report that Coveralls did not take
changes nothing about the 90 %. The OpenSSF Scorecard is another thing altogether: it rates how the repository is run, not how much
is tested.

## Limits

A line that was executed is not yet a line that was checked. The site's steps therefore check state and answer, not only the
HTTP status. Long campaigns, real load and other servers are not part of the coverage; the acceptance runs are for those.

## Locally

`QS_COVERAGE=1` and `QS_COVERAGE_DB=…` for `tools/qs.sh` run the same measurement.
