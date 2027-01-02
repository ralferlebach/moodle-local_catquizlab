# moodle-local_catquizlab

[![Moodle Plugin CI](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/moodle-ci.yml/badge.svg?branch=development)](https://github.com/ralferlebach/moodle-local_catquizlab/actions?query=workflow%3A%22Moodle+Plugin+CI%22)
[![Moodle Plugin Release CI](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/moodle-release.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/moodle-release.yml?query=branch%3Amain)
[![Worker CI](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/worker-e2e.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/worker-e2e.yml?query=branch%3Amain)
[![Interface end-to-end](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/ui-e2e.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-local_catquizlab/actions/workflows/ui-e2e.yml?query=branch%3Amain)
[![Coverage Status](https://coveralls.io/repos/github/ralferlebach/moodle-local_catquizlab/badge.svg?branch=main)](https://coveralls.io/github/ralferlebach/moodle-local_catquizlab?branch=main)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/17731/badge)](https://www.bestpractices.dev/projects/17731)
<!--
  The Best Practices badge shows the project's real state on bestpractices.dev (project 17731, registered; the
  self-assessment is the owner's, see docs/dev/betreiberaufgaben-190.md). It is not a passing certification by itself.
  Badges that exist only after a first successful publication (#190) are left out until then rather than shown as a
  placeholder:
  - OpenSSF Scorecard: the first run on main was green on 01.01.2027 (run 53203265813). The badge goes in as soon as
    api.scorecard.dev answers for this project (404 on 08.12.2026):
    [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/ralferlebach/moodle-local_catquizlab/badge)](https://scorecard.dev/viewer/?uri=github.com/ralferlebach/moodle-local_catquizlab)
  The Coverage badge reads what coverage-publish.yml sent for main; it says "unknown" until the first upload. Measured and
  checked in the release CI is the coverage whether it is published or not (docs/dev/testabdeckung.en.md).
-->

The **CAT experiment suite** (`local_catquizlab`) is a Moodle local plugin
that manages the complete lifecycle of simulation experiments for the
DPF-based Computerized Adaptive Testing (CAT) engine implemented in
[`local_catquiz`](https://github.com/Wunderbyte-GmbH/moodle-local_catquiz)
together with its host activity `mod_adaptivequiz`.

One plugin covers everything — definition, provisioning, execution, trace
collection, evaluation, reporting and export:

- **Test preparation** happens through internal routines and Moodle APIs
  (user/enrol API, course-module API, question bank API). Where neither Moodle
  nor the engine offers a suitable function, the plugin writes its own rows
  directly; [every such place is listed with its reason](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/schreibvertraege.en.md).
- **Execution** is maximally implementation-near: simulated attempts are
  played by an external **Puppeteer worker** through the real
  `mod_adaptivequiz` attempt UI, triggered by **timed ad-hoc tasks** of this
  plugin. The worker is a dumb executor; every answer decision comes from
  the plugin's server-side **response oracle** (IRT likelihoods against the
  stored ground truth, seed-deterministic).
- **Evaluation** runs inside the plugin (PHP metric library: RMSE,
  correlation, bias, Spearman-ρ, precision@k, recall, nDCG@k, confusion
  matrices, test-length and stability analyses) — either directly on the
  collecting instance, or computed anew on a **central hub instance** running
  the same plugin in hub role (off by default, [contract](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/hub-vertrag.en.md)).
  External computation is never required.
- **Export** of every dataset level (raw traces, ground truth, metrics,
  aggregations) is available as **xlsx, ods, csv, json** (Moodle dataformat
  API) and **xml**, so external tooling remains an option.

The full architecture and the epic/milestone backlog live in
[`docs/design/architektur.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/design/architektur.md) and
[`docs/design/backlog.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/design/backlog.md). For an end-to-end
walkthrough (define → orchestrate → run → collect → report → export), see
[`docs/dev/durchfuehrung.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/durchfuehrung.md); how the plugin is
tested is described in [`docs/dev/testen.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/testen.md).

## Repository

- GitHub: <https://github.com/ralferlebach/moodle-local_catquizlab>
- Author: Ralf Erlebach
- Branch model: `development` is the integration branch (dev CI runs there
  and on all feature branches); `main` carries releases and is guarded by
  the release CI gate.

## Status

**0.8.0** (`MATURITY_BETA`). The whole chain — definition, sweep expansion,
provisioning, engine materialisation, played attempt, trace collection,
evaluation and export — has been exercised end to end **against a real CAT
engine**, not only against guard paths: a simulated person sits an adaptive
test through the `mod_adaptivequiz` interface, and the recovered ability is
compared with the ground truth the person was generated from. A study of 90
attempts across three pool variants has been run through it.

The **experiment definition is the sole source for what a run does**: strategy,
item budgets, SE bounds, IRT model with its item parameters, and the pool
variant with its recipe all come from the stored definition and are recorded in
the run manifest. Nothing falls back on silent defaults.

What beta means here: the function is complete and measured, what is missing is
field use. Replication counts in a real study need to be well above the five
used so far — at 30 attempts per cell the confidence intervals of the pool
variants still overlap almost completely.

A **web interface** covers the workflow end to end: define an experiment,
validate it, preview the sweep, expand it into runs, watch and filter them,
compare cells, and exchange settings as JSON. The command line
(`cli/sweep.php`) and the web interface use the same service layer, so an
identical definition expands to identical cells either way.

## Requirements

- Moodle **4.5 or newer**, declared as supported up to **5.3** (`version.php`: `requires`, `supported`). The PHPUnit
  jobs of the CI run exactly these combinations, each on MariaDB and on PostgreSQL:

  | Moodle | PHP | MariaDB | PostgreSQL |
  |---|---|---|---|
  | 4.5 | 8.2, 8.3 | 10.11 | 16 |
  | 5.2 | 8.3 | 10.11 | 16 |
  | 5.3 | 8.3, 8.4 | 11.4 | 17 |

  Only these combinations are supported. **Unconfirmed: Moodle 5.0, Moodle 5.1, PHP 8.1**, and every other database than
  these two, MySQL included. Moodle installs the plugin there all the same, because `supported` in `version.php` can only
  name a range from one version to another; nobody has checked what it does. The
  [support contract](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/supportvertrag.en.md) says what that means.
- The CAT engine: three plugins are **hard dependencies**, declared in `version.php`. Moodle does not install or upgrade
  this plugin without them, in at least these versions:

  | Plugin | At least | What it is |
  |---|---|---|
  | `local_catquiz` | 2026090553 | the CAT engine ([Wunderbyte](https://github.com/Wunderbyte-GmbH/moodle-local_catquiz)) |
  | `mod_adaptivequiz` | 2026090604 | the host activity, in Wunderbyte's fork |
  | `adaptivequizcatmodel_catquiz` | 2026082704 | the bridge between the two |

  `local_catquiz` itself needs `local_wunderbyte_table`. The release gate plays against this engine set
  (`.github/engine-pins.env`):

  | Moodle | `local_catquiz` | `mod_adaptivequiz` | bridge |
  |---|---|---|---|
  | 4.5 | `ALiSe-v-1.2.0-legacy` b59e40da | `ALiSe-v-1.2.0-legacy` d4139530 | `ALiSe-v-1.2.0-legacy` 4b23376d |
  | 5.2, 5.3 | `migration-zu-moodle-5.x` df008129 | `v-3.0` 06b68d6f | `v-3.0` bdb34b5b |

  The Worker CI also plays a **candidate** set, the current heads of the same branches: a preview of the engine, not a
  supported version. A red cell of either set is a red cell, whatever this page says: the state of a commit is in its
  CI runs.
- For the Puppeteer worker: Node.js 22.12.0 or newer on the worker host (Puppeteer 26.1.0, pinned with its lockfile).

Beside the declared dependency the suite looks at the engine at runtime (`classes/local/environment.php`) and shows the
result on the settings page: an installed plugin may be older or newer than what a strategy needs, or its files may have
been removed since. What cannot be played is then said and refused instead of failing half way.

## Installation

Install the engine plugins listed above first, or together with this one; then this plugin like any other local plugin into

    /local/catquizlab

(from Moodle 5.1 on `/public/local/catquizlab`), then visit *Site administration → Notifications* (or run
`php admin/cli/upgrade.php`). See
[`docs/dev/testsystem-setup.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/testsystem-setup.md) for the
test-system walkthrough including verification steps.

After installation, check *Site administration → Plugins → Local plugins →
CAT experiment suite*: the environment status shows whether the CAT engine
is present, experiment runs are **disabled by default**, and the instance
role defaults to **Node**.

## Where to find it

Once installed (and after a cache purge), the management page is reachable in
two places, for any user with the `local/catquizlab:manage` capability:

- a **CATQUIZ-Lab** button in the navbar, directly next to the engine's
  **CATQUIZ** button; and
- **Site administration → Reports → CAT experiment suite**.

Both open the same page (`local/catquizlab/index.php`). Plugin *settings*
(master switch, instance role, environment status) stay under *Local plugins*
as above.

From there the workflow continues through four further pages:

    index.php        experiment and run overview, "New experiment", JSON import
    experiment.php   the editor: validation, sweep preview, sweep creation, export
    import.php       JSON import with a preview before anything is stored
    runs.php         run overview with filters; run detail with the manifest
    compare.php      cells side by side, with a chart and a CSV export

Four capabilities separate what a user may do: `:view` reads, `:edit` creates
and changes definitions, `:execute` starts and cancels runs, `:export` takes
data off the instance. Every state-changing action is a POST guarded by
`sesskey` and the capability belonging to that specific action.

## Server logs for worker requests

Every request the worker makes carries two headers: `X-CatQuizLab-Correlation`
(the execution's correlation id, from `job_claim`) and `X-CatQuizLab-Attempt`
(`attemptid.execution`). Two logs use them.

**The plugin's own line per request.** For every request carrying the header,
the plugin writes one JSON line to `moodledata/catquizlab/requests/YYYY-MM-DD.jsonl`:
time, method, path (session keys and tokens redacted), HTTP status, duration in
milliseconds, what became of the connection (`normal`, `aborted`, `timeout`),
peak memory, process id, correlation id, sitting and execution — and what the
web server cannot know: the exception Moodle turned into an error page (class,
message, error code, debug info, file, line, first frames), or a PHP fatal
error. A file, not the database, since a failing request most often fails at
the database. The logs page shows these lines as the source `request`, filtered
by experiment, run or sitting like every other source. They are kept as long
as the artefacts (`artefact_retention_days`). Requests without the header —
every real user's — are not touched.

Not caught there: an exception thrown before Moodle's configuration is
complete (a database that cannot be reached, a session that cannot be
started), since the plugin's hook runs after it. For those, set Moodle's
debugging to NORMAL with *Display debug messages* off, and see the web
server's error log.

**The web server's access log.** Its default format knows neither the
duration nor the correlation. With Apache:

```apache
LogFormat "%h %l %u %t \"%r\" %>s %b \"%{Referer}i\" \"%{User-Agent}i\" %D %X %{X-CatQuizLab-Correlation}i %{X-CatQuizLab-Attempt}i" catquizlab
CustomLog ${APACHE_LOG_DIR}/access.log catquizlab
```

`%D` is the duration in microseconds; `%X` what became of the connection when
the response was done: `X` aborted before the response completed, `+` kept
alive, `-` closed. The last two fields tie a line to the sitting.

## Repository layout

    version.php                     component, version, dependencies
    lib.php                         navbar button callback (next to CATQUIZ)
    index.php                       management/edit page (report layout)
    classes/local/environment.php   runtime detection of the CAT engine
    classes/local/manifest.php      run reproducibility manifest builder
    classes/local/experiment_definition.php  declarative experiment format + validator (E1.1)
    classes/local/sweep.php         sweep expansion: spec -> runs (E1.2)
    classes/local/registry.php      persist expansions; read runs for the UI (E1.3)
    classes/local/naming.php        name-pattern expansion (requirement 2.6.D)
    classes/local/person_generator.php  seed-deterministic ground-truth profiles (E2.3)
    classes/local/pool_planner.php  ideal-pool item blueprint (E2.1)
    classes/local/pool_mutator.php  deterministic pool variants (E2.2)
    classes/local/strategy_catalog.php   strategy key -> engine constant -> label
    classes/local/model_catalog.php      model name -> engine catmodel key + parameters
    classes/local/distribution.php       declarative item-parameter distributions
    classes/local/seed_domains.php       one seed per random source (digital twins)
    classes/local/experiment_service.php the layer CLI, web and API share
    classes/local/experiment_io.php      JSON export/import with schema versioning
    classes/local/run_registry.php       run listing, filtering and cell comparison
    classes/form/experiment_form.php     the experiment editor form
    classes/form/import_form.php         the JSON upload form
    classes/local/user_provisioner.php  create Moodle users from profiles (E2.3)
    classes/local/course_provisioner.php  course + enrolment per run (E2.4)
    classes/local/run_cleanup.php        reset/remove a run's residue (E2.5)
    classes/local/attempt_scheduler.php  queue a run's attempts (E3.1)
    classes/task/schedule_attempts.php   ad-hoc task wrapping the scheduler
    classes/local/response_oracle.php    IRT answer model (E3.4)
    classes/local/metrics.php            evaluation metrics vs ground truth (E4)
    classes/local/diagnostics.php        deficit ranking + detection measures (E4.2)
    classes/local/exporter.php           serialise data to CSV/JSON/XML (E6)
    classes/local/result_aggregator.php  traces -> stored metric rows, run+stratum (E4.4)
    classes/local/trend_analysis.php     trend + stability over metric series (E4.3)
    classes/local/report_builder.php     results grouped for the report page (E4.5)
    report.php                           results report: tables + charts (E4.5)
    classes/task/aggregate_results.php   async aggregation task (E4.4)
    classes/task/collect_attempts.php    async trace collection task (E3.5)
    classes/local/attempt_collector.php  engine attempt -> lab trace (E3.5)
    classes/local/test_binder.php        bind run to an adaptivequiz CAT test (E2.4)
    classes/local/test_provisioner.php   create an adaptivequiz CAT test (E2.4)
    classes/local/question_template.php  render templated MC questions (E2.1)
    classes/local/scale_provisioner.php  create engine scale tree + mapping (E2.1)
    classes/local/item_registrar.php     register questions as CAT items (E2.1)
    classes/local/materialiser.php       blueprint -> questions + items (E2.1)
    classes/local/worker_launcher.php    exec the Puppeteer worker (E3.2)
    classes/local/capacity.php           parallelisation + throughput (E3.6)
    classes/local/subscale_evaluator.php per-subscale DPF diagnostics (E4.2)
    classes/local/answer_matrix.php      persons x items response matrix (E6.2)
    classes/local/run_exporter.php       export a run answer matrix to files (E6.3)
    classes/local/export_dataset.php     export level/scope selection (E6.1)
    classes/local/run_package.php        a finished run as one package, and its contract (#203)
    classes/local/hub.php                the central installation: receive, compute, compare
    classes/local/hub_client.php         the sending side (cli/hub_transfer.php)
    classes/local/run_orchestrator.php   set up a full run end to end (E7)
    classes/local/tier_planner.php       order experiments by tier (E7)
    classes/local/se_diagnostics.php     SE-aware diagnostic measures (E4.2)
    classes/event/                       run lifecycle events (scheduled/aggregated/aborted)
    classes/task/pipeline_tick.php       scheduled reclaim + dispatch (E3.1/E3.2)
    classes/local/item_repository.php    read active item parameters (E2.1/E3.4)
    classes/local/response_oracle.php    IRT answer model incl. GPCM/GRM (E3.4)
    cli/sweep.php                   CLI: expand a sweep spec, persist or list runs
    classes/external/*.php          five web-service functions (oracle, jobs, hub)
    classes/privacy/provider.php    privacy provider for the lab store
    db/install.xml                  lab-store schema (eight tables)
    db/upgrade.php                  upgrade path for existing installs
    db/services.php                 worker and hub web services
    db/access.php                   manage/view/worker/hubtransfer capabilities
    settings.php                    settings page + Reports entry registration
    templates/manage.mustache       management page (collapsible sections)
    worker/                         Puppeteer worker + node --test harness
    tests/                          PHPUnit, generator, Behat
    docs/design/                    architecture (Rev. 2) and backlog E0–E7
    docs/dev/                       setup, operator guide (durchfuehrung.md), testing guide (testen.md)
    docs/sessions/                  session log
    makefile                        local mirror of the CI check suite

## Development

    make qs             # mandatory local QS before a delivery (tools/qs.sh)
    make check          # PHPCS + worker syntax check
    make fix            # phpcbf auto-fix
    make phpunit        # plugin test suite (initialised phpunit env required)
    make behat          # @local_catquizlab scenarios
    make worker-setup   # npm install for the Puppeteer worker

CI (GitHub Actions) runs PHPCS, PHPDoc, structure validation, savepoints,
PHPUnit and Behat across the Moodle/PHP/DB matrix, plus a syntax check of the
worker.

The PHPUnit and Behat jobs install the CAT engine as well
(`.github/scripts/fetch-engine.sh` fetches `local_catquiz`,
`mod_adaptivequiz`, the `adaptivequizcatmodel_catquiz` bridge and
`local_wunderbyte_table`, on the branch that fits the Moodle version): Moodle
would not install the plugin without them, and only a real engine shows what
matters — the first run against one found five defects that testing without it
could not have shown. The lint jobs read files and install no plugin; they run
without the engine on purpose, so that a broken engine checkout cannot make the
coding standard look red.

`worker-e2e.yml` holds the worker's own pipeline and keeps two things apart
that answer different questions. Its toolchain job needs no Moodle, no token
and no network beyond the checkout: a syntax check, the unit tests over the
worker's pure helpers, and an offline self test that also starts a browser.
Its end-to-end job is opt-in and provisions PostgreSQL, Moodle, the CAT engine
and its host activity, prepares a run with a queued attempt, issues a worker
token, plays one attempt through the real `mod_adaptivequiz` interface and
verifies the queue afterwards. The preparation is a command of the repository
(`e2e_prepare.php`, not delivered), so the end-to-end path uses the same
provisioning an operator does.

## Feedback and contributing

- **Bug reports and enhancement requests**: GitHub issues,
  <https://github.com/ralferlebach/moodle-local_catquizlab/issues>. Please name the plugin version
  (`$plugin->release`), Moodle, PHP and database, and the steps that show the problem. Reports in English or German
  are welcome. Security problems: not as an issue, see [SECURITY.md](SECURITY.md).
- **Contributions**: pull requests against `main`. The CI must be green on the pull request: the Moodle coding style
  (moodle-plugin-ci PHPCS and PHPDoc, no warnings), the static analysis (PHPStan level 8, Psalm level 2 with taint
  analysis, Semgrep — no new finding), PHPUnit and Behat on the Moodle/PHP/database matrix.
- **Tests with every change**: new or changed functionality comes with tests that show it (PHPUnit; Behat or
  Playwright for the interface; Node tests for the worker), and a fixed defect with a test that fails without the fix.
  How the plugin is tested: [`docs/dev/testen.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/testen.md).
- **Obtaining it**: the source from this repository (`git clone`, or GitHub's ZIP of `main`); installation as
  described above.

## Quality and security

- **Static analysis** (every push and pull request, release CI before PHPUnit): PHPStan level 8, Psalm error level 2
  with a taint analysis of Moodle's request, SQL, HTML, JavaScript, header and shell APIs, and Semgrep. Configuration
  and limits: [`.github/static-analysis/README.md`](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/.github/static-analysis/README.md).
- **Coverage**: at least 90 % of the statements in each delivered layer — pages, classes, commands, installation and
  upgrade, worker, page scripts — and of all PHP together; the CI fails below that. PHPUnit, a site with every page and
  command, and two runs by the real worker are measured (artifacts `coverage-php`, `coverage-js-worker`;
  [docs/dev/testabdeckung.en.md](https://github.com/ralferlebach/moodle-local_catquizlab/blob/main/docs/dev/testabdeckung.en.md)).
  Published to Coveralls after each green release CI on `main`.
- **OpenSSF Scorecard**: on every push to `main` and weekly —
  <https://scorecard.dev/viewer/?uri=github.com/ralferlebach/moodle-local_catquizlab>.
- **Reporting a vulnerability**: privately, see [SECURITY.md](SECURITY.md).

## License

GNU GPL v3 or later — see [LICENSE](LICENSE).

2026 Ralf Erlebach
