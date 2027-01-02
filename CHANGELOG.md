# Changelog — local_catquizlab

All notable changes to this project will be documented in this file.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/);
versioning follows [Semantic Versioning](https://semver.org/).

---

## [0.8.0] — 2027-01-02 — Version 2027010200. Consolidated release 0.8.0 (restart order of 09.12.2026, follow-up Rev. 5)

The release is 0.8.0. It is made of twenty-six builds, newest first: 2027010200 (this one), 2027010101, 2027010100, 2026123101, 2026123100, 2026123000, 2026122901, 2026122900, 2026122800, 2026122500, 2026122400, 2026122301, 2026122201, 2026122200, 2026122100, 2026121800, 2026121703, 2026121702, 2026121701, 2026121700, 2026121600, 2026121500,
2026120902, 2026120901, 2026120900 and 2026120802. Build
2026120900 was pushed with the release string "0.8.1"; there is no release 0.8.1, and no further release designation is
taken without the operator's approval. The build number goes on from 2026120900 because that build is installed on
development sites with another release string: the same number must not name two states (Moodle would neither run the
upgrade step nor drop its plugin caches, and the site would go on showing "0.8.1"). Historical evidence keeps the
version it was taken on.

### Build 2027010200 — 2027-01-02 (what the audit of 2027010101 left open)

#### Added

- A release with one start: the [release orchestrator](docs/dev/release-orchestrator.md) takes the tag, makes sure that every release check
  is green on exactly its commit, and then has the ZIP built, installed on new Moodle 4.5 and 5.3 sites and published with its SHA-256 and
  its bill of materials, which now names the ZIP's checksum.

#### Fixed

- A number in an imported design that is too large for a computer is refused in every field, also where nothing uses the field and
  where the number stands in quotes, and the message names the field. Names and other texts stay as they were. (#231)
- The list of answers and the submissions inside a worker's report have a form as well. What has another one is left out, also in rows
  written before; all that today's and earlier workers write is kept. (#233)
- Confirming the same recovery a second time while the first is carried out is refused. Before, it could be accepted with the message of
  a success although nothing was left to do. Nothing was done twice. (#221)
- A change of a course also waits for a sitting whose lease runs out in this very second: its worker may have renewed it just now. (#217)
- The README links the support contract on GitHub: the document is not part of the delivered archive, and the check of the archive
  refused the link.
- A check with injected faults asks a worker whose faults nobody can read to stop, also where finding that out took all the time it
  waits. Before, it could end without having asked.
- The coverage of a green release CI on `main` reaches Coveralls. The first run looked for the report in the wrong directory and sent
  nothing. (#190, #205)

#### Documentation

- [Support contract](docs/dev/supportvertrag.en.md): what is tested, and that Moodle 5.0, Moodle 5.1 and PHP 8.1 are unconfirmed. The CI
  compares it with the README, `version.php` and its own matrix. (#204)
- [All mass work](docs/dev/kurssperre-kapazitaet-pakete.en.md): the remaining kinds of work, each with its packet or the reason why it
  cannot be divided, and time, memory and queries measured with 1,000 people. (#219)
- The ruleset of `main` does not require the checks yet. [The release gate](docs/dev/release-gate.md) says so now and gives the
  operator's commands. (#234)

#### Tests and CI

- `course_race_test`: a course change stopped before its commit, after it and after a rollback, while runs are stopped and continued,
  leases are renewed and lost, and reports arrive late, all in processes of their own on MariaDB and PostgreSQL. (#217, #221)
- The worker's tests compare what it reports with a recording that the server's tests read too. (#233)
- `mass_reference_test` prints checksums, time, queries and memory of each work, left alone and killed three times. (#219)
- `ruleset_check.py` reads whether `main` requires the named checks, each from GitHub Actions. (#234)
- Tests that compare numbers of queries have everything that is kept for some seconds read before they count. On MariaDB the share of
  database connections was read again in the middle of a comparison, and one of ten PHPUnit jobs was red.

### Build 2027010101 — 2027-01-01 (what a caller may reach, checked on running sites)

#### Security

- Every call of a worker that reads or changes one sitting is accepted only from the process that holds the sitting now: worker id,
  execution, generation of the process, and a lease that has not run out. Before, asking for the state of a sitting and for a
  diagnosis needed the service key only. A diagnosis is made at most once per execution and no longer returns internal details to the
  worker; they stay in the history on the server. (#222)
- A worker's report is limited in size and to the fields a worker knows, and leaves nothing in the history of a sitting that was never
  its own. (#222, #223)
- What a report says in another form than a worker's is left out, also in rows written before. One such row could keep a run's page from
  opening. (#223)
- Requests that carry a key, to the hub and to the site itself, check who issued the other side's certificate. An authority of your own
  has to be known to Moodle or to the server. (#223)
- Names out of imported designs are put out as text in every select box and on the report page. (#223)
- The reproducibility package needs the right to export, as the other downloads do. (#223)
- A design is refused when it holds text or an infinite number where a number belongs, or when it stands for more than 50,000 runs. (#223)
- [Trust boundaries](docs/dev/vertrauensgrenzen.en.md): what each service of the worker is bound to, and what a diagnosis returns. (#222)

#### Changed

- Worker contract 7. A worker of an earlier build that still runs during the upgrade is given no further sitting and ends; the ones
  started next go on. (#222)
- Queueing an export of a run that does not exist is refused instead of leaving a task that fails. (#223)

#### Tests and CI

- Two rules of the static analysis: a select box whose entries are not escaped, and a request that does not check certificates. (#223)
- The checks of the commands start no process the static analysis objects to. (#190)
- A place on the page is measured when the window stands still. From Moodle 5 on the theme scrolls smoothly, and the test of the way
  back read where the element was in the middle of that movement. (#208)
- A dump of a hanging test run no longer ends with "Broken pipe". (#212)

### Build 2027010100 — 2027-01-01 (one round for the open issues)

#### Changed

- Handing runs to a central installation is switched off by default, and has a switch of its own in the site administration
  (`hub_offered`). After the upgrade it is off everywhere, also where the role, the address, the key and the web service are still set:
  nothing is sent, accepted or computed until somebody switches it on. What was received stays.
  [Hub contract](docs/dev/hub-vertrag.en.md) (#203)

#### Fixed

- "Put all incomplete sittings back" changes only the sittings that the preview showed. Before, it chose them again when it was
  carried out: a sitting whose worker had just reported its end, or had renewed its lease, could be put back or set to failed. Now the
  selection is written down when it is confirmed, each sitting is read again under lock right before it is changed, and one that is no
  longer as it was shown stays as it is. A sitting whose lease has run out is taken back only when its worker is known to have
  ended. What was shown holds for the person it was shown to; somebody without the right to carry it out is told so. (#221)
- The same work runs in packets of 500, at most 2,500 sittings per confirmation, and goes on after a crash where it was. (#219)
- Creating simulated people: the account and its record in the plugin are one step. When the process died between the two, an account
  without a record was left over, and the next try created one more. (#219)
- When Moodle could not lock the structure cache of a course right after a change, a setup was set to failed and a sitting ended
  with a page error, although nobody held that lock. Setup, course change and worker now look again after a moment, and a course whose
  check has to wait no longer keeps other courses waiting. (#217)
- Whoever comes back to a page keeps their place also when something arrives above it later. As soon as they scroll, type or click
  themselves, the page no longer steps in. (#208)

#### Tests and CI

- The test of "Continue" from 1 of 6 runs to 6 of 6 waits for what the page says about the experiment, not for the network to be quiet.
  Both ways in which a reload and a new address can overlap are forced, and the test prints what the pages and the background requests
  did. (#212)
- The browser of the tests asks no other site than the Moodle under test. (#212)
- The course gate is tested with a cold and a warm cache, with the change committed and undone, and prints a time line of both
  sittings and the change. (#217)
- A run of 1,000 people whose works were killed again and again is compared with one that went through: the same people, answers,
  figures and export. (#219)

#### Documentation

- [Course gate, capacity and packets](docs/dev/kurssperre-kapazitaet-pakete.en.md): the confirmed selection, its limits, and the
  structure cache. [Accessibility](docs/dev/barrierefreiheit.en.md): the place on coming back, and what is still open.

### Build 2026123101 — 2026-12-31 (follow-up of the CI of 2026123100)

#### Fixed

- Several setups that wanted the same course at the same moment: on MariaDB one of them ended with a database error (deadlock), and
  its run was not set up. The course gate is now found by its number and no longer by the index on its state. The same comparison is
  written that way for leases, stopped sittings, bindings, workers and global operations. (#217)
- The lines under "Right now" on an experiment's page move with the figures beside them. After a stop "cancelled by an operator" stayed
  at the first 500 until the page was loaded again. (#219, #220)
- Whoever comes back to a page finds the element they left by at the same place in the window, also when something has begun or
  ended above it meanwhile. Before, the page went to its old distance from the top, which could be other rows.

#### Tests and CI

- Closing the gate of one course from four processes at the same moment has a test of its own. A test that waits for other processes
  says what those answered that ended early.
- The matrix of all actions no longer depends on which test played last: after a stop every seeded worker reports its end. (#205)

### Build 2026123100 — 2026-12-31 (levels and previews, course gate, packets, measuring again)

#### Changed: the page "Execution & progress"

- Four levels, each with its own line and its own actions: all experiments, one experiment, a run, a sitting. An action never reaches
  further than its line. Rare actions stand behind "More", maintenance under "Operation & settings".
  [Levels, actions and diagnosis](docs/dev/bedienebenen.en.md)
- "Continue" for all experiments only releases the queue. It no longer starts planned experiments; several are started together by
  choosing them under "Plan".
- "Diagnosis & repair" is a preview that changes nothing: whom a repair concerns, why, what happens and what stays. It is carried
  out only for the state that was shown. Earlier repair addresses lead to the same preview.
- After runs are created or started, the page of the experiment opens instead of the library.
- Somebody who may only look no longer sees buttons that would be refused.

#### Added

- Stop one sitting without holding its run; put back, it goes on where it was.
- Sittings that ended without a result can be chosen and measured again from the first question, with the same person, seeds and answer
  rule. What was there before stays in the history and the exports ([Measuring again](docs/dev/nachmessung.en.md)). (#215)
- "At work now" below the selection: phase, amount, last sign, reason and next check of everything that is running. (#220)
- Delete log entries of the simulation before a chosen date and time, by kind, after counting them
  ([Deleting log entries](docs/dev/log-loeschen.en.md)). Nothing is deleted by itself.
- Experiments can be marked as archived from the library.
- The package for a central installation names sittings that were measured again. (#203)

#### Changed

- New tests are always created without a grade; the engine no longer needs one.
- While a course is changed, no worker opens a page in it. The sitting waits before its next question, keeps its lease and uses no
  try. (#217)
- Setting up, evaluating, deleting and mass actions share a limited number of places in the background, given in order and taken back
  from processes that ended. (#218)
- Mass actions are done in packets that go on after a crash at the same point, each piece once. (#219)
  [Course gate, capacity and packets](docs/dev/kurssperre-kapazitaet-pakete.en.md)
- Buttons change their colours at once instead of fading through unreadable ones. (#208)

#### Fixed

- A page that failed once on the server and opened at the next try is recorded as such and not as a failed execution. (#216)
- A stored state that is not valid is no longer handed out as if it were, and an installation name that is damaged is neither used nor
  replaced in silence. (#213)
- A research package asked for before its experiment was deleted ends with a line in the task log instead of failing again and again.
- A deletion under the GDPR waits for a report that is being taken in; a late report brings nothing back. (#206)
- The history names an interrupted execution in the reader's language. (#214)
- Times that a page shows stay those of its data when the minute changes. (#199)

#### Security

- The worker's lock file takes `ws` 8.23.4 instead of 8.23.2. The older one let a peer stop the process with crafted WebSocket
  frames (GHSA-8862-65x6-997w, GHSA-25qv-j4h4-x525). The worker only speaks to its own browser over it. The runtime is
  installed again with the worker of this build, as after each change of the worker.

#### Tests and CI

- Every action is tried the wrong way and the right way in the browser, for four roles; one that is not in the list fails the
  test (`actions_matrix.spec.js`).
- A pushed state is compared with the one that was checked: files, contents and executable bits
  ([Handover](docs/dev/uebergabe.en.md)). (#210)
- The coverage publisher checks which source its report belongs to. (#190)
- The release archive is built from the checked commit and tried on both databases: installed, backed up, restored, removed, and as an
  upgrade from 0.7.60 and from the last build. Packages, licences and known vulnerabilities are listed in
  [Dependencies](docs/dev/abhaengigkeiten.en.md). (#204)
- The new ways have tests for both outcomes of their decisions; the critical paths are listed in
  [Critical paths](docs/dev/kritische-pfade.en.md). (#205)
- Tests of the interface no longer compete with a page that is being left. (#212)
- The check of several task runners at once finds its own lines in Moodle's task log by process. A failure of its own counts even
  with exit code 0; somebody else's line does not. (#211)

### Build 2026123000 — 2026-12-30 (runs stopped while others were set up, untranslated texts)

#### Fixed

- Setting a run up no longer stops the runs being played. Moodle worked out every grade of the lab's course again for each new activity;
  with many simulated people that took minutes, in which every page of the course answered with HTTP 500 and other setups failed
  waiting for the course. Causes, fix and measurement: [docs/dev/einrichtung-im-betrieb.en.md](docs/dev/einrichtung-im-betrieb.en.md)
- "The course module of the activity is not there" is said, and a run stopped for it, only when the activity is really gone.
- The worker opens a page again, up to four times, when the server answers with an error.
- A run waiting for its setup says why the last try failed.
- The history of a sitting and the log of a run are shown in the reader's language, also what was stored before in another one; every
  code in them has words in English and German.
- "Ended because" on a run's page lists only reasons why executions ended. Notes such as a cleanup stand on a line of their own, and
  a sitting's end reason is no longer taken from them.
- A page that refreshes itself no longer does so over a click: the start of an experiment could lose its confirmation, and a form could be
  dropped.
- The advice for stopped runs names only a cause that was found; the badge "Queued" is shown only while an experiment waits.

### Build 2026122901 — 2026-12-29 (follow-up of the CI of 2026122800)

#### Fixed

- Two pipeline ticks at once on a new site: one of them ended with a database error, because both wrote "last dispatch" for the first
  time in the same moment. What the plugin keeps for itself in its configuration is now written through one place that expects
  this (`kept_state`); what is decided once, such as the installation's own name, is decided under a lock.
- Two ticks no longer close the accounts of simulated people side by side, waiting for each other at each one.

#### Tests and CI

- The coverage cell takes the installed copy for what it is, also when it carries a `.git`.
- The identity race prints a failed task's own words.
- Browser tests wait for the page an action opens and for the end of a change of width, before they measure or click.

### Build 2026122900 — 2026-12-29 (slow settings page)

#### Fixed

- The page with the number of workers loaded for ten seconds on a site with forty experiments in the queue, now 0.4. Below the form
  it checks whether the database can carry the workers; for that it read the sittings of each experiment by itself and searched
  the whole table for each sitting begun. The preview before a start and the batch start gain too.
- A server without a way to the internet waited for the worker's download hosts on every page while packages or browser were missing.
  Only the "Preparation" page asks now, and it keeps the answer.
- Every page of the plugin counts the queue faster, and Moodle's administration pages no longer build all settings of the plugin for
  their menu.

The upgrade adds an index on the engine attempt of a sitting. Causes, fix and measurement:
[docs/dev/ladezeit-seiten.en.md](docs/dev/ladezeit-seiten.en.md)

### Build 2026122800 — 2026-12-28 (production readiness, closing order of 27.12.2026)

#### After the upgrade

- **Accounts of simulated persons** are open only while their sitting is played. The upgrade closes all others: suspended,
  without a password, their sessions ended. A sitting in play keeps its account until it ends. No account is deleted.
- **The worker's service key** is a new one. Workers of the build before are not admitted any more; pause or finish running
  experiments before the upgrade.
- **The central installation** (hub) is off unless the setting "role" says otherwise.

#### Security

- Rights, accounts and service keys are tightened.
  [docs/dev/vertrauensgrenzen.en.md](docs/dev/vertrauensgrenzen.en.md) says who may do what, and what leaves the site.
- CSV downloads: a text that begins like a formula stays a text in a spreadsheet. Numbers are unchanged. The research package
  holds every value as stored. [docs/dev/r-reanalyse.md](docs/dev/r-reanalyse.md)

#### Added

- Test coverage (#190, #205): at least 90 % in each delivered layer and in all PHP, checked by the CI. Besides PHPUnit, a site of
  its own measures every page, two runs by the real worker, all commands, the upgrade and the uninstallation.
  [docs/dev/testabdeckung.en.md](docs/dev/testabdeckung.en.md), [docs/dev/kritische-pfade.en.md](docs/dev/kritische-pfade.en.md)
- One release archive with manifest and bill of materials, installed, upgraded, restored and uninstalled on both databases
  (#204). [docs/dev/sicherung-wiederherstellung.en.md](docs/dev/sicherung-wiederherstellung.en.md),
  [docs/dev/abhaengigkeiten.en.md](docs/dev/abhaengigkeiten.en.md)
- Handing a run to the central installation (#203): one versioned contract, the source identified, all or nothing, the same
  transfer twice is one. [docs/dev/hub-vertrag.en.md](docs/dev/hub-vertrag.en.md)
- Data requests (#206): what people did with the suite is found, exported and removed; research data of simulated persons stay.
  [docs/dev/datenschutz.en.md](docs/dev/datenschutz.en.md)
- Accessibility (#208): planning, acting and reading by keyboard, at 320 pixels, from right to left, and with a screen reader.
  [docs/dev/barrierefreiheit.en.md](docs/dev/barrierefreiheit.en.md)
- Every write to a table of Moodle or the engine is listed and checked (#209).
  [docs/dev/schreibvertraege.en.md](docs/dev/schreibvertraege.en.md)

#### Changed

- Numeric settings have one set of limits, on the setup page and in Moodle's settings. A wrong value is refused at its field and
  no longer corrected silently (#207).
- Facts of finished runs are stored under one lock, against the revision of the moment. An older build never replaces a newer one
  (#199).
- The export tab names the number of subscale rows as "at most": sittings without an estimate have none.
- Installed or upgraded, a site has the same tables. The upgrade adds two indexes and defaults that new installations lacked.

#### Fixed

- Upgrading from a version before 0.3 stopped at build 2026091604: the table was there in its present form already.
- An error of the engine during a trial question before the start of a run left a database transaction open.
- The export of a run deleted in the meantime failed and was tried again and again.

### Build 2026122500 — 2026-12-25 (re-audit 2026122400, closing order of 24.12.2026)

#### Fixed (red CI)

- Progress (#199 AK07): a stored card said "as of", "ends" and "remaining" of the minute it was built in, in the time zone of
  whoever caused the build. Times are kept as times now and said when the card is read, to the reader's clock and zone. The
  test had found a real difference; it now also reads three minutes later and in another zone.
- Checks that play (#201): `check_workers` could read a worker that had just started before the kernel had given it its
  environment, and took the empty answer for "no fault set". It reads again for up to a second while the process lives. An
  environment that stays unreadable is said and is not harmless: such a worker is asked to stop.
- Coverage on Moodle 5.3 (#190): PHPUnit 11 takes its scope from `<source>` only, found none in `phpunit.xml` and wrote no
  report. `phpunit-11.xml` is for Moodle 5; the gate measures with the CI's own command.
- Five tests that compare numbers of queries depended on the clock: the load guard counts again every fifteen seconds, and what it
  counted for a view is kept for one second. They settle it first now; the budget of an unchanged poll is the 12 queries a
  request of its own takes.

#### Fixed (#198: which commit was played)

- A run whose executions recorded no engine kept the commit of its setup, as if it had been played under it. Three states
  now: a commit the executions recorded; proven to be without git (a ZIP installation, where the component versions stand in);
  not known. The last pairs with nothing (`engine-commit-unproven`). The commit of the setup is told as such, beside it.
- **After the upgrade**: a run from before build 2026122400 that was set up with a git checkout of the engine has no proven
  commit. It can neither be a CLASSIC reference nor have one until it is played again. Its own results stay as they are.
- What proves each side is told in the same words on the assignment's page, in the pair list and in the research package (four
  new columns); `detection.R` stops at a pair whose two engines are not proven to be the same.

#### Changed (#199: what a CLASSIC reference costs)

- The comparison with a reference was computed anew at every view, run by run, also where the figures below it were stored. It
  is decided from facts of each run now, read for all runs together and kept for each that has ended. The number of queries
  does not depend on the number of runs, computed or stored; with one run still playing, only that one is read.
- Cron runs one build after another in one process. The second went on with the reference as the first had looked it up: a source
  corrected in between was shown as compared before, under its new revision. Each build starts from the database now.
- Deleting a person's data raises the revision of the runs it was in; stored figures of them went on being shown.

#### Changed (#183 AK04, #181: probes)

- `cli/phase_profile.php`: the parts of the REST call are timed inside one request and add up to it; before, they were
  differences of medians of separate requests and could be negative. Rows fetched by index, met in a table read from end to end,
  and returned are three figures. A small table read whole is said with its size and checked once more by index; a figure that
  is missing is no pass; loading the whole history is the negative control and must be found to grow.
- `cli/smoke.php`: 100 % of the questions is accepted while the last sitting is handed in, as for the single run. It stays an
  error while a question is unanswered or a sitting waits.
- `cli/seed_reference.php`: two finished experiments with a CLASSIC reference, for `cli/bench_http.php`.

### Build 2026122400 — 2026-12-24 (re-audit 2026122301, closing order of 23.12.2026)

#### Fixed (red CI)

- PHPUnit on Moodle 5.3: `queue_adhoc_task($task, true)` returns the id of a task that is there already since 5.3, `false`
  before. `build_snapshots::queue()` took that for "newly queued". `task_queue::once()` looks for a waiting task of the
  same class and data itself, under a lock, and says the same on every Moodle version. There was no second task.
- Worker CI, collection under concurrency (#201): a worker of the golden pairs step lived on with its injected fault
  (`endexecution@15`) and played the next step's sittings, 65 s of hold and an ended execution each. A check that plays now
  first sends away live workers of this host whose fault setting is not its own, and waits for them. No time budget was
  changed.
- Interface CI on Moodle 5.2: "Start accepted" was gone when the page reloaded itself at once. A reload by the page
  itself keeps the messages that stand, for the same page and at most a minute. An accepted experiment without runs yet
  counted as settled and was asked for only every 30 s; it no longer does.
- The test classes carry PHPUnit's attributes beside the annotations (90 deprecations on Moodle 5.3).

#### Fixed (#198: the engine a run was played under)

- The reference compared the engine of the run's setup. It now compares the one played under: each execution writes the
  engine's versions and commit into its history at its start and its binding (new column
  `local_catquizlab_attemptlog.engine`); for older ones Moodle's upgrade log proves that nothing changed, or the pair is
  refused by name. Nothing is filled in afterwards.
- **After the upgrade** an assignment may be suspended until it is checked and assigned again.

#### Changed (#199: progress and results)

- An experiment that still plays: its ended runs are not read again. Overview, item use, exposure, provenance and scales go
  on from a stored part of the ended runs and add the playing ones.
- A large selection nobody has stored is not computed by every reader: the page says that the figures are being prepared and
  shows none of them, one request computes them, the others wait for it and read. `snapshot_direct` (2000 sittings) is
  the limit; without JavaScript a link computes them on the page.
- Robustness of an experiment that still plays takes the scale results of its ended runs from what is stored of each run; it
  read every sitting's digest and profile again. The deviations of the simulated people are stored with the view, and no
  results tab asks once a run any more (designs, item pools, question limits).
- "All experiments" cuts its page before it reads: of every ended experiment the few figures of the totals, a card only for
  those shown. A run's page reads the traces of an ended run once, when it ends, not at every view.
- Population and funnel are made when the analysis basis is opened; what is wrong stays above the figures.
- The reference's revision covers everything the comparison reads. A damaged block is replaced from the traces behind it, of
  the same revision. A change during a read ends it and it starts once more; CSV and JSON are sent when they are whole, the
  step level ends with a line that says it is incomplete.
- `profile=1` shows caches, snapshots and the normalised statements; `cli/bench_http.php` names its metrics for what they
  are, keeps every cold sample and every fingerprint.

#### Added (#183 AK04)

- `cli/phase_profile.php` counts the rows read and returned per phase, by table, with tables read from end to end, and splits
  the oracle's REST call into server and setup, token and rights, and the oracle.

#### Fixed (#202: what the documents say)

- README, docs and the CI's header say what `version.php` and the PHPUnit matrices say: three hard dependencies with their
  minimum versions, the tested combinations of Moodle, PHP and databases. A static comparison in the gate and in both
  workflows keeps it so.

### Build 2026122301 — 2026-12-23 (re-audit 2026122201, closing order of 23.12.2026)

#### Fixed (P0, #177/#183: the end of a D1 chain)

- `d1_compare.py`: a segment is done only when its matrix row, its summary, the states of all sittings (lab status and
  host state), `check.json` and `lifecycle.ndjson` say so together, about the same experiment, sittings and engine
  attempts — also a chain that ends in segment 1, 2 or 3. A contradiction in either direction is a gap with its reason
  and exit 1. The auditor's probe (row done, summary not, every sitting cancelled, no check, no lifecycle) was exit 0
  with 2026122201 and is a regression test now. Request samples need their fields with finite values; the pins are
  checked at their component. `long_run_check.php` names its experiment and attempts in the JSON.
- Golden pairs: an end counts only when regular, valid, collected, with a stop reason, θ, SE and at least one item, none
  twice; the manifest names the design it belongs to (seeds, definition, pool, people).

#### Fixed (#197: the SE check)

- `cli/se_check.php` of 2026122201 called the engine's SE of a design's category "a scale the design does not map": every
  sitting of the paired regression would have been a mismatch. Categories are known now and compared engine against
  trace. Every local SE is set against the Fisher information at the scale's own θ, as the root's was.
- `cli/se_unanswered.sh`: the paired fixture with a presented question left unanswered (closed by the engine's time
  limit), played by real workers; in the Worker CI.

#### Fixed (#198: the CLASSIC reference)

- One decision per target sitting (`classic_reference::decide()`) for the dashboard, the CSV, the pair list, the research
  package and R: paired, paired within the run's own experiment, or excluded with its reason; the exclusions follow the
  selection shown. New columns `baseline_classic_status` and `baseline_classic_assignment`.
- Provenance: seed blocks are compared by the seeds they yield, an empty or invalid block is refused;
  `adaptivequizcatmodel_catquiz` belongs to the engine set (older manifests: from Moodle's upgrade log, or refused); every
  design field that matters is compared. A twin with several sittings and none with a trace is excluded by name.
- Assigning, revoking, purging and deleting take the same locks: no assignment to an experiment being deleted.
- **After the upgrade** an existing assignment may be suspended (`changed-since-assignment`): the comparison is stricter.
  It pairs nothing until it is checked and assigned again; no data is changed.

#### Added (#199: progress and results without repeated scans)

- Snapshots of finished runs and of the views made of them (`local_catquizlab_snapshot`), bound to a counter per run
  (`local_catquizlab_revision`) that every change raises. Built once by a task, never by a page view; a build that a
  change overtook is discarded; bounded by `snapshot_maxmb`, the least used go first. A mixed experiment reads the
  finished runs from their snapshots and the others live.
- Folded parts (analysis basis, an ended experiment's runs, a worker's log) are read when they are opened, by a web
  service with the page's capability and selection; without JavaScript by a link.
- The live view of a settled experiment is answered by its revision ("unchanged"), from the first poll on. An ended
  experiment's own page and the overview take its figures from the snapshot.
- One stream of observations across runs; plans, run counts, provenance, access checks and listings read for the page,
  not per run or experiment. Indexes (runid, id) on both logs.
- `task/backfill_engine_measures` writes only where the trace is still the one it read.
- What the plugin notes for itself among its settings (the reconciliation's cursor, the database's facts, telemetry) no
  longer ends every snapshot of the site and no longer makes a settled view "changed": only settings a result or the live
  view reads count.
- The live view asks no process any more (Node's and PHP's versions once a day per file) and does not hash the worker's
  runtime; the minute's tick and every worker start still check it. The condition for sittings on hold is decided for the
  failed sittings first (PostgreSQL compiled the statement at every poll). Together, local fixtures: a poll of a finished
  experiment of 10 000 sittings from 2.0 s to 0.1 s of server time.
- A results tab and the basis above it share one pass over the sittings. Without snapshots a pass is as fast as before
  this build, with about half the queries: the runs are walked in spans that are sorted once, settings and scales are
  read for twenty runs ahead, and a sitting the filter drops is counted without building its row.
- The raw data tab makes rows only for the page shown, and what the sittings' export needs of a run is read for twenty
  runs together (nine queries a run before).

#### Added (evidence tools)

- `cli/hold_sitting_check.php` (#181 DoD04): a real sitting put on hold by a worker's report while others are played,
  then decided and resumed in the same engine attempt; in the Worker CI. `cli/phase_profile.php` (#183 AK04): the cost of
  an answer by phase and history. `cli/bench_http.php` (#199 AK01): every page as a request, cold, warm and with
  snapshots.
- The worker's JavaScript coverage counts productive scripts no test loads (#190 AK05).

### Build 2026122201 — 2026-12-22 (re-audit 2026122200, closing order of 22.12.2026)

#### Fixed (P0, #177/#183: the regular CI and the D1 comparison)

- The regular CI step that called `d1_cells.py plan --cells missing` without `--expect` (run 50976247559, step 11)
  calls `.github/scripts/ci-gate-selftest.sh`, which the local gate runs too: the workflow's commands and the gate's
  are the same. The D1 plan of the open cells is `--expect 8` (pgsql labbase 625/30 is accepted, from D1 run
  50507193371); without `--expect` and with a wrong count it is red.
- `d1_compare.py` fails closed against a non-empty plan of the expected size and its design (`--expect`, `--design`)
  and against the run and commit of the dispatch (`--run`, `--commit`). A leg must carry: a manifest per part (one
  run and one commit for a leg, the engine set of the variant with the pins of this checkout, Moodle 4.5, its
  database, `labbase.diff` for the lab before only), the same commit, Moodle, pins and database on both sides of a pair
  measured now; one matrix row per part whose request count is the raw CSV's and the report's, valid durations and
  samples (the matrix row's count); a job's smoke summary with W sittings collected and valid and exactly W × effective
  oracle answers; a chain from segment 1 without a gap, one experiment, the same sittings and engine attempts in every
  segment, each segment starting where the one before ended, `design.json` in segment 1, and an end with W sittings
  collected at the effective answers, `check.json` without a problem and a complete `lifecycle.ndjson`. The two
  probes of the re-audit (an empty cell string; two legs of one answer with a text "PASS") are red now and were exit 0
  with 2026122200. A reference with two matrix rows of its step is a gap (the last one stood).
- `d1-segment.sh` exports the lifecycle before the long run check, writes the check also as `check.json`, and a red
  segment of `d1-attribution.yml` hands on its end (`ended.json`, `long_run_checkpoint.py end`): the later segments
  name the segment the chain ended in instead of failing on a missing state artifact.

#### Fixed (#198: the CLASSIC reference across campaigns)

- At most one active reference per target, held by the database: `activetarget` (the target while the row is active,
  null when revoked) under a unique index, set by `assign()` under a lock per target. Upgrade 2026122201 fills it for
  the active rows; a target with two active rows keeps none filled and stays refused.
- Provenance fails closed: two missing engine commits or versions are never the same, an engine commit on one side
  only is no evidence; a lab version is required on both sides and another lab version is evaluated, not refused
  (`lab-version-differs` in the cell; `docs/dev/classic-referenz-vertrag.md`). A pool with a key twice or an item
  without its fingerprints, and a scale structure with an engine scale behind two keys, are not compared. Profiles are
  compared exactly (no rounding to 9 decimals).
- Twins are compatible per target run, not as the union of a cell's runs. A source sitting is a reference only when it
  answered its whole pool, each item once; a twin's sittings are counted in the database (one without a trace counts).
  A target sitting with an answer twice, and a twin that sat the same contrast twice, pair with neither (no
  first-wins). One rule (`classic_reference::pair_problem()`, `PAIR_REASONS`) for the dashboard, the pair list, the
  export (`baseline_classic`, new `baseline_classic_reason`) and the R re-analysis (`detection.R`); the pair list and
  the research package are of exactly the selection shown, and the dashboard gets no reference sittings of twins it
  does not show.
- An assignment made before 2026122201 may be suspended after the upgrade (`changed-since-assignment`): the comparison
  is stricter. It pairs nothing until checked and assigned again; no data is changed.

#### Changed (#199: what the views cost)

- A view writes nothing (`request_mode`): a GET, and the live poll, evaluate a stale load guard for the request only
  (not stored, no throttle entry logged), keep no network preflight answer, and write no engine measure into an old
  trace; the new task `backfill_engine_measures` (queued by the upgrade) writes those.
- Per-run queries batched: `population_plan::actual()` and `person_integrity::check_runs()` (5 queries a run → 6 in
  all), `analysis_population::funnel()`, the selection's run records, pool sizes and scale maps, the experiments'
  definitions. `cli/bench_ui.php` measures the views on identical fixtures (1/10/100 runs, 1k/10k/50k sittings).
- The live revision of a finished experiment is not moved by the workers (they serve others), and its groups are
  ordered.

#### Fixed (#183, #184, #197)

- `cli/golden_pairs.php --compare` fails closed (`local\golden_pairs`): against each list's manifest of planned
  sittings (`--list` writes `FILE.manifest.json`), a row of another width, a key twice, a planned sitting or end
  missing on both sides, an end without its reason, a step gap, and two different designs are red.
- `worker_registry::confirm_legacy_end()` writes its audit entry under the fence from the row it confirmed.
- `se_check`: every subscale of the design is one local entry; values under two engine scales of one subscale are
  ambiguous; a local SE of an unmapped scale is said; unknown local scales only are no pass.

### Build 2026122200 — 2026-12-22 (re-audit 2026122100, closing order of 21.12.2026)

#### Fixed (P0, #177/#183: the D1 comparison could report PASS with nothing measured)

- `d1_compare.py` reads the reference where the CI puts it: a single artifact downloaded by id is extracted flat into
  its path, several go below their names. The comparison looked only below the name, found no reference, and the
  auditor's probe of 22418aa — two FAIL segments, done=false, one answer — still ended with exit 0. Every gap is now
  named and none is a PASS: a failed or missing leg, missing samples, a sitting not terminal, an incomplete chain, a
  missing or ambiguous reference (mixed layouts, two references, a duplicated cell). The summary says "N gap(s) — NOT
  A PASS" or, only when every planned cell is measured, terminal and paired, PASS. Self-test 19/19; the regression
  tests are red against the comparison of 22418aa (7 failures, the probe exit 0) and green now.
- `d1_cells.py`: the selection is required (`--cells` has no default) and its size is stated (`--expect N`); every
  cell carries its nominal and its effective answer count (25/36, 100/102, 625/624, 2500/2502: the pool is made of
  whole subscales). `d1-segment.sh` checks in segment 1 that the prepared pool has the effective count before anything
  is played, writes `design.json`, and checks the end against the effective count. A chain of 2500 that played 2502
  answers per sitting is its design, not a deviation; the original CI status of earlier chains is left as it was.

#### Changed (#172: the long run of twenty sittings in up to four segments)

- `acceptance.yml` long-run-twenty-1 … -4; segment 3 hands over, segment 4 carries the final "finished within four
  segments" error; the manifest job waits for all four; release policy: four jobs.

#### Fixed (Moodle CI 50873200366 on 4.5/PHP 8.2)

- `local_analysis`: the engine scale of a sitting is the one the sitting estimated, not the last of the run's scale
  maps (`array_flip` kept whichever map came last; the maps are now read by id). New test with the maps in either order.
- Worker lifecycle and audit tests used fixed pids (4242, 4343, 999999) that may exist on a runner; they use a pid
  above pid_max.

#### Added (#198: CLASSIC as a reference across campaigns)

- Table `local_catquizlab_classicref` (upgrade step 2026122200): one active assignment of a CLASSIC source experiment
  per target experiment, with its compatibility and a hash of it; revoked assignments are kept as history.
- `classic_reference`: compatibility per condition (tier, model, variant, strength, stratum, severity, replication;
  strategy and budget are the contrasts), runs (RNG schema 2, master seed and response seeds, engine and plugin
  versions, the pool item by item, the scale keys one to one), twins (id and profile). Per sitting: one per twin,
  valid, every stored score the drawn one, no item twice, the items both answered scored alike in the target.
  Everything that does not fit is out with its reason. The reference is used only for a selection of exactly one
  target experiment and is suspended when the compatibility changed since the assignment.
- `classicref.php`: view, check, assign and revoke (local/catquizlab:edit, sesskey), pair list as CSV (export).
  Results page: the provenance of the CLASSIC baseline, or why it is suspended.
- `mode_detection`: reference sittings join the comparison; a twin with two baseline sittings is ambiguous and out,
  not first-wins; the attempt CSV names the baseline's experiment.
- Research package: `classic_reference`, `classic_reference_pairs` and the paired reference sittings as `reference_*`
  tables; the R re-analysis builds the same comparison from them.
- Purger: deleting the target deletes its assignments, deleting the source revokes them. Privacy provider: the
  assigning and revoking users.
- `classic_reference_test` (20 tests, PostgreSQL and MariaDB) and a real worker end-to-end step (`worker-e2e.yml`,
  `cli/classic_reference_e2e.sh`): CLASSIC played once in a source, two targets of other budgets, one twin without
  partner; pairs, pages, CSV, package, R and the SE check of #197 over the same sittings.

#### Added (#184 DoD04: worker registrations of before 2026122100 without a pid)

- A registration started by the launcher before `spawn()` recorded the process has a generation and no pid. No pid is
  given to it afterwards: not from a process list, not by name. While its heartbeat is fresh it plays on untouched.
  Once lost, its slot stays refused until its end is proven: by the host's boot after its last sign of life (the
  reaper, automatically, also for a pid of before the boot that may now name another process), or by an operator who
  confirms it with `cli/worker_legacy.php --confirm-ended` naming its generation fingerprint and a note (kept in the
  run log). `--drain` asks a live one to finish its sitting and stop. The system status says how many there are.
- `worker_legacy_test` (8 tests, PostgreSQL and MariaDB); red with the registry of 22418aa.

#### Added (#183 DoD02: golden pairs of real sittings)

- `cli/golden_pairs.php` lists an experiment's sittings canonically (each step's item, answer, θ and SE; each end) and
  compares two lists exactly. Worker end-to-end step: the same design played one sitting at a time and undisturbed,
  and four at once with a forced retry and a late completion in every sitting; both lists must be identical.

#### Changed (#197 DoD02: the SE check of real sittings, re-audit 2026122100)

- `se_check` checks exactly the sittings that must be there: every one of the runs collected or validated, also one
  without a trace (a mismatch, until now left out), and a row shown for a sitting that has not ended is a mismatch.
  "Unknown" is a verdict of its own only where it is unknown everywhere: the engine kept no root SE and no surface
  shows a number. It passes only when every expected sitting was checked, none is a mismatch and at least one has the
  engine's SE (until now: more than none checked).
- Every local scale the engine estimated: its own SE in the engine's attempt record against the trace, the subscale
  CSV and the research package (`estimated_profiles`).
- `cli/se_check.php --rscript=…`: the package's R re-analysis must end without error, reproduce every figure of the
  dashboard and contain its SE figures (global, coverage of the local SE, per step); used by the worker end-to-end
  step of #197, with R installed before it. Locally on real sittings (#198 and #183 experiments, 21 sittings, 50
  local scale results, R 490–825 figures each): all match; with R missing the check fails.
- Not reached: real sittings with a question left unanswered (none of these runs had one).

#### Changed (#199 AK06, first part: the live poll of the operations view)

- One poll at a time (`amd/src/poller.js`, used by `livestatus.js`): the next request is planned when the one before
  has ended, an answer for a scope or a moment no longer shown is discarded, failures back off (4 s, 8 s, then the
  interruption notice with its reconnect button), a hidden tab is not polled, and coming back asks once — there were
  two visibility listeners, and every return asked twice. Until now a fixed two-second interval sent requests whether
  the one before had come back or not.
- A settled scope (no sitting queued, playing or waiting for its trace, no run moving, no worker reporting in, no
  deadline of the load guard ahead) is asked every 30 s with its revision, and `local_catquizlab_live_status` answers
  "unchanged" for a few grouped counts instead of computing the whole view (`live_revision`). Any change of what the
  view is drawn from — sittings, runs, run log, execution history, workers, experiments, settings — gives another
  revision and the full answer; a scope in play is always answered in full, so forecasts, guard and recovery states
  are not lost. The view's own caches (the load guard's last check, the preflight results) are not counted as a change.
- Tests: `worker/test/livestatus_poller.test.js` (5, a clock and a server of the test's own; 0 of 5 with the schedule
  of 2026122100) and `live_status_revision_test` (12; 11 errors against the endpoint of 2026122100).
- Not yet done of #199: the profiling (AK01), the N+1 paths (AK02), lazy loading (AK03), the completion snapshots and
  their invalidation (AK04/AK05), the benchmark (DoD01). Found on the way: computing the view writes the load guard's
  state and the preflight results into the plugin's settings on every request — a write on a normal GET (AK05).

#### Fixed (found by the gate of this build)

- `local_catquizlab_classicref.compathash` was CHAR NOT NULL with an empty default, which XMLDB rejects (a debugging
  message on every schema read); it has no default now (install.xml and the upgrade step).
- Type and null safety in `classic_reference`, `worker_registry`, `results_page` and `classicref.php` (PHPStan,
  Psalm); `classicref.php` in the coverage configuration; CSV written and read with the escape given (PHP 8.4).

### Build 2026122100 — 2026-12-21 (Worker CI of 2026121800, Ralf's approvals)

#### Fixed (#184 DoD04 and every worker end-to-end leg: the identity race prepared too few sittings)

- The dispatched Worker CI of 2026121800 failed on all six legs at "R2-P0-1/P0-2/P1-2 and Issue 178": build 2026121600
  had raised `identity_race.php` to 22 queued sittings (its cases 16 to 20), the step still prepared 16, and every step
  after it did not run. The step prepares 22; the script's usage names 22.

#### Fixed (#151, #184 DoD04, #196: a killed worker's slot was never given again — found by replaying the job locally)

- Since 2026121700 the stable slot identity of a generation the heartbeat reaper marked lost goes to no new process
  until its end is seen: its own stop report, or its pid found gone on its host. The launcher never recorded a pid, so
  for the workers it starts no end could be seen: a worker killed without a stop report (out of memory, a kill) held
  its slot for good, every later start was refused ("previous-generation-unconfirmed", the tick saying
  "no-slot-acquired") and sittings stayed claimable with no worker. The worker E2E step "Issue 151 — one start, then
  nobody" stalled there in a local replay of the job; in CI it was never reached (the identity race failed before it).
- `worker_launcher::spawn()` says the started process (env execs Node, so it is the worker's own), and
  `worker_registry::record_process()` records it for exactly that generation on this host, and only while none is
  recorded. The rule itself is unchanged: while the lost process still runs, its slot stays refused.
- `worker_registry::process_alive()`: a zombie has ended. Where the reaper of last resort does not collect orphans (a
  container whose first process is no init) a killed worker stays a zombie, and signal 0 still answers it.
- `worker_process_test`: spawn, record, heartbeat lost with the process alive (refused), killed (given again with a new
  generation), and a zombie counted as ended. RED with the classes of 2026121800 (no pid could be recorded), and the
  zombie case RED with signal 0 alone.
- `check_fixture_sizes.py`: a workflow step prepares as many sittings as the script it runs states it needs ("needs at
  least N queued sittings"); red otherwise. The worker end-to-end job only runs when dispatched, so the gate and Moodle
  Plugin CI check this on every push (red on 2026121800, green now).

#### Added (#183 AK03/DoD02: the oracle's decisions against a golden file, approved 21.12.2026)

- `oracle_golden_test`: 112 decisions — seed, common random number, true probabilities, category and score — for both
  RNG schemas, two master seeds, two replications, two twins, every model of the catalogue (1PL, 2PL, 3PL, PCM, GPCM,
  GRM, GGRM) and a hierarchical ability profile, pinned in `tests/fixtures/oracle_golden.json`, the same on every Moodle
  line and engine set PHPUnit runs on. Beside it the pairing and retry contract: a twin answers an item alike in every
  run and strategy of its replication; asked again, in another order, between other people's draws, the oracle gives
  the same answer (a retry, a reload or a late answer changes nothing); a repeated presentation and another replication
  draw anew; schema 1 keeps its per-run seeds. A changed random number or seed derivation is red (checked).
- `oracle_binding_test::test_a_and_b_find_the_same_question_in_every_slot`, the A/B golden the comment of 17.12.2026
  asks for: in every slot of usages of different questions, a question shown twice and a newer version made midway, the
  bounded lookup (B, since 0.7.88) finds the question version the whole usage loaded (A, until 0.7.88) has there. The
  answer is a function of that question, the person and the seeds alone (pinned above); a strategy only decides which
  question is shown, so this holds for every strategy. A lookup of the wrong slot is red (checked).

#### Changed

- The executable bits of five scripts were lost on the remote again; they are set again. Nothing relies on them: every
  workflow and script calls them through `python3` or `bash`.

### Build 2026121800 — 2026-12-18 (re-audit of 2026121703: 9 open issues)

#### Fixed (#177, #183: D1 comparison with the accepted reference leg)

- D1 would have measured `pgsql:labbase:625:30` and then failed it as unpaired: the comparison loaded only the
  artefacts of its own run. The plan now names, for a leg paired with an accepted leg of an earlier run, the reference
  itself — run, artefact id and name, step, commit, release engine set, design and the pages of a sitting's collection
  (`d1_cells.py`, output `references`). The comparison job fetches those artefacts by id from their run
  (`actions: read`), and `d1_compare.py` checks each one independently before it pairs: the manifest (run, commit,
  release engine set, Moodle branch, database), the engine pins and design of the checkout, the step's whole telemetry
  and matrix row (PASS), the raw request count against the step's report and row, and the SHA-256 of every file,
  printed. A reference that is gone, altered or incompatible is a gap; nothing is measured again and the pair policy
  is not relaxed. The collection pages, changed after the reference's commit (#197), are shown apart as a before/after
  of the commits, never as the lab's optimisation.
- Offline regression from plan to comparison through the command lines (`test_d1_reference.py`): a valid reference
  gives a real comparison, a missing, altered (request count), other-commit, other-engine-set, other-design or failed
  reference a named gap; the nine open cells plan exactly one reference. In the gate, in Moodle Plugin CI and in D1's
  plan job.
- The output, state and budget contract of a segment, played offline against stand-ins of Moodle and the database
  (`test_d1_segment_contract.py`): an open segment hands on a fresh checkpoint before its reports; a report failing
  after it is red and keeps it; a terminal segment whose report fails claims no end (no `done=true`, no `done.json`);
  no progress, no checkpoint; too little time, nothing played. The phases are timed for the budget. `d1-segment.sh`
  takes the services' directory from `INITD` for that test only.
- `d1_attribution.py`: where the time of a long run goes, computed from the telemetry a step already wrote (endpoints,
  the answer path by answers already given, a heartbeat control of the machine's drift, the engine's and host's
  phases, outliers against CPU saturation, resource limits, trace integrity, SQL loads growing with the history, the
  labbase/release pairs bucket by bucket). No measurement; applied to the eight historical segment-1 artefacts of
  run 49918437499 (evidence of this build).

#### Fixed (#172: the failure summary of a long run)

- The summary of a failed sitting showed the last four lines of its history only; in M5 segment 2 of run 47519877490
  those were three reconciled slow submits and "abandoned", and the line that ended the third try was not among them.
  `attempt_history::story_of_failure()` gives how each try ended beside the last lines; `long_run_segment.php` prints
  it (`failure_story_test`).

#### Fixed (#197 DoD02: an empty group on both sides)

- A strategy whose every scale result has no global reference was left out of the dashboard's spread, while the R
  re-analysis showed it as an empty group: the comparison failed on figures one side did not have. The dashboard now
  keeps the strategy as an empty group too (n 0, no figure), as R does — no precision made up, the denominators the
  same (`research_package_test`, R re-analysis).

#### Changed

- `.github/scripts/d1_segment_row.py` and `cli/se_paired.sh` are executable again (the bits were lost on the remote).

### Build 2026121703 — 2026-12-17 (re-audit of 2026121702: 10 open issues)

#### Fixed (#177, #183: D1)

- The cause of the eight red segment-1 jobs of D1 run 49918437499, as the auditor read it in the job logs: the matrix row
  iterated the summary's sittings maps as lists — they are objects keyed by sitting id — and stopped with
  `AttributeError: 'str' object has no attribute 'get'` (build 2026121701 had assumed the time limit). The row and
  the hand-on state are read by `.github/scripts/d1_segment_row.py` now: the producer's counters `answeredbefore`/
  `answeredafter`, checked against the maps (objects or empty lists; null answers 0); disagreement, a missing counter
  or a malformed map is a problem of the segment, never an exception. Self-test on the producer's real format (local
  segment summaries, minimised), the old loop's error reproduced, the CLI path; in the gate, in Moodle Plugin CI and
  in D1's plan job.
- The state of a segment is uploaded only when that segment wrote it (`checkpoint=written`, `done=true`) or carried a
  finished cell on (`todo=false`) — no longer on whatever may still lie in `state/`. `SEGMENT_MIN` comes from the plan
  (250); the script records the times of its phases (`seg*-phases.jsonl`) as the measured budget of checkpoint and
  reports.
- D1 plan of the nine open cells (D1 50053782633 refused `pgsql:labbase:625:30` as unpaired): a leg pairs with an
  accepted leg of run 49918437499 when the release engine set (`engine-pins.env`) and the measuring design are the
  same; the plan names the pairing. No `--allow-unpaired`, no replay of the accepted release cell. `plan --cells
  missing` with the 55 accepted cells is a CI regression.

#### Fixed (#197 AK03: local consumers)

- A sitting whose global reference is not known (final θ contradicting the engine, or none) gave its subscale rows a
  reference of 0. Now its rows keep their own estimate and the engine's verdict but have no deviation, no error and
  no coverage (`referencereason`); they are in no summary, spread, ranking, chart or valid figure by either rule,
  unknown in the filters, counted (`unknownreference`) on the results page, in the research package and in R. The
  deficit evaluation leaves such a sitting out (`dpf_unknownreference`) instead of using the mean of its subscales;
  that mean stays the reference of older traces without any final θ (`dpf_meanreference`).

#### Fixed (#181: the running forecast in the interface CI on Moodle 5.3)

- `progress_time.spec.js:74` saw "unreliable" for 30 s on Moodle 5.3. The seeded running experiment stood at the end
  of the execution line, behind an experiment an earlier spec had started whose runs the population guard holds; the
  forecast then rightly gives nothing behind it (`eta:whyguard`). The running seed now takes the front of the line for
  two minutes, as the parallel seed has since 0.7.94. Reproduced locally on Moodle 5.3/PostgreSQL 17 with the guard
  on and a held experiment holding the line: red with the old seed, the same message as in CI; green with the new one,
  the whole spec file too. The assertion is unchanged.

#### Fixed (#195 DoD03: batch start in the interface CI)

- `batch_select.spec.js` was skipped on all three interface lines: the workflow set no `BATCH_NAMES`. The interface
  CI now seeds two planned experiments before the interface run (`cli/seed_progress.php --state=batch`, new) and
  hands their names and ids on; without them the step is red, not the test skipped. The test, unchanged in what it
  checks (375 px, choice taken back and given again, preview, one confirmation, the withdrawn one not started),
  stops what it started afterwards, so the specs after it find the line as it was.

### Build 2026121702 — 2026-12-17 (re-audit of 2026121701: 15 open issues)

#### Fixed (#197 AK03)

- Every consumer reads the sitting's one decision. The validity rules took the root error from the engine's raw
  measures first and the verified one after it; they now take the decision of `se_source::global()` alone — its root,
  status and value — through `result_validity`. A contradicting, ambiguous or unverified error is `se_unverified`, an
  unknown root `root_unknown`: neither valid nor invalid, *unknown*, and out of the valid figures. A fixed form, which
  has no error bound, is not affected.
- No root of the run stands in for a sitting's unknown root: the results page passed the run's newest root on to the
  rules where the sitting's own was not known; it now passes none.
- A final θ the engine's own root row contradicts (`finalthetasource` engine-conflict) is no estimate: empty in the
  results row, exports and the global reference of the subscale figures (`se_source::theta()`), `theta_conflict`,
  unknown.
- New regression `se_consumers_test`: verified, re-provisioned, conflicting, missing, unknown-root and θ-conflict
  sittings through rows, validity counts, the three filters and the attempt export, and the rule itself.

#### Fixed (#172, #177, #183: D1 segments)

- All eight segment-1 jobs of D1 run 49918437499 were red in "Play segment 1", and the follow-up jobs found no
  checkpoint. A segment played 290 minutes inside the same 330-minute step that also prepared the pool (segment 1) or
  restored the state (segments 2–4) and ran the reports of the engine tracing, and it wrote its checkpoint only after
  those reports. `d1-segment.sh` now plays until the step's deadline less 45 minutes (`STEP_DEADLINE`, `POST_MIN`),
  writes the checkpoint before the reports, and the workflow keeps the state once a checkpoint (or `done.json`) exists,
  also when a report after it failed. `d1_cells.py` plans 250 minutes of play per segment.
- `d1_cells.py` carries the 35 cells the re-audit of 17.12.2026 accepted from run 49918437499 (55 of 64 in all);
  `--cells missing` is the nine open cells (`OPEN_20261217`). Self-tests of `d1_cells.py` and `d1_manifest.py`
  adjusted.

### Build 2026121701 — 2026-12-17 (re-audit of 2026121700: 18 open issues)

#### Fixed (#197)

- The CAT attempt of a sitting is the one of its own host attempt, user and instance: none → `missing`, several →
  `ambiguous` (`engineattemptsource`); no first match among several.
- One measurement tuple per scale from the engine's final result rows of that CAT attempt, user and context (θ, SE, N,
  validity, status codes; provisional and prior rows left out); differing final rows → `ambiguous`. `finaltheta` keeps
  the attempt row's full precision; the result row (stored by the engine at two decimals) is its check
  (`finalthetasource`: `engine-root`, `engine-conflict`, `engine-attempt`).
- Stored, unverified standard errors are shown and no longer used: `se_source::global()`/`scales()` give `se = null`
  for them, so the result rows, the validity fallback, scatter and exports use only engine, verified or corrected root
  values. A recorded `missing`/`ambiguous` per scale is not overwritten by the validity evidence; a contradicting engine
  value is `engine-conflict`.
- The root is the sitting's own (`se_source::root_of()`: recorded, else the single parentless scale of the trace in the
  run's scale map of any generation, else unknown); the completion contract and the result page's validity thresholds
  use it — not the run's newest generation, never a guessed root.
- The lab's Fisher control leaves out the engine's pilots: the engine's played lists keep pilots, its SE does not
  (experiment 160). The collector reads them from the engine's per-question record (`trace.pilots`); without it, without
  a played list, with missing parameters or polytomous items the control is `partial`; true and stored parameters apart.

#### Fixed (#172)

- The long-run check (`cli/long_run_check.php`, the twenty-check of the segmented 20 × 2502 run) counted a resume one
  answer above the stopped execution's last report as a problem (CI 47519877490: 15 of 20). At the operator's stop a
  submission can be in flight: the engine stores it, the stopped worker never confirms it, its late report is fenced
  as stale. The rule is one place now (`resume_baseline::verdict()`): one more after the operator's stop, for the same
  engine attempt, with no snapshot or one read before the answer landed, is counted apart (`inflightatstop`), as the
  in-flight answer at an execution's end already was; anything else stays a problem. Doubled or lost answers remain
  the final counts' check.

#### Added

- `cli/se_check.php`: per sitting the engine's root θ and SE against trace, results row, attempt CSV and research
  package, and 1/√I at the engine's θ over the productive root items; exit 1 on any mismatch. `cli/se_paired.php` and
  `cli/se_paired.sh`: the paired fixture (CLASSIC, CAT fastest, ALLSUBS; same persons and seeded pool; four pilots per
  run set before any worker), played by real workers. A new step of the Worker end-to-end CI runs it on both engine
  sets.
- `cli/se_audit.php`: reads through the result query at every validity level; per run manifest pins, the sittings' own
  roots (unknown apart), verified and unknown denominators, all and valid (the result page's filter), and a SHA-256 of
  the raw rows before and after.

### Build 2026121700 — 2026-12-17 (re-audit rev2 of 16.12.2026: 18 open issues, #197 new)

#### CI

- Moodle Plugin CI 134729770895, Behat on Moodle 5.2/5.3: Moodle 5 paints Bootstrap 4 classes (`ml-*`, `mr-*`,
  `badge-*`, `sr-only`, `custom-select`, `form-inline`, `font-weight-*`, `btn-block`, `text-left/right`) on Behat sites,
  and axe read the painted background as a contrast failure. The plugin's pages, templates and AMD modules use the
  Bootstrap 5 names that Moodle 4.5 bridges (`ms-/me-/ps-/pe-`, `text-start/end`); where 4.5 has no bridge, the class is
  chosen by line (`output\bs::select()`: `custom-select` on 4.5, `form-select` on 5.x; the AMD select by
  `--bs-body-bg`) or styled (`visually-hidden`, `fw-bold`, `fw-normal`). Badges are `bg-* text-white|text-dark`.
- The direct-request steps cut the answer at 60,000 characters before the refusal on heavy Moodle 5 pages; they read the
  page's main region now (`behat_local_catquizlab::ANSWER_TEXT`).
- German scenarios failed in a run after other scenarios (on 5.3 always, in CI flaky): Moodle 5 cleans a new user's
  language against the installed ones, and the runner kept the list from its first user. The step "the German language
  is installed" decides by the file, empties the string and user-field caches, and runs before the users are made.
  Moodle 5.3, PostgreSQL 17: 79/79 scenarios.
- The code export stamped every file with one fixed date; version.php keeps its size, so tools comparing size and time
  skipped it. Every file now carries the time of its last commit.

#### Fixed (re-audit rev2)

- #197 — the global standard error is the root scale's of the same CAT attempt, user and context (no local scale's,
  missing/ambiguous said, never zero); per-scale errors by the internal CAT id; `finalse` is the engine's value only,
  the lab's Fisher control separate (productive items, subtree, true parameters, polytomous items left out and said).
  Older traces are read against their own engine evidence (`se_source`: verified, corrected, unverified, missing),
  stored values unchanged; results, exports and the research package carry `sestored`, `sesource`, `serule`. New
  read-only `cli/se_audit.php`.
- #194 — a confirmed end outlives the worker row: `keep_confirmations()` skipped writing it after any later STALE row
  (a fenced bind) although only an ending one confirms; maintenance then removed the only proof and the resume stayed
  refused.
- #184/#196 — the stable slot identity of a generation the heartbeat reaper presumes lost is given to no new process
  (start or adoption) until its end is seen; its runtime stays in use. Runtime activation (in-use check, removal, rename,
  release, cleanup) is one section under the claim lock; a damaged runtime is revoked only under that lock (busy: not
  revoked, the start still refused).
- #196 — the worker loads Puppeteer only from the released runtime (`CATQUIZLAB_RUNTIME`), not from a `node_modules`
  beside the script; the installer compares the self-test's resolved Puppeteer, browser executable and version with
  the pin and refuses a mismatch.
- #195 — the archive import's second step stores only what the confirmed preview showed (signed: user, draft, token,
  entries' content, targets, offered modes); otherwise a new confirmation. Replacing is offered only where `canreplace`
  holds. An import token is one person's.
- #188 — the development gate is judged cell by cell like the release gate (skipped or missing mandatory jobs and
  manifests block); of two dispatches that see each other active, the earlier measures.
- D1 (#177/#183/#172) — `d1_manifest.py` builds the 64-cell manifest from downloaded earlier and new artefacts (telemetry,
  matrix row, manifest commit/pins, segments complete and terminal, sources hashed; missing and red cells said);
  `d1_cells.py --manifest` plays only what it does not carry.

### Build 2026121600 — 2026-12-16 (follow-up order of 16.12.2026, re-audit: 18 open issues)

#### CI

- D1 attribution (run 134224899386): the PostgreSQL cells set `pg_stat_statements.track` before the extension was
  loaded ("unrecognized configuration parameter"); `d1-db.sh` now loads the library, restarts, sets the parameter and
  reads it back. MariaDB segment 1 ended with exit 255 in `db_health.php`: it held the whole request trace of a
  290-minute window in one array; `db_health::step()` now takes the trace as a stream. The classic-w30 cell at 625
  answers had an empty trace report: `trace_report.php` kept every trace's spans (41 KB per trace, about 19,000
  traces, peak 1018 MB of 1024 MB on PostgreSQL measured with 19,000 traces); it now reads in two passes and pages of
  500 and keeps only the values the figures are computed from (`trace_span_summary`; peak 220 MB, same output byte for
  byte). The reports' stderr no longer goes to /dev/null (`load_matrix.sh`: `<step>-*.err`, their last lines in the
  verdict; `d1-segment.sh`: a failing report names itself and shows its output). `d1_compare.py` names a step without
  `matrix.jsonl` as a gap instead of ending in FileNotFoundError.
- Interface E2E (run 134225051027): the German cases of `cell_budgets.spec.js` saw "0.4" for "0,4" because the CI site
  had no German language pack; `ui-e2e.yml` installs it for the Moodle line of the cell and checks that it is listed,
  and the spec asserts the page language before it compares numbers.
- D1 cells measured validly in run 134224899386 are kept (`d1_cells.py` COVERED): the 20 MariaDB cells whose step
  passed in a green job, both legs of each pair (25 and 100 answers at 1–30 workers, 2500 at 1 and 5). A dispatch with
  `cells=missing` plays the other 44 — PostgreSQL entire, MariaDB 625 and 2500 at 20/30 — not all 64 again.

#### Fixed and changed (order of 16.12.2026)

- **#194 AK01 — a reaped heartbeat is no end.** The heartbeat reaper still marks a silent worker crashed, now with the
  state `lost:heartbeat` and the message that nobody saw the process end. `worker_registry::ended()` is the one answer
  to "has this process ended": stopped, or crashed with an end someone saw (its own fatal-error report, its pid found
  gone on its host). `global_control::confirmed()`, the purger (`kill_workers()`, which keeps such rows and counts them
  as "unconfirmed") and the runtime's `in_use_by_live()` all read it. A stale history row confirms an end only with the
  reason `report_fenced` (the execution's own completion report) or `worker_gone` (kept by the purger); a fenced bind
  (`bind_fenced`) or a stale row without a reason does not. The process check of a host (`reap_dead_processes()`) now
  also looks at lost rows: a pid gone confirms the end (`stopped:process-gone`), a pid alive keeps it unconfirmed.
- **#194 AK01 — an end seen before the stop counts.** The frozen-worker E2E found a second execution whose worker had
  ended by its own fatal error minutes before the stop (its sitting still playing until the lease ran out): the stop
  counted it unsettled for good and no resume was possible, because the end had to be later than the interruption.
  `global_control::confirmed()` takes the registry's seen end of that same generation whenever it was seen; a
  generation is never given again. A lost row stays no end (`test_an_end_seen_before_the_stop_confirms_it`).
- **#184 AK04 — the handshake is the planned generation's own.** `worker_registry::has_reported()` and
  `worker_launcher::await_handshake()` take the generation of the plan; a report of another process under the same
  worker id is no handshake, and the cleanup (`release()` by generation) leaves that process alone. `identity_race`
  has a case "handshake" with two real processes.
- **#196 AK02/AK03/AK05 — a runtime is intact only as installed.** `runtime_installer::intact()` checks the manifest and
  lockfile byte for byte against the release, every package the lockfile resolves at its version, the `node_modules`
  tree against the hash written at the installation (`.catquizlab-tree.sha256`), and the Chrome build Puppeteer pins as
  an executable in the workers' cache — an empty cache directory or another build is no browser.
  `verify_released()` (start, setup, status check; never per claim) revokes a damaged released runtime
  (`runtime_generation::revoke()`): nothing matches it, no worker starts, the preparation is asked for once. Runtimes
  prepared before this build have no tree hash and are prepared once more (on the development host 3 s, the browser
  stays in its cache). A worker and the self-test no longer inherit `PUPPETEER_EXECUTABLE_PATH` (the self-test on the
  development host started Chrome 158 from the system instead of the pinned 159). The self-test probes whether Chrome's
  own sandbox could run (`sandbox available=yes|no`); the sandbox decision with its tested evidence and residual risk is
  in `docs/dev/worker-runtime.md`.
- **#191 AK03 — the causing cell named.** A budget problem names its cell — strategy, swept levels and, for a cell of
  the saved sweep, its other factors — and where the value came from (this cell, the strategy, the swept level, the
  shared field), the same sentence in the browser and on the server; two cells' problems are two sentences, not one
  merged one; the causing cell's fields are marked invalid.
- **#192 AK01 — no silent zero.** "1e-999" (below the float range) is refused by `decimal::parse()` and the editor's
  parser alike, by a cell's own budget fields (which before stored it, PHP's `is_numeric()` taking it and `(float)`
  making it 0) and by the definition's validation of an imported cell budget. Five more shared parser fixtures.
- **#188 AK02/DoD02 — the dispatch judged by the policy.** `acceptance.yml` has the input `gate`: `release` judges the
  gate workflows cell by cell by the release policy (`evaluate()`: cells, manifests, pins), fail closed without them;
  `development` reads conclusions only and says the measurement is no release evidence. Every input is in the run's name
  and read back (`run_name_inputs()`), so another `load_workers` is another measurement; the release report records every
  input. A run whose own check found a duplicate or existing evidence measured nothing and counts as neither evidence
  nor blocker (`decision=` in the pre-dispatch artifact).
- **#190 AK05/AK06** — the external blocker documented with read-only evidence: both publishing workflows run only in
  the trusted context of `main`, and `main` (0.7.98) does not contain them yet.
- **#181 DoD06** — the one-shot runners record the code that ran by its content; the "commit 5cabd8f" of the D run came
  from a stale `.git` in the development copy (the run's file hashes are those of 7fa7f96).
- **#178 DoD02** — `identity_race` case "entrypoints": the scheduled tick through `admin/cli/scheduled_task.php` and two
  ad hoc kicks through `admin/cli/adhoc_task.php` at once, while the host finishes one start and rolls another back;
  exit codes and Moodle's task log checked. The CI run prepares 22 sittings for it.
- **Behat** `operations_ui.feature`: forged global control and Continue requests (no session key, no capability) change
  nothing; stop and resume in German on a phone's width with accessibility checks; the load guard for an operator and a
  viewer, English and German; the Continue's database readiness, read again, English and German, refused while all is
  stopped. `import_batch.feature`: a forged batch start or archive import (no or a wrong session key, no right to start)
  changes nothing (#195 AK05). `db_readiness.feature`: the settings' readiness for the workers meets the accessibility
  rules, in English and German, and is read again in German (#182 DoD03).
- **Accessibility** — the target size of the pages' disclosure summaries and of links in tables is at least 24 px (WCAG
  2.2 SC 2.5.8, found by the new Behat accessibility checks), on the plugin pages and its admin pages.
- **#178/#184 `identity_race`** — the registry rounds free the identities of the round before and fail when a
  registration is refused, so a round can no longer pass without having run ("not exercised" is an error, not a
  warning).
- **#184 AK06 — a refused worker says so.** A worker the claim does not admit (not registered, stale, draining, another
  runtime, an older contract) ended with "reason=queue-empty" — found in the frozen-worker E2E, where three manually
  started workers were refused and logged an empty queue beside twelve ready sittings. It now logs the server's refusal
  and ends with `refused-<refusal>`; waiting states (busy, not yet, guard, held, empty line) are waited for as before
  (`claim_end_reason.test.js`). A worker refused because no runtime is released for the plugin's worker code yet is
  told so (`job:unknownworker_runtime`); the message said that no slot was free while every slot was.
- **#186** — the load guard's contract in English (`docs/dev/load-guard-contract.en.md`), the German decision template
  §6 cross-referenced.

### Build 2026121500 — 2026-12-15 (follow-up order of 11.12.2026, E2E re-audit: 21 open issues)

#### Changed

- **#194 — quiet is confirmed, not timed out.** A missing fence row on a site that has the control, a held mode whose
  operation is missing or of another sequence, and negative numbers are BLOCKED (fail closed). An interrupted execution
  whose end is not confirmed (its fenced report, or its process found gone) stays unsettled: the phase stays STOPPING,
  a resume is refused (`unsettled`), and the claim does not hand its sitting out even if the mode were forced back.
  A parked task's key is stable (class, order, sequence): run again after a crash, it parks no second copy. Clearing
  tasks and clearing workers are one boundary with the global check (the fence row held exclusively); only workers
  confirmed gone are removed (their confirmations kept as history first) — a running idle worker is asked to end and
  keeps its row. Planning runs (`create_sweep`, `create_missing_runs`, from page, task or command line) goes through
  the admission in its own commit.
- **#196 — a released runtime is checked on disk.** "Unchanged" only if the released runtime is the required one and is
  intact (directory, lockfile, pinned Puppeteer, browser in the workers' cache); checked again under the installer's
  lock; no runtime matches while a switch is pending; a runtime directory a live worker uses is not replaced under it.
- **#184 — generations, not time.** The heartbeat reaper reads the exact lease set under the claim lock and marks a row
  crashed only by id, heartbeat, start and generation; it releases exactly that set. A launch spawns only into the slot
  its plan took, under the plan's generation.
- **#186 — section and assignment in one commit.** The experiment's course section and its assignment are written in one
  transaction: a crash leaves neither, and the next setup creates exactly one.
- **#187 — full binding identity.** A sitting is handed out only for its run's course module, of the run's course (0 is
  no course), with the instance recorded at binding and its module context, read under a shared lock on the run row;
  the claim's answer and the STARTED history carry that validated binding.
- **#195 — replacement and batch handoff.** An import replaces a definition only under the line's and the experiment's
  locks, re-checked in its own commit, and never one with an order in the line; the batch start queues the line's move
  in its acceptance commit (no reliance on the periodic tick), once.
- **#189 — single flight with a fresh look.** The telemetry's age is checked again under its lock from the committed
  row; the DB indicator is OK only with its values, UNKNOWN otherwise.
- **#188 — pre-dispatch contract in the dispatch itself.** `acceptance.yml` starts with "Pre-dispatch check"
  (`release_policy.py --dispatch-check`): every gate workflow green on the commit, pins complete, no duplicate, evidence
  only with a verified PASS report of the same pins; otherwise nothing is measured or reported.
  `test_release_policy.py` now runs all its classes when started as a script.
- **#185 — C runner on Moodle 5.1+.** `cli/oneshot_c_suite.sh` finds core's `init.php` under `public/` and stops
  before any run when a PHPUnit environment cannot be initialised (it went on to six empty runs). Moodle 5.3 itself
  refuses PostgreSQL 16 ("version 17 is required"): C's PG16 leg cannot run on 5.3.
- **#191/#192 — editor parity.** The browser applies a cell's own budgets as the server does; cell placeholders in the
  language's decimal mark; a decimal with a space inside, or one beyond the float range, is not a number (PHP and JS).

### Build 2026120902 — 2026-12-10 (follow-up order Rev. 5: 25 issues)

#### Added

- **Global execution control (#194).** Pause, stop and resume all execution at once (Verlauf page, capability
  `local/catquizlab:operateglobal`). A fence row read with a shared lock inside every admitting transaction (start
  order, claim, worker registration, setup stage, run start) and written under an exclusive lock: a mode change and an
  admission serialise on PostgreSQL and MariaDB (two-process regression `tests/fence_race_test.php`). Operations are
  durable (`local_catquizlab_globalop`, at most 500 kept, task `global_operation`), a newer one supersedes an older
  open one. A stop interrupts every sitting being played by a CAS on its exact execution and cancels nothing; an
  interrupted sitting is handed out again only through the host reconciliation; a resume waits for actual quiet
  (requested / confirmed / unsettled) and brings parked tasks forward in the same commit as `running`. While paused,
  start orders are accepted into the line and nothing of them is provisioned; while stopped they are refused.
  `killpipeline` leads to this stop; "drop stuck setup tasks" and "clear worker registry" are maintenance allowed only
  while stopped and quiet. Docs: `docs/dev/globale-steuerung.md`.
- **ZIP import and batch start (#195).** An archive of several JSON definitions, checked as a whole before anything is
  read (paths, links, encryption, nesting, entry count, sizes, compression ratio), each definition validated as in the
  editor, previewed with conflicts and totals, the chosen ones stored once each (`local_catquizlab_importlog`: a
  resubmission stores nothing twice). Several experiments chosen in the library (or the imported ones) previewed in
  order and accepted with one confirmation under the line's lock and the fence; refused ones are named one by one.
  Docs: `docs/dev/archiv-import.md`.
- **Worker runtime switch (#196).** Puppeteer pinned to exactly 26.1.0 with its complete lockfile, installed only with
  `npm ci`; Node 22.12.0 or newer, checked semantically everywhere (PHP, worker, setup, CI). Install and upgrade only
  queue the task `runtime_upgrade`; it prepares the runtime beside the old one (Node, rights, disk, `npm ci`, pinned
  version, browser through Puppeteer's own command line from its `bin`, self-test with a real browser), renames it into
  place and releases it under the claim lock; until then no worker starts. External blockers (Node, rights, disk,
  network) wait for the operator, other failures are retried a bounded number of times. Docs:
  `docs/dev/worker-runtime.md` (with the sandbox decision).
- **Prior population warning (#193).** Where experiments are started, prepared and followed: the engine's effective
  minimum, what it can hold up, the recommendation 0 and the link to the engine's setting — read only.
- Typed reasons `global_stop` and `global_paused` (#175); an interrupted execution uses none of the sitting's tries.
- DB readiness on the batch start and the global resume, by the same plan rule as a single start (#182).
- Pre-dispatch check for measurements: premature, duplicate, existing evidence (#188).

#### Changed

- A run's sweep and the experiment's section are created once also when several processes do it at once: under a lock
  per experiment and per course, rows read again under it; nothing is deleted (#186). A section lock held is a bounded
  transient retry.
- A sitting is handed out only with its activity bound: the run's course module exists, is an adaptive quiz with its
  instance, is not being deleted and is in the run's course; otherwise the run is paused with that cause and its
  sittings stay as they are. The execution's history names the course module it was bound to (#187).
- Decimals in the editor: a point or a comma read unambiguously (one mark at most; never silently 0), shown in the
  person's language without rounding, locale neutral in JSON; new experiments default to μlog 0.1, σlog 0.3
  (E(a) = exp(0.145)) and 1000 DigiTwins per replication; stored definitions keep their values (#192).
- Every GitHub action is pinned by its commit SHA; the Scorecard workflow reads its published report back and checks
  it is of this commit (#190).
- The editor keeps the chosen base strategy with a sweep: the field stays operable (no longer disabled and therefore
  no longer silently sent as `fastest`), a missing or unknown base strategy is an error (#191 AK01).
- The editor's budget check uses the budgets each cell is run with — shared, swept level, the strategy's own, the
  cell's own, then the strategy's neutralisation, as `sweep::apply_factors()` resolves them — on the server and, for
  the swept levels and the strategy's own budgets, in the browser. A problem is reported on the field that set the
  value, a swept level or a cell's own budget with the cell named (#191 AK03). Regressions
  `tests/effective_budget_test.php`, `tests/base_strategy_test.php`, Playwright `sweep_levels.spec.js`.

#### Fixed

- A claim refused with a hyphenated code (`global-paused` …) failed the web service's response validation and ended
  the worker instead of letting it wait (found by the parallel worker E2E).
- Two starts of one experiment at once could fail one of them with a database error on MariaDB: the start's setup
  check wrote the runtime preflight's cached answer with `set_config()`, which reads and then inserts, so two first
  writes of the same key met on the unique key. The order itself was always accepted once. The cache is now written
  so that the second writer updates (found by `concurrent_setup_test` under load: 3 of 30 runs failed before, 0 of 30 after).
- The global control's check between two setup stages works inside a caller's transaction; the attempt scheduling
  task skips only ended runs; `batch.php` is in the coverage scope.
- Python bytecode caches were versioned by mistake in this build and are removed; `__pycache__/` is ignored. The local
  gate neither copies nor counts the self-tests' `.pytest_cache` (it made the tested copy differ from the checkout).

### Build 2026120901 — 2026-12-09

#### Fixed
- **The push of 2026120900 (568ff301) left out 11 changed files.** Taken over unchanged from the saved commit d684e9b1
  (tree 7619c189, freeze b9f3c59f, 860 files), after a file-by-file comparison of the GitHub tree with that commit:
  every other path, blob and mode was identical. The 11: `.github/scripts/fetch-engine.sh`,
  `.github/scripts/test_release_policy.py`, `.github/scripts/test_static_analysis_gate.sh`,
  `.github/static-analysis/gen-psalm-stubs.php`, `.github/static-analysis/phpstan.neon`,
  `.github/static-analysis/psalm-report.php`, `.github/static-analysis/run.sh`,
  `.github/static-analysis/semgrep-exceptions.json`, `.github/workflows/moodle-ci.yml`, `docs/dev/einmalaufruf-c-d.md`
  (new) and `docs/dev/sperren-reihenfolge.md`. Among them the taint evaluation and the PHPStan exceptions without which
  both static-analysis jobs of CI 48309211487 were red, and the "CI complete" condition of #188 AK02.
- **#190 AK05 — the coverage cell measured the wrong files.** The plugin ships its own `phpunit.xml`, so
  moodle-plugin-ci does not build it from `tests/coverage.php` (it builds a plugin's configuration only when there is
  none), and Moodle's `init.php` builds only the top-level one. The shipped coverage section was Moodle's default:
  `tests/generator` in, `cli/`, `db/` and the 15 pages at the top level out. The Clover report of the release CI's
  coverage cell (5.3/8.3/pgsql) would have been refused by `coverage_check.py`, and the step "Issue 190 — PHP coverage
  checked" would have failed in the first pull-request run; found by the local QS before any CI run of that cell.
  The section is now the one Moodle generates from `tests/coverage.php`. `tests/coverage_scope_test.php` holds it there
  (RED on the `phpunit.xml` of 2026120900, GREEN now) and checks that every productive file is in the denominator.
- **Release string 0.8.0.** `version.php`, README, the C/D call and lock-order documents; source comments that named
  the build "0.8.1" name it by its number, 2026120900.

#### Added
- **`tools/qs.sh` (`make qs`): the mandatory local QS as one portable, versionless entry point** (restart order §5).
  It calls the existing tools only — moodle-plugin-ci as in the CI, `.github/static-analysis/run.sh` in both API
  contexts, the self-tests under `.github/scripts`, PHPUnit, actionlint, shellcheck — and decides fail closed over a
  fixed list of expected checks (21, plus one whole PHPUnit suite per configured database). What the local wrapper of build 2026120900 (`gate-081.sh`, kept only as historical
  reference with its evidence) got wrong is corrected:
  - `--only` checks a part and ends PARTIAL (exit 3), never PASS; a missing row, FAIL, unknown status (a skip), an N/A
    without a reason, a duplicate row or a moved freeze is never PASS. Its own self-test covers these cases.
  - A result of an earlier run is reused (`--reuse`) only for a check whose scope hash (SHA-256 over its files) and
    tool/engine environment are unchanged.
  - Node syntax covers `amd/src` (ES modules checked as modules), as its scope says.
  - The database server of a PHPUnit row is the one Moodle's PHPUnit header reports for its connection, for
    PostgreSQL and MariaDB alike, not a client's version.
  - PHP syntax runs per installed context (8.2, 8.3, 8.4); a context not installed is EXTERN ("not checked locally",
    CI obligation stays), not N/A. XMLDB (`db/install.xml` against Moodle's schema) is a check of its own.
  - The whole PHPUnit suite per configured database with `--fail-on-skipped`, R required and a clean JUnit report;
    with `QS_COVERAGE=1` the first run writes the Clover report (pcov) and `coverage_check.py` checks scope, commit and
    aggregate, without a second test run.
  - PHPUnit runs with the plugin's own `phpunit.xml`, as `moodle-plugin-ci phpunit` does in the CI.
  - The worker tests pass only with a TAP summary of tests > 0 and no failure, cancellation, skip or todo
    (`node --test` exits 0 with skipped tests).
  - The copy tested must equal the checkout's versioned files (`git ls-files`), byte for byte.
  No host paths: Moodle trees, tools and output come from the environment. `release-gate.md` §5,
  `environment-setup.md` and the README point to it; `make check` stays the quick everyday loop.

### Build 2026120900 — 2026-12-09, pushed to development as "0.8.1" (568ff301, without the 11 files taken over in build 2026120901). Re-audit of 0.8.0 (08.12.2026): the remaining code criteria of #184, #187, #188, #189, #190, the PHPDoc and taint findings of CI 48176487119, and the one-shot calls for C (#185) and D (#181)

#### Fixed
- **CI 48176487119.**
  - **PHPDoc, 647 times "incomplete parameters list".** local_moodlecheck 1.3.2 accepts only certain @param types:
    - for a native `array`, only `array` or a type ending in `[]`;
    - for `iterable`, only `iterable`;
    - and it reads a type only up to the first space.

    Every generic @param type is rewritten to that notation:
    - `array<V>`, `list<V>` → `V[]`;
    - `array<array<V>>` → `V[][]`;
    - shapes and other generics → `mixed[]`, with the form kept in the description;
    - `iterable<…>` → `iterable`.

    That is 824 by `release/0.8.1/analyse/phpdoc_param_types.py` (path in the evidence archive of build 2026120900) and two by hand. Return types stay precise.

    The precision this took from PHPStan and Psalm is restored without casts:
    - `resource_guard::mark()` returns its new start;
    - `experiment_continue::continue_runs()` takes only the queue's answer;
    - `resume_integrity::resumes()` makes its rows a list;
    - `engine_hygiene::hand_over()` fails closed on a class that does not exist;
    - the twelve `iterable` parameters have a narrow, counted PHPStan exception.
  - **Taint, red on Moodle 4.5 and 5.3.** Psalm ended with 0, and its report held one `TaintedHtml` in Moodle core.
    `psalm-report.php` took that for a contradiction. Exit status 0 is now a contradiction only with an error-level
    issue of the plugin. `run.sh` writes why a step failed into the job's log.
  - **PHPUnit (Moodle 5.3, PHP 8.4, PostgreSQL), `worker_capacity_test::test_the_load_guard`.** The order the test passed
    to `get_fieldset_select()` was dropped, because that function takes no sort. It reads the events sorted in SQL now.
    `run_recovery_test` had the same mistake and is fixed the same way.
- **#188 AK02 — "CI complete" waits for every job of its workflow.** `lint-php` and `lint-structure` were missing.
  `test_release_policy.py` checks both gate workflows, and the check fails on build 2026120802.
- **#184 AK01/AK02/AK04 — a registration decides everything under the claim lock.** A registration or an adoption now
  reads under the claim lock:
  - the identity, the slot, and for an adoption whether a live process holds it;
  - the exact executions the process before it holds (`attempt_scheduler::held_leases()`).

  In the same write it records the new generation and, for an adoption, its admission. After the lock it releases
  exactly those executions (`release_held()`), each under its sitting lock. A claim of the new process in the same second
  is no longer among them. Two adoptions at once admit one; the other is refused. The generation an adopted process
  gets is the one the registry holds. `cli/identity_race.php` adds five rounds of adoptions at once.
- **#187 AK02/AK04 — a failure is bound to the sitting's active execution.** The headers are the client's to set. A
  failure is bound only when what the server recorded of the execution matches:
  - its start's row id;
  - its try number;
  - the correlation id the claim gave it.

  The same account naming an earlier execution, or another worker with the worker capability, opens nothing; it is kept
  apart for diagnosis. An open failure is closed only by a page that began after the failure had ended.
- **#189 AK04 — the count on the operations view.**
  - Kept under the release's own time, no longer under the guard's rolling window start, which made every view count
    again.
  - Read again from the database under the lock.
  - Its last attempt and its last count are kept apart: a failure keeps the count before it, with its own time.
  - No count is "unknown", not zero.
  - A changed window says so (`loadguard:countchanged`, `eventsunknown`, `executionsunknown`, `notcountedfailed`,
    EN/DE).

- **#182 DoD03 — the readiness check on PostgreSQL 16 within its query budget.** The checkpoint counters are read from
  the view of the server's version (`pg_stat_checkpointer` from 17, `pg_stat_bgwriter` before). A failed first try cost
  PostgreSQL 16 a ninth query, one over the budget of 8. Found with `cli/readiness_adapters.php` on Moodle 5.3 against
  PostgreSQL 16.15, PostgreSQL 17.12 and MariaDB 10.11: build 2026120802 fails on PG16 with 9 queries, build 2026120900 passes all three.

- **Shell scripts pass shellcheck (warning level), which the local gate now runs.** `cli/load_matrix.sh` and
  `cli/contract_matrix.sh` quote their comma arguments and split the extra arguments explicitly.
  `.github/scripts/fetch-engine.sh` reads the engine's `version.php` list with `mapfile`. The arguments are the same;
  the engine fetched by the changed script is file for file the one before.

#### Added
- **#185 C and #181 D on an isolated development site.**
  - `cli/oneshot_c_suite.sh`: six full suite runs, PG16 and PG17.12 alternating, with `CATQUIZLAB_D2_ANALYZE=0`.
  - `cli/oneshot_d_eta.sh`: the approved load comparison.
  - The isolation preflight both scripts run before anything is written: `cli/isolation_check.php` and
    `cli/isolation_site.php`.
  - Documentation: `docs/dev/einmalaufruf-c-d.md`.
  - `cli/eta_load_compare.sh` survives an interruption. It keeps the settings as they were in `OUT/settings-before.env`
    and refuses a second start over them. `RESTORE_ONLY=1` puts them back and stops its processes and the experiment.

### Build 2026120802 — 2026-12-08, delivered as 0.8.0. Re-audit of 0.7.99 (08.12.2026): the remaining code criteria of #161, #184, #187, #188, #189, #190, and the three red CI cells of 7351aca

#### Fixed
- **CI of 7351aca.**
  - PHPUnit (Moodle 4.5, PHP 8.3, PostgreSQL): `host_reconciliation_test` read the cleanup decisions without an order.
    It reads them by id now. Two more tests that read a history's last or first row are fixed the same way.
  - Grunt (Structure/PHPDoc Lint): moodle-plugin-ci could not copy its backup back over the plugin's read-only git pack
    files. A step makes only the plugin's `.git` writable for its owner first.
  - Static analysis under Moodle 5.3:
    - The core API guards are now marked per API context.
    - A Composer package's test file is no longer scanned (it declared a global `s()`).
    - `admin_root`, an alias under 5.3, is declared for Psalm.
    - The parts of `lib/ddllib.php` are given to Psalm as stubs.
    - Four places in `cli/` that could fetch a property of `false` or compare a mixed value loosely are fixed.

    PHPStan, Psalm and the taint run are at 0 on Moodle 4.5 and 5.3.
- **#184 AK01/AK02 — a restart cannot slip between the admission check and the claim.** A new process under a known
  worker id now writes its generation under the claim lock (`worker_registry::REGISTER_LOCK_WAIT`). Before, the old
  process's claim could be committed under the new generation after its admission was checked again. Its sitting then
  stayed leased under the worker id, renewed by the new process. Now the lease is refused, or it is committed first and
  released by the registration. A new worker id takes no lock. The lock order is in `docs/dev/sperren-reihenfolge.md`.
- **#187 AK02/AK04 — the primary error is bound when it is written.**
  - Only a request of the sitting's person, or a web service call of an account with the worker capability, opens a
    failure, writes the execution's first failure, or recovers an open one by a served page.
  - A failure of any other account, or of none, is kept apart (`request_trace::UNBOUND`) and shown as unbound. It no
    longer takes the first writer's place.
  - The AK03 closing document is delivered with the comments.
- **#161 AK3 — one lock per adaptive quiz instance for every deletion of the lab.** Deep deletion, reset and the
  cleanup of a run whose activity is gone take the same lock. Before, only the last of them did.
  - `run.testcmid` and `run.testinstance` are written in one statement.
  - The cleanup of a gone activity runs in one transaction. It reads its scope again right before the adapter and is
    undone when a row of the instance is left.
- **#189 AK04 — the guard's count for the view is taken centrally.** `guard_metrics::cached()` counts at most once a
  minute, for everybody, through one reader at a time (single flight). The view says when the count was taken, how
  long it took, how many queries it cost and whether it failed. Before, every operator view counted the window itself.
- **#190 AK03 — two HTML outputs no rule saw.**
  - `json_encode()` without `JSON_HEX_TAG` written into a page: rule `moodle-json-into-html`.
  - `format_text()` with `noclean` or `trusted`: rule `moodle-format-text-noclean`.

  Both had counted as sanitizers, but under `taint_assume_safe_functions` a function call ended the trace anyway. Each
  rule has fixtures. The 7 JSON responses found are listed with their reason, and all 77 exceptions were reviewed in
  context (`analyse/190-ak03-ausnahmen-review.md`).
- **#190 AK04 — the analysis gate fails closed on the tool's exit status, not only on its report.**
  - Every report is written fresh.
  - Each tool's exit status is kept and checked against its report: PHPStan 0/1, Psalm 0/2, Semgrep 0.
  - `psalm-report.php` checks Psalm's schema and refuses a finding of unknown location.
  - `semgrep-report.php` checks the report's completeness and that every production file was scanned.
  - The synthetic self-test now has 48 cases.
- **#188 AK04 — the test web server is checked before a real test runs against it.** `preflight.sh --web` and
  `cli/eta_load_compare.sh` end before they change anything when it does not answer.

#### Changed
- **#190 AK07:** README shows the Best Practices badge of project 17731 with its real state. The operator tasks no
  longer ask for what is done: private reporting, the registration, the ruleset. Coveralls becomes an operator task
  only after a refused upload.
- **Documentation corrected:** Semgrep does not scan test code (its default ignore). Its Python rules have been in use
  since 0.7.99.

## [0.7.99] — 2026-12-08 — Version 2026120801. Re-audit of 0.7.98 (08.12.2026): the remaining code criteria of #161, #176–#190, static analysis at zero

### Fixed
- **#161 AK3, AK-CI-02/03 — deep deletion owns what it records, not what it derives.** A run now keeps the adaptive
  quiz instance of its activity (`local_catquizlab_run.testinstance`, set together with `testcmid` by
  `run_registry::bind_activity()`). The upgrade fills it for runs whose module still exists. Once the module is gone,
  `purger` cleans only that instance through the adapter's `attempt_cleanup::delete_for_instance()`. Before, it derived
  the instances from the CAT attempts of the run's accounts.
  - `orphaned_scope()` checks every row the adapter would take for another account: host attempts and their trace, CAT
    attempts of the instance and of those host attempts, person parameters, progress.
  - Check and deletion hold one lock per instance.
  - Blocked with the reason, never guessed: `instance-not-recorded` (CAT rows naming another gone activity, or a run
    without a recorded instance), `instance-not-exclusive`, `adapter-without-instance-cleanup`.
  - A deletion that finds the instance being cleaned is retried (`purge_incomplete`).
  - The adapter's deletion scope is the same in all four pinned adapter states.
- **#187 AK02/04/05 — the primary error is bound and still open.** The correlation headers are the client's own. A
  failed request now counts as the primary error only if two things hold.
  - It was made by the sitting's person or by the reporting worker. The account number is kept with the failure only
    and dropped from the report.
  - No served page followed it in the same execution: its "open" failure.

  Otherwise:
  - A failure the worker went on after is kept as `earlierfailure` (recovered, not the cause).
  - An unbound one is kept as `primaryunbound`; it decides nothing.
  - A `primary` sent in the worker's own diagnosis is discarded.

  The history, `runs.php` and the lifecycle export show all of them apart.
- **#186 AK05, #180 AK05 — the plan is the denominator before the first run row.** An experiment with a valid plan
  and no run rows showed 0/0 in progress, status and preview. Progress, status (runs and sittings), the library, the
  Continue preview, completeness, the results' "not created" and the database capacity need now count every planned
  cell as planned and not created. `experiment_service::absent()` and `planned_without_rows()` provide this. Creating
  runs still goes through `missing_runs()` and `create_sweep()`.
- **#182 AK04/AK05.**
  - Bytes per answer are calibrated on the site: every table an answer writes to (including the engine's progress
    events) over the question attempts stored, with the index share apart. Before, two steps and two data rows were
    assumed.
  - Counter deltas need the same counter base. PostgreSQL `stats_reset`, MariaDB `FLUSH STATUS` and a counter that went
    back within one server run give neither a rate nor a count "since start".
- **#183 AK04 — the oracle row budget test.** The 202 rows read in one CI cell were a sequential scan of the test's tiny
  table (2 × 101 rows). The test now measures on a table of realistic size. The product lookup is unchanged.
- **#178 DoD02.** The pipeline tick's hygiene has one entry point, `engine_hygiene::tick()`. The scheduled tick, the
  ad-hoc tick and `cli/identity_race.php` all use it. The race test now also checks the lifecycle export against the
  history after the concurrent ticks (#176 DoD04).
- **Static analysis (#190) found 17 defects, each fixed at its cause.** The list is in the release notes (`190-sa-defekte`).
  - Run start without a warning shown as an error.
  - xlsx/ods export failing.
  - Silent empty JSON exports.
  - The experiment report's empty rows.
  - The blocker line without its stage.
  - An unescaped filter value.
  - The capacity callback not run with a warm cache.
  - A missing question aborting `cli/export_pool.php`.
  - Others.

### Added
- **#189 — native load indicators, diagnostic only.**
  - `native_telemetry`: load average (raw, scope unknown, never a CPU share), PHP CPU time as a difference within a
    request (a reset said as such), wall time, PHP memory (not the host's), this request's DML counts, and the DB
    check's connections with scope.
  - Taken centrally at most once a minute by one reader.
  - `guard_metrics`: the load guard's count as events beside executions, labelled; the guard's semantics unchanged.
  - Shown to operators in the load guard's panel (EN/DE).
  - Decision template: `docs/dev/lastindikatoren-entscheidungsvorlage.md`. No new regulator.
- **#184 AK05/AK06.**
  - Test that page, forecast and snapshot count the same admitted workers.
  - The cost of a waiting worker, measured with `scripts/waiting_worker_cost.js` and documented in
    `docs/dev/worker-kapazitaet.md`: 0.04 % CPU, 74 MB, three heartbeats and one claim a minute, no browser, and
    bounded server queries.
- **#190** — PHPStan level 8, Psalm level 2 with taint analysis and Semgrep (Moodle rules), from 2151/1488 findings to
  zero. Exceptions are listed per finding with a reason. `tests/coverage.php` covers every productive file.
  `SECURITY.md`, Scorecard and the OpenSSF matrix are in place; the operator's registrations are listed apart.
- **#172 DoD02** — the long-run checkpoint is verified before every restore (commit, run, line, segment, checksums,
  progress), with a regression (19/33 → 33/33). **#177/#183** — the D1 workflow measures 2500 answers in the matrix,
  compares `labbase` with `release` on the same commit, and is fail-closed.

### Changed
- `local_catquizlab_run.testinstance` (new column, upgrade 2026120801).

## [0.7.98] — 2026-12-07 — Version 2026120503. Re-audit of 0.7.97 with the architecture proposal (P01–P10): every transition hands over its next work under its own generation; #187 primary errors and failure classes; #184 process generation; the remaining criteria of #161, #172–#182, #186, #188

One database change: `local_catquizlab_worker.generation` (char 32; upgrade step 2026120502, which also removes the
config value `enginestrategyfingerprint` — the fingerprint is kept in the application cache `enginefingerprint`). New
strings EN/DE. The engine, the host and the adapter are not changed; the adapter's own cleanup and the engine's own
expiry task are called. The proposal's diffs were reviewed hunk by hunk and ported by hand, none applied
(`P01-P10-review.md` of the delivery).

### #186 — the transition hands over the next work
- Start (P01): the line is entered under its `advance` lock — without it, `busy` and nothing written —, the entry and
  its handover in one transaction, then the line moves at once (`advance_now()`), no maintenance tick in between.
- Sweep (P02): planned cells whose rows are missing are created from the stored plan, once, under the runs' lock.
- Setup (P03): SCHEDULED, a new setup generation in the manifest and its task in one transaction, only from DRAFT; a
  task of an earlier generation changes nothing (`stale-setup`); publication under the setup lock, which reset and
  aggregation share; a busy lock is a native retry. `set_status_if()` is a real compare-and-set.
- Workers (P04): READY and the work that starts the workers in one commit (`kick_pipeline` mode `workers`); also for a
  sitting put back by a person (`reopen_for_work()`), which waited for the five-minute tick until now.
- Aggregation (P05): AGGREGATING, its generation and task in one transaction; only the current generation aggregates,
  under the run's lock; nothing half written on a failure before the commit; a retry after stored results only hands
  on.
- Continue and Resume (P06): the whole intent — the line entry and the task carrying it out — committed before
  anything is changed, then done at once; a process dying in between leaves the task, which carries the same intent
  on. A Continue the line refuses changes nothing.
- Preparation (P07): a busy lock is a native retry; the task names its line entry and does nothing for an earlier one.
- AK05: the plan is the denominator everywhere, also where a planned run's row is missing — progress says "blocked"
  and names the cells, the questions' total is unknown (no percentage), the times are provisional or recoverable, the
  results' completeness counts them (0/0 is never complete), the population funnel counts them per strategy.
- DoD02 (acceptance): the run to protect is played by the workers before the five failed setups get the breaker's
  reset and the Continue (`seed_setup_failure.php --play`, `continue_check.php --play-only`/`--played`).

### #187 — controls, HTTP and the primary error
- The first failed request of each execution on the server (5xx, an exception behind the page, a fatal, a 4xx of a
  page) is kept apart (`request_trace::note_primary()`), read when the failure is reported and stored with it as
  `primary`. A navigation failure takes its code from it: 5xx/fatal → `http_error` (retried with backoff), a missing
  permission → `permission_denied`, a course module that is not there → `invalid_course_module` (both held at once,
  the run paused after three in a row). The worker tells Moodle's error page apart by its error code
  (`[nav:invalid-cm]`, `[nav:no-permission]`) and the login page (`[nav:login]`).
- Five classes for the run's pause and the next step: identity, permission, capacity, deterministic, unknown
  (`circuit_breaker::category()`). The run page shows for each failed execution the primary and the follow-up error,
  the engine attempt and usage with the answers stored, the execution and the next step; the lifecycle export carries
  `category` and `primary`.
- A test site can be asked for a server error by a header (`X-CatQuizLab-Fault: servererror`, only with
  `$CFG->local_catquizlab_testfaults`); the worker's faults `servererror@N` and `resumeerror@1`; `request_report.php`
  counts them as injected, not as the server's 5xx. Worker E2E step "Issue 187".
- The historical cause of CLARA's 5xx of 05.12.2026 is not in the export and stays open (AK03).

### #184 — the worker process's generation
- Every process registers with its generation; claim, heartbeat, report, stop and release name it; a process of an
  earlier generation changes nothing and gets nothing (worker contract 4). The browser starts at the first admitted
  sitting. `admission_check.php` samples memory and CPU of waiting and playing processes and fails a browser before
  the admission.

### #161 — deletion
- The mark and the task in one transaction under a row lock; a deletion of another depth is refused, one of the same
  depth is the one already accepted; from the commit on no sitting of the experiment is handed out. CAT rows of a gone
  activity go through the adapter's contract where the run owns every CAT attempt of it, otherwise `purge_blocked`.

### #173, #176, #178, #179, #180, #181, #182
- #173 DoD05: the upgrade job writes the shapes of CLARA's runs 103 and 120 and a foreign account's data with 0.7.60
  (`seed_legacy_recovery.php`) and checks them after the upgrade (`legacy_recovery_check.php`): ambiguous and held,
  engine attempt missing (not a foreign usage), nothing of the engine or the foreign account changed. The usage a
  worker would show is read with the new `engine_identity::shown()`: the checks `bind()` makes, without a lease and
  without writing (`bind()` uses the same code).
- #176 DoD04: one lifecycle export over a server error, the host's time limit, a reset and a new generation, the
  hygiene's decision and a deletion, paged by cursor.
- #178: `identity_race.php` cases `barrier` (host insert, CAT callback, usage, bind, four hygiene ticks after each) and
  `rollback` (a start rolled back while the ticks run).
- #179: the worker's part of the ends the host decides (`attempt_ends.test.js`); worker E2E step "Issue 179" with the
  engine's real time limit, the retry collecting it as technical, an explicit recovery to a new generation and a
  regular adaptive end beside it (`timeout_recovery_check.php`).
- #180 DoD03: the worker E2E step of #141/#142/#160 interrupts every sitting after 29 answers and resumes it in the
  same engine attempt while the page and the snapshots are read.
- #181: a missing usage is not "the same"; capacity only from admitted workers; the sample read in one grouped pass
  instead of correlated subqueries per history row (208–278 ms → 13 ms on 18 000 history rows, same result).
- #182: rates only between two readings of the same run of the same server (start, version, family) — no rate across
  a restart, whatever the counters do; PostgreSQL checkpoints; the plan with missing cells, one credit per engine
  attempt, an unknown basis; reading again only with the session key; Behat `db_readiness.feature`.

### #188 — CI
- Acceptance measurements and the screen readers only on request (manual, selected); the mandatory gate, the
  manifest and the test matrices unchanged; release policy with its own tests. The worker E2E reads its legs from
  the engine-sets job.

### #172 — from the CI logs of 0.7.97
- The bound on consecutive recoveries is reset by a stored answer (a slow submission the server stored is no stall);
  the stop check's off-by-one; the order of the load guard test's events.
- Interface CI of 0.7.96 (`restart_changed.spec.js`): the fixture's held sitting has an engine attempt in progress, not
  a complete one the host reconciliation would collect between the seed and the test.

### Found by the internal gate before delivery
- #182 AK06, the settings page: `dbrefresh=1` without the session key no longer throws (`confirm_sesskey()` without
  a key fails with "missing parameter"); it is ignored and the kept findings are shown. Found by
  `db_readiness.feature` in the gate. RED/GREEN: `red-green/red-182-ak06-dbrefresh-ohne-sesskey-behat.txt`, `green-…`.
- `cli/identity_race.php` (Worker CI, R2/#178): a heartbeat of its case worker "race-g" registered it as a live
  process, and the script left it registered. With the CI's single slot no worker was started for the next step's
  sitting until that heartbeat ran out five minutes later (moodle5: the first strategy's sitting unplayed at the time
  limit). The script now removes its cases' worker identities like its claimers' and fails if any is left. RED/GREEN:
  `red-green/red-178-identity-race-worker-slot.txt`, `green-…`.
- Worker CI, the steps of #180 DoD03, #187 and #179 on Moodle 5 (moodle5, moodle53): they set the lab's settings with
  `php admin/cli/cfg.php` from `dirroot`, where Moodle 5 has no `admin/cli` (it is in the core root, outside
  `public`). They now call core's `cfg.php` in `matrix.coreroot`. The legacy stack, where both roots are one, hid it.
- Interface E2E, the forecast specs (`progress_time`, `trace_progress`): their seeds left sittings under a lease with
  no worker registered. Since #181 AK07 a lease nobody may renew is no capacity, so the page said "No reliable
  estimate" where a running experiment was meant. `seed_progress.php` (running, parallel) and
  `seed_question_progress.php` now register the lease owner as a live worker playing it; the other states remove it.
  RED/GREEN: `red-green/red-181-ak07-ui-seeds-ohne-worker.txt`, `green-…`.

## [0.7.97] — 2026-12-05 — Version 2026120500. #187: a sitting the server has in progress is continued, not held as another attempt

No database change, no new setting, no new string. The engine and the host are not touched.

### #187 — CLARA 05.12.2026, run 135: nine sittings held as identity_mismatch, the run paused
- Nine sittings whose answer the server had stored after an HTTP 5xx ("stored": same engine attempt, same usage, in
  progress) were held as `identity_mismatch` ("the page offers none to continue"); three such holds paused the run.
- Worker, `startAttempt()`: whether an attempt is in progress is read from the host's resume block
  (`data-region="resume-attempt"`, mod_adaptivequiz `resume_attempt()`), which always carries Continue; the restart form,
  rendered only where one more attempt is allowed, was the sign before. A page with Continue only (or Continue with a
  new question for an expired item) led to "none to continue". Start and Continue are the host's own controls
  (`activityOffer()`), never a generic submit button or primary link; a restart is still never clicked.
- Worker, `gotoSettle()`/`gotoActivity()`: the HTTP status of the page is kept — an activity page answered with an
  HTTP error, Moodle's error page, a redirect elsewhere or the page of another course module is a navigation failure
  (`[nav:http-<status>]`, `[nav:error-page]`, `[nav:elsewhere]`), before anything is clicked.
- Worker, start and `reenter()`: the server has the sitting's attempt in progress and the page does not offer it —
  `[nav:no-continue]`, not `[identity:no-attempt-to-continue]`. Identity stays what the server says (an attempt or
  usage it does not know is still `identity_mismatch` and held).
- Server, `reason_catalog::WORKER_TAGS`: `[nav:http-` → `http_error`, `[nav:` → `navigation_error`; both capacity
  causes of the circuit breaker (retried with backoff), neither a hold cause. The breaker's thresholds are unchanged.
- Tests: `worker/test/start_resume_contract.test.js` (13 cases; RED against the 0.7.96 worker: 8 of 13 fail),
  `engine_identity_test::test_a_page_without_the_attempt_is_navigation_not_identity`.
- Open: the cause of the HTTP 5xx on CLARA and of "Ungültige Kursmodul-ID" (run 134) is not in the exports and is not
  known; sittings already held on CLARA are not released by this version — that is the operator's decision.

## [0.7.96] — 2026-12-04 — Version 2026120400. Re-audit of 0.7.95 (03.12.2026): the remaining code criteria of #172–#186

No new table, no new column. One new setting (`dbreadiness_profile`). The engine's numerical core is not touched;
nothing outside the lab is changed. Engine pins: see the end of this entry (moved at delivery to the heads of then).

### #178 — engine hygiene
- A failed start goes to the host only with proven ownership: exactly one lab person of exactly one run on exactly this
  activity, with sittings. Otherwise it is `foreign`, `ambiguous` or `nositting`, and nothing is touched.
- The hand-over runs under the sitting locks and the claim lock (try 0, the documented order). The sittings are read
  again under the locks (`active`, `changed`). The host gets the inventory's generation, not one read afterwards.
- Every decision is in the sitting's history once (`hygienehanded`), with expected and observed generation. The
  inventory reads playing starts first, then the newest, up to 200.

### #174 — person parameters
- A breaker release is a resume: it removes only proven legacy seeds. A new generation removes everything in the run's
  own contexts and only its own persons' rows in shared ones.
- A cancelled sitting of a stopped, resumable run counts as open for the cleanup.

### #173 / #176 — identity and lifecycle
- The bind history is written under the sitting lock: one "bound" row for six concurrent binds.
- The record of ends: success only when the line is written in full. Lines are deduplicated per execution, not per try
  counter. A cut-off line is ended before the next one. A failed write stays pending and is diagnosed once
  (`artefact:not-written`).

### #186 — complete start, recovery, planned denominator
- Planned runs whose rows are missing are created once by Continue, under a lock.
- The setup counts as complete only with the planned sittings, persons, pairing, activity and a materialised pool.
- The recovery intent is written before the reset. Continue enqueues first. Only a transient engine answer is retried.
- The question denominator includes the planned sittings not built yet.

### #184 — worker admission
- One server-side admission: `unknown` (adopted within the limit, otherwise nothing), `stale`, `draining`, `notyet`
  (even beyond an hour) and `guard` (wait, not drain).
- Starts are planned by one planner at a time. A start in the same second counts as a window taken. Nothing is made
  up for after an outage.
- Lifecycle rows: `worker_planned`, `worker_admitted` (plan and actual), `worker_refused` (once per 10 min).
- The progress page shows the admission: limit and what set it, last planned start, heartbeat age, last claim.

### #181 / #180 — ETA and progress
- A duration sample is one proven execution: one start, one collection of that very execution. Deltas count only
  within the same question usage.
- Capacity is the workers admitted now, at most the limit in force. Waiting, draining, stale and above-limit
  processes are said apart.
- Experiments waiting in the line are projected in its order, even when they played before.
- A stalled setup is recoverable, not final.
- Sittings without their question usage and planned sittings not built yet are said apart. What does not add up is
  said in words.

### #182 — database readiness
- Optional reference profile (pool/max/auto_min), compared variable by variable.
- Coverage is measured against the site's InnoDB tables.
- The plan covers all runs, including unbuilt sittings. Credit is fenced by owner and activity. No N+1.
- Connections are modelled as open now + workers still to come + reserve. Missing counters give `unknown`.
- Log waits counted only since the server started give `unknown`.
- Shown on the Continue page and on the progress page.

### #179 — research data
- Golden over selection, export and aggregate with mixed ends: valid, invalid and unknown are 2/3/1 of 6, and the
  denominator is said. No code change was needed.

### Found by the end-to-end runs before delivery
- `cli/claim_bench.php` and `cli/claim_race.php` (Worker CI): their claimers are workers like any other since the #184
  admission — one the server does not know is admitted only into a free slot within the limit in force. Both now set a
  limit with room for their own claimers and an untripped load guard for the measurement and put both back;
  `claim_race` removes its claimers' registrations. The product's refusal was the intended one. RED/GREEN:
  `red-green/claim-bench-e2e.txt`.
- `cli/readiness_adapters.php` (#182 DoD03): the site's settings are read before `$DB` is swapped for a target's; with
  an empty config cache the targets were asked for the site's config table and every adapter failed. The message of a
  failed read now carries the database's own words.
- The setup-recovery E2E found that the experiment's status and the progress page left the sittings of a planned run
  whose row is missing out of the denominator ("2 of 10" for a plan of 12). They count them now, as the experiment's
  state does (`experiment_service::missing_sittings()`, two queries for a list). RED/GREEN:
  `red-green/186-fehlender-run-nenner.txt`.

### Found by the acceptance CI of 0.7.95 (GitHub, 04.12.2026) — #172/#173
- The retry ceiling counts failed executions, not every execution. An execution an operator's stop ended is "a stop,
  not a failure" (`experiment_stop`), yet it used one of the three tries: a long run played in segments (each segment
  ends with a stop) gave a sitting up at its first transient fault in the third segment ("1 sitting(s) failed",
  "2 sitting(s) failed" in the twenty). `attempt_scheduler::stopped_executions()`; the try number stays the
  execution's number. RED/GREEN: `red-green/172-retry-decke.txt`.
- `cli/long_run_segment.php` says why a sitting failed: its tries, answers and the last lines of its history, in the log.
- acceptance.yml, the twenty: a segment's database is dumped through stdout (segment 2 could not write over the dump
  the restore had copied in as root: "Permission denied", its state lost); after a restore the planner statistics are
  gathered once (`vacuumdb --analyze-only`), as after any restore.
- The release manifest was red for two reasons, and both were reasons, not faults of the check:
  - The Worker CI of the same commit failed in its unit tests (job 144601512826), so its end-to-end jobs were skipped
    and left no manifest. The failing test was "a retry continuing at 264 answers 1000 and more": after 294 s, a click
    on the page ran into the 180 s protocol timeout. The worker did what it should with a page that no longer answers:
    it ended the execution as failed, for the server to retry.
  - Locally the test passed twice (232 s and 228 s). The renderer's memory over the 2236 answers rose from 117 MB to
    about 300–400 MB and stayed there. With the back-forward cache off it was the same. No leak was found and the
    cause is unknown.
  - The test now says, when such a sitting does not finish, how many answers the attempt had after how many seconds,
    and gives the end of the worker's output (`worker/test/long_run.test.js`). Nothing in the worker is changed.
  - The load job `allsubs` failed; its log was not among the logs read here.

### #184 DoD02/DoD03 — the admission with real workers
- `cli/admission_check.php` and the acceptance job `worker-admission` (both engine lines): four real workers five
  seconds apart — every start planned by the server, the interval kept, no sitting before its planned start; an
  intruder refused and written down once; every process killed, nothing planned on slots still held, after the
  heartbeat timeout the slots planned again from then: no window made up, no burst.

### #186 DoD02 — the recovery cases on a real site
- `cli/recovery_cases.php`: before the one Continue of the setup-recovery job, a planned run whose row is gone, a run
  with its sittings whose activity is gone and one whose person is gone; and, on an experiment of its own, a Continue
  whose process dies right after the reset (SIGKILL at experiment_continue's fault point), after which the
  installation alone must set the run up. The fault point is open to a CLI process only on a site configured as a test
  site (`$CFG->local_catquizlab_testfaults`).

### Engine pins
Moved on 04.12.2026 (git ls-remote, 23:52 CET) to the heads of then:
- local_catquiz legacy b59e40da / Moodle 5 df008129 (2026120401);
- mod_adaptivequiz legacy d4139530 / v-3.0 06b68d6f ("fix CI");
- adaptivequizcatmodel_catquiz legacy 4b23376d / v-3.0 bdb34b5b (2026120402);
- local_wunderbyte_table unchanged (4f17efd3).
Tested before on the same day: the pins of 00:29 (local_catquiz 2e9fe5fc / 8b53c47f, mod_adaptivequiz eba224fe /
21281161, catmodel bbd255d0 / 2006f5fb) and of 10:30 (803040b6 / 8897b146, ca7a25a2 / 2af7b37d, catmodel unchanged).
The gate and the end-to-end runs of the delivery were made again on the new set; which run used which set is in the
delivery's comments.

## [0.7.95] — 2026-12-02 — Version 2026120201. #186: an experiment goes on with one Continue; "ready" only with its setup, never "Complete" over the sittings that happen to exist; parallel materialisation no longer invalidates every pool of the installation

No database change, no new setting. The engine's numerical core is not touched; nothing outside the lab is changed.
Engine pins moved on 02.12.2026 evening to the heads of that evening (git ls-remote, 20:40 CET):
- local_catquiz 2026120200 (legacy 80bb2f3e) / 2026120201 (Moodle 5, 58ed3a1c);
- mod_adaptivequiz 2026120200 / 2026120201 (aa99eb60 / 469db490), #27 second round;
- adaptivequizcatmodel_catquiz legacy 53021bc3;
- local_wunderbyte_table 4f17efd3.

Moved again on 03.12.2026 (same version, after the CI of 208fddf; git ls-remote at 12:10 CET) to the heads of that
morning, committed 05:51–06:02 — before the delivery of 06:29, which still carried the pins of the evening before:
- local_catquiz 2026120300 (legacy 7b140c31) / 2026120301 (Moodle 5, 498fd07b);
- mod_adaptivequiz 2026120300 / 2026120301 (7fb5ff95 / b0dab481);
- adaptivequizcatmodel_catquiz 2026120300 / 2026120301 (legacy bbd255d0, v-3.0 2006f5fb);
- local_wunderbyte_table unchanged (4f17efd3).

### CI of 208fddf (03.12.2026) — the same version, fixed
- **Acceptance `setup-recovery` (#186), both lines, red at its first step:** every setup of `cli/materialise_profile.php`
  returned "stage-returned-no-result" in 0.2 s. On a fresh site there is no experiment course, so no question category,
  so the materialisation had nowhere to put the items. `materialise_profile.php` and `seed_setup_failure.php` now make
  the experiment course as the setup wizard does (`experiment_container::ensure_course()`) before their experiment. The
  job had only been run on a development site that had the course.
- **Interface end-to-end, moodle5 and moodle53 (already in the CI of 0.7.94):** the progress pages' database readiness
  table (#182) made the page 16 to 42 px wider than 320 px under Moodle 5's Boost (`experiments_resume.spec.js:140`).
  The table now sits in its own scrolling box (`table-responsive`) and its findings wrap (`text-break`).
- **Acceptance `long-run-retry` (#173), moodle53:** "execution 2 started at 1098 answers" against `--min-baseline=1099`.
  The fault fails the 1100th POST to `attempt.php`. On the Moodle 5 host the first of them is the start button (a
  `single_button`, POSTed; the legacy host has a link), so the 1100th is the 1099th answer: the engine held 1098, and
  both retries rightly started at 1098, the engine's count (reproduced on a fresh 5.3 site at POST 60: 58, 58; the
  web server's log has the start's POST right after `view.php`). `cli/long_run_check.php` now compares each later
  execution's start with the count the execution before it ended at, as its worker reported it; the job asks the start
  to be past 1000 (`--min-baseline=1001`) instead of a fixed 1099.
- **PHPUnit `results_scale_test` "fifty thousand" (D2, #185; 5.3 / PHP 8.4 / PostgreSQL):** on every PostgreSQL cell of
  the CI each of the ~600 queries of the larger size took ~25 ms instead of ~2 ms (database 18–31 s of the global tab,
  PHP unchanged); MariaDB not. The test measures right after inserting tens of thousands of rows, with planner
  statistics that have not seen them. It now brings them up to date on PostgreSQL before measuring, as autovacuum does
  on an installation (`CATQUIZLAB_D2_ANALYZE=0` measures without, for the A/B). The limits are unchanged.
- **Interface end-to-end `progress_time.spec.js` #160 "a nearly finished run" (moodle53 in the CI of 0.7.94, and here on
  03.12.2026):** "No reliable estimate" where "≈" was expected. The seeded experiment's runs are started outside the
  execution line, so it only got a place behind whatever an earlier spec had left holding the line, and a forecast
  behind a holder that never finishes rightly says it has none. `cli/seed_progress.php --state=parallel` now takes the
  front of the line for two minutes (`execution_queue::take_front()`, as the smoke and load tools do); then the
  displaced experiment holds it again.
- **Worker unit test `admission_clock` ("two hours ahead"):** the planned start lay 4 s after the stand-in server
  started; a worker slower to come up than that asked only after the start, and "asked before the start" failed. The
  stand-in now takes the start relative to the worker's first claim (`startsafterfirstclaim`). With the worker's start
  delayed by 6 s: before 0 of 2, after 2 of 2.
- **Acceptance release manifest, "readiness-adapters: no job of this name":** GitHub shows a job name without an
  expression that is longer than 100 bytes cut to 97 bytes and "...", and the manifest matches a run's jobs by name.
  The #182 job's name (109 bytes) is now 95 bytes.
- **Not fixed here: acceptance `long-run-twenty` (#172):** one or two of the twenty sittings failed in a segment
  (legacy segments 2 and 3, moodle53 segment 1). Why is only in the run's artefacts; it stays open until they are read.

### mod_adaptivequiz #27 — failed starts removed by the host (#178)
- `engine_hygiene::abort_failed_starts()`, called by the pipeline tick after the inventory, hands every attempt of no
  sitting being played to the host's `lifecycle::abort_initialization($quiz, $attemptid, $userid, $timecreated)`, with
  the owner and generation of the row read.
- The host removes only a start whose first binding failed for a technical reason (`initfailed`) at least 60 s ago, with
  no request and no question on it, and says why it keeps every other (`notfailed`, `young`, `busy`, `generation`, ...).
- The lab still deletes nothing itself. A host without the four-parameter API: nothing removed, as before.
- Test: `engine_hygiene_test::test_a_failed_start_is_removed_only_by_the_host`. Taken from a parallel 0.7.93 variant of
  01.12.2026 evening, together with `cli/claim_race.php` (no headroom limit when the engine takes no population). Its
  third change, the population guard reading the engine's minimum exactly, has been in this line since 0.7.93 R1
  (`population_guard::policy()`).

CLARA 02.12.2026, stress test 2 (runs 133–138): six runs of 111 scales and 2500 items set up at once; five failed in
materialisation ("engine-item-not-visible"), the circuit breaker's reset then made them "ready" with no activity, people or
sittings, and the experiment read "Complete, no problems" at 1000 of 1000 sittings — the 1000 of the one run that had any.

### AK04 — the cause of "engine-item-not-visible" in parallel setups
- `cat_item_provisioner::provision()` purged by event (`changesintestitems`) after every item. That event's listeners
  include the engine's store of pool revisions (`runtimepoolrevision`): every item of one run's materialisation threw
  away the revision tokens of every pool of the installation. A parallel materialisation that verified its pool saw the
  revision change under each load, and the engine gave up after three loads with `poolunstable`.
- `visible_items()` caught that exception and answered "no items", kept for the request: every item of the scale was
  reported "not visible", and the engine's message was lost.
- Now: no global purge in the materialisation path. After all items and their parameters are written, the run's own
  pools are marked changed through the engine's revision tokens (`pool_revision::params_changed(context, scales)`,
  `pools_changed()`). A new scale tree is announced scoped: `scales_created()` purges the scale list store directly and
  bumps its context. The people stage's purge (`purge_engine_cache($runid)`) is scoped to the run. An engine without
  revision tokens is purged by event as before.
- `visibility()` keeps the engine's exception: class, error code, message, scale, context, root and pool revision as
  the engine computes them. A transient answer (`poolunstable`, `locktimeout`) is asked again, three times with a growing
  pause. Errors are not cached.
- The materialisation's failure says `engine-visibility-unavailable` where the engine could not answer, not
  `engine-item-not-visible`. A diagnosis per scale (expected, delivered, missing sample, error, tries) goes into the
  stage result and the run's log. The materialise step is logged as failed when it failed; it was logged "completed"
  with its reason.
- A transient visibility failure retries the setup by itself: at most three times, 60/120/240 s apart, with the run
  staying scheduled (`orchestrate_run` queues itself with distinct custom data). Then the setup fails. The visibility
  check itself is unchanged and not switched off.

### AK02 — setup errors apart from execution errors; no blind "ready"
- `setup_evidence` (new) judges a run's setup from what a setup builds last: its planned sittings (the cell
  definition's persons; at least one for a run without a plan of its own). The attempts stage creates them only after
  a complete materialisation, the activity and the people, and checks their number; people and activity are reported
  beside it.
- "Ready" comes from a setup that passed every stage, and from nothing else: `circuit_breaker::reset_and_continue()`,
  `run_lifecycle::recheck()` and `reopen_for_work()` refuse a run without its setup (`setup-incomplete`).
- A pool that only half exists fails the materialisation (`materialisation-incomplete`) instead of being built a second
  time on top of itself.
- The reset of a run also removes questions a failed materialisation created without recording an item. They are found
  by the run's ID number prefix in the lab's question categories (`materialiser::unrecorded_questions()`); the
  engine footprint counts them as the run's. The pool's question category is recorded when the pool is.

### AK01/AK03 — one Continue for the whole experiment
- `experiment_continue` (new). The preview shows each run's status, setup state, sittings, action and blocker, and what
  a reset of a setup removes. Then, under a lock and idempotent:
  - finished runs are left as they are;
  - drafts are started;
  - runs whose setup failed or is missing are reset (only with nothing collected, else blocked `hasresults`) and set up
    again with the same cell and seed;
  - runs held by the breaker, or failed while played with their setup there, are released through the breaker;
  - pauses are taken back;
  - cancelled runs are resumed as `experiment_resume` does;
  - a lost setup task is queued again.

  The experiment then takes its place in the execution line.
- Runs page action `continueexperiment` (sesskey, `local/catquizlab:execute`), one button on the runner card, the status
  bar's next step "Continue experiment" for a blocked experiment, and the library's "More" menu. "Prepare again" is not
  offered beside it, and "Resume" only when a stop is all there is to continue.
- The line does not close an experiment while setups are to come. Runs a Continue reset to drafts are marked; a crash
  between reset and start leaves a marked draft that the line prepares. A scheduled run whose setup task is gone gets
  its task again on the next tick (`ensure_setup_task()`).

### AK05 — the plan is the denominator
- `run_figures` counts each run with its planned sittings (`planned`, `sittings`, `unbuilt`; total = max). This flows
  through the progress, the header, the library, the poll, the exports and the ETA.
- `live_progress` says per run what is planned and not created and why: to come, setup failed, marked as set up without
  it, or stopped before its setup. A run whose setup failed or is missing blocks the experiment, with the runs named.
- `experiment_runner::state()` counts a ready/running run with fewer sittings than planned as needing a person
  (`setupmissing`); `cancontinue`, `continueruns`.
- `experiment_status`: such runs are problems ("N run(s) without their setup"), never "No problems". The library uses
  the same denominator.
- ETA: planned sittings of runs whose setup failed or was stopped are no work left until continued.
- The reason of a blocked experiment names every run whose setup failed or never happened. Such a run has the status
  FAILED, and `live_progress::derive()` took it for a run stopped by the circuit breaker: "Run #9 was stopped after
  repeated failures" for five failed setups (found by the interface end-to-end run of 03.12.2026,
  `experiments_continue.spec.js`). Held runs with their setup are still said first.
- The status bar of a blocked experiment with a held run offers the one "Continue experiment" (a POST to the preview),
  no "Review problems" beside it; `status_bar.spec.js` follows. The recovery section stays on the page.
- `cli/seed_question_progress.php` (fixture of `trace_progress.spec.js`) creates its question usage in the activity's
  context: since 0.7.94 the binding refuses a usage of another context (`quba-foreign-context`), and the 625-question
  check could not be seeded. It also plans the one person whose sitting it seeds: with the planned count as the
  denominator (AK05) the example's 50 persons read "0 / 50" where the check expects the one sitting, "0 / 1".

### Runs apart from sittings, the task's end apart from the setup's
- The status bar, its poll and the library say the runs finished of the runs planned beside the sittings ("1 of 6 runs
  finished · 1000 of 6000 sittings"; `status:runs`, `runstext`, the poll's `runs`).
- `orchestrate_run` reports a failed setup as `FAILED (not retried automatically): <reason>` (it said "skipped"); a
  transient one as its retry.

### Evidence and tools
- `tests/experiment_continue_test.php` (new, real engine). It covers:
  - CLARA's stress test 2 end to end (6 strategies, one finished, five failed by the engine's own seam, the breaker's
    reset, one Continue, setups by their tasks, 6 of 6, the finished run's hash unchanged, no question twice);
  - the engine's exception said as such, with bounded retries;
  - one run's materialisation leaving another run's pool revision alone;
  - a half pool not built twice;
  - no way round the setup makes a run "ready";
  - the line keeping a setup to come.
- `cli/materialise_profile.php` (new): N runs set up by N real processes at one barrier (parallel; start order
  forward, reverse or rotated, optionally staggered) or one after the other, with queries, seconds and peak memory per
  run and stage and the engine's diagnosis. `--invalidation=legacy` puts 0.7.93's invalidation in place (a test seam,
  `cat_item_provisioner::$legacyinvalidation`): the causal A/B with the same diagnosis around it.
- `experiment_continue_test::test_the_state_0_7_93_left_goes_on_with_one_continue`: the database state 0.7.93 left on
  CLARA (five runs FAILED→READY by the old breaker, the line's entry closed), recognised and continued.
- `cli/seed_setup_failure.php` and `cli/continue_check.php` (new): CLARA's case seeded, then one Continue, five setups
  in parallel task processes, cron and the workers to the end, with the verdict.
- CI: acceptance job `setup-recovery` (both engine lines). It runs six parallel setups with 111 scales and 2500 items
  each, then CLARA's case end to end. The interface workflow seeds the fixture for
  `tests/playwright/experiments_continue.spec.js` (one-click recovery, 1 of 6 → 6 of 6, sesskey, capability, 320 px,
  keyboard, EN/DE).
- `experiment_status_test`: the fixture plans as many people as it gives sittings, and the blocked phase's next step is
  the Continue.

---

## [0.7.94] — 2026-12-02 — Version 2026120200. Re-audit of 0.7.93, round R2: the binding checked whole before it is written, finalisation that finishes once, cleanup that waits, results said apart, readiness for MySQL/PostgreSQL and unknown values, segmented long runs

No database change (the comment of `local_catquizlab_attempt.paramcleanup` now names its bits; existing values 1 are
read as "parameters pending"). Three settings added (`dbreadiness_coverage`, `dbreadiness_reserve`,
`dbreadiness_hostmemory`). The engine's numerical core is not touched; nothing outside the lab is changed. Engine pins
checked on 02.12.2026 (git ls-remote): every branch head is the SHA pinned since 0.7.93, so the set is unchanged.

### R2-P0-1 — the binding (#173 AK09/DoD03/DoD05)
- `engine_identity::bind()` checks a first binding whole before it writes: lease fence, owner, the attempt shown,
  foreign usage, retired, the usage belongs to the activity's module context (`usage_belongs`), the usage is described
  (a missing one is refused), a different binding, the host attempt in progress (`host-not-inprogress`), ambiguity.
  Then one conditional UPDATE (`engineattemptid` empty, same execution, same lease owner, status running) and a read
  back: a binding lost in between is `bind-lost`, a lost lease is fenced. A database error after the write began is
  `bind-write-unknown` (the worker ends with `[state:unavailable]`), before it `lookup-failed`.
- Refusals are kept once per execution and reason in the history (`bindrefused`, with reason code, usage), not for
  transient reasons.
- `cli/identity_race.php` (new): real concurrent PHP processes — duplicate binds, two generations, six adversarial
  usages, reap against bind, direct claims of a worker not yet admitted and of one asked to stop — with a fingerprint
  of everything outside the cases; a step of the worker E2E workflow.

### R2-P0-2 — finalisation and cleanup (#174 AK02/AK04, #176 AK06, #178 AK04/AK06)
- `paramcleanup` holds three bits: 1 person parameters, 2 the end documented in the artefact, 4 the terminal history
  row. Each is cleared only when its step is shown done; the sweep finishes exactly what is left after a crash at any
  point after the trace (`aftertrace`, `afterparams`, `afterartefact`, `beforedelete`), the artefact line and the
  COLLECTED row once (`artefact_store::document_once()`).
- The person parameters go only when nothing else may need them: fail-closed without account, run scope or engine;
  under the claim lock taken without waiting (`deferred:claim-lock-busy`); not while another sitting of the account in
  a shared context — or one whose run's scope is unknown — is open (`deferred:account-sitting-open`); done only when
  counted gone (`blocked:params-remain`). Each changed decision is one `paramcleanup` history row with what was
  expected and found; a deferred sitting goes to the back of the sweep's line. Lock order: `docs/dev/sperren-reihenfolge.md`.
- The hygiene's "kept" decisions are recorded under a lock (`local_catquizlab_hygiene`/`decisions`): the scheduled and an
  ad hoc tick at once recorded the same decision twice. Nothing is deleted, as since 0.7.85.

### R2-P0-3 — results apart (#179 AK03, #180 AK03/AK05)
- The question progress says unclassified ends, sittings waiting for their trace and sittings whose usage is gone apart
  (`unclassified`, `tracepending`, `qubamissing`); only a regular verdict counts as collected. The status card has
  cards for a run held for a decision and for one with nothing left to start; its progress line says held apart from
  failed.

### R2-P1-1 — database readiness (#182)
- Read with `SHOW GLOBAL VARIABLES/STATUS` (MariaDB and MySQL, no extra right), server told apart by vendor and
  version, variables the version lacks said absent; data and index bytes apart, the schema beside the site, non-InnoDB
  tables; PostgreSQL with `pg_table_size`/`pg_indexes_size` and the database size. Counters as deltas between two
  snapshots or since the start. Unknown is never OK; PostgreSQL's coverage is never "OK" (shared_buffers is no
  measure of its cache). Pool limits by version (10.11.12/11.4.6/11.8.2), MySQL not applicable; auto_min = 0 at runtime
  unknown — observed on 10.11.14 and 11.4.13 (`werkzeug/automin_isolated.sh`): 0 or no value at startup becomes the
  maximum, 0 only by SET GLOBAL. Coverage threshold, connection reserve and the database host's memory configurable.
- The plan of an experiment or run (grouped: open sittings, answers stored, most and least answers still to give) and
  the bytes it adds (question engine per answer from this site's rows, traces per sitting, reserve) with its basis
  (none, partial, estimate). A change of the worker limit warns when the readiness does.
- `cli/readiness_adapters.php` (new): Moodle's own drivers against MariaDB 10.11/11.4, MySQL 8.0 and PostgreSQL 16/17 as
  a user without extra rights; a CI job (`readiness-adapters`).

### R2-P1-2/P1-3 — workers (#184)
- Worker summary and capacity line in one reading: the live workers each in one state (playing, draining, waiting,
  ready), the overlaps said as overlaps (asked to stop while playing, begun before the planned start), stale workers
  and sittings held by no live worker (`orphanleases`). Planned starts leave out workers asked to stop.
- Lifecycle events (installation log): `worker_registered` (slot, process generation, restart, the identity it
  replaced and its state) and `worker_reaped` (why: heartbeat or process gone, heartbeat age, leases handed back).
- Test clock: PHP (`admission_testclock_test`: 0/1/20 s staggers, 100/400/500 slots, starts beyond an hour, two waves,
  gaps, an outage, stop while waiting, heartbeat 299/301 s, the CLARA state of 30.11.2026) and Node
  (`worker/test/admission_clock.test.js`: the worker's clock two hours off, a stop while waiting for a start more than
  an hour away).

### R2-P1-4 — oracle (#183 DoD01)
- Rows read per oracle answer measured (PostgreSQL per-transaction counters, MariaDB/MySQL `Handler_read%`) at
  1/100/625/2500/10000 slots: constant.

### D1/D2 — measurement (#177, #183 DoD03, #185)
- `d1-attribution.yml` (new, dispatch only): paired A/B of the previous and the release engine set on PostgreSQL and
  MariaDB, 25/100/625 answers at 1/5/20/30 slots; `scripts/d1_compare.py` pairs the cells.
- D2: `werkzeug/d2_campaign.sh` — the 9k/50k results benchmark three times on four environments, PostgreSQL statistics
  before and after, auto_explain on the test database only. Report: `nachweise-lokal/d2/`.

### Tests
- The 217 PHPUnit deprecations of the Moodle 5.x stacks (PHPUnit 11) were all the lab's own: metadata in doc comments
  of 204 test classes (`@covers`, `@coversNothing`) and 13 test methods (`@dataProvider`). Each now carries the same
  metadata as an attribute as well (`#[CoversClass]`, `#[CoversMethod]`, `#[CoversFunction]`, `#[CoversNothing]`,
  `#[DataProvider]`), placed before the doc comment (moodle-cs 3.9.2 looks for the doc comment right before the
  declaration); PHPUnit 9 (Moodle 4.5) keeps reading the doc comments. No warning is suppressed
  (`werkzeug/deprecation_attributes.py`, `deprecation_attributes_order.py`).
- `results_scale_test` says per step the database's time (Moodle's driver timing), PHP's and the queries beside the
  total (D2); its limits are unchanged. `CATQUIZLAB_D2_ANALYZE=1` brings the planner statistics of the seeded tables up
  to date before measuring — a switch for the D2 comparison on a test database, off by default.

### Defects found in R2
- The launcher counted only the line's holder as assignable (`worker_launcher::assignable()`, since 0.7.93): with the
  line empty and an experiment waiting at its front — resumed after the others were through —, its sittings were
  claimable but no worker was started for them, and without a worker no claim moved the line. CI run 46827370773
  (acceptance, #163 scheduler, all four cells): after "Resume S" nothing was played for 35 minutes. Now the front of a
  line nobody holds counts, as for the claim and `queue_breakdown()` (`execution_queue::next_holder()`); test
  `engine_policy_test::test_the_launcher_counts_the_front_of_a_line_nobody_holds`. `cli/scheduler_check.php` runs the
  site's tick once before its last reading (the line closes a finished holder at the next claim or tick).
- The progress page's poll dropped the workers' states (`live_status` did not declare `now.workerstates`): every poll
  emptied the line the page was rendered with (since 0.7.93). Found by `progress_rows.spec.js`.
- `cli/long_run_check.php` counted the late report of an execution ended by the operator's stop — fenced as "stale",
  as it should be — as a problem: the segmented long run would have failed at its end. Now such a report is counted
  and said apart; any other stale or held execution is still a problem. `cli/long_run_segment.php`: resuming with
  nothing left open and every sitting collected is done, not a refusal.

### CI
- Long runs on both engine lines (Moodle 4.5/PostgreSQL 16 and 5.3/PostgreSQL 17); twenty sittings of 2500 answers as
  three segments within GitHub's 360-minute job limit, state carried by artifacts (`pg_dump`/`pg_restore`, moodledata);
  `cli/long_run_segment.php` (new). The retry job with a second run for the fault cases; the paired job with the
  engine's six strategies.

### Interface
- Seeded rows 120–125 (`cli/seed_progress.php --state=rows`) and a browser test for them (`progress_rows.spec.js`);
  "Discard and start again" refused when the sitting changed since it was shown (`restart_changed.spec.js`,
  `cli/seed_restart.php`).

## [0.7.93] — 2026-12-02 — Version 2026120103. Final order of 01.12.2026, round R1: engine settings in the lab, recovery without crash windows, results apart from diagnoses, worker admission and contract 3, the oracle fenced, database readiness

Database change: `local_catquizlab_attempt.paramcleanup` (with an index), added by the upgrade; existing rows 0. The
engine's numerical core is not touched; nothing outside the lab is changed — the component parts of the order go back to
their own repositories' issues (the operator's decision of 01.12.2026). Engine pins moved to the heads of 01.12.2026
evening (`engine-pins.env`).

### CI
- The acceptance workflow's release manifest failed on every run since 0.7.90 (CI run 46647660471 on 0.7.91): the
  check counted every job whose step text named `.github/scripts/release-manifest.sh` as one that writes a manifest —
  its own job too, whose check code names the script; still running ("None"), it had none. Now a job writes one when a
  line of a step calls the script with bash, and the checking job is left out. Replayed offline against the real job
  list of 0.7.91 (`werkzeug/manifest_replay.py`): the old check fails as the CI did, the new one passes, and a manifest
  left out still fails it.

### §2.1 — the engine's minimum population and time penalty (#174, #181, #184; local_catquiz #181/#182)
- `population_guard::policy()` reads `population_policy::effective()` as the engine reads it: a positive minimum is
  the threshold exactly (until 0.7.92 bounded by the old default: 400 stayed 50), 0 switches the guard off and no
  population is read; an engine without the policy is read from its constants (50, "legacy"); an answer that is no
  policy is unknown and held.
- The forecast's scopes count the admissible abilities as the claim does: a scope's cap is the minimum less the most
  admissible abilities of its contexts (run 128: 50 with 10 admissible is 40 in play, not 50) — read for all scopes in
  one query (`admissible_counts()`).
- `engine_policy` (new): the minimum population and the time penalty a run is played under are recorded at its first
  claim (run log `engine_policy_recorded`); a change holds the run (`engine_policy_changed`, with the sittings in play
  then) until the operator accepts the new settings (`cli/accept_engine_policy.php --apply --note`, `engine_policy_accepted`)
  or changes them back. Nothing is changed automatically.

### §3.1 — recovery without crash windows (#173–#176, #178–#180)
- Sweep: fair and bounded — a cursor goes on above the last sitting looked at, and starts again at the end; what is
  not collected says why (`skipped`). Each tick that did or skipped something leaves one structured event in the installation's log
  (`reconcile_sweep`: looked, collected, skipped with reason codes, cleanups resumed, cursor — ids and codes only). Until 0.7.92 every tick took the lowest 25 ids, and 25 that could not be collected
  kept every other out for good.
- Historical protection by id: the sweep takes only sittings created after it was armed (`reconcile_since_id`); until
  0.7.92 an old sitting changed for any other reason fell into it. A second, concurrent arming keeps the first cutoff.
- A crash after the trace is stored and before the person's engine parameters go no longer leaves them for good: the
  flag `paramcleanup` is set with the trace and cleared with the parameters; the sweep resumes a cleanup left a minute,
  under the sitting's lock, deferred while another sitting of the account is in play. `cli/param_cleanup.php` lists,
  read-only, collected sittings of before with parameters left; removed only for sittings named, with a note.
- The reconciliation confirms status, binding, retirement and identity again right before it writes, and records
  "reconciled" after the collection, with its outcome — not before it.
- A host that cannot be read before a retry is held (`reconcile_unknown`), not played again on a guess.
- "Discard and start again" confirms the engine attempts the person was shown (`changed-since-shown`), and ends one
  still open on the host by the host's own way for a new start (`resume_actions::restart()`, stop code `restarted`)
  before it is retired — the next execution starts a new attempt instead of continuing it. An attempt ended for a
  restart is not collected by the reconciliation (`host-restarted`). The #165 reset is unchanged.

### §4 — results apart from diagnoses, restartable, forecast (#179, #180, #181)
- A collected sitting is a result only with a regular end: the figures count regular, technical, incomplete and
  unclassified ends apart; the progress says "Finished, incomplete" when not every sitting ended regularly (run 128
  after its reconciliation, 1 regular and 9 technical, is no longer "10 of 10 finished"), the experiment list says the
  same, the card says how many of the processed sittings are results.
- A sitting can be started again only in an adaptive quiz that is there and not being deleted (`activity_join()`, one
  rule for the run page, the figures and the experiment list); until 0.7.92 any course module row counted.
- The forecast calls failed sittings that can be discarded and started again recoverable, as the experiment says
  "Incomplete" (until 0.7.92 final with nothing left).
- §4.3: a requeued sitting's kept answers shorten its own group — its retry, at its due time — instead of the run's
  first fresh sittings (`run_figures` groups carry `kept`); the pace counts the answers of exactly the live sittings
  whose baselines it has (`flyinganswered`), no longer every running sitting's against the live ones' baselines. The
  queue simulation is checked against a ground truth written sitting by sitting (`queue_ground_truth_test`, experiment
  27: six strategies × 1000, CLASSIC 2500, 100 slots, guard at 50 and off, sittings in flight, late retries with
  credit) to the second.

### §2.2/§2.3 — worker admission, contract 3, oracle (#173, #183, #184)
- The server holds a worker's planned start: a claim before it gets no sitting (`refusal` "notyet", `admission`
  seconds, asked again within a minute with a little scatter); no try is spent. The worker waits for it reporting in; its
  own start delay is no longer cut at an hour. New starts go into the free windows between the starts still planned
  (`plan_starts_around()`), not behind the last one.
- The launcher starts workers only for work the population guard lets out (per scope: its cap less what is in
  play, `worker_launcher::assignable()`), not for every queued sitting: no workers waiting for runs held at 50. The
  setting "sittings per worker start" is named as what it is, an optional rotation (0: no rotation).
- A lease is released only for the execution that was read, and only an execution started before the dead process's
  last heartbeat; the reaper marks a worker row only as it was read. A worker id used again by a new process keeps its
  claim.
- Worker contract 3: every answer without a sitting carries a code (contract, draining, notyet, busy, empty); workers
  of contract 2 get nothing new and drain.
- The oracle answers with the sitting's lock held, checks the usage's component and context, finds the newest slot by
  its key (no count of all slots), and refuses with a code and its kind (transient, lease, state, identity). The worker
  asks again only for a transient refusal and ends otherwise with the matching tag.
- The worker summary says playing, ready, waiting (and when the next may claim), draining and stale apart; the
  progress card shows it.

### §5.2 — database readiness (#182)
- `db_readiness` (new): read-only — MariaDB/MySQL variables and status counters, PostgreSQL settings and connections,
  this site's table sizes by group — kept five minutes, read again on request. Findings OK/warning/unknown/not
  applicable with the value, what would do, how it was derived and what an operator can do; buffer pool coverage (not a
  cache hit rate), pool limits, durability, redo log waits, connections (planned slots and a reserve, or the limit
  already reached), non-InnoDB tables; the planned work's growth from this site's own bytes per answer, or unknown.
- In Moodle's performance checks, on the resume page (with "Read again") and with a start; a hint, never a block.

### Interface
- The progress card names the results beside the processed sittings and the workers' states; "Finished, incomplete"
  reads "not every sitting is a result, and none can be started again". A seeded state `technical`
  (`cli/seed_progress.php`) and an interface test for it (`progress_time.spec.js`); the resume test checks the
  readiness box.

## [0.7.92] — 2026-12-01 — Version 2026120102. Order of 01.12.2026 §3: a complete engine attempt is collected by the server, not played again; #181 AK06: on hold or failed for good is "Incomplete", and a sitting can be discarded and started again

No database change. The engine's numerical core is not touched; nothing outside the lab is changed.

### §3 — server-side reconciliation of complete hosts (#173, #174, #175, #179)
- CLARA run 128 (30.11.2026): ten sittings failed with three tries and no trace while their bound engine attempts were
  complete on the host — nine closed by its time limit, one at "no more questions". Nothing looked at them again: the
  lease recovery collects only after a lapsed lease, `recover_traces` lists only traces given up, and a failure report
  was retried or failed whatever the host held. Their engine person parameters stayed and counted for the population
  guard for good.
- `host_reconciliation`: a failed or queued sitting is collected by the server — the way the collector does after a
  finished report — when it is bound to an engine attempt of its account on the run's activity, not retired by a
  decision, complete on the host, with the activity's question usage (component and module context), and no lease
  held. How it ended the completion contract says: a regular end is a result, a time limit a technical end kept as a
  diagnosis, never a result. The person parameters go only after the trace is stored. Nothing is played again,
  requeued or deleted.
- Three ways: before a retry, an abandon or a hold (`attempt_scheduler::apply_retry()`, `::hold()`, with the sitting's
  lock held — `release_lease()` now takes it too); the pipeline tick's sweep, only for sittings changed since it was
  first armed (`reconcile_since`), never historical ones; and `cli/reconcile_hosts.php`, a dry run by default, applied
  only to the sittings named with the engine attempt approved for each (`--apply --sittings=S:E,… --note`).
- What is not collected, and why, is said per sitting: not bound, host open, another account or activity, the usage
  not the activity's, retired, trace given up (`recover_traces.php`), running, leased.
- `attempt_collector::preview()`: the collection's own reading and verdict, writing nothing — the dry run judges as the
  collection will. `collect()` reads through the same code (`assemble()`).
- History: `hostreconciled` with the path, the note, who and the server's snapshot (EN/DE).

### #181 AK06 — "Incomplete", and "Discard and start again" (decision of 30.11.2026)
- Nothing left to play, but sittings on hold or failed for good: "Incomplete" while one of them can be continued or
  discarded and started again (its run's activity is there, the run not cancelled), "Finished, incomplete" where none
  can — never "Complete". Progress, status bar, list of experiments, "All experiments" and the poll say the same
  (`live_progress::INCOMPLETE`, `FINISHED_INCOMPLETE`; phases `incomplete`, `completefailures`). The next step is
  "Continue or start again"; the recovery card names the sittings and opens their run.
- Until 0.7.91 such an experiment read "Finished" on its progress card; with only sittings on hold left it read
  "Complete" in the status bar too (0.7.90 counts them apart from "failed").
- "Discard and start again" on a failed sitting's row (`sitting_recovery::discard_and_restart()`): after a page that
  lists the engine attempts to be retired and a confirmation, they are retired (not deleted), the person's estimates
  go (#174), and the sitting is queued with its tries cleared and no binding — its next execution starts a new engine
  attempt. Idempotent; refused for a running sitting and where the activity is gone (EN/DE).

### Engine pins, and the guard with the engine's new setting
- Pins moved openly to the heads of 01.12.2026 morning: local_catquiz 2026120100 (1.2.2, `c2497750`) and 2026120101
  (1.3.2, `daa5ed66`); 0.7.91 just missed them. The previous set is `engine-pins-previous.env`. mod_adaptivequiz, the
  adapters and wunderbyte_table unchanged; the lab's calls unchanged.
- The engine's minimum population is a setting now (its #181: `population_minimum`, `population_policy::effective()`;
  unset 50, 0 off). `population_guard::threshold()` takes a setting below the engine's default (50) as its threshold —
  with 25 set, the engine uses the population from 25 on, and the guard held only at 50 until now. Above 50, switched
  off or unreadable, 50 still bounds it: held earlier than needed, never later. The full reading (off, provenance,
  display, ETA) is the order's §2, planned for 0.7.95.

### Tests
- `host_reconciliation_test`: run 128 in small (dry run writes nothing; ten approved pairs: one regular, nine
  technical, none played again, person parameters gone after the trace, twice changes nothing), what is not collected
  and why (nine cases, nothing written), an unapproved engine attempt, the retry decision, the sweep, discard and start
  again, fifty failed hosts (the dry run lists fifty, the sweep takes them in two ticks, each once), a collection broken
  off before the trace was stored (failed, estimate kept; collected once by the next call).
- The fifty-host test found that the sweep's limit had no effect during development (it read with
  `get_fieldset_sql()`, which takes no limit, and took all fifty in one tick); it reads with `get_records_sql()` now.
- The interface job found before delivery that adding "Discard and start again" had renamed two strings of the
  #165 way as well (`restart:heading`, `restart:done` → `restartsitting:…`): resetting the stopped runs said a
  sitting was discarded instead of how many runs were reset. Back to `restart:heading` and `restart:done`.
- `prior_isolation_test::test_the_engine_setting_lowers_the_threshold_never_raises_it` (unset, 25, 1, 50, 400, 0, -3,
  x).
- `experiment_status_test::test_on_hold_or_failed_for_good_is_incomplete_while_it_can_start_again`.

## [0.7.91] — 2026-12-01 — Version 2026120101. CI of 0.7.90 (8858189): the interface end-to-end fixtures follow #180 AK05 and #181 AK01/AK02; engine pins moved to the heads of 30.11.2026 evening

No database change. No change to the plugin's classes: what was wrong was three test fixtures, which 0.7.90 left
behind its own rules. The engine's numerical core is not touched.

### CI run 46577338471 (ui-e2e, push of 8858189 = 0.7.90)
- The four screen reader jobs (NVDA on legacy, moodle5, moodle53; VoiceOver on all three) green.
- Interface end-to-end red on all three stacks, the same four tests each (79 passed):
  - `downloads.spec.js:327` — a run's stored export lists 4 files, the test expected 2. 0.7.90 (#180 AK05) stores the
    run's progress beside its answer matrix, as CSV and JSON. The test now expects the four and checks that two of
    them are the progress.
  - `progress_time.spec.js:71` and `:185` — the forecast said "calculating" ("no finished sitting yet"), the run's own
    work no worker time. `cli/seed_progress.php` wrote collected sittings without a completion verdict; since 0.7.90
    (#181 AK01) only a sitting the completion contract judged regular is a duration sample, one without a verdict is
    counted apart as collected before the contract. The seeded collected sittings now carry a regular verdict
    (`{"class":"regular","source":"seed"}`), as every sitting the collector has taken in since 0.7.85.
  - `trace_progress.spec.js:81` — "calculating" where the pace of the sitting being played gives a provisional
    forecast. `cli/seed_question_progress.php` bound the sitting with `engine_identity::bind()` alone, which writes no
    BOUND row; since 0.7.90 (#181 AK02) the pace counts from that row, and without it the pace is unknown. The seed
    now binds through the web service the worker calls (`sitting_bind::execute()`), which writes the row with the
    server's count at the bind.
- Negative control: the seeds of 0.7.90 on the development site give "calculating" (`eta:whysample`) for running,
  parallel and the 625-question sitting; with the fixtures of 0.7.91 the 625-question sitting is "provisional".
- Why the local gate of 0.7.90 did not see it: it runs the Worker E2E, not the interface end-to-end job; the
  interface job ran here last on 16.11.2026. It is now run before a delivery (legacy).

### Interface job: the evidence listing failed the job
- Locally (01.12.2026) every test of the interface job was green and the job red: "Package the evidence" listed the
  first forty files with `find … | head -40`; head closed the pipe while find was still writing, and under the step's
  `-o pipefail` find's SIGPIPE (exit 141) failed the step. In CI it depends on how much find has written by then (green
  on 0.7.90). Now `sed -n '1,40p'`, which reads to the end (`.github/workflows/ui-e2e.yml`).

### Engine pins
- `local_catquiz` moved to the heads of 30.11.2026 evening, openly: 1.2.2 `a6874046` (2026113000) and 1.3.2 `a4daff75`
  (2026113001). The engine's #180 (one loader per runtime pool), #179 (the kept revision under the scope's lock),
  #178 AK04/AK05 (the expiry policy under the test's settings lock), #157; the cache definition `runtimepoolrevision`
  without static acceleration; no schema change. The lab's calls are unchanged; the span `pool:query` stays and has
  two children now. The previous set is in `engine-pins-previous.env`. mod_adaptivequiz, the adapters and
  wunderbyte_table unchanged.

### Order of 30.11.2026
- What the order planned as 0.7.91 (#182, #176, #178, #179, #173 DoD05, #181 AK06 as decided) comes as 0.7.92.

## [0.7.90] — 2026-12-01 — Version 2026120100. Order of 30.11.2026 (rev 2), part B: held by its disposition, the pace from the bind, worker and calendar time apart, the forecast against the observed rate

No database change. The engine's numerical core is not touched.

### #175 AK05, #180 AK03 — held is a disposition, not an open host
- Until 0.7.89 a failed sitting counted as held (resumable on a decision) while its engine attempt was open on the
  host, and as failed for good once the host closed it — both ways wrong: a sitting whose retries were used up looked
  resumable, a sitting held for a decision looked lost when the host closed its attempt.
- Now the history decides (`attempt_scheduler::held_sql()`, the rule of `state_in_words()`): held is a failed sitting
  whose last word among held, requeued, resumed, failed and decided is "held", or whose last error is an identity
  problem not yet decided. The progress (`question_progress`), the queue (`queue_breakdown`), the sittings table and
  the forecast read the same rule; a decision ends the hold. No query per sitting (index `attemptid, id`).
- The forecast's note for held sittings says they are resumable once the cause is dealt with (EN/DE).
- **#180 AK05 — one definition everywhere:** until 0.7.89 the header and the queue said on hold and failed for good
  apart, but each run's row — in the table, in the poll (`runs`, `progress.runs`) — counted both as failed. Now
  `run_figures` counts a run's sittings on hold in the same query, by the same rule (`heldsittings`); the row, the
  poll and the forecast's own work read it. Beside a run's sittings the row says what is neither done nor ahead: on
  hold, failed for good, and executions that ended without a whole sitting — sittings, executions and questions
  apart (EN/DE). Whether an experiment with sittings on hold is finished is unchanged (they count as ended there, as
  before).
- **Export:** a run's export (the button on the run's page) now stores its progress beside its answer matrix
  (`run-<id>-progress.csv|json`, `progress_export`): one row per figure with its unit — sittings planned, collected,
  in flight, queued, trace pending, on hold, failed for good, cancelled; executions ended without a whole sitting;
  questions expected, done, remaining (with their kind), kept on hold, discarded, unknown; the remaining time and end
  with their reliability — from the snapshot the page shows.

### #181 — samples, pace, units, plausibility
- **Samples (AK01):** only sittings the completion contract judged regular — positively; an unknown verdict or none is
  no sample. Sittings collected before the contract (0.7.85) are counted apart (`legacy`).
- **Pace (AK02):** from the bind, not the claim (`flyingbound`): the start page, the login and the attempt's start come
  before the first answer. An unknown baseline or bind time is no pace — until 0.7.89 `($run['flyingbaseline'] ?? 0)
  === null` was never true and an unknown baseline counted as 0 (order §7, eta.php:797). A baseline is that of the
  execution and the engine attempt it bound; a sitting bound to another attempt since has none.
- **Units (AK09):** the work of other runs ahead is worker time; its calendar time is that over the slots doing it.
  Both are said, with the slots (`aheadcalendar`, `aheadslots`, `eta:ahead`).
- **Plausibility (AK10):** each run's forecast is checked against the linear reference of its observed question rate
  (open questions at the pace since the bind over the sittings in flight). What one sitting's end at that rate or
  retries not yet due explain is `consistent` or `explained`; beyond, `deviates`: provisional, with the reason
  (`eta:whydeviates`, EN/DE). Without a pace or a known number of questions: `unknown`, nothing inferred.

### #181 AK11, DoD06 — the queue played through as job_claim hands it out
- Until 0.7.89 the forecast shared all work in flight out over every slot first, then took each run's queued
  sittings one run after the other, each on every slot. It knew neither the population guard (#174) nor that work in
  flight holds its slots. Experiment 27 (100 workers, guard threshold 50): the CLASSIC run plays 50 sittings at a time
  and the short runs take the other 50 slots meanwhile. The old forecast gave the CLASSIC run all 100 slots and made
  the short runs wait behind all of it (fastest: 143759 s instead of 2280 s, highestsub 148500 s instead of 11880 s;
  serial with 30 workers, CLASSIC 494500 s instead of 480000 s: its work in flight shared out over every slot).
- Now `queue_simulation` plays the queue through with job_claim's conditions: the line's holder first, within it in
  claim order (timecreated, id), a sitting not before it is due (what is due behind it goes first meanwhile), a run
  not while its guard scope is full. Work in flight holds its slots until it ends. Sittings that start together end
  together, so it steps from end to end with counts: no loop per sitting, at most `MAX_STEPS`.
- Guard scopes (`population_guard::scopes()`): runs that share an engine context share one count, capped at the
  engine's threshold; one query for all runs. A run whose threshold or context is unknown hands out nothing, as the
  guard holds it: its forecast, and that of every run behind it in the line, is unreliable (`eta:whyguard`, EN/DE),
  no end is guessed. A run without engine context (no scale map, no test) has no scope.
- The site's last run: slot-bound (its own slots, as the guard lets it) and processor-bound (all work over all slots)
  can differ when the others finish first. The forecast is the middle of the two, its range holds both
  (`slotbound`, `processorbound`). Processor-bound, too, no sitting is played before it is due: a retry due in an hour
  ends after that hour, however idle the site is meanwhile (found by `eta_test`'s claim order case against the first
  draft, which shared the work out from now).
- Not foreseen (documented, `docs/dev/eta-methode.md`): admissible abilities waiting for their collection, which
  lower a scope's room while they wait; runs on partly overlapping contexts are taken as one scope (stricter than
  the guard).

### Tests
- `queue_simulation_test` (new): the simulation against a reference that hands out one sitting at a time to the slot
  free first, as job_claim does for each worker — 300 seeded queues (slots, ranks, guard scopes and caps, sittings in
  flight, retries, credit): every run's end, last claim, processor-bound end and sittings never handed out the same;
  complete exactly when nothing is held. Serial runs, a full scope, a scope that hands out nothing, a late retry.
- `eta_schedule_test` (new, #181 DoD06, experiment 27 as configured and as it ran): six strategies × 1000 sittings,
  CLASSIC of 2500 items; ground truth derived slot by slot in each test's doc:
  - overlapping, 100 workers, guard 50: fastest 2280 s, balanced 4680 s, allsubs 7080 s, lowestsub 9480 s,
    highestsub 11880 s; CLASSIC between its slot-bound 285000 s and processor-bound 148440 s, the range holds both;
    work ahead in worker and calendar time;
  - serial, 30 workers: 480000 s, 484080 s, 488040 s, 492000 s, 496080 s, 500020 s;
  - 50 retries of fastest due at 5000 s keep their place in the claim order: fastest 5160 s, balanced 4560 s;
  - a run whose guard context cannot be read: unreliable, said why, no end.
  Negative control against the forecast without AK11: all four red.
- `question_progress_test`:
  - the CLARA case of #181 (DoD01): CLASSIC 2500 items, 0 collected, 20 broken-off executions, 48 running, 2 queued;
    no sample, 119200 questions ahead, 6 s a question since the bind, forecast against the ground truth (both true
    ends in the range; since AK11 22088 s, the middle of 14900 s and the slot-bound 29274.89 s, was 22244 s);
  - held by disposition against the open host, both ways; a decision ends the hold; page, poll and snapshot give the
    same held and failed counts;
  - no query per sitting for the disposition (2 against 40); the snapshot and forecast cost the same at 6 × 1000
    sittings as at 6 × 10 (six strategies, CLASSIC of 2500 items);
  - a baseline of another engine attempt is unknown;
  - a forecast its observed rate does not bear out is provisional.
- `eta_units_test` (new): an unknown baseline is no pace; the pace runs from the bind.
- `eta_test`: worker and calendar time apart; a held sitting stays held after the host closed its attempt, a decision
  ends it.
- Fixtures: running sittings bind as the worker binds (a BOUND row with the server's count); collected sittings carry
  the completion verdict. Runs with a stand-in test get a root scale in an engine context of their own
  (`create_root_scale()`), as the materialiser provisions it: without one the guard cannot read their context and
  holds them, and the forecast with them (`eta_test`, `question_progress_test`).
- `question_progress_test::test_held_is_the_disposition_not_the_open_host`: the run's row in the table, both rows of
  the poll and the export say one on hold and one failed for good, as the header does; the row says the executions
  apart. Negative control against 0.7.89's `live_progress` and `live_status`: red.
- `run_exporter_test` (new case): the export task stores the progress beside the answer matrix, with its figures.
- `progress_overview_test` found the guard scopes reading each run without a scale map on its own (2 queries a run):
  now one read for all of them.
- Negative control: the new tests against 0.7.89's `eta`, `run_figures`, `attempt_scheduler` and
  `question_progress` — red (pace 7.2 s from the claim instead of 6.0 s; held by the open host).

## [0.7.89] — 2026-11-30 — Version 2026113000. Order of 30.11.2026 (rev 2), part A: the oracle without the whole usage, identities said apart, the guard closed on the unknown, every span measured

No database change. The engine's numerical core is not touched; the lab still plays the real engine with every
estimation it makes. Engine work of the order (pool single-flight, local_catquiz #180; host QUBA growth) is the
engine's and the host's — not in this repository.

### #183 — the oracle finds its question by one bounded lookup, and only for the sitting's own
- Until 0.7.88 every answer loaded the whole question usage (`question_engine::load_questions_usage_by_activity`) to
  read one slot's question id: the oracle's memory grew with the answers given — measured with the 0.7.88 code, PHP
  peak of one call 1.05 MB at 1 slot, 7.6 MB at 2500 (`negativkontrolle/183-oracle-kosten-0.7.88.txt`).
- Now `oracle_binding::presented()`: one lookup of the slot's question attempt by its unique key (usage, slot) — the
  question version played, not the newest in the bank. 12 queries and no memory growth at 1, 100, 625 and 2500 slots
  (`oracle_binding_test`); more queries than before (7), because of the checks below.
- Before any answer: the sitting of this run, running, its lease held by the calling worker and execution (the worker
  now sends both), bound to the engine attempt behind the usage shown, of its account on the run's activity, with its
  usage, in progress, the slot shown its newest; a supplied question id is checked against the slot, never used
  instead. Refused with the reason, nothing written. The run is read once per call.

### #173 AK09 — the engine attempt's problems said apart
- `engine_identity`: a bound attempt that is gone (`engine-attempt-missing`), of another account (`foreign-user`), of
  another activity (`foreign-instance`), without its question usage (`quba-missing`, never "found" any more), and a
  database that cannot be asked (`lookup-failed`) are each their own reason; until 0.7.88 the first three were
  `identity-mismatch` or `foreign-usage`, and an attempt without usage was "found". `lookup-failed` is transient: the
  worker reports it as `[state:unavailable]`, not as an identity problem held for a person.

### #174 AK04 — the population guard closed on what it cannot establish
- An engine threshold that cannot be read, or a run whose contexts cannot be established (no scale map, and its test
  names no CAT context and scale), let the run's sittings through until 0.7.88. Now the run is held, with `unknown`
  (`threshold`, `context`) in its state and in the run log. A run without a scale map is taken at its test's CAT context
  and scale.
- A run with neither a scale map nor a test has no engine context: no engine attempt can start for it. The guard does
  not apply there and says so (`context: none`).
- The test generator is unchanged; fixtures with a stand-in activity get a root scale (see Fixtures).

### #177 — every span, by position and in time; every web service function apart
- `cli/trace_report.php`: all spans of the lab sittings' traces, summed per request and name (`allspans`): count,
  quantiles and maximum of time and queries per name, medians by question-position bucket (1–100 … 2001–2500), the
  least-squares line of the request's queries against the position (descriptive), the pool reloads per minute (a
  stampede is a wave). `--spans-ndjson=FILE`: one line per trace, lab ids only. Missing values stay unknown.
- Request traces carry the web service function's name; `request_report.php` counts every function apart
  (`server.php#local_catquizlab_oracle_answer`) and writes it to the raw CSV.
- `load_matrix.sh`: `REPEAT=N` plays every step N times (`…-r2`); every step writes its spans as NDJSON.

### Engine pins
- Moved, openly, to the heads of 30.11.2026: local_catquiz 9a40a8a0 (2026112802, 1.2.2) and 7edac40a (2026112803,
  1.3.2) — expiry policy re-read under a lock (#178), the previous pool revision kept for readers (#179), #157; no
  schema change, the lab's calls unchanged. mod_adaptivequiz, adapters, wunderbyte_table unchanged. The order asks that
  pins for comparable benchmarks not be exchanged silently: they are named here, in `engine-pins.env` and in every job's
  manifest; the previous set (0.7.86–0.7.88) is `engine-pins-previous.env`.

### With the new engine heads
- `host_time_limit::keep_open()`: since local_catquiz 2026112802 the engine refuses to set its expiry policy on an
  activity without test settings (a coding exception instead of writing nothing). The lab says so
  (`error: no-test-settings`, nothing written) instead of stopping a resume or a provisioning over it — found by the
  suite on the new pins (experiment_resume, operator_cancel, run103_legacy); test added.

### Fixtures
- Engine attempts of tests that had no question usage (`uniqueid` 0 or made up) get an empty real one where the test is
  not about a missing usage; runs with a stand-in activity (no CAT test) get a root scale with a context, as a
  materialised run has (`engine_world::world_activity`, `engine_identity_test`, `orphaned_engine_attempt_test`). What
  the tests check is unchanged; `trace_integrity_test` (a complete attempt whose usage is gone: collected, trace
  missing) passes unchanged.

### CI — a missing mandatory manifest is no pass
- The acceptance workflow's manifest job reads the job list of every gate run on the commit (its own and the three
  others) with each job's result, and fails when a job that writes a manifest ran without leaving one, or a gate
  workflow has no finished run (until 0.7.88 these were listed and passed). The release manifest carries the job
  list, the accounting per job and this workflow's needed jobs with their results. Job manifests carry their job key
  and run.

---

## [0.7.88] — 2026-11-29 — Version 2026112900. Acceptance CI of 0.7.87: the retry of #173 starts where the engine stands — 1099, as the fault makes it

No database change, no change to the plugin's code or to the worker.

### Fixed (CI)
- **`acceptance.yml`, job `long-run-retry`, step "Issue 173 — a retry past 1000 answers".**
  - Red on the CI of 0.7.87 (29.11.2026). On the CI of 0.7.86 it had not run: it stood behind "twenty past 1000" in
    the same job, which failed first (its log has no line of this step).
  - Both sittings played, were retried and finished (smoke: PASS, 2 of 2 with estimates); the check failed with
    "execution 2 started at 1099 answers" against `--min-baseline=1100`.
  - The fault `endexecution@1100` fails the 1100th answer's POST before it reaches the server (worker, `injectFaults`):
    the engine holds 1099 answers, and the retry continues from them — as it should. The expectation was off by one.
    It now asks for 1099, the engine's count; still past 1000. The comments say what the fault does.

### Engine pins
- Unchanged: the heads of 28.11.2026, checked again on 29.11.2026 at 20:45.

---

## [0.7.87] — 2026-11-28 — Version 2026112801. Acceptance CI of 0.7.86: the long runs side by side, the twenty past 1000 with the time of a whole job

No database change, no change to the plugin's code. Found by the Acceptance CI of 0.7.86 (28.11.2026, commit caa97763).

### Changed (CI)
- **`acceptance.yml`, job `long-run` split into four jobs that run side by side** (as the other acceptance jobs do),
  each with its own Moodle: `long-run-twenty` (#172), `long-run-retry` (#173, with the lifecycle of #176),
  `long-run-paired` (#174), `long-run-failure` (#175). The manifest job waits for all four. The steps themselves are
  unchanged; each job writes its own request report and manifest.
- **`long-run-twenty`: the time of a whole job.**
  - The CI of 0.7.86 was red only there: twenty classical sittings of 1101 items at once on the runner's four cores.
    After the 140 minutes the step had, eighteen sittings stood at 857–954 answers and two at 392 and 461. None had
    failed, none was retried; the check reported "not finished".
  - About 2.2 answers a second for all twenty together. The time per answer grows with the answers already given
    (engine and question usage, #177: about 0.5 ms of server time and 61 KB more per answer); it is capacity, not a
    fault.
  - Now: job 358 minutes (GitHub ends a job at 360), step 340, the run 325 — with nothing else in the job before it.
    Estimated from the measured pace: about 210–230 minutes. That is an estimate, not a measurement: the two slower
    sittings have no explanation in the job log.
- The scope stays as ordered: 1101 × 20 is a partial proof; the acceptance of 2500 × 20 is on CLARA.

### Engine pins
- Unchanged since 0.7.86: the heads of 28.11.2026 (checked again at 16:00).

---

## [0.7.86] — 2026-11-28 — Version 2026112800. CI of 0.7.85: the end-to-end checks follow the population guard and the execution identity; a sitting waiting for its trace is not "collected"

No database change. Found by the Worker CI and the Interface CI of 0.7.85 (28.11.2026); the local gate of 0.7.85 had
not run the end-to-end workflows. This one does (Worker E2E, legacy).

### Fixed
- **Worker E2E, all six jobs — `cli/claim_race.php`.**
  - The race expected 200 sittings handed out of 300. Since 0.7.85 the population guard (#174 AK04) lets no more of a
    run's sittings be played at once than keep the admissible abilities plus those in play below the engine's
    threshold (50). 50 were handed out, 150 claims refused; the check read that as lost claims.
  - It now races for the guard's room, reads the guard before and after, and requires every claim beyond it to have
    been refused while the guard holds the run. Never twice, never busy, as before.
- **`cli/race_collect.php` (#138, the step after it).**
  - The late trace was simulated by deleting the engine attempt. Since #173 every sitting is bound to its engine
    attempt, and a report whose bound attempt is gone is an identity problem the server holds for a person — it was
    held, not collected. Now the engine attempt stays and its answers (the question usage) come late, which is what a
    late trace is. The racing reports carry the execution they were handed (#173), not the try number.
  - The trace comparison compared types: a theta of exactly 3 was 3.0 collected and 3 read back from JSON. Now by
    value; what was compared is in the report.
- **Interface E2E, `trace_progress.spec.js`, all three stacks.**
  - `cli/seed_vanished_trace.php` and `cli/seed_question_progress.php` reported and bound without the execution's
    identity (#173): fenced. They now take it as `job_claim` hands it out, and the 625-question sitting is bound to its
    engine attempt at its first question, so that the progress (#180) counts it and the pace (#181) runs from the bind.
  - **The page:** a sitting waiting for its trace was shown as "Collected, its end not decidable" (0.7.85, #175/#179).
    It is not collected. Only collected sittings take the completion's words; a sitting waiting for its trace stays
    "finished, trace missing" (#138). `sitting_state_words_test` has the case.

### Engine pins
- Moved to the heads of 28.11.2026 morning (every delivery pins the newest heads): local_catquiz 662304e3 (2026112800,
  1.2.2) and 46f42841 (2026112801, 1.3.2); mod_adaptivequiz f7287793 (2026112800) and a3309d8a (2026112801). Adapters
  and wunderbyte_table unchanged. The previous set is the release set of 0.7.85.

### Not changed
- `sweep_levels.spec.js` red once, on legacy only (no row after "Add level"): green locally and on 5.x, the code
  unchanged since 0.7.84, no cause in the log. Left as it is.
- VoiceOver: one test flaky, green on its retry; the job was green.

---

## [0.7.85] — 2026-11-27 — Version 2026112701. One execution, one identity; a completion contract; nothing deleted behind a start; progress and forecast by identity (#172–#181)

**Database:** two new fields and one new table.
- `local_catquizlab_attempt.executionid` and `local_catquizlab_attempt.completionjson`;
- `local_catquizlab_attemptlog.executionid`;
- table `local_catquizlab_retired`.

**Worker contract 2:** workers older than 0.7.85 are given no sitting. Strings are in EN and DE.

**Triggers:**
- the CLARA run 103 follow-up order of 27.11.2026: completion and host timeout, extensions of #172–#177;
- #178: engine hygiene against starts in progress;
- #179: completion and timeout;
- #180: progress by identity.

### Engine pins moved to the heads of 27.11.2026, 22:30 CET (`.github/engine-pins.env`; the 0.7.84 set is now `previous`)
- **local_catquiz:**
  - `53b809e2` → `78043b8f` (Moodle 4.5 line, 2026112703);
  - `e7d07d78` → `284b538c` (Moodle 5.x line, 2026112704).
  - New: the per-test expiry policy (local_catquiz #178), the clean-up task closing under the host's lock, and the
    site default of 24 h when it is not set.
- **mod_adaptivequiz:**
  - `5a037404` → `f4ed4bef` (2026112700);
  - `f587a1ee` → `772fe171` (2026112701).
  - New: a reset and a deletion remove only the attempts they read, and the question page is bound to its own
    attempt (`attemptlost`) (#27).
- **Unchanged:** adaptivequizcatmodel_catquiz `4c081901` / `ed2fca18`, local_wunderbyte_table `3e4a0db6`.
- **Checked:** every pin is the head of its branch (`git ls-remote`, 27.11.2026, 22:31 CET). The dev site and all
  five gate mirrors run this set; a classical and an adaptive smoke run pass on it.

### The lab's tests are kept open by the engine (`host_time_limit::keep_open()`)
- **What it does:** at provisioning and at resume, the run's test gets the engine's per-test policy `none`. No time
  limit is shown to the person, and no other test or site setting changes.
- **Where the policy comes from:** it is read through the engine itself (`enginesource`) and kept in the manifest
  (`keptopen`).
- **Older pins:** without the policy, nothing is written.
- **A host time-out that happens anyway** stays a technical end (#179).

### #173 — an execution identity and fencing (`lease_fence`, `executionid`)
- **Identity:** every claim's STARTED history row is that execution's identity. It is unique and never reused; a reset
  of `tries` does not touch it.
- **Where it travels:** the worker sends it with bind, heartbeat and report, and in the header
  `X-CatQuizLab-Attempt: sitting.try.executionid`.
- **When a call takes effect:** only while the sitting is running under the same lease owner and the same execution,
  with the lease not expired.
- **Fenced calls:** others are recorded (`stale`, with their reason) and change nothing.
- **Recovery after a fenced report:** the server decides from its own state alone.
  - A lapsed lease is reclaimed.
  - A queued sitting whose own engine attempt is complete is collected.
- **Generations:** `local_catquizlab_retired` holds the engine attempts an explicit decision took out of a sitting.
  They are never resolved, bound or collected for it again.
- **Ambiguous legacy sittings** (two or more unbound attempts) are held at resume (`[identity:ambiguous-engine-attempt]`).
  Nothing is chosen automatically. `cli/sitting_recovery.php` decides bind, new generation or keep, with a note.
- **Late commit:** the worker re-enters a sitting only after asking the server, and never starts a new attempt there.
  The FINISH path is confirmed with `sitting_state`.

### #179 — the completion contract (`completion_contract`)
- **Classes:** every end is judged before anything is stored as regular, incomplete, technical, unknown or inprogress.
- **What the verdict carries:** host state, technical reason, form, trace, recovery, source and time.
- **Where it is kept:** `completionjson`, and `completion` in the trace.
- **Validity:**
  - a host time limit is never a result;
  - a fixed form is judged by its form before any "maximum reached";
  - `completion_technical`, `completion_incomplete` and `completion_unknown` are reasons of their own.
- **Host time limit** (`host_time_limit`, `cli/time_limits.php`):
  - the policy is analysed and kept in the manifest;
  - the deadline of every open attempt is shown;
  - the pipeline warns two hours ahead (`time_limit_near`).
- **The host's end as a lifecycle event:** `hostclosed`, with the host's time or "unknown" and the time it was
  detected.

### #174 — isolation and a fail-closed audit
- **Population guard:** no sitting is handed out while admissible abilities plus sittings being played in the run's
  contexts reach the engine's threshold (50, read from the engine). The run log records `population_held`.
- **`resume_integrity` (rules 2):**
  - every sitting, engine attempt and resume, with denominators;
  - unknown is unknown, never "none".
- **`--mark`:** writes a history row once per finding and changes nothing else.

### #176 — lifecycle
- Execution id in requests, history and the lifecycle export; filters by execution.
- The server's own snapshot with bind, report, collection and recovery.
- Worker and server progress kept apart.

### #178 — no tick deletes an engine attempt
- The hygiene removed every lab attempt without a question usage, and with it a start between the host's insert and its
  usage (CLARA run 120, sitting 46856). It now only counts them, in both ticks.
- **Inventory:** state initialising or not played, executions, age, decision "kept".
- The removal path and its operations action are gone.

### #180 — questions by identity (`question_progress`, `cli/question_progress.php`)
- **Counted once:** every engine attempt of the run's persons in its test, by the sitting it is bound to.
- **Buckets:** collected, technical, running, queued, held, terminal.
- **Not counted, said apart:**
  - discarded: retired by a decision;
  - unknown: owned by no sitting;
  - foreign and missing bindings.
- **Never chosen:** `MAX(id)` is no longer taken as the owner.
- **Retries:** a requeued or held sitting keeps its answers, and the ETA's queued work is net of them.
- **Fixed form:**
  - the denominator is pool × sittings;
  - `done + remaining + notahead = expected`;
  - invariants such as doublebound, unaccounted and overcount are diagnosed, not hidden.
- **One statement, one snapshot.** The query count is independent of runs and sittings.

### #181 — samples, pace, the run's bar and finished runs (`run_figures`, `eta`, `live_progress`)
- **Duration samples:** whole sittings only, meaning collected regularly in one execution, with a running time, and
  not a technical or incomplete end. Broken-off, failed and retried executions count as `partial`. Until 0.7.84,
  twenty executions broken off by a connection timeout were "its own 20 finished sittings".
- **Pace:** the answers of the running executions since they bound their engine attempt (the server's count at the
  bind, as baseline), over their running time. Without every baseline there is no pace.
- **The run's bar:** shows questions where their total is exact, estimated or bounded (`barpercent`, `barkind`,
  `bartext`). The sittings are said beside it (`sittingsshort`). Page and poll use the same fields.
- **A finished run:**
  - its end is the recorded `run_finished`, else the end of its last execution, never the clock;
  - its time is frozen;
  - it shows no forecast, band or basis;
  - sittings failed for good are named.
- **Held sittings:** nothing to play but sittings on hold gives the new state `recoverable`, "waiting for a decision"
  instead of "Nothing left". Queue, status line and the "now" box count them apart from those failed for good.

### #175 AK05 — a sitting's state in words
The run's sitting list says on hold, failed for good, decided, or technical, incomplete or unknown end, in EN and DE
(`attempt_scheduler::state_in_words()`). The status alone said "failed" or "collected" for each of these.

### Fixed: the worker's report through the web service (found by the real 2502-item run)
- **Symptom:** `job_complete` described `executionid` before `reason`, while `execute()` takes `reason` first. Moodle
  passes parameters in the described order, so every report failed with "Argument #9 ($execution) must be of type int,
  string given".
- **Effect in the run:** the 2502-answer sitting was collected through the lease recovery, not the report.
- **Fix:** the described order now matches the signature.
- **New `external_parameter_order_test`:** checks every web service function of the plugin position by position, and
  calls `job_complete` through Moodle's dispatcher.

### #177 — the latency of a long sitting, measured
- **The run:** a real 2502-item sitting on one worker, with telemetry.
- **Findings:**
  - every answer costs exactly one database query more than the one before (+1.001 per answer given);
  - PHP's peak memory grows by 61 KB per answer, to 193 MB;
  - the answer time grows by 0.54 ms per answer.
- **Evidence:** raw data, the analysis script and the disturbances log are in the evidence package.

### Tests
- **New:**
  - `completion_contract_test`, `host_timeout_test` (real engine), `run103_legacy_test`, `host_time_limit_test`;
  - `large_log_test` (100.8 MB, 5200 events), `prior_isolation_test` (real engine);
  - `engine_hygiene_test` (real engine, both ticks between the host's insert and the usage);
  - `worker/test/late_commit.test.js`;
  - `external_parameter_order_test`, `sitting_state_words_test`;
  - `eta_test`: CLARA run 121 situation, a finished run, a held sitting.
- **Extended:** engine_identity, lifecycle_export, question_progress (#180) and others.
- **Gate find:** `engine_identity_test` compared a lease against a second `time()` call; on 5.3/MariaDB the clock
  ticked between them (1 of 1285 red). The test now holds the instant once (two places); no plugin code changed.
- **Red against 0.7.84:**
  - hygiene: the start's attempt was deleted;
  - progress: 300 kept answers showed as discarded, and a newer unbound attempt was taken for the sitting;
  - late-commit worker: 4 of 4.

## [0.7.84] — 2026-11-27 — Version 2026112700. Long sittings, a bound engine identity, retries that keep the estimates (#172–#177)

No database table changes. Changes for operators:
- one new web service function, `local_catquizlab_sitting_bind`;
- a worker contract: workers older than 0.7.84 are given no sitting;
- strings in EN and DE.

The trigger was CLARA run 103 (27.11.2026). 18 first executions stopped after exactly 1000 answers, a retry
continuing at 264 after 1264, and all 19 were requeued as `navigation_error`.

### Engine pins moved to the heads of 27.11.2026 (`.github/engine-pins.env`; the old set is now `previous`)
- **Why:** every delivery pins the newest heads, so that the local gate and the CI after the delivery test the same
  engine and it is the current one.
- **The heads:**
  - local_catquiz `53b809e2` (1.2.1, 2026112700) and `e7d07d78` (1.3.0, 2026112701);
  - mod_adaptivequiz `5a037404` / `f587a1ee`;
  - adaptivequizcatmodel_catquiz `4c081901` / `ed2fca18`;
  - local_wunderbyte_table `3e4a0db6`.
- **The engine's progress is now a head of fixed size and its events** (local_catquiz #177, table
  `local_catquiz_progress_steps`).
  - The collector reads it through the engine's own `progress::stored_structure()` where the engine has it, and as
    before where it does not.
  - The run's engine footprint and the deep deletion check count the events too (`progresssteps`).
  - `engine_isolation_test` crosses the CAT attempt ids of A and B. It now renumbers the events with them; left
    behind, B's head read no events, and the new engine ended B (Moodle 4.5) or broke on it (Moodle 5.x,
    `filterbystandarderror`). B going on to its next question is asserted without exception again.
- **`lifecycle_export_test`** gives back the exception handler `request_trace::begin()` installs (PHPUnit 11 marked
  it risky).

### #172 — no fixed number of turns (`worker/run_attempt.js`, `worker/sitting_watch.js`, `sitting_budget`)
- **Removed:** the answer loop's `guard++ < 1000`. The loop now ends where the sitting ends: the activity's finish
  page, or the server's word.
- **What stops it early, and only on evidence:**
  - the question usage changes, or the slot goes backwards (`[identity:…]`);
  - the same question comes back after an answer three times in a row, or nothing moves for 10 minutes
    (`[guard:noprogress]`, after asking the server);
  - one more answer would exceed the run's pool (`[guard:budget]`, after asking the server).
- **The bound:** the server sends it with the claim (`budget`, `budgetkind`, `expectedlength`). It is the run's pool,
  `local_catquizlab_item` — the poolsize the collector and the validity rules use — because the engine presents an
  item at most once. A run without items has no bound, and none is invented.
- **Counts kept apart, and reported in the diagnosis's `progress`:**
  - start and its source;
  - confirmed answers, loop turns, reconciliations;
  - last slot, usage, engine attempt;
  - bound;
  - the server's last word.
- An answer counts only once the next question or the finish page shows that the engine moved on.

### #173 — the sitting's own engine attempt (`engine_identity`, `sitting_bind`, `sitting_state`)
- **Binding:** the first execution that reaches a question binds the activity attempt behind the usage it shows
  (`local_catquizlab_attempt.engineattemptid`).
  - It does so under the sitting's lock, and only as the lease holder.
  - Every later execution confirms the binding and gets the engine's count as its start.
- **What is refused, and changes nothing:**
  - a usage of another account or activity;
  - a second attempt beside the one shown;
  - a bound attempt of another identity.
- **The page has to agree:** it must show the newest slot of that usage.
- **No more "newest attempt":** `sitting_state`, a finished report, a late report and an experiment's resumption all
  read the bound attempt. Without a binding they read the account's only attempt; two unbound attempts are
  "ambiguous". Until 0.7.83 each of them took the newest.
- **No start of 0 by default:**
  - A server that cannot be asked is asked three times, then the execution ends with `[state:unavailable]`,
    unanswered.
  - A count that is not a non-negative whole number is refused.
- **An attempt already complete before the start** is collected, not started again. The activity would have
  offered a new attempt.
- **Mixed versions:** `job_claim` takes `contract`. A worker without it gets nothing (`job:outdatedworker`), and a
  worker given a sitting by a server of another contract plays nothing.

### #174 — the engine's estimates survive a failed execution (`job_complete`, `resume_integrity`)
- **Engine read analysis (`docs/dev/engine-personenparameter.md`), both pins:**
  - A running attempt continues from its own intermediate estimates (provisional personparams of its CAT attempt).
  - These estimates are no one else's prior.
- **What 0.7.83 did wrong:**
  - It deleted them at every failed report, so the retry's next estimate started from ability 0 with prior mean 0.
  - It deleted them in the TRACE_PENDING path too, before the collector read the standard errors from them.
- **Now:** `job_complete` deletes nothing. The collector removes the parameters once the trace is stored, as before.
- **Audit of past runs:** `cli/resume_integrity.php --runid=N [--mark]` lists every sitting that went on after such a
  failure (at-risk / after-fix / new-attempt). With `--mark` it gives each at-risk sitting one history row
  ("audited"), results unchanged.
- **Measured, not only in the code** (local, Moodle 4.5, new pins; CLASSIC and FASTEST, 3 twins each, every first
  execution ended after 19 answers and resumed):
  - With 0.7.84 every twin is identical to its uninterrupted run, and the control agrees too.
  - With the deletion of 0.7.83 put back locally, 4 of 6 twins part. The ability path parts at the first step after
    the resumption, and FASTEST's final SE moves.
- **Paired comparison:** `cli/paired_resume_check.php` compares, twin by twin, played through against interrupted and
  resumed, with a control. It covers items, answers, the ability after every step, the final ability, SE and stop
  reason, against fixed tolerances.

### #175 — a broken invariant is held, not retried (`reason_catalog`, `attempt_scheduler::hold()`, `circuit_breaker`)
- **New codes:** `budget_violation`, `no_progress`, `identity_mismatch`, `state_unavailable`. The worker sends the
  code with its report (`job_complete` parameter `reason`); without one, the code is read from the message as
  before.
- **Recorded first:** the code is written to the history before the retry decision and the breaker read it.
- **Held:**
  - `budget_violation`, `no_progress` and `identity_mismatch` fail the sitting at once, with a "held" row.
  - The engine attempt and the parameters are kept.
  - A person puts it back with the existing actions.
- **The run:** three held sittings in a row with the same cause pause the run.
- **Not counted towards the streak:** lost leases, operator stops and the breaker's own pause.
- `state_unavailable` is transient and retried with backoff, as before.

### #176 — executions correlated, a complete lifecycle export (`log_view`, `logs.php`, `cli/export_lifecycle.php`)
- **Request lines:** they carry their execution (from the header's second number) and the worker that started it
  (from the execution's start record). New filter: `execution`. The worker filter finds the requests of its
  executions.
- **History lines:** they carry the execution, the engine attempt and the execution's progress.
- **"Lifecycle only":** history and run records without the requests.
- **"Download the lifecycle":** complete, NDJSON, streamed, oldest first, UTC with milliseconds. Each line carries
  a cursor; `--limit`/`--after` page it without a line twice or lost, within the same millisecond too.
- **Every download says more:**
  - the requested window in UTC;
  - the span its lines cover;
  - `complete` (neither cut nor partial).
- **Ordering fix:** a source row without milliseconds is placed at its second, no longer at 1970.

### #177 — latency by page (`cli/request_report.php`)
- **Per page:** n, p50, p95, p99, max.
- **Outliers:** requests above their page's p99, with sitting and execution.
- **Synchronous peaks:** windows of `--peak-seconds` in which requests of two or more sittings were slow together.
  They are said, not explained.
- **Procedure for CLARA:** `docs/dev/clara-latenz.md`.

### Tests
- **Worker, against a stand-in for Moodle (real worker process, real browser):**
  - 999, 1000, 1001 and 2500 answers;
  - a retry from 264 to 2500;
  - complete before the start;
  - server unavailable;
  - foreign attempt;
  - an answer beyond the pool;
  - no progress;
  - the contract.
  - Run with the worker of 0.7.83, all of them fail, the first two exactly as on CLARA ("after 1000 answer(s)",
    "after 1264 answer(s)").
- **PHPUnit:** `engine_identity_test`, `retry_integrity_test`, `lifecycle_export_test`.
- **Fault `notstored@N`** (tests only): from answer N on, the answer never reaches the server and the browser is sent
  back to the question. It is a failure a retry repeats. The acceptance steps stop the workers of an earlier smoke run
  before a run with other faults, because a worker keeps the faults it was started with.
- **Acceptance, jobs `long-run-2500` and `long-run`:**
  - 2502 items alone, and 20 sittings of 1101 items at once (20 of 2502 at once is for CLARA: about three hours of
    server time alone on the runner);
  - a retry past 1000;
  - the paired comparison (CLASSIC, FASTEST);
  - 20 sittings with a broken invariant against a transient fault.

## [0.7.83] — 2026-11-26 — Version 2026112601. A read sent once more when the server closed the connection (#110)

No database change, no new string. On c6ec43c2 (0.7.82) Release CI, Interface and Worker CI were green, and so was
the #170 replay job. Acceptance was red in one job: load classic, 50-worker step.

### Why classic@50 was red (Acceptance 45843506329, first attempt)
- **What failed:** one execution of 51.
  - The call: `local_catquizlab_oracle_answer` after 178 ms, `UND_ERR_SOCKET: fetch failed (other side closed)`: the
    server closed the connection without a response.
  - Retried; all 50 sittings collected, no 5xx, no fatal.
- **Why that failed the step:** `smoke.php` says "navigation" on any transport failure. The step's verdict allows
  CAPACITY then only with the load guard tripped, and the guard needs 5 failures in its window.
- **What the samples show:** Apache's thread total fell from 100 to 75 four seconds before: a process of 25 threads
  ended, and its keep-alive connections with it. That fits the time; it is no proof.
- **Not known:** whether the request reached PHP.
- Every other step of classic passed, and the 25 workers required were carried.

### The worker sends a read once more on a new connection (`worker/run_attempt.js`, `postWs()`)
- **When:** only when the server closed the connection before any response (`UND_ERR_SOCKET`, `ECONNRESET`, `EPIPE`),
  as a browser does.
- **What:** only the two functions that only read, `oracle_answer` (its answer drawn from the seed) and `sitting_state`
  (both `read` in `db/services.php`).
- **How often:** once. A second closed connection is the failure.
- **Never:** a write (claim, heartbeat, completion) is never sent twice. A timeout, a refused connection or an HTTP
  status stays a failure.

### Counted, not hidden
- Each resend is one line in the worker's log, `[catquizlab:resend] <ISO time> …`.
- `smoke.php` counts the step's lines (`worker_launcher::resends()`) into its summary (`executions.resent`, up to 20
  lines kept). The step's verdict names them, with PASS as with CAPACITY.

### Tests
- `worker/test/closed_connection.test.js` (new, 6 cases), against a real HTTP server that closes the connection
  without a response: Node's own fetch throws the error of the CI there.
  - A read is sent twice and said; a second close fails.
  - The writes are sent once.
  - A refused connection, a timeout and a 503 are not resent.
  - Without the resend, 3 of the 6 fail.
- `tests/worker_launcher_test.php::test_resends`: lines of the step counted; lines before it, not at the start of a
  line, without a time, or in a log not written since, not counted. The mark is the same string in PHP and JS.
- `cli/load_step_verdict.py --self-test`: 56 cases, two of them new (a resend named under PASS and under CAPACITY).

### Unchanged
- The verdict rule.
- The load guard.
- Apache's settings in the measuring environment.

---

## [0.7.82] — 2026-11-26 — Version 2026112600. #170 DoD 2: the reference run replayed from its original artifacts

No database change, no new string. On 70965702 (0.7.81) the CI was green on 67 of 67 jobs, and #171 is closed.

### The reference replay (`cli/clara_reference.py`, new)
- **The fixture:** acceptance run 45038234242 on e605b2e7 (0.7.78, 22.11.2026).
  - Its three original artifact ZIPs (after, before, report), byte for byte, with the engine pins of that commit, in
    `tests/fixtures/clara-reference-e605b2e7/` (README there).
  - Their SHA-256 digests are written in the script, not beside the data.
- **The replay checks**, in order:
  - the digests;
  - the unpacking (no absolute path, no "..");
  - `host.json` of both legs (that commit, that run);
  - the current `clara_bench.py`, unchanged, with `--profile 0.7.78`, that commit and its pins, expecting exit 0;
  - `--verify-report`;
  - every point against the original report: its original status, #87/#88 WAIVED in both, GATE-170 PASS.
- **When it fails:** anything else ends nonzero, a missing fixture included. It writes the protocol
  `reference-replay.md`: digests, commands, expected and actual exit, each point.
- **The negative control** (`--self-test`): copies of the fixture with one thing wrong, each of which must fail:
  - a ZIP missing or changed by one byte;
  - a file removed inside the after leg;
  - a pin changed;
  - the original waiver turned PASS;
  - another commit;
  - not a ZIP.

  The same mechanics also run on a synthetic reference, with a positive case and the same negative cases.
- **Machine-readable result:** besides the Markdown protocols, it writes `reference-replay.json` and
  `reference-negative-control.json`: the checker's commit, the digests, each exit code (expected and actual), each
  point (original and replay).
- **Pins against git history:** before the replay, the CI job compares the fixture's pins with `git show
  e605b2e7:.github/engine-pins*.env` (re-audit of 26.11.2026, section 2.3).
- Both run in the CI job "Issue 170 — benchmark gate: negative matrix, reference replay" (Release CI and CI). Their
  protocols go into the artifact `catquizlab-gate-selftest`.
- `.gitattributes`: the fixture is `-text -diff`, so no line-ending conversion on any platform can change a byte
  the digests check.
- `docs/dev/clara-benchmark.md`: new section "Positivkontrolle mit dem Referenzlauf".

## [0.7.81] — 2026-11-23 — Version 2026112301. #171: no unserialize(); the CI's lint toolchain pinned and the same locally

No database change. One new string (EN, DE): `metadata:unreadable`.

### Why 7cb86911 (0.7.80) was red in Release CI and not in the local gate
- **The CI:** both lint jobs (PHP 8.2 and 8.3) failed on
  `classes/local/experiment_metadata.php:157: The use of function unserialize() is forbidden
  (moodle.PHP.ForbiddenFunctions.Found)`.
- **Why not before:** the line was not new. The workflows installed moodle-plugin-ci as `^4`, and on 23.11. that
  resolved to 4.5.12, with moodle-cs 3.9.2 and PHP_CodeSniffer 4.0.4, which forbid `unserialize()`. The local lint gate
  still ran 4.5.11 with moodle-cs 3.7.0 and found nothing.
- **What changes:**
  - The workflows pin `MOODLE_CI: '4.5.12'`.
  - The local gate runs exactly that version, and its first check compares the version the workflows pin with the one
    installed. If the two differ, the gate fails before anything else runs.
  - A new version of the toolchain arrives only deliberately, in both places at once.

### `experiment_metadata::history()` reads the standard log without unserialize() (#171)
- New `experiment_metadata::decode_other()` reads only:
  - JSON, the standard log's default;
  - a PHP-serialized array (the log's "jsonformat" off), and only through the log store's own decoder,
    `\logstore_standard\log\store::decode_other()`, with its warnings caught.
- An object of any class, stdClass included, is not read. The core decoder leaves it an incomplete class.
- Only oldname, newname, olddescription and newdescription are taken, each a string. A value missing, unreadable, of
  another shape (no old and new name) or not a string gives `null`.
- In the history, such an entry is shown as "(not readable)" / "(nicht lesbar)", never as a change from "" to "".
  Names still go through `format_string()`.
- Tests (`experiment_metadata_test.php`):
  - JSON and serialized arrays are read; serialized objects (stdClass, DateTime, a forged class) are not;
  - missing, empty, `null`, `N;`, broken JSON, broken serialization, foreign shapes, lists, scalars and non-string
    values all give `null`;
  - in the history, an unreadable entry is marked, and a `<script>` in a name is not shown;
  - with the log's "jsonformat" off, Moodle itself writes the change serialized (the data basis of that path), and the
    history reads it.

## [0.7.80] — 2026-11-23 — Version 2026112300. #170: the benchmark gate fails closed; the "Invalid login" of the engine-session test explained

No database change, no new string.

### On 521b961 (0.7.79)
- **Acceptance:** CLARA-like benchmark all PASS, the resume step included; classic at 50 workers PASS, the classic
  resume step PASS. One job red: engine-session, legacy candidate — "Invalid login" five times (below).
- **Release CI:** one job red — the upgrade job on 5.3/MariaDB could not reach github.com for its checkout (three
  tries, 136 s each): the runner's network, not the plugin. Rerun.

### "Invalid login" with the right password (tests/playwright/support/adaptivequiz.js, worker)
- The trace of the failed test kept the login POST: username sent, password **empty**. Moodle's password toggle
  (`core/togglesensitive`, on by default since 4.3) loads a template after the page's load event and then replaces the
  password field by its own outerHTML — a copy without what was typed. A field filled before that is emptied after the
  test had checked it. The stale-token theory of 20./21.11. was wrong; this was the cause there too.
- `login()` now waits until the toggle has replaced the field (`formReady()`; and Moodle's pending JavaScript), then
  fills, and notes for each refused try what was waited for and the lengths of the fields that went out.
- The worker's login waits for the same (`loginFormReady()`), and notes when the toggle never appears.
- Local, with the toggle's template held back 1 s: the old order 6 of 6 refused (empty password), the new 6 of 6 in.
  Worker test: the form is filled only after the toggle (`login.test.js`; fails without the wait).

### #170: the CLARA benchmark gate fails closed (`cli/clara_bench.py`)
- The data set is checked before it is judged. Each defect is named by leg, cell, file and figure, and with the points
  it fails; it fails them and the new point **GATE-170**.
  - Every required cell exactly once, no other: after load 1/5/12/25, querylog 5, faults 5, resume 5; before load
    1/25.
  - HIGHESTSUB, a pool of at least 2 500, the same in both legs.
  - Every step file there and readable.
- **Samples:** they are read on their own.
  - Parseable (only a cut last line forgiven), at least one, as many as the matrix says.
  - Inside the step's time.
  - Workers read and seen; `workers_live_max` and `throttled_samples` as the samples say; nothing above the cap.
- **Status counts and latencies:**
  - Sittings add up to their total and the step's persons, validity to the collected, executions at least the
    sittings that ended.
  - Latencies are ordered, non-negative figures.
  - 5xx and fatals counted, and 0 in the after leg.
- **Provenance:**
  - `host.json`: plugin commit = the commit under test (`--commit`), runner, CPUs, CPU model, memory, leg, set.
  - Engines: every component a resolved commit, exactly the pin of its set (`--pins-release`, `--pins-previous`).
  - Comparability: CPUs and the web PHP/FPM/database settings equal between the legs. The two runners are said to be
    two, never one machine.
- **`--verify-report`:** reads the written report back. Every point once, statuses allowed, the waiver of #87/#88
  `WAIVED` and nothing else waived, Markdown = JSON, nothing FAIL.
- **Negative matrix:** `--self-test` with 37 cases, each a complete data set with one defect injected, run through the
  command line. Every case ends nonzero, the complete one with 0. With `--protocol` it writes the table as Markdown.
- **Reference run:** profile `0.7.78` (the matrix without the resume step) holds for e605b2e7 only.
- `acceptance.yml`:
  - `host.json` with CPU model, memory, kernel, leg and set;
  - `clara-report` runs the negative matrix, then the judgement with commit and pins, then `--verify-report`.
- New job in Release CI and CI: "Issue 170 — benchmark gate: negative matrix". It is part of "CI complete", and its
  artifact is `catquizlab-gate-selftest`.
- `docs/dev/clara-benchmark.md`: mandatory matrix, raw data, sample rules, provenance, waiver semantics, limits of the
  causal statement.

## [0.7.79] — 2026-11-22 — Version 2026112201. Re-audit of e605b2e (0.7.78): a retry counted from 0, the benchmark's gate made complete

No database change, no new string.

### On e605b2e (0.7.78), Acceptance 45038234242
- **CLARA-like benchmark:** `clara-report` judged all eight points PASS (historical runs #87/#88 waived). After leg
  (release engine set, 2 502 items): 1/5/12/25 workers, query-log and faults steps, every step PASS, 2/10/24/50
  sittings collected. Before leg (previous engine set): 1 worker 0 of 1 collected, 25 workers 0 of 25 collected (18
  failed). Selector of the previous set up to 257 130 ms per question, of the release set at most 997 ms. In the before
  leg at 25 workers, 43 uncertain submissions had no side (worker's times or sitting missing) — not explained yet; the
  artefacts of that leg are needed.
- **Classic at 50 workers: FAIL** — sitting 50 lost to `submit_state_mismatch`, a real worker bug (below). 1/5/12/25 and
  the faults step PASS; classic carries the required 25.

### A retry counted its answers from 0 (worker, `run_attempt.js`)
- Sitting 50's first execution ended after 65 answers (CDP timeout under load); the retry continued the same engine
  attempt (the activity offers "Continue") and counted from 0. The next uncertain submission was reconciled as "66
  stored, the worker had 0" → mismatch → the execution failed, and the next retry again (67/0, 69/4).
- Now each execution asks the engine where it stands before its first answer (`sitting_state`) and counts on from
  there (`answeredBaseline()`; a fresh attempt has 0).
- New test fault `endexecution@N` (first execution only): the Nth answer request lost and the execution ended; and a
  load step `resume` (`RESUME_AT=W`): `lostresponse@3,endexecution@4` — each sitting loses its first execution after
  three answers, the retry's third answer has its response lost and must be reconciled as stored. In the load job for
  classic (12 workers) and in the CLARA benchmark's after leg (5 workers).
- Locally: with the 0.7.78 count the resume step fails exactly as in CI (0 of 4 collected, "9 answered, the worker had
  2"); with the fix it passes.

### The benchmark's gate (re-audit 22.11.2026, section #110)
- A step without any worker sample wrote `workers_live_max: 0`, and AK-CLARA-04 only refused `None`: now no sample is
  `None` (`load_matrix.sh`) and 0 or `None` fails the point.
- DoD-CLARA-01 (and AK-CLARA-04/-05 for the after leg) now require the whole cell set — after 1/5/12/25, before 1/25 —,
  an engine manifest in each leg, the release set after and the previous set before, different engine commits, the same
  pool, a selector time in every load step. AK-CLARA-05 also requires the resume step: each sitting retried once, for
  `execution_context_destroyed` only.
- The root cause says how many uncertain submissions of the before leg had no side, and that the cause rests on the
  others.
- `clara_bench.py`: 15 self-test cases, among them no worker sample, the 12 and 25 worker cells missing, the before leg
  without its 25 worker cell, no engine manifest, the before leg on the release set, both legs on one engine commit, no
  or a failed resume step.

## [0.7.78] — 2026-11-22 — Version 2026112200. Re-audit of 935bcceb (0.7.77): #110 CLARA-like benchmark, #168 operator inventory

No database change, no new string.

### On 935bcceb (0.7.77; re-audit 22.11.2026)
- 63 of 63 jobs green (Release 25, Worker 7, Interface 7, Acceptance 24). #136, #164, #169 closed by the auditor.
- On 07bb3e97 the release CI had two red upgrade cells: `rsync` skipped version.php of the same size and second;
  github.com refused composer a clone. Both fixed in `.github` before (`--checksum` + `diff -rq`, `install-plugin-ci.sh`).

### #110 — the CLARA incident as a benchmark (acceptance jobs `clara-bench`, `clara-report`)
- HIGHESTSUB with a pool of about 2 500 items, as CLARA's run #87. Release engine set: 1/5/12/25 workers plus a
  query-log step and a faults step, gated. Previous engine set: 1 and 25 workers on the same seeds, not gated — what
  the incident looked like. `clara_bench.py` writes `clara-bench.json` with every figure and `clara-bench.md` with the
  root cause from the figures, and judges the eight open points: database errors, web/PHP limits, database limits,
  AK-CLARA-01/-03/-04/-05, DoD-CLARA-01. A point passes only on data; the historical runs #87/#88 are waived as operator
  evidence, never reported as tested.
- `load_matrix.sh`: `POOL`, `QUERYLOG_AT` (a step with Moodle's query log on, before the faults step); per step the
  database (`db_health.php`) and every uncertain submission (`cdp_timeline.php`). A step fails on a deadlock, an
  exception of the database layer, counters it could not read, a submission without a side (in the faults step: causes
  other than those injected), a trace INSERT not measured in the query-log step (`load_step_verdict.py --extras`; 56
  self-test cases).
- `classes/local/cdp_timeline.php` (AK-CLARA-01): every uncertain submission to the millisecond — the worker's click,
  its wait, its question to the server (worker: new fields `postedat`, `waitedms`, `reconciledat`), the server's
  request line of that POST, the engine's trace — and its side: not received, not delivered (client), server slow,
  server error, or unattributed.
- `classes/local/db_health.php`: limits (max_connections, timeouts), counters before and after (PostgreSQL
  pg_stat_database; MySQL/MariaDB SHOW GLOBAL STATUS), DML exceptions of the step's requests by class.
- `load_sampler.php`: workers live and playing, the limit in force, the safety cap, throttled — every sample.
- Every step starts with the load guard released (`GUARDWAIT`, default 900 s, waited for and said): a throttle the step
  before set off held the next one (local run: 5 workers played as 1–2 after a faults step). The query-log step runs
  before the faults step for the same reason.
- `.github/scripts/server-limits.sh`: PHP asked through the web server, PHP-FPM, Apache, gateway, database.
- Request lines carry `maxexecution` and `sapi`. `request_report.php`: `memorylimit` is now the web requests' own;
  until 0.7.77 it was the command line's (1024M where the web server had 512M), `clilimit` beside it.

### #168 — the operator's inventory (AK4)
- `cli/progress_provenance.php`: the installation (wwwroot, database, plugin and engine version, read at) and
  `exposure`: per experiment the recorded exports and research packages, and how many found sittings a later one
  carries; browser downloads are said to be unrecorded. `docs/dev/fortschritt-provenienz.md`: one command per
  installation, what goes into the issue, the risk-waiver wording if the inventory is waived.

## [0.7.77] — 2026-11-21 — Version 2026112102. Re-audit of a1a0b685 (0.7.76): #169, #110 accounting, #136 AK 5 equality matrix, #164 AK02, #168 provenance

Database: new table `local_catquizlab_provenance` (upgrade step 2026112102). New strings: `package:failed`,
`population:excluded` (EN/DE).

### On a1a0b685 (0.7.76)
- Release CI, Worker CI: success. Acceptance measurements: **24 of 24 jobs success**, among them classic, allsubs,
  highestsub and control at 1/5/12/25/50 workers (classic 48 minutes; GitHub API, run 44943637490). Their step
  verdicts are in the jobs' artefacts, not read here.
- Interface end-to-end: legacy and moodle53 83/83, all four screen-reader jobs green; **moodle5 82/83** — the one red
  test is #169.

### #169 — the research package test raced the package (`tests/playwright/downloads.spec.js`)
- The package was built before the page was read again; the test expected "Queued/Being built" and found the ZIP.
  Now every state is allowed — exactly one new entry, queued, building or ready, never failed — the test drives it to
  ready (the build task, then a reload, at most ten times) and downloads and checks the ZIP: manifest schema,
  codebook against the tables, every table's SHA-256 and header, reproducibility runs, the reanalysis files, the
  reference CSV. A second path: ready at once. Negative: an empty and a cut ZIP throw; without the package link no
  attachment. No waiting time made longer.
- The list says each entry's state (`data-state`, `data-file`), and a failed build: "Failed; tried again at …".

### #110 — every execution and sitting of a load step accounted for (`cli/smoke.php`, `cli/load_step_verdict.py`)
- smoke.php's summary counts executions (total, failed, navigation, by cause with capacity flag, each failure listed)
  and sittings (queued, running, collected, failed, cancelled, other; each failed sitting with its cause).
- The verdict checks the accounts first: states add up to the total, the total is what was queued, failures add up to
  their causes, every failure listed, no unexplained cause (`''`, `none`, `unknown_failure`). PASS only with all
  sittings collected and none open or failed. CAPACITY reads "NOT SUSTAINABLE at N workers" and is never a release
  PASS; `--safe-load FILE --required N` exits 1 when the matrix carries fewer workers than required (load_matrix.sh:
  `REQUIRED_SAFE`, default 25). 47 self-test cases, among them a missing cause, sums that do not add up, open and
  failed sittings.

### #136 AK 5 — the equality matrix valid | invalid | unknown | all (`classes/local/output_agreement.php`)
- `smoke_outputs_agree()` moved into a class and extended: all four filters; per filter the same sitting ids in the
  analysis, the CSV and the JSON (no id twice), strategy, validity state and verdicts, SE, TI@n, items, the engine's
  end, stop text, end and terminal codes and verdict, the limits broken, the engine's own count; per scale result the
  steps' count, SE, verdicts and **the engine's own reasons** (new column `enginescalereasons`, codebook entry; e.g.
  `max_questions_exceeded`); the step table against the analysis; the plots of overview and global tab per filter.
  Across the filters: valid, invalid and unknown disjoint, together all, each sitting under its own state. Per
  sitting: its engine progress is its own (#168), and no progress is stored with two sittings of different items.
- `tests/output_agreement_test.php`: a deterministic experiment of two real strategies (fastest, allsubs), lengths 12
  to 18 against a maximum of 15, invalid, unknown and engine-rejected (`max_questions_exceeded`,
  `maxquestionsreached`) sittings with exact reference sets per filter; negative: a foreign progress, a duplicated
  progress (two sittings), a reordered progress (suspect), a broken partition — each found.
- The fixture of the research package test is now a trait (`tests/fixtures/sittings_experiment.php`).

### #168 — whose engine progress a stored sitting carries (`classes/local/progress_provenance.php`)
- Rules v1: verified, mismatch, suspect, notreconstructable, notassessed (items from the sitting's own question usage
  against the progress' played questions).
- `cli/progress_provenance.php`: read-only inventory (counts, ids, the part last changed before 0.7.75, fingerprint
  before and after — exit 3 if the database changed); decisions as rows added, never changed: record, exclude
  (left out of every analysis, export and count; the population says how many), include, rederive (only from the
  engine's own progress, provably the sitting's; the stored trace kept with its SHA-256), revert (byte for byte).
- Development site: 18 603 sittings, 3 mismatch (8158, 8160, 8161 — the three known), re-derived; the output check of
  their experiment from 13 disagreements to none. DoD 1: the two read-progress tests fail on the 0.7.74 collector and
  pass on this one (new: no fallback to another person's row under the activity attempt's number).

### #164 AK02 / DoD02 — the request time taken apart, from measured counters (`classes/local/trace_decomposition.php`)
- Per request at its edge (`request_trace`): database time of all queries (`perf_get_queries_time()`), reads, writes,
  session lock waited and held (`$PERF->sessionlock`).
- The engine trace's own INSERT: timed by Moodle's query log (`dboptions['logall']` while
  `$CFG->dataroot/catquizlab-querylog` exists; `trace_report.php --querylog=on|off`; `acceptance-setup.sh` writes the
  line into config.php), matched to its trace by the request id. The engine computes `requestms` before it writes;
  the write is in no trace — now measured apart, without touching the engine.
- Per sitting: the worker's runtime less the server's busy time for it (union of its requests' intervals) — browser,
  CDP, navigation, network.
- `trace_matrix.sh`: after the 2 × 2 a query-log cell per strategy (`PERSIST=1`, default). `trace_matrix_check.py`:
  fail closed — in every cell server and client measured whole, in the query-log cell every trace INSERT; the
  query-log cell missing or the log on in a comparison cell is a finding; `report.md` gets the table (p50/p95/p99, n).
  42 self-test cases.

## [0.7.76] — 2026-11-21 — Version 2026112101. CI on d0916f86 (0.7.75): 21 of 24 acceptance jobs green; a sign-in that typed into a form still starting up; the runner lost at 50 workers

No database change. No new string. Nothing in the plugin's PHP changed.

### On d0916f86
- Release CI, Worker CI, Interface E2E: success. Acceptance 21 of 24: **allsubs and control PASS up to 50 workers**
  (allsubs: 50 of 50 collected, 50 valid; the output comparison that found the wrong progress in 0.7.74 now agrees),
  traces, scheduler, migrations, costs, five of six engine-session jobs, the release manifest.
- **classic and highestsub**: GitHub's annotation "The hosted runner lost communication with the server", after 79 and
  74 minutes in the matrix step — by its length presumably the 50-worker step, the last and longest; no log, no
  artefact to say so. Not a verdict of the matrix: the runner's own agent starved or was killed.
- **engine-session legacy release**: the second learner refused three times ("Invalid login"); the database had the
  right password, nothing locked (`--verify-learners`, 0.7.74).

### Sign-in (`tests/playwright/support/adaptivequiz.js`)
- Each try now checks that the form holds what was typed before it submits. Locally, on the login page of a fresh
  session, a field was empty again right after filling it in 2 of 5 tries (the page's own scripts still starting) —
  a right password then reads "Invalid login". The form is filled again until it holds both, after the page's network
  is idle; each refill is counted.
- After three refused tries, two more with the context's cookies cleared (a fresh session: Moodle also says "Invalid
  login" for a form token its session does not know). Every try that did not get in is recorded — message, token
  sent, session cookie before and after, typed or not, refills — in `artifacts/signin.jsonl` and the test's output,
  and in the error after five.
- The acceptance workflow now uploads the Playwright output of engine-session and engine-migration (screenshots, trace,
  error context, `signin.jsonl`): it lies under `artifacts/`, the workflow copied `test-results/`, which is empty.

### Load job (`acceptance.yml`)
- Before the matrix: the runner's agent (`Runner.Listener`, `Runner.Worker`) out of reach of the OOM killer and ahead
  in the CPU queue; the matrix and everything it starts (smoke, workers, browsers) at `nice 10` and first in line
  for the OOM killer. A browser killed that way fails its execution, and the step's verdict says so.
- `vmstat` every 30 s into the job's evidence, for the next step that goes wrong.

## [0.7.75] — 2026-11-21 — Version 2026112100. A sitting could carry another person's engine progress; found by the output check of #136 AK 5 on cd4a6dfc

No database change. No new string.

### The defect
- `attempt_collector::read_progress()` looked up the engine's progress row under two numbers — the sitting's CAT
  attempt (`local_catquiz_attempts.id`, the key since local_catquiz 1.2.1) and, for older engines, its activity
  attempt (`adaptivequiz_attempt.id`) — and took the newest row. The activity attempt's number is also the id of some
  other CAT attempt; where that one's progress row was newer, the sitting was collected with **another person's
  progress**: its played questions, scale states, responses and ability path, the step-level export and the test flow
  built from them. The engine's own results (items, SE, ability, end) were the sitting's.
- CI cd4a6dfc (0.7.74), the 50-worker steps: highestsub sitting 89 with 46 steps of another, still running sitting for
  its 65 items ("TOO SHORT … answered 46"; by scale steps {24: 20, 25: 26}, results {17, 26, 22}); allsubs sitting 56
  with 105 steps of another for its 105 (by scale one apart). The output comparison (0.7.72, #136 AK 5) caught both;
  the steps of 0.7.74 named the scales and showed that neither sitting was resumed.
- Locally, of 317 stored sittings on the development site 3 carry a progress other than their own CAT attempt's;
  re-collected with the 0.7.74 lookup, 131 would. It takes parallel sittings and two counters that meet; with one or
  a few workers it rarely happens, which is why only the 50-worker steps showed it.

### The fix
- Only the sitting's own CAT attempt (the activity attempt's number only where there is none, an engine before 1.2.1),
  and in both cases only rows of the sitting's own person.
- `tests/attempt_collector_test.php::test_read_progress_is_the_sittings_own`: another person's CAT attempt numbered
  like the sitting's activity attempt, with the newer progress row — red with the 0.7.74 code (it read [91, 92]),
  green now ([11, 12, 13]).
- Sittings collected before 0.7.75 keep what they were collected with; a re-collection reads the right row.

### Everything else on cd4a6dfc: green
- Release CI, Worker CI, Interface E2E (with the screen-reader jobs): success. Acceptance: 22 of 24 jobs green —
  classic and control PASS up to 50 workers (no failed execution, no load guard trip on this runner), allsubs and
  highestsub PASS up to 25, the trace matrices, the scheduler, every engine-session job (moodle5 candidate included),
  the three migrations previous → release, the four cost jobs, the release manifest.

## [0.7.74] — 2026-11-20 — Version 2026112001. CI on 0.7.73 read: two broken run blocks, the manifest's sort, a git race; the open findings made readable

No database change. No new string.

### Broken by 0.7.72/0.7.73 itself, found on GitHub (no local gate read the workflows)
- `ui-e2e.yml`, step "Verify exact Interface E2E engine commits": the closing quote of its last `echo` was lost in
  0.7.73 — "unexpected EOF while looking for matching `"'", all three interface jobs red, the screen-reader jobs
  after them without their snapshots.
- `acceptance.yml`, the trace matrix step: a stray quote after `exit $rc` since 0.7.72 — both trace jobs red with the
  same message, after the matrix itself had run: on 0.7.73 every cell PASS, the checks by sequence clean, selector p50
  32–52 ms (the span `strategy`, n 252 per traced cell). On 0.7.72 bash reached the quote after the rule's findings.
- The local lint gate now runs `actionlint` (with shellcheck on every run block) over `.github`, `bash -n` over every
  shell script, and the self-tests of the three Python checks.

### Release manifest
- "TypeError: '<' not supported between 'NoneType' and 'str'": a job without the engine (None) and jobs with commits in
  the same set could not be sorted. Sorted as text now; checked against made-up manifests, the pin check included.

### engine-migration (legacy): `rm: cannot remove …/mod/adaptivequiz/.git: Directory not empty`
- Fetching a commit that is not the branch head (the previous set) can start git's automatic gc in the background,
  still writing into `.git` while the script removes it. `fetch-engine.sh` turns automatic gc and maintenance off for
  its clones and tries the removal again for a few seconds; it fails with a message if `.git` stays.

### Load: the 50-worker steps of classic and highestsub
- classic@50: "no valid sitting" — with sittings still in play `smoke.php` stopped before it counted the
  engine's verdicts. It counts them now (read, not compared). The step stays FAIL all the same: one
  `submit_state_mismatch` remains, despite the late-answer reconciliation of 0.7.73; its text is in the step's
  `*-smoke.json` (`executions.failures`).
- highestsub@50: all 50 sittings ended (886 s), and the comparison of the outputs found one sitting whose items per
  scale differ between the steps and the scale results ([17,19,29] against [20,20,25], 65 items either way). A real
  disagreement, not yet explained; the message now names both counts by scale and the sitting's executions (resumed or
  not), so the next run says which scale and whether a resumption is involved.

### engine-session (Moodle 5.2, candidate): "Your login info may be incorrect" three times
- The seed reported nothing wrong. `engine_session_seed.php --verify-learners` reads each learner of the session as the
  database has them (exists, auth, suspended, confirmed, password valid, locked out, failed logins); the browser test
  adds it to the error when a learner cannot sign in.

## [0.7.73] — 2026-11-20 — Version 2026112000. CI on d23b39c0 (0.7.72) read and fixed; the engine pins moved to the heads of 20.11.2026, a candidate set that follows the heads unpinned, the old set as "previous"

No database change. No new string.

### Engine sets (#136, re-audit 16.10.2026 AK 5)
- `.github/engine-pins.env` (release) moved to the heads of 20.11.2026: legacy local_catquiz `2b39e3c` (2026111707),
  mod_adaptivequiz `4869fc5` (2026111704), catmodel `fee42fd` (2026111707); Moodle 5 local_catquiz `6be6852`
  (2026111708), mod_adaptivequiz `8488f74` (2026111706), catmodel `9a07cca` (2026111708); local_wunderbyte_table
  `d45e1ea` (2026111600). Checked locally on Moodle 4.5 before pinning: the plugin's PHPUnit suite (1199 tests), the
  engine-session browser test (two attempts in one session, purge, item change, usage probe) and `--change-items`.
- Why pinned at all: the engine's branches moved three times in 26 hours (19.11. 07:18 and 23:22, 20.11. 09:37–09:45);
  a job taking the head it finds tests another engine than the job before it, with nothing in the plugin changed — two
  runs of one commit would no longer be comparable. The commit is what makes them so; the manifest names it.
- `.github/engine-pins-candidate.env` (new, replaces `engine-pins-interface.env`, a second pinned set a month behind):
  the branch heads at the moment of the run, not pinned — the candidate legs of the worker E2E and of `engine-session`
  say the same day that a new engine state breaks the lab, and their manifests name the commits they found.
- `.github/engine-pins-previous.env` (new): the release set until 0.7.72. The upgrade test now runs previous → release
  (`engine-migration`), the cost comparison previous against release (`engine-bench`).
- `fetch-engine.sh`: writes `engine_set release|candidate|previous|heads` into the manifest; checks that the parts of a
  set fit each other (each part's `$plugin->dependencies` against the versions fetched) and stops with exit 3 and both
  versions when not — a head pushed before the one it needs; fetches submodules one by one and leaves out one whose
  recorded commit its remote does not have, with a warning and a manifest line (local_catquiz from 2026111706 records
  the hub host at `ec77e605`, which moodle-catquizcentralhub_host does not serve: "not our ref").
- The release manifest of the acceptance workflow checks every job of the release set against the pins of its line
  and fails on a difference. The interface E2E reads the commits it verifies from `engine-pins.env` instead of a copy
  in the workflow, which had fallen behind.

### The engine's new end codes (local_catquiz #172, #64; mod_adaptivequiz 2026111701)
- Engine status 12 (`error`, a general error stored as such) and 13 (`stopscalescomplete`: every measured scale done by
  its own stop rule after the minimum); the host's codes `scalescomplete` and `noeligiblebeforeminimum`. Status 13 and
  `scalescomplete` are `subscale_rule_satisfied` — a planned end — and before the minimum `ended_before_minimum`;
  `noeligiblebeforeminimum` is `no_eligible_item_before_minimum`; status 12 is an engine error, never a valid result.
  `tests/result_validity_test.php` covers each.

### CI d23b39c0: what was red and why
- **engine-session, release × 3**: `--change-items` exit 1 against local_catquiz `ee1f096` — the release engine kept its
  runtime pool in a session cache (`adaptivequizattempt`, invalidated only by `changesinadaptivequizattempt`): an item
  deactivated in its scale and the new difficulties stayed in the warm pool. The test found what it was written for
  (#136 AK 3); the engines since #146 rebuild the pool on these events. With the new release set it passes locally.
  The browser test now shows what the seed script printed when it fails, not only "Command failed".
- **trace cold/warm**: "21 item(s) chosen, 20 selector span(s)" in every sitting. The rule counted every next_item
  trace as a selection; the release engine names the request of the last answer next_item, though it chooses nothing.
  `trace_report.php` now lists each sitting's traces in order with their selector spans (`sequence`), and
  `trace_matrix_check.py` checks them in order: first_item and every next_item one span, except the last trace that
  ended the sitting; complete none; never two. 32 self-test cases (24 before).
- **load allsubs@50, highestsub@50**: at 99.5 % CPU, request p95 31 s and 41 s, the browsers' submissions ran into
  their 60 s limit (`submit_cdp_timeout`), the load guard tripped and asked the workers above 25 to stop, and the step
  could not end in its 40 minutes. smoke.php stopped at its navigation check before comparing anything, so the step
  only knew "error". The same code and engine as the green run on ca851469; this runner was slower from the first step
  (highestsub at 1 worker 60 s against 47 s, mean request 181 ms against 114 ms).
  - smoke.php writes every failed execution (cause, whether it is an overload cause, its text, up to 200) and the load
    guard's trips and drains into the summary; with sittings still in play after the limit it says "overload" and
    compares nothing (the run is moving); with navigation failures it checks every collected sitting first and says
    "navigation" at the end.
  - `load_step_verdict.py`: such a step is CAPACITY only as overload answered as designed (#110 AK 3) — the guard
    tripped, every failed execution failed for an overload cause and none for another, no 5xx, no fatal, a valid
    sitting, more than 5 workers; otherwise FAIL with its reasons. 29 self-test cases.
  - highestsub@50 also had nine `submit_state_mismatch` and one `unknown_failure` — FAIL under this rule as well. The
    likely cause of the mismatches: a submission the browser gave up on still ran on the server (queued, or holding the
    session) when the worker asked the server, which said "not stored"; stored a moment later, the worker counted one
    answer too few and the next reconciliation found two more. The worker now asks again once back in through the
    activity page (behind the session's lock): one more than it counts is that late answer, counted once
    (`storedlate`, recorded as a reconciliation); anything else ends the execution as before. Proven by unit tests,
    not reproduced end to end here: the delay is on the server, which a browser-side fault cannot make.
  - The load guard decided and drained concurrently: two heartbeats in the same second each logged "load_throttled",
    three drains asked 15, 6 and 21 workers to stop at a limit of 25 (the same ones counted twice). Both now under a
    lock; the drain reads the workers under it.

## [0.7.72] — 2026-11-19 — Version 2026111901. The critical-friend re-audit of 19.11.2026 on ca851469: load steps judged from what they left (#110), the trace matrix fail-closed (#164), the engine's item freshness tested and judged (#136 AK 3), every output compared (#136 AK 5)

No database change. One new string (EN/DE).

### #110 — every step of the load matrix judged from its evidence
- On ca851469 "control" failed in all five steps with every sitting collected, and "allsubs" at 50 workers failed with
  all 50 collected and valid. Correlated from the artefacts: control's design ended every sitting after four questions
  with SE ≈ 1.02 above its `se_max` 1.0 — invalid by definition, "Results report no observations"; allsubs@50 had 42 of
  50 in the 40 minutes, the other eight still answering and collected 35 s later, on a 4-vCPU runner at 100 % CPU (p95
  of the requests 0.7 s at 5 workers, 23.5 s at 50). A test design error and the runner's capacity — no 5xx, no fatal,
  no failed sitting.
- `cli/smoke.php --summary=FILE` (with `--stall`): what the test came to, however it ends — queued, collected and
  failed at the limit and after it, every sitting open at the limit with its answers so far and the seconds since the
  last one, held back, still in play, the validity of every collected sitting, the verdict.
- `cli/load_step_verdict.py`: PASS, CAPACITY (every sitting collected and valid, nothing failed, stalled, held back or
  left in play, some only after the limit — not at 1 or 5 workers) or FAIL with reasons; the safe load per mode in
  `safe-load.txt`; a self-test of 20 cases, run before every load job. Invalid sittings are counted and named; a step
  fails only when none is valid. The verdict, the smoke summary and the step's engine traces are in `matrix.jsonl`.
- The control mode's `se_max` is 1.5: still four questions, valid by the engine's definition.
- `cli/load_matrix.sh` and `cli/trace_matrix.sh` play with `--keep`, read the step's engine traces and records, then
  delete it (`cli/delete_experiment.php`, new): `smoke.php` deleted the engine traces with the experiment before the
  report read them.

### #164 — the trace matrix fails closed
- `cli/trace_report.php --json`: every map an object, also when empty (an empty PHP array became a JSON list, and the
  matrix's inline Python broke on it, printed the traceback and went on); per lab sitting its traces by kind and the
  item selections in them (`bysitting`); every trace of no lab sitting with whether its engine attempt still exists
  (`unlinked`); the selections in all.
- `cli/trace_matrix_check.py` (new): each cell — files there and readable, smoke passed, no 5xx/fatal, maps as maps; no
  trace with tracing off; with it on every answer request mapped onto exactly one next_item/complete trace, the first
  request onto one first_item trace, every item selection onto its selector span, every trace linked except the
  preparation's dry run — and the whole 2 × 2 of every strategy REPEAT times. 24 failure cases as a self-test.
- `cli/trace_matrix_compare.py`: a missing pair, an empty sample, an unreadable file or a list for a map is a problem in
  the report and exit 1 (it skipped a missing pair before); a self-test of 4 cases.
- `cli/trace_matrix.sh`: the inline Python replaced by the check; any finding fails the job. `acceptance.yml` runs the
  self-tests before the matrix and keeps the report in the job summary whatever the outcome.

### #136 AK 3 — what the engine knows of its items, and how old
- `cli/engine_session_seed.php --change-items` reads the engine's runtime pool warm, shifts every difficulty of
  activity A with the invalidation the engine's own save triggers, makes one item nobody was asked inactive through
  the engine's own call (`catscale::add_or_update_testitem_to_scale()`), and reads the pool again: the item was in it,
  is out of it at once, no difficulty older than the change. `engine_session.spec.js` then checks that no later
  question of either learner in A is that item.
- `--usage-probe` at the end: the pool's usage numbers as cached against the same pool built from the database — how
  many items, how many answers behind (locally: 3 of 19 items, 6 answers); never ahead.
- `docs/dev/engine-aktualitaet.md`: the four sources of the engine's item data, how old each can be (runtime pool until
  an item/parameter/scale event; usage numbers and the question bank's hidden/draft up to 600 s; the personal history
  until the person's next attempt start), what each feeds (balancing — not playable in the lab — and pilot items; the
  lastplayed penalty), and what the lab shows.
- The exposure block of the results says where its numbers come from: the sittings' own steps, never the engine's
  cached usage counts (`exposure:source`, EN/DE).

### #136 AK 5 — every output says the same
- `cli/smoke.php` compares, in every smoke run (Worker CI with both engine sets on every stack, the load matrix), under
  the filters "valid" and "all": the analysis the tables read, the CSV and JSON exports of the sittings and of the scale
  results, and the plots of the overview and global tabs as rendered. The same filtered sample; per sitting validity
  state and verdicts, SE, TI@n, the engine's end (finished, end code, terminal code), the limits broken
  (`max_questions_exceeded` among them), the engine's productive count against its own record; per scale result the
  items administered against the steps (the actual scale exposure); the plots' points against the analysis. Any
  difference fails the run.

## [0.7.71] — 2026-11-18 — Version 2026111802. The final round of the re-audit of 18.11.2026: an acceptance workflow for #110, #136, #137, #149, #163 and #164, the complete R re-analysis (#157), the single-subscale mode plot (#144), one read-only inventory, a release manifest of every gate job, skips checked

No database change. One behaviour fixed (run reset, below); everything else is new evidence and its tooling.

### Release gate (re-audit 18.11.2026, sections 3 and 4)
- New workflow **Acceptance measurements** (`.github/workflows/acceptance.yml`), part of the gate with Release CI,
  Worker CI and Interface end-to-end: jobs `scheduler` (#163, #149), `load` (#110), `trace` (#164), `engine-session`,
  `engine-migration`, `engine-bench` (#136/#137) and `manifest`. Every job uploads what it measured and fails on a
  broken condition. Setup in `.github/scripts/acceptance-setup.sh` (Moodle, the pinned engine set, Apache + PHP-FPM
  with `memory_limit=512M`, mod_status).
- **Release manifest** (`.github/scripts/release-manifest.sh`): per job the plugin commit and version, Moodle branch,
  commit and version, the engine set with local_catquiz, mod_adaptivequiz, catmodel and wunderbyte_table, PHP, web
  server, database, Node, npm, browsers, OS. Written by every job of all four workflows (artefacts `manifest-…`); the
  job `manifest` of the acceptance workflow puts them into one `release-manifest.json`, the other workflows' once their
  runs on the same commit have finished, and names what is missing. Fails when a job tested another plugin commit.
- **Skips checked**: the release PHPUnit jobs run with `--fail-on-incomplete --testdox`; `.github/scripts/phpunit-skips.py`
  reads every skipped test by name and fails the job unless `.github/phpunit-allowed-skips.txt` lists it with a reason.
  The list is empty (the last skip of the gate was the R re-analysis without R).
- **VoiceOver**: the three VoiceOver jobs, of which GitHub repeatedly started none or only some ("not acquired by
  Runner"), are one job on one macOS machine that walks the three stacks' pages in turn and fails after all of them
  (`screen-reader-voiceover`); NVDA stays a matrix of three.
- **One read-only inventory** (`cli/acceptance_inventory.php`, `classes/local/acceptance_inventory.php`): plugin
  version and schema, status sums, due versus actually claimable, holder and order of the execution line, the circuit
  breaker's pause reason from the run manifest, worker/claim/lease contradictions, orphans and duplicates, collected/
  cancelled/failed disjoint, result, provenance and export counts, task state and the last dispatch diagnosis; counts
  its own database writes (must be 0). Text or `--json`.

### #163 — the scheduler under real parallelism
- `cli/scheduler_check.php`: five experiments (a backlog of 1 200 due sittings held by the circuit breaker, A and B with
  two runs, S, C held by the breaker), 11 and 25 real workers, PostgreSQL and MariaDB; A stopped while it plays and
  resumed, C released while B holds the line, S stopped while it plays; 30 minutes of polling on a fake clock in which
  nothing may change; S resumed and played to the end. Every 3 s: one holder at most, nothing in play beside it, the
  backlog untouched, stopped means out of the line. At the end every sitting collected once, the backlog never started
  and closed by its stop, the line empty, the inventory without contradiction. It does what the pipeline tick does
  every minute — including collecting traces that arrive after their sitting ended (#138) — and waits for those.
- `cli/claim_bench.php` in the same job: the claim's query budget and its plan, 11 and 25 claimers.

### #110 — load, faults, resources
- `cli/load_matrix.sh`: per mode (CLASSIC, ALLSUBS, HIGHESTSUB, a short control mode) 1/5/12/25/50 real workers; a
  fault step at 12 workers (a lost response, a lost request, a response too late per sitting; nothing answered twice);
  every step's figures in `matrix.jsonl`; fails on a sitting not played to the end, a 5xx or a PHP fatal.
- `cli/load_sampler.php`: CPU busy and I/O wait, disk MB, browser processes and memory, Apache busy/idle (mod_status),
  database connections and waiting sessions. `cli/request_report.php --raw`: every request with its duration;
  duration statistics.
- `docs/dev/abnahme-messungen.md`: what each job shows, what ran locally, and the wording of the historical waiver for
  the original HTTP-500 logs, which are not available.

### #136 / #137 — the engine in the browser
- `tests/playwright/engine_session.spec.js` with `cli/engine_session_seed.php`: two attempts in one session, a second
  learner, purge, the cache's TTL waited out (610 s in CI), and — new — the stored difficulty of one activity's items
  shifted with attempts open (`--change-items`); the engine's record of every attempt counts the items the activity
  counts. On every stack and both engine sets.
- `tests/playwright/engine_migration.spec.js`: attempts left open across the in-place upgrade release → candidate.
- `cli/engine_bench.sh`: a sitting's cost by length (10/50/100/150) and pool (100/500/1000), release against candidate.
- `tests/playwright/support/adaptivequiz.js`: sign-in tried up to three times when the login page answers "Invalid
  login" for the right password (a stale form token on a cold, recorded page), with the page's message when it fails.
  The seed fails when it cannot write its file, instead of leaving an older one to be read.

### #144 — the mode plot with one shared subscale
- `tests/playwright/mode_single_subscale.spec.js`, `cli/seed_modes.php --single`: two shared subscales (ten points)
  and exactly one (five points); signed errors, zero axes, 45° line through (0; 0), tooltips, keyboard, and SVG, PNG,
  PDF, CSV, JSON from the same points. `scatter_chart::add_zero_axes()` draws both zero axes (`data-region`
  `zero-axis-x`/`zero-axis-y`, `identity-line`).
- `tests/mode_plot_language_test.php`: every string of the plot in German, not English, with the same placeholders.

### #149 — logs already written
- `cli/scan_logs_for_secrets.php` (`classes/local/log_scan.php`): the operator's scan of existing logs (also rotated
  and gzip), counts, categories and hours only, never a value; `--redact-to` writes a copy without values. Tested on
  synthetic logs of every format (`tests/fixtures/logs149`, `log_scan_test`, acceptance job `scheduler`).
  `docs/dev/log-datenschutz.md`: the operator's process, or an explicit risk waiver.

### #157 — the R re-analysis, complete
- Recomputed from the raw tables, no longer "not reproduced": the scale results with an administered item (steps ⋈
  items' assigned engine scale ⋈ the new package table `scale_maps`, so also those the engine gave no estimate), scale
  coverage and its counting chain, the reasons a scale result was left out, the spread per strategy, the item count
  classes, and the comparison of flows (every counted sitting's estimate and SE after each step); plot data for the
  item plots and the flows. The validity filters `invalid` and `unknown` are supported for the subscales
  (`estimated_profiles.validitystate`). Robustness uses valid scale results of valid sittings whatever the filter, as
  the dashboard does.
- `research_package_test`: 2PL and GPCM, with and without a baseline, one subscale only, 625-question sittings, two
  replications, valid/invalid/unknown sittings; filters valid, all, invalid, unknown; every row PASS, nothing
  NOT_REPRODUCED; a bias, a changed step and a broken scale-map join each turn it red.
- The package writes `scale_maps` last, in the codebook's order (the manifest listed it before `attempts`).

### Fixed
- **Worker CI on 995b4a7 (0.7.70), legacy, both engine sets: FASTEST "No attempt was played to completion".** The
  smoke test found two workers "already running" — the last of the step before, which leave when the queue is empty —
  and started none; nobody took the queued sitting for four minutes. `cli/smoke.php` now does while it waits what the
  pipeline tick does every minute: reaps workers whose process is gone and fills the free slots.
- **A run reset left the twins' claims and the attempt history behind.** Provisioned again, every twin was found
  "provisioned before" and the history mixed two lives of the run. Reset and its preview now include them, deletion
  removes them, and a claim whose person is gone is replaced (`run_lifecycle`, `run_cleanup`, `person_generator`,
  `tests/run_reset_claims_test.php`).

## [0.7.70] — 2026-11-18 — Version 2026111801. The lab's deletions against a crossed running attempt (adaptivequizcatmodel_catquiz #11), taken over; a drowned-out VoiceOver announcement asked again

No database change, no change of behaviour.

A snapshot `main-20261117001` carried this test as "0.7.65", version 2026111700 — after 0.7.65 (2026111501) was
released and above 0.7.69 (2026111603), so an installation that had it would refuse 0.7.69 as a downgrade. 0.7.70
takes the test over with a version above both; nothing else of that snapshot differs from 0.7.64. Not 2026111800:
that number was on the first ZIP of 0.7.64 (15.11.2026) before the numbering went back to 2026111500.

- New `tests/engine_isolation_test.php`: a run whose activity has a real running attempt of one of its people, and an
  activity outside the lab with a real running attempt of somebody else, their CAT attempt numbers crossed. Deep
  purge, run reset, reset and rerun, and the same deletion again each take the run's footprint and leave the other
  attempt value for value as it was (every field of every row), create no new orphan, and the other person goes on
  to the next question. Red when the adapter deletes progress by the activity attempt number.
- Run here by the plugin's PHPUnit on every stack of the matrix, and by the mandatory job "CatQuizLab integration"
  of adaptivequizcatmodel_catquiz (both lines).
- Its coverage is named in the class docblock (`@covers`) like every other test here; the `#[CoversClass]`
  attributes between docblock and class hid it from the Moodle sniff (one warning, which fails the lint gate).

### Screen reader: an announcement drowned out by the hint before it (#159 DoD5)
- Interface end-to-end on fd478bd (0.7.69), VoiceOver on moodle5: of the item model's twelve controls, the second
  Help button was heard only as "You are currently on a button. To display a list of options, press
  Control-Option-Space …" — the usage hint of the combobox before it, which VoiceOver spoke after the focus had moved.
  The button itself was not heard at all, so the test found no name. The retry then lost VoiceOver's connection to
  System Events (-609). The same page passed with VoiceOver on moodle53 and with NVDA on all three stacks.
- `tests/screenreader/walk.js`: when all that was caught for a control is a VoiceOver usage hint, the reader is asked
  once what has the keyboard focus (VoiceOver's "describe the item that has the keyboard focus", VO-F4), as a user
  would; its answer is checked for name, role and value as before. Both captures go into the artifact
  (`askedagain`). NVDA is unchanged. A control without a name still fails.
- The rest of that run's red VoiceOver jobs never started — legacy in both attempts, moodle5 in the second: GitHub
  had no macOS runner for them ("The job was not acquired by Runner of type hosted even after multiple attempts").
  Nothing in the code; they need a new run.

## [0.7.69] — 2026-11-17 — Version 2026111603. CLARA read-only snapshot of 17.11.: what it could not tell, told; a stopped experiment no longer "Finished"

The read-only snapshot of CLARA (17.11.2026, 20:30 UTC, 0.7.67) found three runs "running" with 87 sittings due, no
worker, no entry in the execution line — and could only say the failures were "compatible with" the circuit breaker.
It also found six crashed workers still holding a sitting. 0.7.69 answers the first in one command and puts the second
right; on the way, a new browser test found "All experiments" calling a stopped experiment "Finished". No change to
the database.

### Why waiting work is not played, run by run (#110, #133, #163)
- `cli/diagnose.php` lists every run with sittings waiting or in play and says, with the conditions the execution
  line and the claim use and in their order, why it is or is not played: being deleted, not ready, paused by the
  circuit breaker (cause, failures, and "Clear the errors and continue" on the run's page as the way out), paused by a
  person, waiting out a retry delay, not yet in the line (the next tick adds it), waiting in the line behind the
  holder, or claimable now. A count per verdict on top; `--json` has it as `runswithwork`, with `enabled`.
- New class `idle_diagnosis`; `idle_diagnosis_test` plays the CLARA case: three paused runs, the line does not take
  them in, the next tick changes nothing; one released — not in the line, then claimable after the next tick.
- `docs/dev/stillstand-diagnose.md`: the verdicts and what releases each.

### A stopped or crashed worker holds no sitting (#124)
- Every way a worker stops — finished, told to stop, fatal, process gone, silent — clears its `currentattempt`; rows
  an older version left behind are put right by the next reap.
- The status card of a stopped or crashed worker says stopped or crashed, with its last error — not "working on
  sitting …" (six crashed workers on CLARA read as working). The operations view lists a sitting only for a live
  worker.

### Stopped, not finished (#141, #158, #166)
- An experiment whose open sittings an operator closed is "Stopped" in "All experiments" and in its progress snapshot,
  with how many the stop closed — it was "Finished" there for 1018 of 6000 collected, while its own page said
  "Stopped". New state `live_progress::STOPPED`, string `progress:statestopped` (EN/DE).
- New browser test `stopped_runs.spec.js` (#141 DoD-CLARA-02, #158 DoD-CLARA-11): six runs of 1000, stopped the real
  way with 1018 collected (`cli/seed_progress.php --state=stopped`): 1018 / 6000, 4982 cancelled, 0 failed on the
  experiment's page and after a reload, every run's row and own page (997 of 1000 is 99 %, not 100 %), "All
  experiments", and the research data package's runs table.

### Engine and Moodle versions in CI (#136)
- The worker E2E plays every stack with both engine sets: `release` (`engine-pins.env`) and `candidate` (CatQuiz
  #146, `engine-pins-interface.env`), six jobs. The candidate becomes the release set once its legs are green.
- New release CI job "Moodle 5.2 → 5.3 in place": Moodle 5.2 with the engine and this plugin, data written, then only
  the core switched to 5.3 in the same directory and upgraded — tables, rows and readability checked
  (`cli/upgrade_check.php`), a second upgrade with nothing to do. Run here with PostgreSQL 17: PASS.
- `cli/upgrade_check.php`: the item identity must stay empty only for data older than 2026111500; data written by a
  version that has it keeps what it had.

### Measured here (evidence files beside this release, not CLARA)
- Progress with 1, 10, 100 and 1000 runs (`cli/bench_progress.php`, PostgreSQL 16): queries per call constant
  (33–35, 97, 216), the overview of 1000 runs in 1.4 s and 35 MB (#158).
- The claim under 40 000 queued sittings of other experiments on MariaDB 11.4 (`cli/claim_bench.php`): 0 twice, 0 of
  another experiment, p95 117 ms with 11 claimers and 295 ms with 25 (#163).

### Tests
- `worker_registry_test::test_a_stopped_or_crashed_worker_holds_no_sitting`, `idle_diagnosis_test` (2),
  `progress_overview_test` (stopped, not finished), `stopped_runs.spec.js` (2).

### Upgrade
No change to the database. Branch protection: the worker E2E checks are now named "Worker end-to-end (legacy,
release engine set)" and so on.

## [0.7.68] — 2026-11-17 — Version 2026111602. The re-audit of 9bd6152: every open checkbox against code, test or CI; what was missing, added

The consolidated re-audit of 17.11.2026 (commit 9bd6152, 0.7.67) listed 321 open checkboxes in 38 issues. Each is
now matched to the code, the test that runs it and the CI job it ran in, or named as what only the operator, the
engine or a scientific decision can settle (evidence files beside this release). No change to the database.

### Tests that were missing (#112, #115, #160/#163/#158, #166, #133, #167)
- **What is not valid moves no figure** (`validity_matrix_test::test_what_is_not_valid_moves_no_figure`, #112 AK
  "technically aborted or too short tests do not affect correlation, bias, RMSE, ranking and detection"). The
  matrix's invalid, unknown, failed and waiting sittings get estimates five logits off; every tab with figures
  (overview, global, subscales, detection with comparison, robustness, test flow, raw data) is rendered with the
  default selection, then exactly those sittings are deleted and every tab rendered again: the same page, character
  for character, apart from what names the excluded ones on purpose (the "not shown" notes, the denominators of the
  scale results, the rows "all collected" of the before/after table — which must move, and do).
- **The selection is named alike everywhere** (`::test_the_selection_is_named_alike_everywhere`, #115 AK-PROV-03):
  a non-default selection (invalid ones, by the engine's verdict) is the same in the CSV, JSON and subscale metadata,
  in the reproduction package, in every figure's own metadata on every tab, and marked as current on the page.
- **Twelve processes elsewhere are not this experiment's** (`progress_overview_test`, #160 AK-CLARA-15/DoD-CLARA-09,
  #163 AK-CLARA-12, #158 AK-CLARA-03): a stopped experiment while twelve workers play two others — twelve processes
  of the installation, none of its sittings in progress, not running, no countdown, no 100 %; the others count
  exactly the twelve.
- **The live case exported, stopped and resumed** (`operator_cancel_test`, #166 DoD-03) and **failures and a breaker
  pause before the stop keep their names through stop and resume** (#133 AK-CLARA-11/12, DoD-CLARA-04).
- **The version is not below any savepoint** (`release_version_test`, #167 DoD-04): the 0.7.64 case (version
  2026111400 below its own savepoint 2026111500) now fails in PHPUnit, not on an installation.
- Test isolation: `operator_cancel_test` and `experiment_resume_test` leave the setup wizard as they found it
  (`assume_ready_for_testing(null)` after each test), and `situation_test` asks the real wizard. Found by the local
  release gate: with the new tests, `situation_test::test_php_cli_does_not_block_readiness` ran after a test that had
  assumed a ready site and was red.

### A response that comes too late (#110 AK-CLARA-01/02, DoD-CLARA-02)
- The worker's test faults have a third kind, `slowresponse@N`: the server processes the answer, the browser gets
  the response only after both of the worker's waits (2 × 30 s + 5 s, like the 56–65 s POSTs on CLARA). The worker
  times out, asks the server, finds the answer stored, goes on to the next open question — once, not in a loop.
- The worker E2E step "Issues 134/155/110" injects it in every sitting beside the lost response and the lost request:
  six reconciliations, exactly two of them timeouts (`smoke.php --expect-recovered-reasons=…`, new), every question
  answered exactly once. Run here on 4.5/PostgreSQL: green.
- Each recorded answer submission carries its start to the millisecond (`startedat`), also in its one-line
  description; with the correlation id it finds the server's request line and the PHP error log
  (`docs/dev/antwortuebermittlung.md`, new section "Ein HTTP 500 finden").

### Resuming after a stop names a pause that stays (#133)
- A run the circuit breaker (or a person) had paused before the stop stays paused when the experiment is resumed; the
  preview says so per run with its cause, the result and the message count them (new strings `resume:held`,
  `resume:heldbyperson`, `resume:doneheld`, EN/DE).

### Words
- "Right now" on the progress page: "{n} simulation processes active on this installation, for every experiment" and
  "{n} test sittings of this experiment in progress" (EN/DE) — the installation's processes and this experiment's
  sittings apart (#163 AK-CLARA-12).

### CI
- PHPUnit runs with `--testdox`: every test by name in the log, so that a test named as evidence can be found as run
  and passed on exactly that commit.
- The worker CI and the interface CI mask the worker token from the preparation step's output (`::add-mask::`); the
  step that shows what the preparation reported shows the token as "(not shown)".

### Docs
- `docs/dev/clara-abgrenzung.md` (new): what of the CLARA run of 15.11. belongs to #110, #162, #163, #164 and
  CatQuiz #27 (#110 DoD-CLARA-04).
- `docs/dev/release-gate.md`: section 2b on version, savepoints and upgrade (#167).
- `docs/dev/worker-kapazitaet.md`: the related issues #110, #133, #120 (#124 DoD-LOAD-03).

### Upgrade
No change to the database. The worker script changes (test faults only); workers already running keep the old
script until they are replaced.

## [0.7.67] — 2026-11-16 — Version 2026111601. The CI of 0.7.66 on GitHub: a file left over from 0.7.65, the NVDA walk on the experiment form

No change to the plugin's code, its database or its strings: one test helper and this version. On GitHub (05cb757,
0.7.66) the release CI and the worker CI were green; the interface run and one screen reader job were red:

- **Interface E2E, all three stacks: 76 green, 3 red — the old resume spec still in the repository.** 0.7.66 renamed
  `tests/playwright/experiment_resume.spec.js` to `experiments_resume.spec.js`. Unpacking the ZIP over the repository
  added the new file but left the old one: the repository at 05cb757 has exactly one file the ZIP does not
  (`tests/playwright/experiment_resume.spec.js`), every other file is the same, byte for byte. So both ran. The old one
  ran before `experiment.spec.js`, as in 0.7.65, waited twenty minutes for workers nobody had set up yet, and on the
  way resumed one stopped experiment and reset the other; the new one then found nothing stopped (`cancelled`
  expected above 0, was 0). `experiment.spec.js` itself was green there (2.2 minutes), the deep delete too.
  **The fix is to delete the old file from the repository** (`git rm tests/playwright/experiment_resume.spec.js`);
  nothing in the plugin changes for it.
- **NVDA on 5.2: the item model group (#159) red, on 5.3 red once and green on the retry.** The walk put the focus
  on its start point right before the group, and NVDA's first Tab said "Skip to main content": it went on from the
  top of the page (the artefact's spoken log), not from the start point, so the group was never reached in seventeen
  Tabs. In browse mode NVDA moves on from its own cursor, which had not followed the focus to the start point on this
  long page. The same group was flaky in 0.7.65 already (5.3: red, then green on the retry). `tests/screenreader/walk.js`
  now takes a key after which the focus is before the start point as one that did not go from there, like a key that
  never arrived: focus away and onto the start point again, half a second for the reader, the key again, at most
  three times per key, each time on record. Checked against a fake reader whose first keys go on from the top of the
  page: recovered; a reader that always does so stays red, with the three retries in the message. Not checked with
  NVDA itself here (no Windows).
- **VoiceOver on 4.5 and 5.3: cancelled by GitHub**, "The job was not acquired by Runner of type hosted even after
  multiple attempts", with the notice "Due to capacity constraints, jobs targeting macOS arm64 runners may experience
  longer queue times" (the jobs' annotations). No step ran. Not the plugin; to be run again.

## [0.7.66] — 2026-11-16 — Version 2026111600. The CI of 0.7.65 on GitHub: the upgrade check, the interface run and the NVDA walk; the experiment form on a slowly loading page; the self-test takes no work

No change to the database or the strings. In the code: two scripts of the experiment form and the self-test's web
service check (last three points below, found while running the interface CI here). On GitHub, 0.7.65 had the release CI's worker check, lint,
PHPUnit and Behat green on every cell, and the worker CI green on every stack; red was:

- **Upgrade job, every cell (#167).** The upgrade from 0.7.60 and its check passed on all six cells (4.5/5.2/5.3 ×
  PostgreSQL/MariaDB). The second upgrade then failed: Moodle's `admin/cli/upgrade.php` writes "No upgrade needed"
  to STDERR (`cli_error(…, 0)`, exit code 0), and the job piped only STDOUT into the file it searched for it. Both
  upgrade calls now take `2>&1`, in `moodle-release.yml` and `moodle-ci.yml`. The local runs wrote both streams into
  their log and so did not show it.
- **Interface run, every stack: the experiment played through the interface never got its turn.** `a11y.spec.js`,
  the first spec, seeds a "running" experiment for its checks (`seed_progress.php --state=running`): sittings a
  worker holds for a day, the rest not due for a month. Since the one rule for the execution line (#163) the line
  adopts such an experiment, and it held the line, with nothing anybody could play, in front of the experiment
  `experiment.spec.js` creates and starts through the interface; that one waited 15 minutes and failed, and with it
  the deep deletion of the played experiment. `a11y.spec.js` now stops the experiment it seeded once it has looked at
  it.
- **Interface run: the resume test ran too early.** Playwright sorts the files as text: `experiment_resume.spec.js`
  came before `experiment.spec.js`, which sets the installation up for its workers through the interface; nothing
  could be played yet, and the resumed experiment stayed in the line. Renamed to `experiments_resume.spec.js`, which
  sorts after it (checked with `playwright test --list`). And whatever a test there sets going — the resumed
  experiment, the one reset and started again — is stopped again after the test if it has not finished, so it cannot
  hold the line for the specs after it.
- **NVDA on Moodle 5.3: "controls the keyboard did not reach".** In one run NVDA's walk with Tab reached none of the
  controls of three of the groups, also on the retry, while the same recording passed with VoiceOver, and NVDA passed
  on the other stacks. Most likely the browser window had lost the foreground and the keys went elsewhere; the logs do
  not say. The walk (`tests/screenreader/walk.js`) now notices a key that did not arrive (the page without the window
  focus, or the focus still on the start point), brings the window to the front again, puts the reader back into the
  page and presses the key again, at most three times per key. The verdict on the controls is unchanged; every such
  recovery is kept in the record and named in the failure message. Not reproducible here (no Windows, no NVDA):
  whether this was the cause shows the next run on GitHub.
- **Experiment form: "[[levels:add,local_catquizlab]]" instead of "Add level".** Found running the interface CI job
  here: the buttons of the level editor (#126) and the words of the log-normal sketch (#159) showed their string keys,
  and three tests of `experiment_form.spec.js` failed. Both scripts read their words from `M.str`, which Moodle writes
  into the page after the AMD init code and after scripts the page loads from elsewhere — here MathJax from a CDN,
  which could not load through this machine's proxy; the page waited until the attempt failed. A script that started
  in that time found no words.
  `amd/src/levels.js` and `amd/src/lognormal.js` now do their work once the page is parsed (`DOMContentLoaded`, at
  once if it already is), marked pending (`M.util.js_pending`) until then for Behat and other waiting tests. On
  GitHub the tests were green; a slow CDN or a slow site could show the same to anyone.
- **Level editor: "Add level", then typing, went nowhere.** Found the same way (`sweep_levels.spec.js`, red here,
  green on GitHub). The button puts the focus into the new row; Moodle's message drawer
  (`core_message/message_drawer`, which acts on every click outside it) then handed the focus back to the clicked
  button — here when MathJax could not load (the browser did not trust this machine's proxy for the CDN; with
  MathJax loaded, in the same setup, it did not happen). Traced with a focus log: the input got the focus, then a
  `focus()` on the button from the message drawer's click handler took it away. `amd/src/levels.js` now puts the
  focus into the new row again right after the click has been handled, if it is still on the button.
- **The self-test took a real sitting and held the execution line with it (#163).** Found in the next run here:
  `experiment.spec.js` failed again, its experiment "waiting for its turn" behind experiment 1, the experiment the
  interface job prepares at its start and nobody plays. The check "Web service answers the stored token" of the
  self-test (which the setup runs) was a real `local_catquizlab_job_claim` as worker "selftest". With the line empty,
  that claim made experiment 1 the holder and handed its one sitting to "selftest", which never played it: the lease
  lapsed after nine minutes, the sitting waited six more for its retry, and the line was held for sixteen (the
  sitting's history: `worker selftest held the sitting and did not renew its lease`). On a live installation every
  self-test run while work was waiting took one sitting the same way, and with the line empty its experiment became
  the holder. The check now calls `local_catquizlab_sitting_state` for sitting 0: a read in the same service with the
  same capability, which takes and moves nothing, and it expects that function's answer (`selftest_probe_test`). On
  GitHub this most likely did not show because another experiment held the line already (the one `a11y.spec.js` left
  running; on 5.3 the resumed one). Run 3 here most likely passed only because the retry came just in time:
  `experiment.spec.js` took 15.6 of its 20 minutes there.

## [0.7.65] — 2026-11-15 — Version 2026111501. A stop cancels, it does not fail (#166), and a stopped experiment goes on keeping what it collected (#165); the upgrade from 0.7.60 tested on every stack (#167); the release CI ships with the plugin (#161, #140); one rule for the line and the claims (#163); the load guard released by a person (#162); traces linked to their sitting (#164)

**Version number.** 0.7.61 to 0.7.64 were numbered a day ahead each (2026111600 to 2026111800) although they were
all made on 15 November; GitHub has 0.7.64 as 2026111500. This release is **2026111501**: today's date, one above the
highest savepoint on GitHub. The numbers 2026111600–2026111800 were never pushed and are not used again.

**Database.** One upgrade step, 2026111501, no schema change: sittings that a stop closed before 0.7.65 become
cancelled (#166, below). See `docs/dev/claim-reihenfolge.md`, `docs/dev/worker-kapazitaet.md`,
`docs/dev/tracing-messung.md` and `docs/dev/fortsetzen.md`.

- **The release CI ships with the plugin (#161, #140).** GitHub's release CI 43746130162 (commit 4ce5120) failed in
  all ten PHPUnit jobs in `engine_footprint_test` (5 errors, 2 failures: `local_catquiz_attempts` and
  `local_catquiz_progress` left behind) because the repository's `.github` is still the one of 11 November: it pins
  the CAT model at `1414a9cc` / `e724f6ac`, whose `delete_instance_callback()` looks for the CAT attempts as
  `component = 'adaptivequiz'` and deletes progress by the activity attempt's id. The model since 2026101701 (pins
  `a7ba075` / `15d4c55`) deletes both, which is what the test asks. Reproduced here on PostgreSQL and MariaDB with only
  the model changed: the old pin fails with the same 7 tests, the new one passes. The workflows of 0.7.61–0.7.64 were
  delivered in a separate ZIP and never pushed; from 0.7.65 they are in the plugin ZIP as `catquizlab/.github`, so
  plugin and CI are pushed together. The one skip of that CI (#140) is `research_package_test::
  test_the_r_reanalysis_reproduces_the_dashboard` ("Rscript not found", position 681 of 1148): the release workflow
  `moodle-release.yml`, the one that runs on `main`, installed no R — also in the workflows delivered with 0.7.61–0.7.64,
  where only `moodle-ci.yml` (branches other than `main`) did. Now both install R 4.3.3 and set
  `CATQUIZLAB_REQUIRE_R=1`: the test fails where R is missing instead of skipping.
- **A stop cancels, it does not fail (#166).** On the live installation a stop left 4982 sittings "failed" beside 1018
  collected: the failure rate, the run cards, the results and the research package counted an operator's decision as
  technical failure. Now:
  - **Own status.** A sitting closed by a stop or by cancelling its run is **cancelled** (`STATUS_CANCELLED = 45`),
    terminal, with the reason `stopped_by_operator` (`pipeline_stopped_by_operator` when the whole pipeline is stopped,
    `aborted_by_operator` when a run is aborted with `attempt_scheduler::abort()`). Every sitting closed gets a history
    line `cancelled` with that reason as a code (`reasoncode`, the same in every language; new
    `attempt_history::record_many()`, in blocks of 500). A technical failure stays **failed** (40) with its own error.
  - **Counted apart everywhere:** run figures and cards, the progress page and its live update, the queue breakdown,
    the forecast, the experiment status and library, the status report, the run registry and its filter ("Cancelled"),
    the results page's run summary and population, reproducibility, the population plan and the research package's
    codebook (`sittingscancelled`). "Failed" counts technical failures only; in the library an experiment whose
    sittings are all collected, failed or cancelled has nothing left to play.
  - **The forecast says "Stopped".** A stopped experiment's times said "Finished" and "Nothing left": what the stop
    closed was simply not counted. Now its status is "Stopped", the remaining work "N sitting(s) closed by the stop;
    played when the experiment is resumed", no end is forecast, and each run it stopped says the same
    (`eta::STOPPED`); "All experiments" leaves it out of the forecast like a finished one.
  - **Upgrade 2026111501** reclassifies what 0.7.60–0.7.64 left: a failed sitting whose error is the stop's text (EN or
    DE) in a cancelled run, or the pipeline stop's text, becomes cancelled; every other failed sitting stays failed. In
    chunks, once, idempotent. Tested from a real 0.7.60 database (#167).
  - **The run registry's "done" counted run statuses (#141):** `run_registry` counted a run's sittings with
    `status >= registry::STATUS_FINISHED (30)`, a run constant, so failed (40) and now cancelled (45) sittings counted
    as done. It counts collected and validated sittings, and its percentage is rounded down: 997 of 1000 is 99 %, not
    100 %.
  - **Tests:** new `operator_cancel_test` (the stop cancels and keeps real failures, every figure; the live case
    6000/1018/4982 with its times; a sitting waiting for its trace and a validated one left alone; the upgrade's
    reclassification; cancelling one run, aborting one; the history lines with their codes);
    `experiment_stop_test`, `mode_detection_test` (the population's `cancelled`).
- **A stopped experiment goes on, keeping what it collected (#165).** Until now the only way on was resetting each run
  on its own page, which deletes its sittings, people, items and results — on the live installation 1018 collected
  sittings in six runs. Now:
  - **"Resume experiment"** on the progress page, as the status bar's next step and in the library's menu (POST, session
    key, `local/catquizlab:execute`). It shows first, run by run, what happens: planned, collected (kept), validated,
    failed technically (kept), closed by the stop, played again, finished in the engine after the stop (collected, not
    played again), engine attempt continued, still held by a worker; then it is confirmed.
  - **What it does** (`experiment_resume`): under a lock and in one transaction, each run the stop cancelled goes on —
    ready again with its sittings, or a draft again if nobody had started it (prepared at the experiment's turn);
    every sitting the stop closed is queued again at its place (history `resumed`); one whose engine attempt finished
    after the stop is collected from it (`TRACEPENDING`, no try spent), one whose engine attempt is in progress is
    continued by the worker that takes it. Collected, validated and failed sittings, results, items, fingerprints,
    seeds and the design are not touched. The experiment takes a place at the end of the execution line (#163) and the
    pipeline is kicked. A second resume finds nothing and says so; a late report of a worker that held a sitting before
    the stop is not applied.
  - **What cannot go on is named:** a run stopped while it was being prepared ("partial"), one whose activity is gone,
    one a worker still holds — each with the safe alternatives (reset and run again, or a new replicate). The others go
    on.
  - **One run on its own:** a run cancelled on its own has "Resume this run (keeps what it collected)" on its page,
    before the destructive reset; the experiment keeps its place in the line.
  - **The destructive way, apart:** "Reset stopped runs and run them again (deletes)" lists per run the sittings, the
    collected ones, people, items and result rows deleted for good, and needs a ticked "I understand" before it resets
    and starts each run.
  - **Tests:** new `experiment_resume_test` (the live case: the 1018 rows and traces unchanged, the 4982 queued, runs
    ready, the experiment in the line and taking its turn, a second resume finding nothing; partial, gone activity and a
    never-started run; a sitting finished in the engine after the stop collected, one in progress continued, a late
    report refused; one run on its own; a hundred runs in one action); `experiment_stop_test`.
  - **Worker E2E, all stacks:** "Issues 165/166 — stopped while played, resumed, finished by cron"
    (`cli/resume_check.php`: real workers and engine; the stop comes with a sitting in play and its worker's report
    after it changes nothing; the stop cancels and fails nothing; after the resume every planned sitting is collected
    once, the ones from before the stop with the same trace, no simulated person with two finished engine attempts, a
    second resume finds nothing, the place in the line is closed).
  - **Interface:** `tests/playwright/experiment_resume.spec.js` — the progress page of a stopped experiment prepared in the real
    engine: both ways offered, resume by keyboard, the preview table with caption and row headers, nothing changed
    before the confirmation, at 320 px no sideways scroll, confirmed, then (in the UI CI, with workers and cron) played
    to the end with figures that only grow; the destructive way refused without the ticked box, done with it.
    `ui-e2e.yml` seeds the two stopped experiments.
- **The upgrade from 0.7.60, tested (#167).** New `cli/upgrade_check.php`: before the upgrade it records each table's
  rows and a digest of the runs, items, pools and sittings; after it it checks the version, that nothing is left to
  upgrade, the schema against `db/install.xml` (`check_database_schema`), the columns and index of 2026111500, the rows
  of every table, every row from before unchanged (a sitting's status only where #166 reclassifies it, and exactly
  there), the identity of old items and pools left empty, and the labels, figures and progress of every run. New CI job
  "Upgrade 0.7.60 → this commit" in `moodle-release.yml` (which runs on `main`) and `moodle-ci.yml` (other branches),
  for Moodle 4.5, 5.2 and 5.3 on MariaDB and PostgreSQL: installs 0.7.60 (`a09be96b`) and runs the installation's
  ad-hoc tasks (on Moodle 5.x they move the question banks, before which nothing can be prepared),
  writes data with its own code (a provisioned run in the real engine, a finished experiment, a blocked one, a stopped
  one, a technical failure), puts this commit in place, upgrades, checks, upgrades again (nothing to do), checks again.
  "CI complete" and "CI complete (release)" wait for it.
- **A claim hands out only sittings of the experiment holding the execution line (#163).** On the live installation
  experiment 21 held the line for a day with 300 untouched sittings while all eleven workers played experiment 19:
  `job_claim` read every ready run of the installation, oldest due time first, and a sitting never started has due
  time 0. Now:
  - **One holder.** `execution_queue::holder()` is the line's running entry; `job_claim::claim_next()` asks only for
    its runs (`next_of()`), in the order the sittings were queued (`timecreated`, `id`). The due time only says from
    when: a retry keeps its place and is taken once its backoff is over (AK4).
  - **Started outside, waits at the end.** Runs started outside the line — a run on its own, "Start runs", "Create
    and start", runs from before 0.7.65 — are given a place at its end (`adopt()`, reason "adopted"), the experiment
    whose sittings were queued first first; only sittings a worker could take count. Their sittings in play finish.
    The start message says who holds the line.
  - **Through means through.** A holder with no sitting to hand out and none in play leaves the line at once
    ("sittings-done"; "blocked" where a run failed or the circuit breaker holds one), whatever is still to be
    aggregated; one whose turn would be empty is passed at once. A claim that finds nothing moves the line itself
    (`take_turn()`): no tick to wait for, nothing prepared by it, no entry passed that still has to be prepared (AK6).
  - **Tools take the front openly.** `cli/smoke.php` and `cli/claim_race.php` take the front for their experiment for
    a limited time (`take_front()`, reason `front:<until>:<by>`) and give it back however they end; the holder they
    displaced waits at the front ("preempted"). A front whose time ran out holds nothing. A tool's front displaced by a
    second tool keeps its time limit: it comes back as a front when the second gives the front back, and its own tool
    can give it back while it waits. Other experiments' sittings are not touched: the smoke test no longer defers them
    (`queue_deferral` only gives back what an old killed run left, #120).
  - **No false empty.** Fifty sittings of a paused run first in the order no longer hide the holder's other runs; a
    worker waits 20 s while the holder's last sittings are in play (`IN_PLAY_WAIT`), and is not kept waiting for a
    paused run (AK9).
  - **Said the same everywhere (AK2, AK7).** New count "waiting for their experiment's turn" (`queue_breakdown`
    `waitingturn`, `holder`); the launcher starts no worker for those and moves the line first; an experiment behind
    the holder is "Waiting for its turn" with its place and the holder, also when it has played before; run cards
    "Waiting for its experiment's turn" / "Finishing what is in play, then waiting …"; the situation line; the idle
    reasons of the tick; the line on the progress page says how each entry got there. The forecast (#160, #158) plays
    the queue in the line's order: the holder first, each experiment after the one before has left the slots.
  - **Tests:** new `claim_order_test` (the live snapshot as a test: the old order's first 50 had none of the holder;
    every claim the holder's, in queued order; the other adopted and its 11 sittings in play untouched; the line
    moving on; retries; paused runs; a blocked holder; a tool's front, also displaced by a second tool; nobody
    holding). `experiment_status_test`,
    `stalled_start_test`, `one_start_test`, `experiment_runner_test` and `eta_test` follow the rule (a ready run has
    its sittings; the line moves before sittings are played; the query count is taken after a warm-up);
    `status_bar.spec.js` accepts "Waiting for its turn" for its seeded experiment, which is not started through the
    line (header, card and run summary must still agree).
  - **Worker E2E, all stacks:** "Issue 163 — claims follow the execution line, under a backlog, 11 and 25 claimers at
    once" (`cli/claim_bench.php`: twenty experiments outside the line, every claim the holder's in queued order, 11 and
    25 processes claiming at once — none twice, none of another experiment —, the line moving on, times per claim, for
    the counts and the forecast, the query plan) and "Issue 163 — two experiments, real workers, the holder first and
    nothing beside it" (`cli/line_order_check.php`: a run started outside the line queued first, an experiment started
    after it; the started one is played first, the other only after the holder's last sitting has ended, moved on by
    the workers' own claims).
- **The load guard released by a person (#162).** The live installation was held at 12 of 25 workers: 37 capacity
  failures (`submit_cdp_timeout`) against 10 executions, 78.7 % over 20 %. Waiting did not end it (every evaluation
  renewed the cooldown), switching the guard off did not end the cooldown in force, and nothing but SQL did.
  - **Release** (`worker_capacity::release_guard()`, action `releaseguard` on `operations.php`): administrators only
    (`moodle/site:config`), session key, a reason and the confirmation that the server's load and the cause were
    checked. It ends the cooldown and the guard counts again from that moment; nothing is switched off, nothing goes
    above `worker_concurrency` or `worker_safety_cap`, no worker is stopped, no lease touched; `kick_pipeline` fills the
    freed slots one after another. Recorded as the event `loadguard_released` (site log, with the actor) and
    `load_released` with `manual` in the installation's lifecycle log (no user id).
  - **No oscillation:** a trip within 30 minutes of a release holds twice the cooldown (at most 2 h) and cannot be
    released before it ends. Two people releasing at once release once.
  - **Switched off is off now:** `loadguard_minfailures = 0` ends a cooldown in force at once.
  - **Shown** on the progress page's worker card ("Load guard", open while throttled), from one reading with its UTC
    time: configured, cap, in force, halved; counted at/since, failures against executions, share, each cause;
    thresholds; until; the last release; what the share is a share of; the release form and the conservative
    alternative (lower the limit).
  - **Tests:** new `loadguard_release_test` (the live snapshot, the release, a trip after it, the cap, draining, the
    guard switched off, the view).
- **Tracing (#164).** `live_correlation::link()` links each engine trace (and engine attempt) to its lab sitting, run,
  experiment and worker while the sitting is played, from the trace's Moodle user, which is the simulated person's
  own; read only, three queries. `cli/trace_report.php` counts every trace of a window (n, mean, sd, 95 % interval,
  p50/p95/p99, max per kind and for `strategy:select_question`), the bytes, the links, the executions and capacity
  causes and the lab's debug log. `cli/trace_matrix.sh` plays the 2 × 2 matrix `attempttrace` × `debuglevel` with
  real workers (order ABCD/DCBA, cold or warm, settings restored). Tests: new `live_correlation_test`.
- **The experiment selector by keyboard (#153 AK8).** It left the page at every change of its value; on Windows the
  arrow keys change a closed drop-down's value at every press, so a keyboard or screen reader user could not choose
  (WCAG 3.2.2). The arrow keys now only choose; Enter or the now visible "Apply" shows the choice; a choice with the
  mouse is shown at once, as before. Tests: `tests/playwright/order_keyboard.spec.js` (keyboard only, and at 320 px,
  for the selector and the library's sort).
- **The log-normal sketch's axis for narrow and strongly skewed distributions (#159 AK-12).** From 0 to the 99.5th
  percentile, a narrow distribution (σlog 0.02) was a spike a few pixels wide whose peak fell between the sampled
  points, and a strongly skewed one (σlog 1.5) had its bulk in the first pixels. Now the range is the 0.5th to the
  99.5th percentile (at least past E(a)): strongly skewed (the 99.5th above a hundred times the 0.5th) on a log axis
  with ticks at 1, 2 and 5 of each decade and the density of log a; narrow starting at a round value below the bulk;
  otherwise from 0 as before. The peak is always a drawn point; the axis titles and the text alternative say which.
  Test: `experiment_form.spec.js` "#159 AK-12".
- **Screen reader CI (#153 AK8, #159 DoD5):** the library's search and sort, the experiment selector and the experiment
  editor's item model with the three log-normal fields are recorded with the results pages and walked by NVDA and
  VoiceOver like the filter bar.
- **The last run short lists without their experiment (#150 AK2).** The debug log on the progress page holds entries
  of every experiment and named a run by its number only; each entry now names its run (linked), its experiment
  (linked, the whole name for screen readers where shortened) and its strategy, one query for all of them, and a run
  deleted since keeps its number. The setup tab still read "claims held longest" and "runs in flight" on every visit,
  two queries per run, without the experiment, although it has shown neither since 0.6.51; both are gone. Test:
  `run_labels_test::test_the_debug_log_names_the_experiment_and_setup_lists_no_runs`.
- **The forecast probe no longer calls a retry a contradiction (#141, #160).** `smoke.php --eta-probe` took any fall of
  the questions answered as a contradiction unless a sitting had failed in between. A sitting whose execution broke off
  and went back to the queue drops the answers of that try without failing (gate 0.7.64, Moodle 5.3: a worker timed out,
  the count fell from 194 to 174, the step failed). Each snapshot now also records the executions that ended without a
  result (the tries of all sittings less those playing or collected); a fall is a contradiction only where that number
  and the failed sittings stayed the same.

---

## [0.7.64] — 2026-11-15 — One start, everything else by itself (#151): save, "Start experiment" once, close the browser; why sittings cannot be claimed, per run (#133)

No database change. See `docs/dev/ein-start.md`.

- **One start (AK1, AK10).** "Start experiment" is the one primary action in the status bar of plan and progress.
  It is offered for a saved experiment whatever is prepared already (planned, runs created, being prepared, ready),
  as long as the experiment is not in the line.
  - "Create runs" and "Start runs" are no longer steps of their own. The progress card no longer offers them.
  - "Prepare" stays as a recovery action for a blocked experiment.
- **The start request only accepts the order (AK6, AK9).** `experiment_runner::start()`:
  - checks that the experiment exists, is not being deleted, has a valid definition (otherwise refused at once,
    with the errors) and is not running, finished, stopped or blocked;
  - puts it in the execution line, under a lock, so a second click or browser finds the order there;
  - asks for a pipeline tick now and redirects to the progress page: "Start accepted … nothing is running yet".

  It builds no run and starts no worker, so a sweep of hundreds of runs costs the request nothing.
- **The line prepares it at its turn (AK2, AK3).** `execution_queue::advance()`, now under a lock: an experiment
  that is not prepared holds the line as "preparing" and gets `task\prepare_experiment`. The task runs as the person
  who started it, under a lock per experiment: it creates the sweep's runs if there are none and starts every draft
  run with its own setup task. From there on the existing pipeline takes over: setup, workers, sittings, traces,
  aggregation, finished. Nothing waits for a page: neither page views nor the live poll drive anything.
- **Sooner (AK8, AK12).** A pipeline tick is asked for at once (`task\kick_pipeline`, never doubled) when a start
  is accepted, when a run becomes ready (workers start then, not at the next five-minute mark) and when an
  experiment finishes (the next one begins).
- **Interruptions (AK4, AK5).**
  - A preparation lost, failed for good or refused by the preflight is asked for again on every tick. Its reason
    stands on the line's entry and in the line, and the entry is no longer taken for an orphan and cancelled.
  - An installation that cannot run yet does not refuse the order: it waits with the reason and goes on once
    that is fixed.
  - Stopped meanwhile: a waiting preparation does nothing.
  - A waiting entry without runs is no longer cancelled as "experiment has no runs": the line prepares it.
- **One at a time (AK7).** An experiment is prepared only at its turn. A second started one waits as saved, with no
  runs, until the first is done.
- **Phases (AK9).** "Queued" while waiting for its turn, "Runs being prepared" while the line prepares it,
  "Starting" when it is prepared and at its turn but nothing has been played. The same in the library.
- **Unchanged (AK11):** the start and the preparation change nothing of the definition; tests compare it before
  and after.
- **Deep deletion on MySQL and MariaDB (#161, found by the MariaDB mirror of the 0.7.63 gate).** Moodle's question
  engine deletes a question usage there only together with its question attempts
  (`question_engine_data_mapper::delete_usage_records_for_mysql()`, an inner join). The usage of an activity attempt
  that never got its first question therefore stayed after the activity was deleted, and the engine check rightly
  stopped the deletion. Such usages are the run's own, from its activity's attempts, and empty; the deep deletion now
  deletes them after the activity. `engine_footprint_test` gives its sittings a first question, as played ones have,
  and covers the empty one apart; it passes on PostgreSQL and MariaDB.
- **No core function Moodle 5.2 or 5.3 calls deprecated (#139, found while checking the 0.7.64 gate).** On the 5.x
  mirrors PHPUnit ended "OK, but there were issues!": 8 notices on 5.2, 34 on 5.3, each "Unexpected debugging() call
  detected" for a deprecation in the plugin's own code. `course_delete_module()` (deprecated since 5.2, MDL-86856;
  the deep deletion of #161 calls it, which brought the 8 on 5.2), `user_create_user()` and `user_get_users_by_id()`
  (since 5.3, MDL-82650; simulated persons, the worker account, the acceptance users, `cli/seed_plain_user.php`,
  the name history). New `local\core_compat` takes the new core call where the running Moodle has one
  (`formatactions::cm()->delete()`, `\core\user::create_user()`, `\core\user::get_users_by_id()`) and the old one on
  4.5. Same behaviour on both paths: the module goes at once (not in the background), a missing one is no error, the
  password policy holds. New `core_compat_test`: both calls on every Moodle of the matrix without any debugging, and a
  scan of every plain function call in the plugin's PHP (PHP's tokenizer, comments do not count) against the core's
  `#[\core\attribute\deprecated]`, so such a call cannot come back unnoticed. On the 5.x mirrors: notices 0.
- **Why sittings cannot be claimed, per run (#133 AK2).** The queue lists sittings that cannot be claimed because
  their run is not handing out work. It now names, per run, the run's state and, for a failed run, the reason it
  failed with: "Run 51: Failed: … — 7 sitting(s) waiting". A run whose scale generations need recovery says so. This
  completes the queue's counts: claimable, being played, retryable and waiting for their retry, held by a paused run
  (with the breaker's cause), cannot be claimed (with the cause), failed for good. Test:
  `run_recovery_test::test_unclaimable_sittings_name_their_cause_per_run`.
- **Tests and CI:**
  - **PHPUnit:** new `one_start_test` (11 tests). `experiment_runner_test`, `experiment_status_test` and
    `stalled_start_test` follow the one start.
  - **Interface E2E, all stacks (DoD1):** `experiment.spec.js` saves a definition and posts exactly one start; every
    form submission to the plugin is counted until the results. It then signs out, which ends the session on the
    server, and closes the browser context. A new session later only reads until every sitting is collected and
    the results are there.
  - **Worker E2E, all stacks (DoD2, DoD5):** new step "Issue 151 — one start, then nobody"
    (`cli/one_start_check.php`). A definition is saved and started once; after that only cron runs, as separate
    processes. Cron is stopped for 90 s on the way, and every worker process is killed once the first sitting is
    in. PASS only when the experiment finished by itself: every sitting collected, results there, its entry in
    the line closed.

---

## [0.7.63] — 2026-11-15 — Deep deletion against the real engine (#161, #145): a run's whole footprint, checked before and after, nothing of others touched, a failure that stops and says so, one deletion record

No database change. Depends on the CAT model's deletion fix (adaptivequizcatmodel_catquiz #11, version 2026101701 or
later); CI pins it (see below). See `docs/dev/loeschen.md`.

- **What a run owns (#161 AK1).** New `engine_footprint::of_run()`: everything of the engine, its activity and Moodle
  that is the run's alone. Found through the lab's own records (the run's activity, its simulated accounts, its scale
  map and item record), never by an attempt number alone:
  - the activity, its attempts and question usages;
  - CAT attempts, progress, abilities and engine traces;
  - test settings, engine contexts, scales, items, item parameters and questions.
  Rows of **others** that share an attempt number with the run, in either id space (`adaptivequiz_attempt.id`,
  `local_catquiz_attempts.id`), are listed apart as at risk.
- **Deep deletion, checked (#161 AK1/AK2/AK4).**
  - **Before:** the footprint is taken first.
  - **A failing activity stops it:** if `course_delete_module()` fails, nothing else goes, and the run keeps
    everything that leads to its engine rows. Until 0.7.62 this counted an "adaptive quiz that could not be deleted"
    and deleted the rest.
  - **Rows it left before:** item parameters go before their items, and items before their questions (deleting a
    question made the engine drop its item and leave the parameters). The abilities of the run's own accounts and
    its emptied engine contexts go too.
  - **After:** nothing of the footprint may be left and every row of others must still be there. Otherwise
    `purge_incomplete`: the run, its lab rows and the experiment stay, the message names tables and ids, and the task
    is retried.
- **Every path ends the same (#161 AK3).** A reset (`run_lifecycle::reset()`, now `engine-incomplete` in the run log
  when it fails) and a run cleanup (`run_cleanup::cleanup()`, now engine first, lab rows after) take the same steps and
  the same check. An activity deleted in the course first ends in the same state after the lab's deep deletion.
- **Not deep stays not deep (#161 AK5).** Nothing of the engine or the activity goes. The preview and the message say
  what stays.
- **The preview** of a deep deletion counts the footprint by kind and says how many rows of others share a number. It
  warns when the installed CAT model is older than 2026101701.
- **One deletion record per experiment (#145 AK6).** `moodledata/local_catquizlab/deletions/experiment-<id>.jsonl`
  holds queued, started, each run's engine check before and after, failed and finished (with what was left in the lab
  tables), with time and correlation id. It survives the experiment.
  - `cli/deletion_report.php --experimentid=N [--json] [--expect-deleted]` reads it; with `--expect-deleted` it is a
    check.
  - The interface E2E keeps all records of its run (`evidence/deletions/`).
- **The library test counts "gone" only with a complete record (#145 AK1):** queued, started, finished, nothing
  left.
- **Read-only inventory for operators (#161 AK6).** `cli/engine_inventory.php --orphans [--json]` counts the engine's
  rows without an owner by kind, with oldest and newest time and component; `--runid=N` and `--runs` show footprints.
  It deletes nothing and attributes nothing to a run that no longer exists.
- **CI:**
  - **Worker E2E, all three stacks:** new step "Issue 161 — deep deletion against the real engine, checked before and
    after". The experiment just played is stopped and queued as by the confirmation, deleted by the background task
    with the real `course_delete_module()`, then checked: the experiment gone, nothing of any footprint left, nothing
    of others lost, no kind of ownerless engine row grown, and the record complete (`cli/deep_delete_check.php`).
  - **Interface E2E, all three stacks:** new last step "Issue 161 — the played experiment deleted deeply through the
    interface" (`tests/playwright/deep_delete.spec.js`, run only with `CATQUIZLAB_DEEP_DELETE`). The experiment that
    `experiment.spec.js` created and played through the interface is deleted deeply in the browser: the preview, the
    name typed, the button. Cron carries out the task, and the test waits for the deletion record, without sleeping.
    The checks before and after are the same. Its recordings and report go to folders of their own, so the main run's
    stay.
  - **CAT model pins:** `engine-pins.env` and `engine-pins-interface.env` pin `adaptivequizcatmodel_catquiz` to the
    fixed heads, `a7ba075` (legacy line, 2026101801) and `15d4c55` (v-3.0, 2026102800). The earlier pins `1414a9c`
    and `e724f6a` still had #11: they deleted progress by the activity's attempt numbers. CatQuizLab does not repeat
    that fix (#161 AK7).
- **Tests:** new `engine_footprint_test` with the real engine tables and activity, and two runs whose ids cross. It
  covers:
  - the footprint and the rows at risk;
  - deep deletion through the task;
  - a callback taking the other run's progress;
  - a failing activity and its retry, also as cron runs it (`\core\cron::run_adhoc_task()`: failed, kept with a fail
    delay, retried, done);
  - reset and run cleanup, failing and passing;
  - an activity deleted in the course first;
  - not deep;
  - the inventory changing nothing.
- **#145 DoD1:** the failures of interface E2E #42703053917 (0.7.52) are traced from its artifacts. In all three stacks
  cron's keep-alive ran the queued deletion within a second of the confirmation, before the test's next page load; the
  experiment was completely deleted and its copy kept. The test was too strict, not the deletion.

---

## [0.7.62] — 2026-11-15 — Re-audit 14.11.2026, open criteria: real screen readers in CI (#122, #143, #144), plot markers from the keyboard with their whole provenance (#143, #144), unknown parameters out of every log (#149), a given-up trace that says where it is and can be looked for again (#138), all 300 sittings of the load test (#139), no PHPUnit skip left (#140), the claim race against its target (#133)

No database change.

- **Real screen readers in CI (#122 DoD 3, #143 AK7, #144 AK9).** New job `screen-reader` in `ui-e2e.yml`, run per
  Moodle stack and reader: NVDA on Windows with Chromium, VoiceOver on macOS with WebKit. Driven through Guidepup, with
  exact pins in `tests/screenreader/package-lock.json`.
  - **The pages:** The Linux interface run records two results pages (`tests/playwright/screenreader_snapshot.spec.js`):
    the overview with its filter bar, and the mode-specific detection with a scatter plot. The recording is a HAR file
    with everything the browser fetched, scripts included. The screen reader jobs replay it, so the pages run as they
    did, without a Moodle behind them.
  - **The filter bar:** walked with the keyboard. Every control must be announced with its name, its role and, for
    the six drop-downs, the value shown, in the order of the bar.
  - **The plot:** Tab reaches its first marker, which must be announced as a graphic with what it stands for. The
    reader's own navigation must reach the next marker.
  - **Evidence:** what the reader said is kept per job, pass or fail. JAWS has no automation interface and is not
    tested. See `docs/dev/screenreader-ci.md`.
- **Plot markers are what a screen reader reaches, and the keyboard too (#143 AK4/AK7, #144 AK6/AK9).**
  - **Structure:** A scatter plot with markers is a group ("scatter plot"), no longer one image that hid its parts.
    Every marker is an image named by its tooltip; axes, ticks, lines and legends are hidden from assistive
    technology.
  - **Keyboard:** The markers are one tab stop. The arrow keys, Home and End move between them
    (`amd/src/plot_points.js`). The focus is ringed, and what the focused marker stands for is shown beneath the
    plot. A hint under every plot says how.
  - **What a marker says:** how many points, where and whose. A single point now says where it is too. Values that
    four decimals hold stay exact; others are rounded and marked "≈" (625.0000000004 reads "≈625").
  - **The mode comparison:** each point names the twin, the subscale and both signed errors Δ̂s − Δs,true with the
    mode they belong to and the sitting they come from, and that it is a pair of valid sittings. Title, description
    and n line speak of one subscale observation per point; the per-person mean difference beneath the plot is
    marked as the tables' figure.
  - **Exports:** the SVG file (from which the PDF and the PNG are made) is checked against the page, marker for
    marker, and the settings file's counts against both.
- **Unknown parameters are not logged (#149 AK2/AK4).**
  - **Request URIs:** In a logged URI, only routing parameters keep their values (`log_redactor::ROUTING_NAMES`:
    ids, page, tab, filters). Every other parameter keeps its name; its value becomes `[omitted]`. Secret names stay
    `[redacted]`.
  - **The worker** applies the same list to the URLs in its logs (`worker/log_params.json`, kept equal by a test).
  - **Long URIs** are cut between pairs. "[redac~cut" no longer appears, and the log scanner no longer reads it as a
    value.
  - **CI:** New `cli/probe_log_secrets.php` sends the plugin's pages requests full of a probe value, in every
    spelling, encoding and place, traced as the worker's. It then reads every log the plugin wrote for it. The
    worker E2E runs it, and the secret scanner over all request traces and worker logs of the run.
  - **Every channel the plugin writes to**, and what lies outside it (the web server's access log): see
    `docs/dev/log-datenschutz.md`.
- **A trace given up says where it is, and can be looked for again (#138 AK3/AK4).**
  - **Provenance:** The history row of the end carries the engine attempt and, under `diagnosis.trace`: the lab
    sitting, `adaptivequiz_attempt.id` and what the host holds of it, the workers' correlation ids, what the trace
    lacked, what the engine says about it, how often it was looked for, and when.
  - **Looked for again:** `attempt_scheduler::reopen_trace_lookup()` and `cli/recover_traces.php` open the lookup
    again, with all looks and nothing played again.
  - **In CI:** The worker E2E now runs the real collection race (`cli/race_collect.php`) on all three stacks: separate
    processes report, tick, re-collect and recover at once on real sittings, while a reader watches every row and the
    engine attempt only comes back late.
- **The load test plays all 300 sittings (#139 AK7):** `--require-all`, within at most 80 minutes. Before, it counted
  what finished in 30 minutes; the Moodle 5.x jobs got 249 to 260.
- **No PHPUnit skip left in CI (#140).** The fifteen skips are gone:
  - **Engine guards:** the twelve tests of what happens without the engine, which skipped where the engine is
    installed, now run against `environment::simulate_absent()`; it refuses outside PHPUnit and Behat.
  - **engine_perf:** runs without `local_catquiz`; `engine_perf::available()` now requires it.
  - **Unwritable runtime directory:** tested under a file, which fails for root too.
  - **preflight:** the two version-bound preflight tests are one test for 4.5 and 5.x.
- **The claim race counts against its target (#133):**
  - Each claim retries a busy queue a bounded number of times (`--retries`).
  - Every claim is accounted for: handed out, or not served with its reason.
  - PASS only with no duplicate, no error, nothing busy, and at least min(queued, processes × claims) handed out by
    this run.

## [0.7.61] — 2026-11-15 — Re-audit 14.11.2026, block C: the same items in every strategy cell (#154), the same answers from the same twin (#155), a research data package (#156) with an R re-analysis of the dashboard (#157)

Database: `local_catquizlab_item` gets `itemkey`, `contentfp`, `fingerprint` and an index on (`runid`, `itemkey`);
`local_catquizlab_pool` gets `fingerprint` (upgrade step 2026111500). Existing rows stay as they are.

- **Every item has a key of its own, apart from its Moodle question (#154 AK1).**
  - **Key:** `r<replication>-<model>-c<category>-s<subscale>-i<index>`, e.g. `r001-2pl-c01-s02-i0017`: the same item in
    every run of a replication, whatever its question id.
  - **Fingerprints:** `contentfp` over the item as the blueprint generated it, `fingerprint` over the item as realised
    (stored parameters, assigned placement, error flags, name, text and options), the pool's over all its keys and
    fingerprints.
  - **Question texts** name the scale by its blueprint label (`K1.2`) and the item by its key, in the site's language.
    Before, they named the engine scale, whose name carries the run, and were rendered in the language of whoever
    set the run up: the same item read differently in each strategy cell. Own templates may still use `{scalename}`.
- **The pools are compared and a defect is said (#154 AK2–AK4).** `item_identity::compare()` groups the runs by what
  their pool may depend on (replication, model, variant, recipe; not the strategy).
  - **Within a group** every pool must be the same to the bit. A run that differs is listed with the items that
    differ, are missing or are extra; duplicate keys too.
  - **Between groups** the differences are the design: the varying factors, and per replication and model each pool
    variant against the ideal pool item by item (same, content changed, realisation changed, removed, added).
  - **Shown** on the results page (a line, and a warning in the analysis basis on a defect), in the package (`itempool`
    per run, `itemidentity` per experiment), and in the research dataset's item table (`replication`, `poolvariant`,
    `itemkey`, `contentfp`, `fingerprint` beside `runid` and `questionid`).
  - **Runs from before 0.7.61** have no keys: named as such, never keyed afterwards.
- **The same twin answers the same item alike in every strategy cell (#155).** New runs are created under **RNG schema
  2**: the random number of an answer comes from master seed, replication, twin and item key, no longer from run,
  person row and question.
  - **Same conditions, same answer:** the same category and score fraction in every strategy cell, dichotomous and
    polytomous.
  - **Other conditions, same random number:** another stratum, severity or a shifted or miscalibrated true parameter
    draws the same number through another probability. Nothing is copied.
  - **Retries, lost responses or requests, restarts and resets** draw nothing new. An item presented again to the
    same twin would get the same answer (documented rule).
  - **Runs from before** keep schema 1 and are answered as they were; the manifest and the package say which schema a
    run has.
- **How each answer was drawn, in the step export (#155 AK5).** New columns: `rngseed`, `uniform` (the common random
  number), `trueability`, `trueprobs`, `responsecategory`, `oraclefraction`, beside `replication`, `twinid`, `itemkey`,
  `rngschema`, `runid`, `questionid` and `score`.
  - **Checkable without the plugin:** the pair, the rule (dichotomous: correct when u < P(1); polytomous: the smallest k
    with u < P(0) + … + P(k)), and that the engine recorded what was drawn.
  - **Schema 1 runs:** the new cells stay empty; their answers are not reconstructed.
- **Proved on a real setup (#154 DoD4, #155 DoD3).** `cli/smoke.php` checks, after the sittings:
  - every group of runs that must share a pool shares it;
  - from the step export, no twin answered one item differently in two runs, every recorded answer is the drawn one,
    at least one item was shared, every run is under schema 2.
  - `--pairs=FILE` writes the steps with their draws as CSV.
  - **Worker E2E:** the step "Issues 141/142/160" writes `pairs.csv`; the step for #134 now plays classic and fastest
    with a lost response and a lost request in each sitting (four reconciliations) and writes `pairs-recovery.csv`.
- **Tests:** `item_identity_test`, `item_identity_setup_test` (real setup with the engine, five strategies, two
  replications, one in reverse order, one run set up twice), `twin_response_test` (2PL and GPCM, five strategies, two
  replications, 100 twins, 200 items: no answer differs; stratum, severity and a shifted pool draw the same numbers;
  schema 1 kept; the step export's draw checked from its own columns).
- **Documentation:** `docs/dev/item-identitaet-crn.md`.
- **A research data package of an experiment (#156).** "4. Results → Export" and the experiment page offer one ZIP
  for an independent re-analysis of the runs in the current selection:
  - **Tables** (UTF-8 CSV): experiments, runs, items, twins, truth_profiles, twin_item_responses, attempts, validity,
    analysis_population, steps, estimated_profiles. Joined by `experimentid`, `runid`, `replication`, `twinid`,
    `itemkey`, `questionid`, `attemptid`, `step`.
  - **Potential answers apart from administered ones:** every twin's answer to every item of its pool, computed by the
    function that answers in a sitting (RNG schema 2 runs only), in a table of its own; the steps hold what was really
    administered, now with slot, time, question state and the answer as Moodle summarises it.
  - **Every sitting,** valid, invalid or unknown; `analysis_population` says which ones the results count under the
    filter and why the others not. Twins without a sitting are in `twins`.
  - **Described and checked:** `codebook.json` (every column with type, unit and meaning, EN/DE), `manifest.json`
    (schema version, versions, filter, per run RNG and item schema, per table rows, bytes and sha256),
    `reproducibility.json`, `README.md`.
  - **Size first:** the export tab forecasts the rows per table from grouped counts, never by reading the sittings:
    exact for every table but steps and subscale estimates, which are bounded from above ("at most"). Up to a million
    rows the package streams directly; beyond, and on request, it is built in the background and listed for download
    (export capability only).
- **No estimate is not an estimate of 0 (#156 AK7).** A sitting without a final ability had `esttheta` 0 and an error
  of minus its true ability in exports, and entered RMSE and correlation as such when "all" sittings were selected.
  Now both are empty and the sitting is left out of RMSE, correlation and `metrics::ability_recovery()`.
- **Found while counting queries (#156 DoD3):** the step export asked for the run's root scale once per sitting on the
  TI@n path; now once per run. The step CSV of the 50 000-sitting benchmark went from 12.9 s to 8.3 s.
- **Tests:** `research_package_test` (3 strategies × 2 replications × 2 pool variants, 12 twins per run, sittings of
  different lengths, valid, invalid and without estimate, twins without sitting: every table counted and checksummed
  as the manifest says, every key joining, one potential answer per twin and item, every administered answer equal to
  it, the population as the results page counts it, the forecast exact; no query per sitting; the background build and
  its access check), Playwright `downloads.spec.js` (the package from the experiment page link, unpacked and checked
  against its manifest; refusals without POST, session key or capability).
- **Documentation:** `docs/dev/forschungsdatenpaket.md`.
- **The dashboard recomputed in R from the package (#157).** The package carries `reanalysis/` (base R ≥ 4.1, no
  packages, offline) and `reference/dashboard.csv`, the figures of "4. Results" as the results page computes them under
  the package's filter (`research_reference`).
  - `Rscript reanalysis/run_all.R` checks every table's rows and md5, recomputes the figures from the raw tables
    (abilities, steps, items, subscale estimates, the population) and writes `figures.csv`, `comparison.csv` (expected,
    actual, difference, tolerance, PASS/FAIL/NOT_REPRODUCED per figure), `coverage.csv`, every plot's points and PNGs.
    Exit status 1 on any FAIL.
  - **Recomputed and compared:** Overview (key figures, strategy and cell tables), Global (recovery, range, exposure),
    Subscales (local recovery overall, by category, by subscale), Robustness (global, local and ranking outcomes —
    Spearman, top-3, nDCG@3 — per cell and their differences to the ideal pool), Test flow (feasibility of the
    precision target), Mode-specific detection (every mode against the truth and against each baseline, paired, on
    common scales and unpaired: recall, precision, F1, bias, RMSE, MAE, correlation, target RMSE, Spearman, top-1,
    top-3, nDCG@3, mean difference).
  - **Not recomputed, said so:** the count of scale results with an administered item in the detection table (it
    includes results without an estimate, which the package does not hold) is NOT_REPRODUCED; scale coverage, spread,
    item classes and the comparison of flows are "not reproduced" in the coverage matrix. Never PASS.
  - **Tolerance:** counts equal; otherwise 1.5e-6 (both sides round to 6 decimals, summation order and half-way
    rounding differ); percentages 1e-9 relative.
  - **Proved:** `research_package_test::test_the_r_reanalysis_reproduces_the_dashboard` runs R on the packages of a
    2PL and a GPCM experiment (3 strategies, 2 replications, 2 pool variants, 2 strata, lengths 12–18, valid and invalid
    sittings, strategies with every detection role): 681 and 1 009 figures, all PASS; an estimate moved by 0.5 logit
    makes it fail on the bias, a line taken from a table makes the package check fail. CI installs R 4.3.3 (pinned) in every PHPUnit job and requires it (`CATQUIZLAB_REQUIRE_R`).
  - **Documentation:** `docs/dev/r-reanalyse.md` (inventory of every figure with definition, columns and status),
    `research/README.md` (EN/DE).
- **The runs table names each run's precision target and test length budget** (`setarget`, `globalminitems`,
  `globalmaxitems`), and the package has `filter.csv`, `codebook.csv` and `manifest-tables.csv` (with md5): what a
  re-analysis without a JSON parser needs.

## [0.7.60] — 2026-11-15 — Re-audit 14.11.2026, blocks A and B: a run's own work apart from when it is done (#160), the claim order instead of the run id, a calibrated range, all experiments at once (#158), questions that do not count said apart (#141); experiments A–Z (#153), runs named with their experiment and strategy (#150), renaming without touching the design (#152), log-normal discrimination as three coupled inputs (#159)

No database change.

- **A run's own remaining work and its completion are two figures (#160).** Until 0.7.59 a run's "Remaining" was the
  work of every run with a smaller id plus its own, over the capacity: run #86 at 997 of 1 000 sittings showed
  2 h 35 min, the time of #84 and #85 before it (screenshot 14.11.2026).
  - **Own remaining work** (new column): the run's open sittings and questions (exact, estimated, at most, unknown)
    and how long one worker needs for them, from its own duration (its strategy's or its experiment's while it has
    none). Other runs never change it. Below it the **own processing time** at the workers the run has right now, or
    "no worker on it".
  - **Done by (incl. waiting)**: the site's queue played through in the order `job_claim` hands out sittings
    (`nextruntime`, `timecreated`, `id`), across every claimable run of every experiment. Work in flight first, then
    each group of queued sittings; a retry waiting for its backoff at the end of the line; the last sitting of a run
    taking a whole sitting. "Waits behind ≈ …" names the other runs' work ahead.
  - The experiment's **Remaining** and **Estimated finish** are its last run's; its own work is shown beside them. A
    help section explains the four terms (EN/DE, keyboard, screen reader).
  - `eta_test::test_the_screenshot_86_no_longer_inherits_84_and_85`: the screenshot as data.
    - **Old method:** over two hours for #86.
    - **New:** 3 sittings, ≈ 75 questions, 3 min of worker time, done in about a minute.
- **Capacity measured honestly (#160 AK07).**
  - **Window:** only the part of a sitting inside the measuring window counts, over the part of the window that had
    any work. The window is sized by the sittings being played now, not by an old experiment's hour-long ones.
  - **Bounds:** at least the sittings in flight, at most the workers there are. Before, a long sitting that ended in
    the window counted whole and made slots no worker had.
  - **No capacity:** no forecast and no countdown.
- **One reading per poll, no query per run (#160 AK12, #141 AK6).** New `run_figures`: counts, durations, starts, busy
  time and the queue groups of all runs in a fixed number of GROUP BY queries.
  - **Shared by:** the progress card, the run table, the poll's run cards (`status_report::run()` takes the figures)
    and step 3's run list.
  - **Before:** `live_progress` and the poll asked twice per run.
  - **Test:** `eta_test::test_the_query_count_does_not_grow_with_runs` (1/10/40 runs).
  - **The whole poll, too:** the queue breakdown checked each queued run's scale generations with two queries per
    run, and each run card read the site's queue again. `cli/bench_progress.php` showed the poll of "All
    experiments" at 4625 queries for 1000 runs and one experiment's poll growing three per run. Now one grouped
    query (`scale_inventory::recovery_required_many()`) and the site's queue once per poll
    (`status_report::run(…, $breakdown)`): 93 and 124–128 queries at 1, 10, 100 and 1000 runs.
    `progress_overview_test::test_the_query_count_does_not_grow_with_runs` covers both polls.
- **All experiments at once (#158).** "3. Progress → All experiments" showed the last 25 unfinished runs. Now:
  - **On top:** the population. Experiments by state, runs, sittings and questions summed with exact denominators
    (never an average of percentages), and when everything open will be done: the open experiments' forecasts, then
    the experiments waiting in the execution queue one after the other. Without a duration for one of them: no
    time, "at least until …".
  - **Below, A–Z:** every experiment, finished ones included, as a section that opens to all its runs (run id with
    link, strategy, design cell, status, sittings, questions, own work, done by). Each section is what the
    experiment's own page shows, built from the same reading (`live_progress::build`).
  - **Paging and live updates:** sections are paged by 20, the totals cover all. The live poll updates totals,
    sections and runs in place. A section somebody opened or closed stays that way, also across a reload.
  - **Test:** `progress_overview_test`. 3 experiments with 32 runs including a paused and a held one add up exactly,
    and each section equals its experiment's page. Waiting experiments come after the running one. The query count
    is the same for 10 and 110 runs. Paging.
- **Questions that do not count, said apart (#141 AK5).** Questions answered in an abandoned execution or in a try
  a retry replaced are shown beside the run's count ("… answered in executions that do not count"), never added to it.
  - A sitting waiting for its trace now counts with its answers. Before, the count fell for a moment with every
    sitting that ended (found by the new probe, below).
  - An adaptive sitting still in flight past its estimated length keeps at least one question open: no 100 % of
    questions before it is collected.
- **Every progress bar says its unit to a screen reader (#141 AK8):** sittings ("… of … sittings") or questions (the
  question text, including "total not determinable"). The labels name the unit, and the poll updates the values.
- **Run lists name the strategy and link the run (#158 AK5).**
- **`cli/smoke.php --strategies=a,b --eta-probe=FILE` (#160 DoD04/05, #141/#142 DoD2).** A sweep over several
  strategies played by the same workers.
  - **Every 5 s:** a progress snapshot, checked for contradictions. Runs adding up to the experiment, own sittings =
    open sittings, nothing left yet not final, the experiment's remaining = its last run's, the question count never
    falling without a failure, no 100 % of questions with sittings still queued.
  - **At the end:** every forecast against the run's actual end (mean absolute error, median and 90th percentile of
    the relative error, share of ends inside the range).
  - **The poll beside it:** each snapshot is followed by the poll the page makes (`live_status`): same total,
    never behind.
  - **The page itself (`--watch-page`, #141 DoD 2):** a browser signed in as a temporary manager
    (`worker/watch_progress.js`, Puppeteer from the worker toolchain) reads the progress page every 5 s while the
    run is played: the header's question count, bar and sittings, and each run row's question count, as the page's
    poll left them, every sixth time freshly loaded. Each reading must never fall, never lag the server by more than
    ten seconds, never be ahead of it, and never show 100 % with sittings queued. The page and the poll now carry the
    counts as `data-done` attributes, so nothing parses translated text. The temporary user is deleted afterwards.
  - **Fails:** on any contradiction, or when no snapshot had two runs in flight.
  - **Worker CI:** new step, with `--watch-page`; snapshots, page readings and summary kept as evidence.
- **The forecast's range is honest about borrowed durations (#160 DoD05).**
  - **Borrowed:** a duration borrowed from another strategy counts with the spread of single sittings, a pace of
    the first questions with half a sitting either way.
  - **Last sitting:** every completion carries the spread of its run's last sitting.
- `cli/seed_progress.php --state=parallel` and two Playwright tests (#160):
  - a run at 17 of 20 shows its own three sittings apart from when it is done;
  - server JSON, poll and page agree;
  - the terms open by keyboard; no horizontal scrolling at 390 px.
- **Docs:** `docs/dev/eta-methode.md` rewritten for the two figures, the claim order, the capacity and the tests. The
  comments about a serial run-id queue are gone.
- **The range calibrated against measured ends (#160 DoD05).** The probe above, run on this installation, showed
  where forecasts missed; four changes, each with a test in `eta_test`:
  - **The last sitting begun:** a run with only sittings in flight is done when the one begun last is, not when their
    average would be. Near the end of a run the forecast came out too early by half.
  - **Its own pace first:** a run with nothing of its own or its strategy's finished takes the pace of its own
    questions before the experiment's mean. A FASTEST run borrowed CLASSIC's 120-question sittings and was forecast
    five times too long. Where only an upper bound of its questions is known, the borrowed duration stays, at most
    pace × bound.
  - **Few sittings:** Student's t for n − 1 degrees of freedom instead of 1.96 (4.303 at three sittings).
  - **Drift:** the gap between the mean of the last five finished executions and all of them widens the range.
  - **Only in flight borrows nothing:** such a run is an estimate on its own duration, no longer provisional because
    of other runs' queued work.
  - **Measured** on this machine (two real runs, CLASSIC and FASTEST, four workers):
    - three sittings per run, as in the worker CI: 96 and 100 % of the actual ends inside the range (66 and 63
      forecasts);
    - twelve sittings per run: 80 % inside (238 forecasts, before 59 %), median relative error 0.18 (before 0.33).

    The misses are the FASTEST run running out alone after CLASSIC, forecast up to twice too late, never too
    early. Its first sittings, played beside CLASSIC's, took longer than its later ones. Recorded in
    `docs/dev/eta-methode.md` as a known limit.
- **Experiments A–Z everywhere (#153).**
  - **Library:** sorted by name by default (the language's collation: case ignored, umlauts beside their letter,
    numbers by value, equal names by id). "Last change" and "state" stay on offer and end A–Z too, so no two rows
    swap places between two loads. The sort is kept as a preference, the search for the session.
  - **Reset:** "Reset" under "No experiment matches" now clears the kept search; with the search kept for the
    session it left the search in place (found by `library.spec.js`).
  - **Selector on every tab:** every experiment, A–Z; it was the last 50 changed, so older ones vanished from it.
  - **"All experiments":** the same order (`experiment_order`).
  - **Tests:** `experiment_order_test` (67 experiments with umlauts, case, numbers and equal names; changed
    timestamps and states; rename), Playwright `names_order.spec.js` (55 seeded experiments: library, selector,
    reload, poll, search and sort kept, "All experiments" across its pages).
- **Every run named with its experiment and strategy (#150).** The run list of step 3, the worker list and the list
  of runs with ambiguous scales show experiment (linked, shortened at 40 characters with the full name for screen
  readers), run id (linked) and strategy, read for all runs in one query (`run_labels`). A rename shows everywhere at
  once. Tests: `run_labels_test` (two experiments with the same strategies, rename, orphaned run, one query for
  300 runs), `names_order.spec.js` (links, one experiment only, 320 px). At 320 px the run list and the task table
  of step 3 widened the page; both now scroll inside their own box.
- **Rename an experiment whose runs lock its design (#152).** Name and description have their own form on the
  experiment page, in every state, beside the locked design.
  - **Only those two:** `experiment_metadata::update()` changes name and description and nothing else; the design
    hash (`designhash` in the reproducibility package) is the same before and after. Runs keep the name they were
    created under (`experimentnameatrun`).
  - **Safe:** POST with sesskey, `local/catquizlab:edit`, validated (not empty, 255/4000 characters), under a lock.
    An editor opened before somebody else saved is refused with the current values shown, not overwritten.
  - **Audit:** each change is the event `experiment_metadata_updated` (who, when, old and new name) in the standard
    log; the page lists the last changes. The event stores names an author typed, no personal data beyond the
    acting user's id, which the log store's own privacy provider covers.
  - **Found by the new browser test and fixed:** the form's fields had the ids of the locked experiment form on the
    same page (`id_name`, `id_description` twice), which broke their labels for screen readers; they are now
    `metadataname` and `metadatadescription`. Experiment names were escaped twice in the selector, the run lists and
    "All experiments" ("&" showed as "&amp;"): names now reach the templates as filtered plain text and are escaped
    there, once.
  - **Tests:** `experiment_metadata_test` (every state, concurrent edit, validation, capability, log),
    `names_order.spec.js` (rename of a running experiment: refused empty name, lost update refused, library,
    selector, run list, package with unchanged design hash).
- **Log-normal discrimination as three coupled inputs (#159).** μlog, σlog and E(a), any two giving the third: the
  two typed last decide, the computed one follows without taking the focus. New experiments start at 0 / 0.3
  (E(a) ≈ 1.046028).
  - **Sketch:** a live density of a with the central 90 % interval and E(a) as a labelled line, a constant for
    σlog = 0, nothing stale for an invalid pair; a text alternative with the key figures.
  - **Phone width:** the editor's three-column row had Bootstrap's negative gutters, which pushed the form 15 px
    past a 320 px screen; it has none now.
  - **Stored:** only `meanlog` and `sdlog`, as before; no third value. Pairs with no solution (E(a) ≤ 0, σlog < 0,
    ln(E(a)) < μlog, not finite) are refused on the field they concern, never corrected silently.
  - **Tests:** `lognormal_test` (the three reference cases, every direction and back, quantiles against tables, the
    density integrating to 1, the form storing two and showing three), Playwright: coupled input, sketch, invalid and
    half-typed values, save and reload; keyboard, decimal comma, 320 px, 1PL; screenshots of the three reference
    cases.

## [0.7.59] — 2026-11-12 — Audit 11.11.2026: counts the downloads have (#115), three levels of an end (#134), a test's queue given back exactly (#120), web memory limit in the traces (#132), a hung page ends its sitting after one timeout

No database change.

- **Export tab counts = download rows (#115/#112/#147).** New `cli/provenance_snapshot.php`: for one experiment and
  each validity (valid, invalid, unknown, all) the observations, the export tab's count, the CSV rows and the JSON rows
  parsed back from the streamed files, the size check and the queue; exit 1 where any disagree. It found two counts of
  the tab that were not the download's: the item level counted the items each sitting used (605 000 for a download of
  1 250 rows, one per materialised item of the selection's runs), the run level only runs with a sitting of the chosen
  validity (0 for a download of 2 rows). Both now count what the download has. The 9 000 → 8 706 of the audit is the
  attempt level: 0.7.56 printed the size check (every sitting with a trace, any validity), 0.7.57 the sittings of the
  chosen validity - the download, byte-identical in both, has 8 706 rows (reproduced with the same seed: valid 8 706,
  invalid 294, all 9 000).
- **Three levels of how a sitting ended (#134).** Results and the attempt export keep apart the terminal code (the
  collected history row's; a failure's only where nothing was collected), the transport events of executions that
  failed and were retried, and the answer submissions reconciled and continued. Before, the history code was whichever
  came last, so a sitting that lost a request and then ran out of questions said `submit_connect_failed`. Attempt
  export: `terminalreasoncode`, `transportevents`, `recoveredevents`, `executions`, appended.
- **An execution nobody reported is a failure in the history (#134).** A worker killed in the middle of a sitting
  (Kampagne B: SIGKILL) reports nothing; its sitting went back into the queue with only a "requeued" row, and the
  export's `transportevents` stayed empty for an execution that was lost. Releasing a dead worker's sittings and
  reclaiming a lapsed lease now write the failure row first (`worker_timeout`, the worker named, tagged
  `[worker:gone]` / `[lease:lapsed]`), then the retry decision, as for a failure the worker reported itself.
- **The collected row carries its end (#134).** A worker's completion report collects the trace first - which is when
  the stop reason and its code are known - and writes the collected history row after; the code went to a collected
  row that did not exist yet. Every sitting collected through a worker's report had a collected row without a code, so
  `terminalreasoncode` came out empty in the live runs of Kampagne B (the unit test had written the row first). The
  code now waits for its row.
- **Smoke and load tests give other queued work back exactly (#120).** `queue_deferral`: each deferred sitting's own
  `nextruntime` is recorded (in the configuration too, so a killed run is put right by the next) and restored only
  where the deferral still holds it. Before, every other queued sitting went an hour ahead and, at the end, to 0: a
  retry's backoff was lost either way.
- **Web memory limit in every request trace (#132).** `request_trace` lines carry `memorylimit` as the request had it;
  `cli/accept_logs.php` reports the web server's limit from its own requests beside the command line's (which the
  audit rightly found said `-1`).
- **A worker waits for a sitting that is not due yet (#110/#133).** An empty claim now says when the next queued sitting
  of a run that hands out work is due (`nextdue`, seconds); the worker waits for it - polling at most every 30 s,
  `--max-idle` / `CATQUIZLAB_MAX_IDLE` in all, default 300 s - instead of leaving. In the CLASSIC load test with 10
  workers one sitting failed ("DOM.resolveNode timed out" on the overloaded machine), went into its retry's backoff,
  and every worker had left the queue as empty by the time it was due: it sat out the 30-minute limit unplayed.
- **A page that stopped answering ends the sitting after one timeout (#110/#133).** In the rerun of the same load test
  one sitting's page froze after its 26th answer. The worker swallowed the first timed-out call, waited out the next,
  then asked the frozen page for a screenshot, its DOM and its title: 15 minutes, and the retry fell due after the
  50-minute limit. Now a DevTools call that runs into the protocol timeout is never swallowed or repeated, and the
  failure is saved from what was recorded before (previous screenshot, events; event `page-unresponsive`) instead of
  asking the frozen page three times more: one timeout instead of six. The timeout is the worker's own,
  `--protocol-timeout` / `CATQUIZLAB_PROTOCOL_TIMEOUT`, default 180 s as Puppeteer's; 90 s was tried: after 37 minutes of
  the same load test 11 executions had failed and 12 sittings were collected (a starved renderer is slow, not dead). Worker test
  `unresponsive.test.js` freezes a page on purpose.
- **"Out of questions" before the minimum is the pool's limit only where the pool was short (#123/#141).** The run
  contract took the engine's word: every `noremainingquestions(beforeminimum)` under the global minimum was
  `pool_exhausted_before_min`, kind "design (the pool could not supply the minimum)". In the ALLSUBS load test two
  sittings ended so at 85 and 90 of 240 items, the minimum 120: the engine had removed one subscale early (at 5 and 2
  items) and closed the two others at their subscale minimum of 40. Now the contract counts what the pool could still
  have given the sitting - per scale the unplayed items, within the subscale maximum - and says
  `ran_out_with_items_left` (defect) where that reaches the minimum; `pool_exhausted_before_min` stays for a pool that
  could not. Where the per-scale count cannot be made (unmapped items) the engine's word stands.
- `cli/smoke.php` lists every sitting that ended short (trace stop, engine status code) and every sitting that did not
  finish (status, tries, next run, lease, last history entry); `--require-all` fails the test on any unfinished one,
  and `cli/load_matrix.sh` passes it. When the time limit ends the wait with sittings outstanding, the smoke test
  holds back the experiment's queued sittings and lets the ones in play end (at most 240 s) before it checks anything:
  the workers went on playing during the checks, and in the gate's load test (300 sittings, 252 collected in 30
  minutes on 2 CPUs) a sitting collected between reading the reproduction package and the run made the two contracts
  differ (`DISAGREES: the package holds another contract than the run`). The end comparison now also takes its sittings
  before the analysis and the export, and compares package and run only on readings with the same sittings. The load matrix's summary no longer
  stops at the sampler's unfinished last line.
- `scale_inventory_test::test_a_sound_tree_passes` stages engine scales with the ids the database gives them; it was
  skipped everywhere before (one of the 16 skips the audit asked about).

---

## [0.7.58] — 2026-11-11 — CI fixes: Behat fixture under the design thresholds (#112), worker E2E end comparison

No database change, no change to what the plugin does; two test fixes found by the CI run on 0.7.57's predecessor.

- **Behat, "Compare related tests" and "Layout" (all three Moodle lines, both scenarios red in CI).** The step
  `a full-trace sitting is collected in run …` wrote a sitting of three questions. Since #112 a run without a readable
  engine test is judged by its own design, whose minimum is ten questions and whose SE bound is 1.0, so the sitting
  counted as invalid and neither the comparison nor the layout section had anything to show. The fixture now plays ten
  questions and ends at SE ≤ 1.0, a sitting the design counts as valid; the rule stays as it is.
- **Worker E2E, step "Issue 134 — a lost response and a lost request are reconciled" (legacy, moodle5, moodle53).**
  `smoke.php` took the reason code of the last history entry (a recovered `submit_connect_failed`) for the sitting's
  end and reported "DISAGREES". It now compares the code of the COLLECTED entry with the engine, the analysis, the
  export and the package (already in the 0.7.57 ZIP, not in the CI'd commit).
- `.gitattributes`, `.gitignore`, `cli/experiment.json`: line endings as in the repository.

---

## [0.7.57] — 2026-11-11 — Results at scale (#147), collection race (#138), validity (#112), acceptance tools (#121, #123, #132), no keys in URLs (#149)

Database change: two columns on `local_catquizlab_attempt` (`digestjson`, `digestbytes`); an ad-hoc task fills them in
for sittings collected before (`build_trace_digests`, requeues itself in shares of 5000; until then the results take the
digest from the trace as they read it).

- **Digests (AK4, AK5).** A long sitting's trace is mostly the engine's record of every step (progress of each question,
  ability path): 94–96 % of it at 625 questions and 20 subscales. The results read none of it. `trace_digest` is the
  trace without those records, written beside it at collection and import; every pass of the results page, its tabs and
  exports, the answer matrix and the subscale evaluation read the digest. Only the step export, the single test flow and
  the comparison of flows read whole traces — the step export now in batches instead of one query per sitting.
  `size_check()` counts the bytes the analysis reads (digests).
- **Fewer passes and queries (AK5).** Runs are described in three queries for all of them, not four per run, and once
  per query object; people are read per batch, profiles per batch when first needed, run records once per query.
  `provenance()` takes any whole pass this query has ended; the overview's people section and the export tab's counts
  come from passes that read them anyway. The test flow tab no longer reads every trace for a verdict that reads none.
  Overview tab of 6 037 local sittings: 26 369 → 1 856 queries, 3.9 → 0.8 s.
- **Memory (AK4, D3).** The subscales tab holds its subscale results packed (`subscale_store`, 49 bytes a result) and
  computes every figure from all of them; its three plots draw a stable sample of at most 2 000 points, said on the
  plot. Robustness and the run export no longer hold every sitting's item list; robustness reads its sittings' digests
  and profiles 200 at a time. 9 000 sittings of 625 questions and 20 subscales: the subscales tab died at 512 MB
  before and peaks at 36 MB now.
- **Stable samples (AK7).** Plot samples are drawn by a hash of the sitting (`stable_sample`), the same on every reading,
  instead of `random_int()`; below 2 000 points nothing is sampled, as before.
- **Same results (AK7, D4).** `trace_digest_test` compares everything the results produce — overview, provenance,
  validity counts, scale coverage, subscale rows, every export level, mode detection, robustness, answer matrix, subscale
  evaluation — from digests, from traces without digest and from whole traces, for three validity filters and both
  rules: identical to the last digit. `cli/measure_results.php --compare` does the same on any site.
- **Export tab.** The attempt level's row count is the export's own (sittings of the chosen validity), not every sitting
  with a trace.
- **Fatal errors (AK1, AK2, AK3, AK8, AK10).** The log line now has `kind` (memory, system, time), `step`, `tried`,
  `current`, `limitini`, `limitraised`, `file`, `line`, `php`, `sapi`, `maxexec`, `runtime`, `queries`, the process's
  `rss`/`hwm` and the memory cgroup's limit, use and OOM kills, and every phase and step with peak/ms/queries.
  "Out of memory (allocated …)" is the system's, not PHP's limit, and said so (`results:outofsystemmemory`); a timeout
  is logged as `local_catquizlab time:`. The analysis is buffered until complete: at a fatal error the half-written
  table or plot is discarded and the message stands in its place, with `role="alert"`.
- **Request profile (AK3).** `results.php?profile=1` shows site administrators what the request took, phase by phase
  and step by step (`request_profile`).
- **One run** in the results page: `runid` is taken from the URL.
- **Step export** 2.7 times faster: the item parameters are read once per sitting, the responses indexed once.
- **Measurement tools.** `cli/seed_results_scale.php` seeds long experiments (twins, two strategies, invalid shares);
  `cli/measure_results.php` measures every step in its own process (a step that dies is recorded with its fatal error).
- Tests: `trace_digest_test`, `resource_guard_kinds_test` (real memory exhaustion and real timeout with half a table
  written), Playwright `results_scope.spec.js` (all experiments, one experiment, one run: every tab whole; the step export
  as a whole file).
- **#138: a waiting sitting collected by a run's re-collection is recorded.** `attempt_collector::collect_run()` collects
  sittings waiting for their trace as well; when the engine's attempt had arrived it set them "collected" without a word:
  no "collected" in the history, and the run was not told one more sitting had finished. Now recorded as when the
  pipeline's look finds the trace. Found with the new `cli/race_collect.php`: real collected sittings played again by
  separate processes at once — workers reporting completion again and again, the pipeline's look, the run's
  re-collection, the lease recovery and a reader — while the engine's attempt is away and comes back. Checked per
  sitting: never "collected" before the engine attempt is back, never without trace or engine attempt, collected once in
  its history, the same trace, no second engine attempt, lease released. 0.7.56 failed "collected once" on PostgreSQL and
  MariaDB; 0.7.57 passes every check on both. The sittings are put back as they were.
- **#149: no key in a URL any more.** Decided 11.11.2026: no session key and no other key is sent by GET. The plot's
  PDF download, the library's delete, the presets' delete, the "start workers" action of the status card and the state
  line, and the axis and comparison forms of the results page sent the session key (the PDF also the plot's key) in
  the URL — into the browser's history, the web server's access log and the next page's referrer. They are posted
  now; the delete preview of an experiment needs no key (it changes nothing; the deleting is the confirmation form's
  POST). The PDF, the reproduction package, both log downloads and the run's artefact ZIP refuse a GET.
  `cli/scan_get_secrets.php` crawls the plugin's pages as an administrator and lists every link, GET form or script
  request with a key (0 found on 144 pages); `no_secret_in_url_test`; `accept_exports.php` and `accept_logs.php` post
  these downloads and check that the GET is refused.
- **#143, #144: a marker's tooltip names every member.** A marker of several observations said the first label and
  "and N other(s)"; it now names every person, twin or subscale on it, each once with how often ("a ×2; b; c").
  Playwright `plot_semantics.spec.js`: every marker of the overview, global, deficits and subscales plots is exactly
  its CSV rows (same exact coordinates, same count) and its tooltip names every label of them.
- **#145: "gone" only after a complete deletion.** The experiment's own row goes last, and only when nothing of it is
  left in the lab's tables — rows of its runs included, found by the runs' ids once the runs are gone
  (`purger::left_of()`). Anything left stops the deletion with `purge:incomplete`; the task is retried and the list shows
  the experiment as being deleted meanwhile.
- **#146: plots at every width and zoom.** Playwright `chart_layout.spec.js`: 320, 375, 390, 768, 1024, 1280, 1440 and
  1920 CSS pixels, and 125 % and 200 % zoom — every plot of the deficits tab and the overview below the bar, inside the
  window, uncovered, with its texts inside it, its download menu reachable by keyboard and not under the bar; the
  bounding boxes in `chart-layout.json` and a screenshot of each case. A second test: every rule of `styles.css` names
  the plugin, and Moodle's bar is the same on a page of Moodle's own.
- **#112: engine validity without the engine test's settings.** `engine_validity::thresholds()` took the stop rule's
  minimum items and SE limit only from the engine test the run was provisioned with. A run whose engine test had gone (or
  an imported run) had no thresholds, and every sitting of it counted as valid under the engine rule — silently. Now the
  thresholds come from the run's design where the engine test is gone (`source: definition`), and a sitting is
  "unknown" only where neither says. Covered by `validity_matrix_test` (ten kinds of sittings × both rules × every
  strategy, the same counts in the stream, overview, provenance, every export, the export tab, the funnel and the
  reproduction package).
- **#121: HTTP acceptance of every download.** `cli/accept_exports.php --experimentid=N` logs in as a temporary manager
  and a temporary user without a role and fetches every export family through the web server: CSV, JSON (its
  `metadata.rows` against its rows), metadata, the reproduction package, log text and JSON, the run artefacts ZIP, plot
  SVG and PDF — for one experiment, all and an empty selection; status, type, file name, size, SHA-256 and schema per
  case, and that the user without a role gets no file.
- **#132: HTTP acceptance of the logs page under a large trace.** `cli/accept_logs.php --runid=N` writes 250 000 request
  lines of the run's sittings across a day boundary into the server's trace files and asks the logs page through the
  web server: three pages (none twice, joined, in order), newest first, errors only (the count written), a search, both
  downloads with their filter, a window across midnight from two day files, the live tail while lines are written, the
  user without a role, retention. Every request goes out with the trace header, so the server records what it cost.
  Afterwards it takes its lines out again (`trace_seed::remove()`).
- **#123: the run contract end to end.** `cli/smoke.php --budget=G1,G2,S1,S2,SE1,SE2` plays real sittings under the
  given budgets, and every smoke run now compares each collected sitting's end and length between the engine's own
  record (its status, the host's stop code, the stop text), the analysis (what the attempt detail and the tabs show),
  the export of sittings and the reproduction package's contract. `cli/contract_matrix.sh` runs the cases of the
  provisioning read-back test — three strategies, global budgets 3–6 and 1–8, subscale budgets 1–3 and 2–2, SE targets
  0.30 and 0.50 — plus the classical test's all items, the sweep with cell overrides (#104) and the root scale (#102).
  `smoke.php` checks and prints the contract and the ends before it fails a case for too short a sitting or for no valid
  observation, and gives the installation's other queued sittings back however it ends (a failed check left them an
  hour in the future).
- **Seeders judged by their design (#112).** `seed_modes.php` writes each scale's standard error, `seed_results.php`
  gives its runs an SE bound its sittings keep: with the design's thresholds applied (see above) their sittings are the
  valid ones they were meant to be.
- **Load matrix with real CAT sittings (#110, #124, #136).** `cli/load_matrix.sh` plays workers × mode (classic and
  allsubs as long tests of `MINANSWERS` questions, a short control mode), each step through `cli/smoke.php`, while
  `cli/load_sampler.php` samples the web server's processes, their resident memory and the database's connections;
  `cli/request_report.php` then reads every traced request of the step: status, 5xx, fatals, PHP peak, process RSS,
  queries per request, web server processes, sittings, and when each sitting's first request came (staggered starts,
  #120). `smoke.php --concurrency` gives the installation's worker setting back when it ends.
- **Request traces say more (#132, #110).** Each traced request's line now carries its database queries (`queries`) and
  the serving process's resident memory at its end (`rssmb`, `hwmmb`) besides PHP's peak.

## [0.7.56] — 2026-11-11 — Security: no request URI in the fatal-error log (#149)

No database change.

- `resource_guard::log_line()` wrote the request's whole `REQUEST_URI` — query string included, so a `sesskey`, a
  token or a personal filter value — to the server's error log when a results page ran out of memory. The line now
  carries only allowed, typed fields: the script path without query, fragment or slash arguments; phase, peak, limit
  and phase peaks (#147); `experimentid`, `runid`, `replication`, `sittings` as numbers; `tab` only as one of the
  results page's tabs; `traces`, `largestbatch`, `read` as sizes. Anything else the page adds is dropped and counted
  (`dropped=N`). Every value is one printable ASCII token of at most 160 bytes: no line break, control character or
  space from the request can start a line of its own (log injection), and an overlong value is cut visibly (`~cutN`).
- New request id in the line (`rid`, `ridsource`): Apache's `UNIQUE_ID`, a proxy's `X-Request-Id`, the worker's
  correlation id, or a random one. The page's own out-of-memory message shows the same id (`data-requestid`), so a
  screenshot finds its log line without the log needing anything personal.
- New `log_redactor`: one rule for all logs — names are compared decoded (also twice), lower case and without array
  brackets, so `ses%73key`, `SESSKEY`, `sesskey[]` and repeated names are caught as well as `sesskey`, `token`, `key`,
  `password`, `secret`, `authorization` and `email`; values that are e-mail addresses go whatever their name. The
  worker request trace (`request_trace`), attempt history and failure reports (`attempt_history`), the log viewer with
  its downloads and the reproduction package (`log_view`), the debug trace's parameters (`debug_trace`) and the
  worker's own reports (`worker/navigation.js`, `worker/run_attempt.js`) use it.
- New `cli/scan_logs_for_secrets.php` (class `log_scan`): reads existing server logs (also `.gz`), counts lines and
  secret parameters by name and line number — never by value — and with `--redact-to` writes copies without them.
- Tests: `fatal_log_redaction_test` (a simulated and a real memory exhaustion with `sesskey=TESTSECRET`,
  `token=TESTSECRET`, encoded, repeated and array names, CRLF, escape sequences, 100 000-byte paths, forged context),
  `log_redactor_test`, `log_scan_test`, worker `navigation.test.js`.

## [0.7.55] — 2026-11-10 — CI: three tests that depended on the runner, not on the plugin

No database change, no change in behaviour. Each cause reproduced locally (Moodle 5.2 with the pinned M5 engine set
and 4.5), each fix checked against the unfixed state.

- `plot_semantics.spec.js` (#146) failed on Moodle 5.2 and 5.3: Bootstrap 5 scrolls smoothly by default, so
  `window.scrollBy()` had not moved the page yet when the plot was measured (top 2814 px). Now scrolls with
  `behavior: 'instant'`. Without the CSS of 0.7.53 the test still fails on 5.2 (plot bottom 1117 px of 1080).
- `trace_progress.spec.js` (625 questions) failed on Moodle 5.2 whenever the pipeline tick (every five minutes, cron
  every twenty seconds in the job) ran during the test: `cli/seed_question_progress.php` seeded an engine attempt
  without a question usage, which the tick rightly deletes as one that never started (`engine_hygiene`), and the page
  showed 0 of 625. The seed now gives it a question usage, as every engine attempt has from its first question on.
- `audit_test::test_the_setup_keeps_the_engine_trace` failed on one runner (Moodle 5.3, PHP 8.4, PostgreSQL): the
  setup downloads Node packages and a browser and asks two internet hosts first; that failed there, the setup rightly
  stopped before the pipeline, and the engine retention stayed "minimal". New `worker_runtime::assume_for_testing()`
  (PHPUnit and Behat only, like `setup_wizard::assume_ready_for_testing()`); the two wizard tests take the runtime as
  installed. New test `test_without_a_runtime_the_pipeline_stays_off` covers the other case on purpose.

## [0.7.54] — 2026-11-10 — CI: PHPDoc check, and every CI lint gate run before delivery

No database change.

- `trace_reader::chunks()`: `@param array<int, int|string>` is not understood by the PHPDoc checker of the CI
  (moodle-local_moodlecheck 1.3.2): "incomplete parameters list" failed the lint job of 0.7.53. Now `@param array`.
- The full set of CI lint gates now runs locally with the same tools and versions as the CI (moodle-plugin-ci
  4.5.11, moodlecheck 1.3.2), each with zero warnings allowed: phplint, phpcs, phpdoc, validate, savepoints,
  mustache (with the HTML validator), grunt (ESLint, AMD build up to date, stylelint, gherkin lint), the worker's
  syntax check. Two of them found what the CI had not reached:
  - `amd/src/livestatus.js`: the poll function had a complexity of 23 (ESLint allows 20). Split into
    `applySnapshot`, `applyRunCards`, `applyStatusBar`, `applyProgress`, `applyTimes`, `pollFailed`; same behaviour,
    AMD build regenerated.
  - `styles.css`: lines over 132 characters (selectors rewritten with `:not(a, b)`), and the one `!important`,
    which replaces Bootstrap's own `!important` on `.text-warning`, is marked as intended.

## [0.7.53] — 2026-11-10 — Results on MariaDB with long sittings (#147), plots below the navigation bar (#146), CI (#145)

Database upgrade 2026111001: a column `local_catquizlab_attempt.tracebytes`, filled for every stored trace during
the upgrade (a thousand sittings per statement, with a progress bar). A cache definition (`plotdrawings`).

### Results: no longer out of memory before the analysis basis (#147, #110)
- Cause, reproduced on MariaDB 10.11 with 512 MB: the results page read traces 500 sittings at a time, whatever
  their size. A trace is the copy of a sitting's engine record — 40 KB for 20 questions, about a megabyte for
  600 questions with many subscales. On MySQL/MariaDB Moodle's driver additionally holds a whole result in PHP's
  memory before the first row is read (`MYSQLI_STORE_RESULT`); PostgreSQL buffers outside PHP's limit, which is why
  the development site never showed it. 600 sittings of 0.9 MB (561 MB of traces) ended in "This analysis ran out
  of memory (limit -1)", exactly as on the production server; with 0.7.53 the same page renders in 12 s.
- `local\trace_reader`: traces are read in batches of at most 500 sittings **and** 16 MB of trace; a larger trace is
  read alone; each batch is a range of ids under the same condition. On fifty thousand short sittings the
  analysis basis takes 2.1 s instead of 3.3 s and the overview 4.7 s instead of 6.9 s (PostgreSQL). Used by the
  results stream (`results_query::each_observation`), `answer_matrix::build`,
  `subscale_evaluator::evaluate_run`, `run_contract::chain` (progress page of a run), the transfer package. The
  run's debug ZIP no longer reads traces at all.
- Measured (`results_memory_test`, 200 sittings of 1 MB): analysis basis, overview, answer matrix, subscale
  evaluation and run contract used 190–199 MB on PostgreSQL and 365 MB on MariaDB before (the run contract 197 MB on
  MariaDB, 14 MB on PostgreSQL); now 22–28 MB on PostgreSQL and 32–38 MB on MariaDB. The run contract on
  PostgreSQL needs more than before (28 instead of 14 MB): its batches are in PHP's memory now, where PostgreSQL had
  buffered the recordset outside PHP's limit — bounded instead of growing with the run.
- The size check counts stored trace bytes as well as sittings: above 4 GiB a selection is declined with its size
  (`results:toolargebytes`), as above 50,000 sittings before.
- "limit -1": Moodle's shutdown handler raises the limit to unlimited before any other shutdown function runs. The
  limit now comes from the error itself ("512 MB"). The message says where the page was (filter, analysis basis,
  tab) and how much it had used; the old advice ("below what Moodle recommends") is gone.
- One line in the server's error log for every exhaustion of the page: `local_catquizlab memory: phase=… peak=…
  limit=… phases=start=…,filter=…,basis=… url=… experimentid=… tab=… sittings=… traces=… largestbatch=… read=…`.
- PHP's other wordings of the same failure ("Hard memory limit of …", "Out of memory") are recognised.
- Plot drawings for the PDF download are kept in an application cache bound to the session, not in the session: a
  page of large plots put megabytes into the session, loaded and written back by every later request of that user,
  and a tab with more than 24 plots lost the PDFs of its first ones.

### Plots fit below the navigation bar (#146)
- A plot drawn at the page's full width grew to 1800 × 1070 pixels on a 1920 × 1080 screen, taller than the window:
  part of it always lay under Moodle's fixed navigation bar. Its height is now bounded by the window (proportions
  kept, centred); jumps to a plot stop below the bar. Playwright checks 1920 × 1080, 1280 × 720 and 390 × 844, and
  the check fails without the change (bottom at 1117 px in a window of 1080).

### CI (#145, Moodle 5.3 job of 09.11.2026)
- `library.spec.js`: with cron running in the background (all CI jobs), the delete task can finish before the page
  is read; the row is then gone, which is the end state. The test accepts "being deleted without a second delete" or
  "gone", read in one step. The in-between state is now checked where no cron runs: a Behat scenario (non-JS).
- `downloads.spec.js`: a control that delivers no file now names itself, its tab and what the page shows instead
  (the CI log named nothing but a timeout). A PNG the browser cannot draw says so beside the button instead of doing
  nothing.

## [0.7.52] — 2026-11-09 — Re-audit: exact clustering, a trace contract, one writer per sitting, a quadratic summary

No database change. A new class (`local\sitting_lock`); the upgrade rebuilds Moodle's class cache.

### Charts: grouping is exact and does not depend on the row order (#143)
- `scatter_chart::clusters()` grouped by a key rounded to nine decimals: 625.0 and 625.0000000004 became one
  marker, and its coordinate and label changed with the order of the rows (the re-audit's reproduction). Grouping
  is now by the stored values bit for bit (−0 and +0 are one value), markers are sorted by x then y, a marker's
  label is the first of its members' labels in byte order, and every member's label is kept (`labels`).
- A marker with several labels says so: "4 points at (625; 0.3) — a and 2 other(s)".
- `data-x`/`data-y` of a marker and the plot's CSV write the shortest text that reads back as the same float
  (`scatter_chart::exact()`); PHP's string conversion rounded to 14 digits.
- Points with NaN or ±INF are not drawn at an edge: they are said beneath the plot and kept in the CSV.

### Sittings: what a trace must hold to count (#138)
- `attempt_collector::defects()`: the host attempt is complete; the engine has its own record of it (without it
  the final ability read as 0.0 — invented); at least one answered question; items, responses and nitems name the
  same questions; fractions between 0 and 1; a finite final ability; a reason for the end. A sitting short of any
  waits for its trace and is given up after `TRACE_RETRIES` looks; the codes are in `lasterror`
  (`trace_missing: [noengineresult] …`).
- The host's count of answered questions and the answers read are kept with every trace (`consistency`), not yet
  enforced: the SQL to measure their agreement on a real installation is in `docs/dev/trace-vertrag.md`.
- The responses are read in one query instead of one per question.

### Sittings: one writer at a time (#138, #134)
- `job_complete`, a repeated report, `reclaim_stale`, `retry_pending_traces` and `collect_run` take the lock
  `local_catquizlab_sitting/attempt<id>` and read the sitting again under it. Two of them at the same moment could
  both pass their check and both collect, record and count the sitting.
- Status, trace, engine attempt id and runtime are written in one update; no reader sees "collected" without a
  trace or "running" with an engine attempt.
- A report that finds the sitting held for more than 15 s is not applied (`job:busy`); its lease runs out and the
  recovery collects it from the engine.

### Results: the streaming summary was quadratic
- `stream_summary::add()` built its value buffers with `$a = ($a ?? '') . $b`, which copies the whole buffer on
  every sitting. The overview took 0.7 s for 9,000 sittings and 18 s for 50,000 (factor 26, linear 5.6); the
  global tab 19.5 s. Appended in place now: overview 6.8 s, global tab 4.5 s for 50,000 sittings. This was the
  failure of `results_scale_test` in the full suite, which 0.7.50 put down to parallel load — wrongly: it failed
  without load too.

### Tests added
- `density_marker_test`: exact grouping and order invariance (25 permutations), near values in SVG and CSV,
  labels of mixed markers, non-finite values.
- `trace_integrity_test`: the contract clause by clause; the real collector without and then with the engine's
  record; an attempt still being written; a sitting held by another request (report, recovery, trace look);
  a sitting collected meanwhile.
- `stream_summary_test`: 200,000 sittings within three times their linear share of 20,000 (fails on the old code:
  134 s against 0.2 s).

---

## [0.7.51] — 2026-11-09 — The library test follows the background delete

No database change, no change to the plugin's behaviour.

- `tests/playwright/library.spec.js`, "create, find, open, compare, copy and delete": failed in CI on 0.7.49
  (47 of 48 green). The test still expected the experiment to be gone straight after confirming, but since
  0.7.49 deleting runs as an adhoc task. 0.7.50 already checked the "deleting" state; 0.7.51 completes the path:
  after the confirmation the row shows "deleting" and offers no second delete, then the test runs the queued
  `delete_experiment` task through `admin/cli/adhoc_task.php` (as `downloads.spec.js` does for the export task),
  and afterwards the experiment is gone and its copy remains.
- The test leaves the library page before running the task: the page reloads itself when its rows change
  (`livestatus`), and that reload cut across the next navigation.

---

## [0.7.50] — 2026-11-09 — Deleting that works and leaves nothing behind; chart labels; the open checks

Database change (version 2026110902): two columns on `local_catquizlab_experiment`, `timedeleting` and
`deleteerror`.

### Deleting: the typed name

Reported the same day on the target system with 0.7.49: deleting a freshly created copy did nothing. The page
said "The name did not match, so nothing was deleted", although the name had been typed as shown.

- The check compared the typed text byte for byte with the shown name. A doubled or protected space in the
  stored name is invisible on the page, and so is a filter that changes the shown name. Either one refused the
  correct name.
- New `purger::name_confirms()` compares as a person reads:
  - whitespace of any kind and length counts as one space, and invisible characters do not count;
  - tags and entities count as the text they show, and case does not count;
  - both the stored and the shown name confirm.
- A wrong name keeps the confirmation page open with the reason. It used to send the person back to the list.
  The string `purge:namemismatch` was replaced by `purge:namemismatchretry`.

### Deleting: a state of the experiment, not of the task queue

- On confirmation the experiment gets `timedeleting`. The library reads "Being deleted" from that, and no
  longer only from the presence of the background task. It also says since when, and that the task runs with
  cron.
- A failure in the delete task is stored in `deleteerror`, and Moodle retries the task. The list shows the
  error ("The last attempt failed: … Moodle tries again automatically").
- If the task is gone (given up after its retries, or removed by "kill tasks") while the experiment still
  exists, the list says "Deleting failed" with the reason and offers **Delete again…**.
- An experiment being deleted cannot go back into the execution queue (`being-deleted`).
- `experiment_stop::stop()` rolls back its own transaction on an error, so a caller recording the failure does
  not write into a transaction that is about to be discarded.

### Deleting: nothing left pointing at a deleted run

Deleting a run removed only five of the lab's tables. Left behind were:

- the history of every sitting (`attemptlog`), the twin claims, the pool variants, the export records and the
  transfer log of the run;
- the run's stored export files;
- the experiment's own pool definitions, export records and execution-queue entries.

One list (`purger::RUN_TABLES`, `EXPERIMENT_TABLES`) now drives the preview and the delete, so the
confirmation names these too. The diagnostic log (`local_catquizlab_debug`) is kept on purpose: it has its own
retention period. The summary no longer says "1 run(s) … 1 run".

### Setup: the scale cache is no longer thrown away per item

0.7.48 reported that the engine reads its whole scale table for every item. That was the lab's doing:
`cat_item_provisioner` purged the engine's scale cache after every item, and the next item's check for
related scales (`get_all_catscales()`) read the table again. Per item it now purges only what an item changes:
the item caches (`changesintestitems`) and the attempt store. The scale cache is still purged where it was
purged before, once after the scales are made and once before the test.

Measured locally with 160 items: materialisation went from 5,605 to 5,127 queries. The time saved grows with
the size of the scale table, which on the target system holds the scales of every experiment.

### Charts

- In the comparison of a mode with its baseline, the label of the diagonal carried the whole reading aid. That
  label was wider than the drawing, so it lost its beginning and looked like a heading centred and cut off on
  the left. The diagonal now says `y = x`, and the reading aid is a note beneath the plot.
- Generally, `scatter_chart::text()` keeps every label inside the drawing. A label that would leave it is moved
  back. One wider than the drawing is shortened, with its full text as a tooltip.
- The German `Y = x` / `Y = 0` became `y = x` / `y = 0`.

### Worker: what became of a lost sitting

- The heartbeat now answers `leasefate` alongside `leaselost`: `requeued`, `taken`, `closed` or `gone`.
- The worker's log line says which one it was. It had always said "went back to the queue", which was wrong
  after a stop.

### Tests added for open review points

- `provisioning_readback_test` (#123): nine configurations are set up through the orchestrator against the
  installed CAT engine, and the engine's own settings are read back with `provisioning_check::compare()` and
  `run_contract::chain()`. The configurations are three strategies, two global budgets, two subscale budgets
  and two SE targets.
- `mode_detection_test` (#144): the strength mode beside "all sub" and the classical test, and the relevant mode
  against the classical test alone. Before, the fixture covered deficits only.
- `experiment_stop_test`: the deleting state, the recorded failure, the vanished task, and that no row is left
  pointing at a deleted experiment. `purger_test`: the name check. `axis_scale_test`: labels stay inside the
  drawing. `run_recovery_test`: the lease fates.
- Playwright:
  - `library.spec.js` expects the background delete ("Being deleted", no second delete link) instead of the
    row disappearing at once, which 0.7.49 had made wrong;
  - a wrong name keeps the confirmation page;
  - `experiment_form.spec.js`: the runs the preview announces are the runs created (#126).

## [0.7.49] — 2026-11-09 — Stop an experiment, completely and now

No database change (version 2026110901).

Reported the same day: deleting an experiment did not stop it, and there was no other way to. Deleting asked
the workers playing the experiment to finish their sitting and refused until they had. Meanwhile every tick
started new workers for the sittings still waiting, so the next try found the same situation. Cancelling worked
only per run and left the run's sittings queued. A setup that was running when a run was cancelled set it back to
"ready" a minute later.

### Stop experiment

- New `local\experiment_stop` with `preview()` and `stop()`, under the claim lock and in one transaction:
  - runs in created, scheduled, ready or running are cancelled;
  - their waiting and running sittings are closed as failed, with the reason "experiment stopped by an operator";
  - running sittings get an `abandoned` line in their history, naming the worker;
  - workers holding a sitting are asked to exit;
  - `orchestrate_run`, `schedule_attempts` and `dispatch_worker` tasks of the runs are removed;
  - the experiment leaves the execution queue.
- A worker in the middle of a sitting is told at its next heartbeat (every 20 s) that the lease is lost and
  that it should stop. It stops before its next answer. Its completion report is recorded as late and not
  applied, and the sitting is not requeued.
- Kept: collected sittings, results, trace collection, aggregation and export tasks, and runs that are
  aggregating. A stopped run can be reset and run again.
- Progress page: **Stop experiment** (capability `local/catquizlab:execute`), with a confirmation that states
  the numbers. It is shown only while there is something to stop; runs that were only created are not that.
- CLI: `cli/stop_experiment.php --experimentid=N [--yes]`. Without `--yes` it only reports.
- `cli/diagnose.php` points to it when the experiment can be stopped.

### A stopped run stays stopped

- `run_orchestrator::setup()` skips a cancelled run, and `setup_locked()` checks before each stage and after the
  last one. A stopped run is reported as `stopped_by_operator`, without setting it to failed or ready. Sittings
  planned before the stop was noticed are closed.
- `run_lifecycle::provisioned()` leaves a cancelled run cancelled and closes its sittings. Before, it set every
  successfully set-up run to ready.

### Deleting stops first

- `purger::delete_experiment()` stops the experiment and then deletes it, instead of refusing with
  `workers-stopping`. The confirmation page says which runs are being played and that they are stopped first.
- The string `purge:workerstopping` was removed.

### Deleting runs in the background

Also reported the same day: deleting an experiment took forever. Measured with a deep delete:

| What | Queries | Where |
|---|---|---|
| Per simulated person | about 125 | almost all in core `delete_user()` |
| Per generated question | about 32 | core `question_delete_question()` |

The lab's own loop around them was a small N+1. For each person it fetched the enrolment instances, checked the
enrolment, read the account, and unenrolled before `delete_user()`, which unenrols anyway. Removing that saved
about 3 queries per person (80 people: 10,168 → 9,931).

Six runs of 2000 people and 2500 items come to roughly 1.5 million queries, minutes of work inside a web request.

- `purger::delete_simulated_people()` now reads accounts and enrolments in chunks of 500 and fetches the
  enrolment instances once. `delete_user()` alone removes the enrolments of the lab's own accounts.
- New ad-hoc task `task\delete_experiment`. After the confirmation, the experiment is stopped at once and the
  deletion is queued. The library shows "Being deleted" („Wird gelöscht“) without a delete link until the task has
  run. The task is safe to run again: what is already gone is skipped. A second click queues no second task.
- New strings: `purge:queued`, `status:phasedeleting`, `task:deleteexperiment`.

Not changed: core's per-account and per-question deletion. Bypassing `delete_user()` would skip the
`user_deleted` observers of other plugins and leave their rows behind.

### Said as such

- New experiment state `stopped` and phase `stopped` ("Stopped" / „Gestoppt“), shown when every run that had not
  finished was cancelled and none failed.
- Before, a stopped experiment read "Needs attention" on the progress page and "Complete, with sittings failed
  for good" in the library.
- Next step: results when a run finished, otherwise progress.

### Tests

- `tests/experiment_stop_test.php`, 6 tests on the stop:
  - what is stopped and what is kept, other experiments untouched, idempotent;
  - real `worker_heartbeat` and `job_complete` calls after the stop;
  - a setup finishing after the stop;
  - state and phase in snapshot and library;
  - the button, with and without the capability;
  - deleting a played experiment.
- `purger_test`: the refusal test now checks stop-then-delete.
- `tests/experiment_stop_test.php`: background deletion (queued once, runs, safe to run again).
- Behat:
  - "A running experiment is stopped at once and says so";
  - "Deleting a running experiment stops it at once and deletes it in the background".

## [0.7.48] — 2026-11-09 — Incident 2026-11-09: workers did not start, and nothing said why

No database change (version 2026110900).

On clara, experiment 16 played nothing. Node 22.23.4, Puppeteer 24.43.1 and Chrome 148 were fine; the worker
self-test passed as `www-data`. The cause was in the plugin:

- the six runs had been created and never started;
- the progress page called that "being prepared" and offered no button;
- the execution queue had been held for 48 days by experiment 6, which had no runs left;
- the only log line, "no-claimable-work", was filed as an error, without a word of what was missing.

The runs were started from the console and the 25 workers came up on the next tick. This release removes all
three causes.

### Runs created and never started are no dead end

- New experiment state `created` and phase `created`: "Runs created, not started". The label "being prepared"
  now means only what it says: setup tasks are running.
- The status bar's next step and the progress page's experiment card offer **Start runs**. This is the new
  action `startruns` on runs.php, which runs `run_lifecycle::start_drafts()`. Each run is prepared in the
  background by its own setup task, the same as "Start runs" on the experiment page.
- `experiment_runner::state()` counts runs that are `draft` and runs that are `provisioning`, and reports
  `canstartruns`.

### The execution queue cannot be held by an entry that runs nothing

`execution_queue::advance()` closes entries that can never run:

- a running entry whose experiment was deleted, has no runs, or whose runs were never started;
- a waiting entry whose experiment is gone or has no runs.

Each is closed as `cancelled` with its reason (`orphaned: …`). The result names who holds the queue and since
when (`holder`, `since`), and which entries were closed. Deleting an experiment now also takes it out of the
queue (`execution_queue::forget()`).

### Logs that say why

- Every tick records why nothing started, as codes and counts in `lastdispatch.why`
  (`worker_launcher::idle_reasons()`):
  - runs never started, and of which experiment;
  - runs being prepared;
  - sittings not due, blocked, paused or in play;
  - the execution queue held by an experiment.
- The tick writes this to cron's output and `mdl_task_log` in words. It also writes the queue's state:
  entries it closed, who holds it and since when, setup incomplete, skipped entries.
- Severity of the tick line in the log view:
  - nothing to do, or no free slot: info;
  - waiting for a person (runs never started, queue held): warning;
  - only a start that failed: error.
- "Start workers" with nothing to play names runs that were never started or are being prepared.
- New read-only `cli/diagnose.php --experimentid=N [--json]` gathers in one command what took a dozen queries
  in the incident.
- New `docs/dev/stillstand-diagnose.md`, the diagnosis procedure in German.

### Fewer queries in setup

- `attempt_scheduler::schedule()` reads the existing sittings once and inserts the missing ones in one batch.
  It used to make two queries per person; a 2000-person run now saves about 4000 queries.
- `person_generator` reads a run's twin claims once and writes person and claim in one step, without the
  placeholder claim it corrected afterwards. That saves two queries per person.
- Measured locally: 300 people dropped from 9805 to 8653 queries; the sitting stage dropped from 608 to 10.
- Not changed: most of the remaining cost is in Moodle core and the engine.
  - Per person, user creation, enrolment and role assignment, about 25 queries.
  - Per item, the question bank and the engine's item registration, about 34 queries. The engine reads the
    whole `local_catquiz_catscales` table once per item.
  - For the incident's 2500-item pool that is about 86 000 queries per run.

### Tests

New `tests/stalled_start_test.php` (10 tests):
- the created state, phase, next step and library;
- the button in the progress template;
- the orphaned running entry from the incident, with the next entry starting;
- entries that can never run;
- a busy queue naming its holder;
- deleting an experiment taking it out of the queue;
- the idle reasons and their text;
- the severity of the tick line;
- the tick itself reporting closed entries and reasons;
- scheduling batched and idempotent.

The Behat scenario "A created sweep is not presented as an executed experiment" now also expects the
**Start runs** button.

---

## [0.7.47] — 2026-11-03 — Re-audit 2026-11-03: trace integrity, question progress, plot semantics

No database change (version 2026110300).

### #138 (P0): no sitting is "collected" without a trace

- `job_complete` and the lease reclaim no longer set COLLECTED when `collect()` returns nothing. The sitting
  goes to the new status **TRACEPENDING** ("finished, trace missing"); the lease is released, nothing is
  replayed.
- `pipeline_tick` looks again (`attempt_scheduler::retry_pending_traces`): up to 5 looks, 60 s apart.
  - A trace that arrives late is collected once.
  - After the last look the sitting is FAILED with history ABANDONED, a technical non-result that is never
    counted as collected or valid.
- `attempt_collector::collect()` writes nothing for a trace without items or responses.
- A second completion of the same sitting changes nothing.
- Population and funnel name "trace pending" and "collected without trace" separately. The runs page filter
  `notrace` lists both.
- Tests:
  - PHPUnit `trace_integrity_test`;
  - Playwright `trace_progress.spec.js` with `cli/seed_vanished_trace.php`, which reports through
    `job_complete` with the real collector behind it;
  - `external_test` and `attempt_recovery_test` now expect the corrected behaviour.

### #141 / #142: progress and forecast in questions

- New `question_progress`: the questions the engine has stored as answered, counted in two places:
  - collected sittings;
  - sittings in flight, using the newest engine attempt of the person, so a retry is not counted twice.
- The expected total has a kind:
  - **exact**: a fixed form plays the whole pool;
  - **estimate**: the mean of at least 3 collected sittings;
  - **bound**: the global maximum, or the pool if that is smaller;
  - **unknown**: shown as "not determinable", never as a number.
- Query cost is fixed, whatever the number of runs.
- A second bar on the progress card, per run as well, updated live by `livestatus.js`.
- The ETA counts work in questions. A sitting 600 of 625 questions in is 1/25 of a sitting from its end, no
  longer half of one.
- Before 3 sittings have finished, the pace of the sittings in flight (seconds per question) gives a
  provisional forecast. On a fake clock it equals the actual remaining time.
- Tests: PHPUnit at 0/1/100/624/625, a 20/625 mix, retry, early CAT stop, an unknown denominator, and a query
  budget for 2 vs 12 runs; Playwright 100 → 624 of 625 without a reload.

### #143: no jitter; density markers; local axis

- Test-length plots no longer move points sideways. Points with identical coordinates become one marker:
  - area grows with 1 + ln n (`r = 2.5·√(1 + ln n)`);
  - `data-count` and a tooltip with the count;
  - the size function is in the plot settings JSON (`markers`).
- Integer axes that ask for it (`xlocal`) centre on values within 4 units of each other: 624/625/626.
- CSV, SVG, PNG and PDF keep every point.
- Tests: PHPUnit for n = 1/2/10/100/625, determinism, axis and export counts; Playwright with 80 sittings of
  exactly 625 questions.

### #144: mode comparison with signed points per subscale

- One point per paired twin and common subscale:
  - x = Δ̂ baseline − Δ, y = Δ̂ mode − Δ;
  - symmetric axes with the identity line;
  - n_plot = the number of common subscales.
- The table figures, including the mean difference, are unchanged: they come from `personpoints`.
- New export level `detectionpoints`: exactly the plotted points.
- Tests: PHPUnit with the counterexample (−0.4; +0.4), four scales giving four points, and opposite errors
  within one person; Playwright with `cli/seed_modes.php`.

### #126 / #127 / filter export

- `preview_runs_test`: for a 2×2×2 sweep, the preview cells are exactly the runs created, and every
  effective parameter agrees with the manifest and the engine options. Save, edit and copy lose nothing.
- `unit_consistency_test`: plot, table and export count the same sittings, people and means for n = 1, n > 1,
  paired, and replicated.
- `filter_export_snapshot_test`: for each of the six factor filters, run and sitting level, CSV and JSON
  contain the selection only, and the metadata names the filter.

---

## [0.7.46] — 2026-11-02 — CI fix, the follow-ups from 0.7.45, language strings

No database change (version 2026110201).

### CI

- The new six-strategy filter test failed in all three interface jobs: "FILTERS_EXPERIMENTID not set". The
  matching workflow step had not been taken over. The test now seeds its own experiment when the variable is
  missing, as the status and progress specs already do, so it no longer depends on the workflow. Checked
  locally without the variable (3/3).

### Follow-ups from the 0.7.45 comments

- **#123:** two new contract rules, each tested with two configurations, plus a negative case:
  - `se_stop_above_target`: the test stopped for its SE, but the final SE is above the target;
  - `subscale_min_undercut`: a scale still active at the end has fewer items than its minimum, although the
    test ended on a criterion of its own. Scales the engine dropped are not counted.
  The SE and subscale-minimum rows of the contract table show "violated".
- **#109:** the test-flow series for one subscale (TI@n, best and least remaining TI) are tested. Each counts
  only the scale's own items; there is no value before the scale's first item; bounded and unbounded remainders
  are both checked.
- **#114:**
  - every row of the mode table (summary and detail) shows "n / N (%)";
  - the strength mode is tested with its own fixture: its targets, never called a deficit, and the missing
    modes are named.
- **#122:** tier, variant, stratum and severity each keep their own values while one is chosen (tested).
- **#130 / #112:** Playwright with 250 sittings and no engine verdict. It checks:
  - the page says "missing verdict";
  - "invalid only" is empty;
  - "no verdict only" shows all 250;
  - export metadata and the raw-data CSV say "unknown" row by row.
- **Accessibility (#126, #128, #130, #131):** new `a11y.spec.js` runs axe-core (WCAG 2.1 A/AA) on every page
  of the plugin and fails on serious or critical findings. What it found is fixed:
  - contrast of a primary button inside an alert, of amber warnings and of codes in tables;
  - links that were told apart by colour alone;
  - the results tabs, whose list lost its list semantics;
  - wide tables and the log area, which could not be scrolled by keyboard (new `accessible_table`);
  - run progress bars without a name.
- **#132:**
  - "newest first" with paging holds the same lines as oldest first, only reversed per page;
  - paging across sources (requests and sitting events) keeps one chronology, with no line lost or repeated.
- **#131:** the "Copy" button is tested: exactly the lines shown, without the toggles, without secrets.
- **#126:**
  - the editor now checks levels by the server's rules: digits only for items, PHP's `is_numeric` for SE and
    strengths, unknown strength keys, a maximum of at least 1, the same level twice;
  - a shared fixture (42 cases) is checked by PHPUnit against `parse_levels` and by Node against
    `amd/src/levels.js`;
  - new Playwright test with several strategies and levels: names per level, a duplicate refused, the preview
    multiplies;
  - the AMD build was regenerated with Moodle's grunt.
- **#129:** the main action follows the phase ("View progress" or "View results"), and a running experiment
  shows its progress in its row (Playwright). Behat: no delete without `purge`.
- **#124:**
  - draining is lease-safe: the draining worker keeps its sitting, the reaper leaves it alone, nothing is handed
    out twice;
  - after a throttle the relaunch is staggered after the worker still waiting (tested);
  - the progress page explains what a worker slot costs the web server (Apache MaxRequestWorkers, PHP-FPM).
- **#133:** a sitting resumed after the circuit breaker continues in its engine attempt, with every question
  and every answer exactly once, and the history only appended to (tested). The step check of the worker
  end-to-end is now the class `sitting_integrity`, tested against double answers, double questions and lost
  answers.
- **#120:** the worker's handshake (`starting`) comes before the staggered wait. Extracted as `beginWork()` and
  tested in Node.
- **#112:** new export column `statisticalvalid`: the statistical rules alone, separate from how the test
  ended (tested).
- **#121:** stored run exports now have their place in the run view: a button that writes them in the
  background, then one link per file (PHPUnit and Playwright).
- **#115:** scale-level tables state their unit, and that the units are not independent.

### Hard-coded strings into the language files (EN/DE)

- **Interface:**
  - strategy names, descriptions and engine reference names (`strategycat:*`, `strategyref:*`);
  - model names (`model:*`);
  - built-in axis profiles (`axes:profile_*`; the stored names stay the same);
  - the scale table head on the run page;
  - the operations confirmations;
  - "max ms";
  - "OK" in the wizard;
  - the contract table's sentinel values;
  - the level editor's labels, with the level number placed by the language;
  - the run log events in words, with the code kept in `data-event`.
- **Messages:**
  - refusal and stop reasons, previously machine codes (`reasontext:*`, through `reason_catalog::text()`);
  - pool too small;
  - copy and version names;
  - counts in the purge and queue lines;
  - the TI@n note, previously a split sentence.
- **Exports and logs:**
  - the uncertainty texts of the export metadata;
  - order and redaction in the log download;
  - the words of the synthesised log lines (codes such as `run=`, `reason=`, `sitting=` stay as they are);
  - the attempt history texts (retry, no tries left, lease, reconciliation, breaker), written in the site's
    language.
- **Objects the plugin creates:**
  - names of tests, scale trees and contexts;
  - the worker account and token;
  - the question stem;
  - the generated question texts, previously German only;
  - the hub-ingest experiment, still found under its old name;
  - the simulated users' last names;
  - the names of the example definitions.

## [0.7.45] — 2026-11-02 — CI on main @ 9c34257 (Moodle 5.3) and evidence for the open issues

No database change (version 2026110200). Four new settings for the load guard (defaults as before).

### CI: the interface run on Moodle 5.3

- `experiment.spec.js` failed with "page.reload: net::ERR_ABORTED; maybe frame was detached?". The progress page
  reloads itself when the experiment's next step changes (`livestatus.js`). On 5.3 that happened while the test's
  own reload was still running. A reload aborted by the page's own navigation is now waited out and the resulting
  page is read; any other error still fails the test. Checked locally on Moodle 5.3+ (Build 20261013): the spec
  passes from definition to results (4.6 min).

### Results: analysis basis (#112, #115, #127, #130)

- The export metadata now carries `attempts.unknown` and `engineverdicts` (the engine's valid / invalid / no
  verdict, with the reasons for missing verdicts). Before this, 250 sittings without an engine verdict were not
  counted in the metadata at all.
- The analysis-basis table shows the engine's verdict as its own row. The reasons for a missing verdict sit
  there, not next to an "unknown: 0" under the uniform rule.
- Funnel: a queued sitting with `engineattemptid = 0` counted as "started". Only values > 0 count as an engine
  attempt now, as everywhere else in the code. Found by the new 1500/1202/48 test.
- The plot basis line ("… n sittings …") counts the sittings the plots actually show, after the validity filter.
  Before, it counted every collected sitting, so 250 collected and 0 valid showed as "250 sittings".
- Reproducibility package: new key `analysis`, with the page's filter, the validity rule, which sittings were
  shown, and the population including the counting chain and engine verdicts. Above the results page's size
  limit it says so (`populationerror`) instead of computing.
- Tab links no longer carry a validity that is just the current tab's default. Raw data → Overview now shows
  the valid sittings again, and Overview → Raw data shows all of them. A choice that differs from the tab's
  default still goes along.
- Independent unit for confidence intervals (#127): experiment, stratum and severity are part of the key. The
  same twin id in another experiment or stratum is a different person.
- New tests in `analysis_basis_test`:
  - 1500 planned / 1202 collected / 48 failed / 250 not played, per run and in total, reconciled against the
    raw-data export (1202 rows, one per sitting);
  - 250 collected / 250 without a verdict: page, export metadata, package;
  - tab defaults.

### Mode-specific detection (#114)

- A targeted mode that was not run in the selection now gets "… not available in the selected
  experiment/filter", as missing baselines already did. Before, it was left out without a word.

### Validity (#112)

- `engine_validity::verdict()` is separated out of `measure()`. All four cases of the engine validator are
  tested: valid, invalid, no scale result (`no_scale_result`), and an exception (`validator_exception`, with the
  message kept).
- New attempt-level export columns:
  - `engineverdictavailable` (0/1);
  - `productiveitems`, the engine's count of answered productive questions (#123); empty, not 0, where the
    engine gave none.

### Downloads (#121)

- An unknown export level is refused in words ("Unknown export level … Known levels: …"). Before, it quietly
  delivered the sitting-level file.
- Stored run exports (`pluginfile`, area `export`) now also require `local/catquizlab:export`, the same as
  every other export. Before, `view` was enough.
- Playwright presses every plot download on all six results tabs that draw plots.
- A user without rights is now also refused the log page, the live tail and the log downloads.
- `docs/dev/download-inventar.md` is updated to match.

### Worker and recovery (#110, #120, #124, #133)

- The load-guard thresholds are settings: window, minimum number of failures (0 switches the guard off),
  failure share, and hold time. They are kept within a range and take effect at the next evaluation without a
  restart. The throttle entry in the log names the thresholds.
- Orphaned engine attempt, tested:
  - lease expired with a complete engine attempt → collected, not played again;
  - lease expired with an engine attempt in progress → back in the queue, with what the engine knew;
  - a live lease → untouched;
  - a late report → ignored, unless it brings the finished result of a sitting waiting in the queue.
- A worker waiting for its staggered start counts as alive for as long as it reports, even past the heartbeat
  timeout, and is reaped once it stops reporting (test).
- Worker end-to-end: PHP's peak memory per request is gated at 80 % of the web server's `memory_limit`. The
  gate step runs with `pipefail`; before, `| tee` swallowed the gate's exit code.

### Sweep levels and library (#126, #129)

- A copy keeps every level: the definition is identical apart from the name. The preview of an unsaved
  definition equals the runs created later (test).
- Behat: without `local/catquizlab:purge`, the library shows no delete; with it, the delete is there.

### Found by the full test run on 02./03.11.

- Log and artefact time stamps on days 1 to 9 of a month read "2026-11-3 00:07:46": `userdate()` strips the
  leading zero of `%d` by default. They are ISO and sortable again (`$fixday`/`$fixhour` off). The test
  `log_view_bounds_test::test_the_log_is_paged` had been checking this all along, and it failed once the clock
  passed midnight UTC.
- The reproducibility package of an experiment whose stored definition no longer reads is still delivered. The
  new analysis section says why it has no population (`populationerror`) instead of breaking the download.

### Filters (#122)

- `cli/seed_results.php --strategies=all` seeds one run for every strategy the installed engine can play. The
  ones it cannot play are named and left out.
- A new Playwright test walks lowestsub → fastest → classic, then the remaining strategies:
  - every strategy stays in the menu;
  - the tab links carry the selection;
  - a tab change keeps it.

## [0.7.44] — 2026-10-19 — CI on main @ 2bf9102: Moodle 5.2/5.3 and PHP 8.4

No database change (version 2026101900). Built on `main` @ 2bf9102. Answers
the CI runs of 18.10.2026 evening on that commit. Release CI: two PHPUnit jobs
red (5.3/PHP 8.4). Interface end-to-end: moodle5 and moodle53 red. Worker
end-to-end: moodle53 red.

Each failure was reproduced here on Moodle 5.2.4+ and 5.3+ (Build 20261013),
with PostgreSQL 17 for 5.3 and PHP 8.4.26 next to 8.3, and checked again after
the fix.

### Worker on Moodle 5.3: clicks that landed on the footer

- Moodle 5.3 keeps a navigation footer fixed at the bottom of the window. The
  worker scrolled a button just into view and clicked at a point the footer
  covered.
  - "Submit answer" then went nowhere: "Could not open …/view.php: Navigation
    timeout" (worker end-to-end, moodle53). This was also the cause of the
    `experiment` spec (interface end-to-end, moodle53).
  - Now every click checks what lies at the click point. If something covers
    the target, the click goes to the element through the DOM, and that is
    recorded (`click-covered`). Scrolling is instant, never smooth, so the
    position is not taken mid-animation.
- An answer is checked after the click. Locally on 5.3 one question in about
  thirty was recorded as "gave up": the click on the option had missed and an
  empty response was sent. The lost-POST step failed the integrity check
  "answer steps per question 2/1". The option is now verified as chosen and set
  directly if the click missed. A question is never submitted without an
  answer.
- "Leave this page?" dialogs (the form change checker) are accepted and
  recorded, so that going back through the activity page after an uncertain
  submission (#134) is not held up by them.
- `worker/test/covered_click.test.js`: a submit button under a fixed footer is
  submitted; the dialog is accepted and recorded. The worker has 35 tests, all
  green.

### Interface on Moodle 5.x

- **Library on a phone** (`library` spec, moodle5 and moodle53): the page
  scrolled 439–506 px sideways at 390 px. Under Bootstrap 5 the table's
  positioned content escaped its scroll box. The three scroll boxes (library,
  progress, engine timing) are now `position-relative`.
- **PNG download of a plot** (`downloads` spec, moodle5): the button is driven
  by a page script that on Moodle 5 can run after the network is idle; a click
  before it ran did nothing.
  - The page now marks itself (`data-catquizlab-png="ready"`), and the spec
    waits for it.
  - If the browser cannot encode the canvas (`toBlob` gives null), the picture
    is saved as a data URL instead of nothing.

### PHPUnit on PHP 8.4

- `fputcsv()` is given its escape character (an empty string, RFC 4180: quotes
  doubled, no backslash escaping). PHP 8.4 deprecates the default; the CI
  reported "Deprecations: 4". CSV fields containing a backslash before a quote
  are now quoted as RFC 4180 says.
- `results_scale_test`: the time limits are ceilings against the pathological,
  not benchmarks.
  - Measured in CI: PHP 8.4 writes the same CSV about 45 % slower than 8.3
    (step csv on 50 000 sittings: 68 s against 47 s), growing just as linearly
    (50 000/9 000 sittings: factor 5.5 on every job).
  - New limits: 30 s for 9 000 and 90 s for 50 000 sittings.
  - New assertion: the larger size may take at most 3 times its linear share
    of the smaller, so a step that grows faster than the sittings fails
    whatever the runtime. The highest factor measured was 13.6 for the
    overview (here, against 16.7 allowed); quadratic growth would be 31.
- `log_view_bounds_test::test_each_keeps_to_the_window` used two different
  "now"s for writing and reading 100 lines per second; a second passing
  between them moved the window by 100 lines (red here once). It uses one now.
  - Locally on PHP 8.4 / Moodle 5.2: green.

### Follow-up without a version change (27.10.2026): PHPUnit on PHP 8.1

- `resource_guard_test::test_the_message_survives_a_real_exhaustion` failed
  on both PHP 8.1 jobs (main @ 72ae23f) while every other job was green. The
  test and the guard are unchanged since 0.6.x; the runtime changed. PHP
  8.1.34 (the build of 21.10.2026 the runners now install) ends a process that
  runs out of memory without running any shutdown function. Reproduced here
  with that build: no shutdown function ran, the fatal error was printed
  despite `display_errors=0`, exit code 1. PHP 8.3 and 8.4 run shutdown
  functions as before.
- The test now first runs a control probe without the guard
  (`tests/fixtures/runtime_oom_probe.php`). If the runtime runs no shutdown
  function after the exhaustion, the test is skipped with that reason, which is
  printed. Otherwise it asserts as before. Results: PHP 8.3 3/3 green, PHP 8.1.34
  2 green and 1 skipped with the reason.
- On such a runtime the results page cannot show its "out of memory" message
  either. That is a limit of PHP 8.1.34, not of the guard. PHP 8.1 has been out
  of support since 31.12.2025.

### Follow-up without a version change (27.10.2026): PHP 8.1 out of the CI

- Decided: PHP 8.1 is no longer tested. Moodle 4.5 runs on PHP 8.2, and PHP 8.1
  has been out of support since 31.12.2025. The PHP 8.1 jobs (lint, PHPUnit)
  leave `moodle-ci.yml` and `moodle-release.yml`.
- The two workflows on `main` carry changes that are not in this line's files,
  so they are edited by a script that touches only the lines naming PHP 8.1:
  `php81-entfernen.sh` (delivered next to the release, not part of the
  plugin). It refuses rather than guesses where a list would become empty.
- README, `docs/dev/environment-setup.md`, `docs/dev/testen.md`: PHP 8.2–8.4.
  `docs/dev/release-gate.md` is changed by the script.

### CI

- The worker token is masked in the worker end-to-end job (`::add-mask::`). The
  preparation log and the environment of every step that received it printed
  it in the public job log.

## [0.7.43] — 2026-10-18 — #136 new engine set: an attempt in progress is continued, never restarted

No database change (version 2026101800). Built on `main` @ 090344c: the five CI
commits after 0.7.42 (interface E2E pins for local_catquiz #146, Moodle 5.3 in
the CI matrices, healthchecks, `\core_external\util::generate_token()`) are
kept as they are; this release touches none of their files except the version
line of `version.php`, where `$plugin->supported = [405, 503]` stays.

Answers the addendum to the re-audit
(local_catquiz #146, 17.10.2026) and the worker end-to-end run against the
engine heads (`engine_heads`, run of 17.10.2026 evening).

### #136 — The new host offers to restart an attempt in progress

- **Found** by the worker end-to-end run against the heads. local_catquiz
  2026101701/2026101702 and mod_adaptivequiz 2026101701/2026101702 were used,
  with the catmodel at its heads. Both jobs, Moodle 4.5 and 5.2, passed every
  step up to the #134 step (lost response, lost request): 0 collected in 480 s.
  Everything before it was green with the new set: install, one sitting,
  claims, six strategies, CLASSIC 120 and ALLSUBS 105.
- **Cause.** mod_adaptivequiz host issue #5 changes the activity page for an
  attempt in progress. It no longer only continues; it offers "Start a new
  attempt" (primary, POST `resume=restart`) before "Continue attempt". After
  the lost response the worker reopened the activity and clicked the first
  submit button, which was the restart. Navigation then never completed, and
  the sitting hung until the step's time ran out. Reproduced on Moodle 5.2 with
  the heads.
- **Fix in the worker.** When the page shows a restart form, the worker uses
  only the continue form and records "resume: continued, not restarted". A page
  that offers only a restart is reported by name and nothing is clicked:
  restarting would discard the sitting's answers, and a retried sitting would
  count twice. A page without an attempt in progress starts as before.
- `test/resume.test.js` (worker, against the host's markup): continued
  although the restart comes first; restart only → reported, nothing sent; new
  attempt → started as before.
- **Against the heads on Moodle 5.2:** #134 step PASS (stored / notstored
  reconciled, sitting finished); see the issue comment for the full sequence.
- **"Collected" without its trace.** Against the legacy heads the CLASSIC
  120-question step read 0 answered questions for a sitting of 120. In
  `job_complete` the status went to "collected" first and the trace was
  written afterwards; a reader in between saw a collected sitting with no
  trace. Now the collector writes both in one update. A sitting without an
  engine trace is still marked collected, as before.
- **Engine defect found, not fixed here** (`issues/local_catquiz-progress-create_new-typeerror.md`):
  on the Moodle 5 heads, `attemptfinished.php` sometimes raises
  `progress::create_new(): Argument #4 ($quizsettings) … null given`. A
  reading caller without quiz settings finds no progress in cache or database
  and still creates one. It was seen in the load test and once in the
  per-strategy smoke; a repeat was green. It is raised as an engine issue.
- **Pins.** `.github/engine-pins.env` stays on the set of 0.7.41 until the
  worker end-to-end run against the heads is green in CI with this fix. The
  next step is in `docs/dev/release-gate.md`.

## [0.7.42] — 2026-10-17 — #135 Moodle 5.2 worker end-to-end, a sitting handed out twice, question bank transfer

No database change (version 2026101700). Answers the re-audit of 17.10.2026
(main @ 851cb66). Gates run here:

- PHPUnit: 918 tests on 4.5; `preflight_test` also on 5.2.
- Behat: 50/50.
- Playwright, strict: experiment, recovery, experiment_form and status_bar.
- Worker unit tests: 30/30.
- phpcs and local_moodlecheck 1.3.2.
- The Moodle 5.2 worker end-to-end job, replayed step by step on a fresh
  Moodle 5.2.4+ with the pinned M5 engine set.

### A sitting was handed out to two workers at once (#133, #134, #124)

- **Found** in the 300-sitting load test on Moodle 5.2. Attempt 71, try 1, was
  "started" by two workers in the same second. Both played it, and Moodle
  refused the second one's answers as out of sequence (HTTP 404,
  `submissionoutofsequencefriendlymessage`). The legacy CI run of 17.10. shows
  4 × HTTP 404 with 4 exceptions and 302 executions for 300 sittings, the same
  pattern.
- **Cause.** `job_claim` read the oldest queued sitting and then marked it
  running "inside a transaction so two workers cannot pick up the same one".
  A transaction does not make that pair atomic: under PostgreSQL's and
  MariaDB's default isolation, two claimers read the same row and both mark it.
  Measured with eight processes claiming at the same instant: 200 claims, 52
  distinct sittings, 47 handed out more than once.
- **Fix.** Claims are serialised by a Moodle lock (`local_catquizlab_claim`),
  held until the claim is committed. The same measurement now gives 200
  claims, 200 distinct, on Moodle 4.5 and 5.2. A claimer that waits longer
  than 10 s gets `retry`; the worker then asks again instead of reading it as an
  empty queue.
- **Regression check** `cli/claim_race.php --runid=N [--processes=8 --claims=25]`:
  N claimers at once; it fails on any sitting handed out twice, and on nothing
  handed out. Against the old claim it fails (exit 1), against the new one it
  passes. It runs in both worker end-to-end jobs.
- `cli/request_report.php` now names every request with 4xx/5xx, an exception,
  a fatal or a broken connection: time, status, page, attempt, correlation id,
  exception with file and line. It no longer only counts them; this is how the
  404s above were traced. A gate over an empty window fails ("nothing was
  measured").

### #135 — Worker end-to-end on Moodle 5.2

- **Three roots, kept apart.** From Moodle 5.1 plugins and the web entry
  points are under `public/`, while core's command-line scripts and
  `config.php` stay at the top. The job ran the installer from `moodle/public`
  and found no `admin/cli/install_database.php`. The matrix now names
  `coreroot` (installer, ad-hoc tasks), `dirroot` (plugins and their CLI) and
  `webroot` (web server) separately. A new step "Check the three roots" fails
  by name if a root lacks what the later steps look for in it.
- **The question bank transfer.** With the installer fixed, the next defect
  showed. Moodle 5 queues the transfer of question banks into question bank
  activities at installation, and without cron it never ran. Until it has run,
  mod_adaptivequiz shows "Item bank is not configured properly" instead of a
  start button, and the worker reported only "No way to start the attempt was
  found on the activity page". The job now runs the queued ad-hoc tasks after
  installing.
- **In the plugin, not only in CI.** On a real site the same state exists until
  cron has run after an upgrade to Moodle 5. `environment::question_bank_transfer_pending()`
  checks for it. `preflight` then blocks the start, with the reason and what to
  do (EN/DE). `cli/e2e_prepare.php` stops with the same reason instead of
  preparing a run that cannot start. New test `preflight_test`: before
  Moodle 5 nothing is pending; on Moodle 5 a queued transfer blocks the start.
- `docs/dev/release-gate.md`: the three roots and the ad-hoc step.

Replayed locally, in the job's order, on a fresh Moodle 5.2.4+ (Build 20261013)
with local_catquiz 2026100923, mod_adaptivequiz 2026100910 and the catmodel
2026100906 (pins of 0.7.41). Web server at 512M, 4 workers:

- installed from `coreroot`;
- `e2e_prepare` before the ad-hoc tasks refused with the transfer named;
- after them, one sitting through the real interface;
- one experiment per strategy (all six PASS);
- CLASSIC 120 questions in one sitting;
- ALLSUBS 105 questions;
- lost response and lost request reconciled (stored / not stored, nothing
  answered twice);
- cases 102 and 104 (engine settings read back);
- request report: 1646 requests, 0 × 5xx, 0 fatals, PHP peak 18 MB.

## [0.7.41] — 2026-10-16 — re-audit 16.10.: release CI, release gate, engine 2026100922, unknown ≠ invalid

No database change (version 2026101600). Answers the re-audit of 16.10.2026
(main @ 5cb7831). Gates run here: PHPUnit (also against the pinned engine,
local_catquiz 2026100922, in a separate installation), Behat, Playwright,
phpcs, PHPDoc parameter lists, and three real smoke runs at 512M against the
new engine.

### Release CI (re-audit section 2)

- PHPDoc: `job_complete::execute()` documented `$diagnostics` twice,
  `run_contract::check_sitting()` lacked `$endcode`. Both fixed; these two
  stopped PHPUnit and Behat on PHP 8.1/8.2/8.3.
- `tools/phpdoc_params.php`: every docblock's parameter list against its
  signature. `make phpdoc` runs it even without moodle-plugin-ci; locally
  `make check` used to skip PHPDoc altogether. Against the files of 5cb7831 it
  reports exactly the two CI errors.
- Checked with local_moodlecheck 1.3.2, the version moodle-plugin-ci 4.5.11
  installs in the CI, over the whole plugin: no error, no warning (the new
  tool's own docblock named the tag in its text, which that check refuses;
  reworded).

### Release gate (section 3; AK 1/3/4/5/6)

- **The release CI installs the engine.** `moodle-release.yml` ran PHPUnit and
  Behat without it, so every engine-facing test skipped in the release gate;
  now with the same pinned set as the dev CI.
- **Engine pinned by branch and commit** (`.github/engine-pins.env`, both
  lines). `fetch-engine.sh` checks out the pinned commits and writes a manifest
  of the commits tested; every job keeps it (artifact `engine-manifest-…`).
  Both end-to-end workflows cloned mod_adaptivequiz and the catmodel from the
  default branch (`master`/`main`) instead of the legacy line; they now use the
  script (Moodle layout, with the hub subplugins). `ENGINE_FOLLOW_HEADS=1` /
  input "engine_heads" tests the branch heads.
- **Interface E2E is a release gate:** on push and PR to `main`, every
  Playwright spec. A missing fixture fails a spec instead of skipping it
  (`tests/playwright/support/needs.js`, `CATQUIZLAB_E2E_STRICT=1`).
- **Worker E2E is a release gate,** once per engine line: Moodle 4.5 with the
  legacy set, Moodle 5.2 with the 1.3 set.
- **512M:** both end-to-end jobs run the web server at `memory_limit=512M`, the
  production value at which #110's fatals occurred; the CLI keeps 1024M. New:
  one long ALLSUBS sitting (minimum 100 questions) beside the long CLASSIC one.
- **`cli/request_report.php`:** HTTP status, PHP fatals and PHP peak memory per
  page from the server's request trace; with `--max-5xx`, `--max-fatals`,
  `--max-peak-mb` a gate. The worker E2E ends with `--max-5xx=0 --max-fatals=0`
  and samples the web server's resident memory every 2 s.
- `docs/dev/release-gate.md`, including the checks to make required in branch
  protection (a GitHub setting, not code).

### Engine 2026100922 / 2026100923 (local_catquiz), 2026100909 (mod_adaptivequiz), 2026100906 (catmodel)

- **#133 scale state trace — implemented in the engine, used here.** The engine
  writes `removed` (prepared here as `dropped`) and locks a scale as two events
  (locked, deactivated). The replay now follows the engine's own
  (`progress::replay_scale_state_trace()`): active, locked and removed are kept
  apart; tested with the engine's own event sequence. With real sittings
  against the new engine (LOWESTSUB) the case view shows each scale's course
  ("steps 1–11 active; from step 12 dropped") and the step export fills
  `scales_active`. **Unblocks #106 (criteria 16/17/18/29) and #109 (7/10/26).**
- **Status 11 `stoptargetprecision`** (mod_adaptivequiz #20) → target SE reached.
- **The host's stop code** (`adaptivequiz_attempt.stopcode`) is collected and
  read where the engine's status is missing (targetprecision, maximumquestions,
  timelimit, noeligiblequestions); the engine's number goes first, it alone
  tells "before the minimum" apart.
- **Progress format 2** (#143): question ids per scale instead of copies; both
  forms are read.
- `max_questions_exceeded` (catmodel #8) known as a validity reason (EN/DE).
- Two tests follow the new engine and still pass with the old: the engine
  applies the fraction rule itself (#140); CLASSIC shows the per-scale minimum
  and the maximum SE as reporting thresholds (#135). catquizlab still hands the
  classical test neutral values; whether it should get the experiment's
  thresholds instead is an open decision (`docs/dev/validitaet-entscheidung.md`).
- The case view's help no longer says the engine records scale states only at
  the end.

### Validity: valid, invalid, unknown (section 4.1, AK 7)

- `result_validity::evaluate_attempt()` returns `state`: valid, invalid or
  unknown — by the engine's rule a missing verdict, by the uniform rule missing
  data only (`no_engine_data`, `trace_incomplete`).
- Counts `valid`, `invalid`, `unknown` apart, plus `unknownreasons`; reasons of
  invalidity only for invalid sittings. "Invalid only" no longer lists sittings
  without a verdict; new switch "no verdict only" (`validity=unknown`). On the
  scale level a missing engine verdict counts as `engine_unknown`, not invalid.
  Coverage line, population funnel and plot notes name "not judgeable" with its
  cause.
- Why there is no verdict, as a code kept with the sitting at collection:
  `engine_unavailable`, `no_engine_attempt`, `no_cat_attempt`, `no_progress`,
  `no_scale_result`, `validator_exception` (class and message in the trace),
  `not_recorded` (collected before 0.7.41). No catch-all swallows the cause.
- Attempt export, appended (no column moves): `validitystate`, `engineverdict`
  (valid/invalid/unknown), `engineunknownreason`.
- The default stays as decided (uniform rule, the engine's verdict beside it as
  column and filter), documented in `docs/dev/validitaet-entscheidung.md`.
- Tests: `validity_unknown_test` (counts, filters, export, causes);
  `result_validity_test` (stop codes, three states).

## [0.7.40] — 2026-10-14 — engine alignment (local_catquiz #140/#141/#136), #110 engine request timing, #126 preview and primary action

No database change (version 2026101400). Gates: PHPUnit, Behat (two new
scenarios), Playwright (`experiment_form`: preview without saving), phpcs.

### Engine alignment — local_catquiz 1.2.1 / 1.3.0 (2026100910)

Checked against both engine branches (ALiSe-v-1.2.0-legacy and
migration-zu-moodle-5.x). Implemented there and taken over here:

- **#141 — the minimum counts answered productive questions, the maximum all
  questions asked.** The run contract checks the global minimum against the
  engine's own count of answered productive questions (`enginevalidity.n`),
  falling back to all played items only where the engine gives none; the
  maximum still counts every item, pilots included. A sitting with 7 items of
  which 5 productive meets a minimum of 5.
- **Engine status 10 `noremainingquestionsbeforeminimum`** (pool empty before
  the minimum) is known: stop reason "No eligible item left before the minimum
  number of questions", contract rule "pool exhausted before the global
  minimum" — not an unknown status.
- **#140 — the validity reasons in the engine's words:** `fraction_all_correct`,
  `fraction_all_incorrect` and, for the root scale, `min_questions_not_reached`
  replace the former single fraction reason; texts in EN and DE. Results,
  plots and coverage counts use them.
- **#136 — the engine's request timing** (see #110 below).
- **Not implemented in the engine: local_catquiz #133** (per-step scale state
  trace). #106 and #109 stay blocked on it.

### #110 — Engine request timing per sitting and per run (AK-ENGINE-02)

- New `local\engine_perf`: reads `local_catquiz_trace` (engine setting
  `local_catquiz/attempttrace`) and only reads it. Per sitting a compact summary
  (`engineperf` in the trace: requests, first item, following items p50/p95/max,
  database queries, the eight slowest spans), so the figures outlive the
  engine's retention.
- Run page: "Engine request timing" — coverage (traced sittings, tracing on or
  off) and, first item and following items apart, percentiles of the whole
  request, its database queries and every span (p50/p95/p99/max).
- `cli/engine_trace_report.php --runid=N [--json]` for the server measurement
  matrix, beside `cli/capacity_report.php`.
- Without a tracing engine nothing is invented; the page says why.

### #126 — Preview of the form without saving; one primary action

- "Preview without saving" computes the sweep preview from what is in the form:
  cells, runs, twins, run-persons, sittings, budgets per cell. Nothing is
  stored; the entries and the level rows stay. The preview says it is unsaved
  and offers no "Create sweep", since runs come from the saved definition.
- The preview applies every rule of the form, as saving does: a level the
  form refuses is marked at its field and there is no preview — never a
  preview that silently dropped it.
- "Save and create runs" is the primary action of the editor (with the right to
  run); "Save experiment" and the preview stand beside it. In the preview card
  "Create sweep" is primary, "Create sweep and start" secondary.

## [0.7.39] — 2026-10-13 — #127 statistics, #125 ETA, #124 worker capacity, #128 status, #130 results, #126 levels, #129 library, #131 logs

Upgrade: new field `local_catquizlab_worker.timestarted` (step 2026101302), an index on attemptlog (timecreated, outcome) (step 2026101303) and
new setting `worker_safety_cap` (0 = none). Gates: PHPUnit, Behat, Playwright
(new: `statistics`, `progress_time`, `status_bar`, `results_ux`,
`sweep_levels`, `library`, `logs_ux`), worker tests, phpcs.

### #131 — Logs: quick filters, advanced filters folded, deep links, one selection, no secrets

- Quick filters above the form: errors, warnings, run lifecycle, workers,
  attempts, reset — one click each, keeping experiment, run and time window.
- The rarer filters are folded as "Advanced filters" and open when one is set.
  The experiment and the user are carried along: applying a filter used to
  drop them.
- Error and warning lines show their short part; the JSON or trace is folded in
  the same line. The time zone is named on the page and in both downloads.
- Empty log told apart: nothing logged at all, no line matching the filters
  (with reset), nothing in this time window.
- What copy, TXT and JSON hold is said under the buttons.
- Tokens, session keys, passwords, cookies and authorisation headers are
  removed from every line shown, copied or downloaded.
- A run paused by the circuit breaker shows its card with the cause, the way to
  its warnings and errors in the log, and "reset and continue" — since 0.7.38
  it read "waiting for a worker".
- `docs/dev/logs-bedienung.md`.

### #129 — The experiment library: one main action, More, delete apart, search and sort

- Each row: name, state in words with its sittings (running ones show how far,
  not worker figures), design (strategy, model, tier, cells, runs), last
  change, one main action fitting the state (Open, View progress, View
  results), and "More ▾" with Results, Compare, Duplicate, Export JSON.
- Delete is a button of its own at the end of the row, shown only with the
  purge capability (it was shown with execute, which the delete page then
  refused). It leads to the page that shows what goes and asks for the name.
- Deleting and duplicating happen by POST only: a GET carrying the typed
  name, or a duplicate link, changes nothing.
- Search by name and sort by last change, name or state; "no experiment
  matches" with a way back; an empty library offers "New experiment".
- "New experiment" is a primary button beside the experiment selector.
- The library no longer overflows on a phone.

### #126 — Varied factors as levels: folded when unused, rows instead of textareas, nothing dropped

- The four sweep textareas (global and subscale budgets, SE window,
  disturbance strength) are in a folded section "Vary further factors
  (optional)", which opens once a factor has levels. Empty says "Not varied —
  the value above applies".
- In the browser each is an editor: one row per level, add and remove, checked
  per row with the message beside it. The textarea underneath stays the value
  sent, in the same lines: save, reload and copy lose nothing.
- Every non-empty line that cannot be read is refused with its line number,
  in the browser (format) and on the server (format and content: whole
  numbers, min ≤ max, at least one item, SE above 0, share up to 100 %, known
  keys, no duplicates). It used to be dropped without a word.
- A varied factor hides its single value above and says so.
- `docs/dev/sweep-stufen.md`.

### #130 — Results: a compact analysis basis, empty states told apart, one download menu

- The page title comes first. The completeness box and the reproducibility
  button that stood above it are in the analysis basis now.
- Above the figures: short warnings for an incomplete design (collected of
  planned, failed for good, the way to the open runs) and, under the engine's
  rule, a missing engine verdict — told apart. Then the basis in one line and
  the validity choice. Population, the funnel from plan to valid, abilities,
  stop rules, completeness and the reproducibility package are under
  "Analysis basis ▸".
- Empty states told apart: no matching runs, no runs, not started, nothing
  collected yet, collected but none valid (with the reasons), no engine
  verdict (with the way to the uniform rule). "No results yet — nothing has
  been collected" no longer appears under "250 collected, none valid".
- Each figure's downloads under one "Download ▾" menu (SVG, PNG, PDF, CSV),
  usable by keyboard and without script; the plot settings beside it.
- `cli/seed_results.php --invalid`; `docs/dev/ergebnisse-basis.md`.

### #128 — One status per experiment, the one next step, words instead of "Show"

- A status bar under the five tabs for the experiment in view: name, phase in
  words (planned, ready, queued, collecting, waiting, paused, needs attention,
  computing results, complete, complete with failed sittings), sittings done of
  planned, problems (sittings failed for good, runs held), when it was taken,
  the worker figures apart, and the one next step the phase allows.
- Header, progress card, run summary and the live poll read one snapshot
  (`experiment_status`): they can no longer say "Running", "Blocked" and
  "working" side by side.
- "Start" only when the experiment is ready and not yet queued: no "Run
  experiment" beside "Queued", no second start.
- Without a chosen experiment the installation line reads in words; it showed
  the internal state ("working", "failing") because the template read fields
  the verdict did not have.
- An experiment whose remaining sittings had all failed for good stayed
  "Waiting" for ever; it is now complete, with failures.
- "Show" replaced by what it shows: execution details, this level, this
  sitting, worker details.
- `docs/dev/status-snapshot.md`.

### #124 — The worker limit holds: draining, safety cap, load guard, real uptime

- Cause of 248 workers at `worker_concurrency = 50`: the launcher counted free
  places only up to the limit. After 250 → 50 the workers in slots 51–250 went
  on, and each tick started new ones below 50. Every live worker now counts.
- A lowered limit drains: workers above it finish the sitting they are playing
  and stop — never killed. They get no new claim; their heartbeat says stop.
  On saving the settings, on every launcher tick and on the heartbeat of a
  worker above the limit; once per worker.
- New setting `worker_safety_cap` (0 = none): an upper bound from a
  measurement of what the web server carries.
- Load guard: five or more capacity failures (5xx, connection timeouts and
  failures, also reconciled ones) making up a fifth of the last five minutes'
  executions halve the limit for ten minutes.
- The worker card names configured, in force, live, playing, starting,
  waiting, draining and free places, and why the limit is lower; worker
  details are folded; a draining worker says so.
- Uptime is the process's: new field `timestarted`, set whenever a process
  takes its slot (the row is reused by a restarting identity).
- Installation events in the log (`capacity_changed`, `workers_draining`,
  `load_throttled`, `load_released`); `cli/capacity_report.php` as evidence
  before and after a change. `docs/dev/worker-kapazitaet.md`, with a
  measurement protocol for the target server.

### #125 — Started, elapsed, estimated finish and remaining

- The progress card shows when the experiment started (first recorded
  execution, with the viewer's time zone), how long it has been going, when it
  will probably finish and how long is left — with a range, and "how this is
  estimated" one click away. The same per run, in a table that folds when an
  experiment has more than eight runs.
- The estimate rests on each run's own observed duration (strategies differ
  a lot), the queue order, and the capacity the experiment actually got in the
  last ten minutes — not the configured worker count. A run not yet observed
  takes its strategy's or the experiment's mean, and the estimate says it is
  provisional.
- "Calculating…" until three sittings have finished; no running forecast while
  a run is held, paused, or nothing moves — with the reason. Once everything
  is done, the recorded end is shown and nothing counts down.
- The start is read from the execution history: a reload or a poll cannot move
  it. Each snapshot carries its time; a failed poll marks the figures as
  possibly out of date at once.
- Run progress per run on the progress card was never rendered (`runs.length`
  does not exist in server-side Mustache); it is now.
- Sittings in status "validated" count as collected in the run counts.
- Method: `docs/dev/eta-methode.md`. Seeds: `cli/seed_progress.php`.

### #127 — Runs, sittings and people counted apart; intervals over the right unit

- The group tables counted sittings in their "Runs" column: one run of 250
  sittings read "250 runs". They now show Runs, Sittings and People apart.
- The basis line above every tab names sittings, simulated people, runs,
  replications and experimental cells, and the uncertainty method.
- Intervals are taken over the independent unit, the simulated person (a twin
  in a replication): a person with several sittings — paired across strategies,
  or repeated — counts once, its standard error from the person means. The text
  no longer claims an interval "over replications".
- Fewer than two people: no interval, shown as "CI n/a".
- Export metadata: `people`, `cells` and `uncertainty` (interval, unit,
  standard-error formula).
- Methodology: `docs/dev/statistik-einheiten.md`.

## [0.7.38] — 2026-10-13 — #133 lease and circuit breaker, #134 answer submissions, #123 parameter chain, #114

### #133 — A technical pause is not a failed run; leases are kept and reconciled

- Cause behind run 51: a sitting's lease was set once, at the claim, for five
  minutes, and never renewed. A sitting that took longer lost it while its
  worker was still answering; it went back to the queue, its person became
  claimable, and a second worker logged in as the same person into the same
  attempt (303 "lease_expired" requeues in run 51).
- Every heartbeat now renews the lease of the sitting its worker holds. A
  worker whose lease is gone learns it from the heartbeat and stops answering
  (`lease_lost`) instead of answering into an attempt another execution holds.
- An expired lease is reconciled with the server before anything else: an
  engine attempt that is complete is collected, not played again; otherwise
  the sitting is requeued with the worker and the engine's state in its history.
- A report from a worker that no longer holds the sitting is recorded
  ("late report, not applied") and changes nothing — except a completed engine
  attempt for a sitting still waiting, which is taken as its result.
- The circuit breaker pauses a run instead of failing it: the run keeps its
  status, its queued sittings stay out of reach, and the pause names its cause
  by reason code (`circuit_breaker:<code>`, capacity or deterministic), counted
  over the failure streak. "Paused by the circuit breaker: …" in every run list.
- Resuming is idempotent and checks the provisioned test's readiness first;
  failed sittings go back to the queue with a history row each, their failure
  history kept. "Resume" and "Reset and continue" take the same path.
- The queue card shows claimable, in progress, collected, failed for good,
  retryable (waiting for their retry) and held — with the cause per run.
- A run that finished with failed sittings says so ("Finished, N failed for good").
- Every pause and resume is in the run's log with cause, counts and who.
- Each execution report records how long its lease was held.
- Upgrade: runs the breaker held as failed before 0.7.38 go back to their
  status and are paused with their cause; nothing is deleted or reset.

### #134 — Every answer submission says what it ended in

- The worker records each submission's main-frame chain: method, status,
  redirect target, final address, a failed connection's reason, usage, slot,
  answers so far. Classes: ok, redirect (303 to the attempt, its finish page or
  review), unexpected redirect, 404, other 4xx, 5xx, connection timed out,
  connection failed, no response in time, Moodle error page, no expected page.
  The status decides before the page: a 404 with Moodle's error page is a 404.
- An uncertain submission is reconciled with the server before going on
  (`local_catquizlab_sitting_state`: answered and presented questions, finished
  or not): stored → counted and on to the next question; not stored → back to
  the same question; finished → reported finished; anything else → stopped with
  `submit_state_mismatch`. A lost session is signed in again. At most three per execution.
- Each class is its own reason code (logs, run page filter, attempt history);
  each reconciled submission keeps a "recovered" row with its cause.
- New export level "Executions": every try of every sitting, failed ones
  included, with reason code, worker, correlation id.
- Worker tests against a server that answers 200, 303, 404, 500, an error page,
  a dropped connection and no response; the worker end-to-end job injects a
  lost response and a lost request into a real sitting and checks that every
  question was answered exactly once.

### #123 — Every parameter from the cell to the sittings

- The run page follows each parameter through requested (cell), effective,
  engine and observed (fewest/most items, final SE range, most items on one
  subscale), with a status: agrees, not used by the strategy, plugin default,
  replaced, engine differs, broken by sittings.
- Rules per sitting: global maximum exceeded, global minimum undercut with
  items left (defects), pool exhausted before the minimum (design), subscale
  maximum exceeded, classical test without every item. Listed on the run page
  with their sittings, in the package (`runs[].contract`) and per sitting in
  the export (`contractviolations`).
- The smoke test checks the chain after every run; every real strategy passes.
- `docs/dev/parameter-kette.md`: form → definition → engine → observation.

### #114 — Relevant scales are the engine's

- Which scales are relevant for a person is decided by the engine (strategy
  relevantscales): the scales whose result it reports. The relevant-scales mode
  shows recovery on exactly those and their share of the scales with items;
  recall, precision and ranking do not apply. No rule of CatQuizLab's own.

New web service function `local_catquizlab_sitting_state` (worker service).
Upgrade step 2026101301 (runs held as failed → paused). No table changes.

---

## [0.7.37] — 2026-10-12 — #132 logviewer memory, #121 downloads, #122 factor filters

### #132 — The logs page no longer runs PHP out of memory

- Cause: `request_trace::read()` read every day file of request traces whole
  with `file()`, and `log_view::lines()` merged and sorted every source before
  cutting to 500 lines. A day file of 250 000 lines took 652 MB; the server's
  512 MB ended in "Allowed memory size exhausted" (`request_trace.php:296`).
- Request traces are streamed (`request_trace::each()`, a generator); a line
  outside the time window is skipped on its time stamp without being decoded.
  One view reads at most 256 MB, from the newest back; what it leaves out is
  shown ("partial"), not hidden.
- Every filter is applied line by line before the lines are cut, so the
  newest 500 are the newest 500 *of the selection*. Each source keeps only
  what the page needs. Measured: 250 000 lines, 18 MB, 1.3 s (was 652 MB, 5.4 s).
- Pages: "Older lines" / "Newer lines", up to 20 pages of 500; the total
  number of matching lines is not counted, and the page says so.
- The database sources show their newest rows; they used to read the oldest
  2000 of the window, so a busy window never showed its end.
- Filtering requests by run or experiment reads the database a fixed number of
  times, not once per sitting.
- The live tail reads only from the last line shown.
- Requests have a channel of their own ("request"); filtering by another
  channel no longer brings every request along.
- Both downloads name their filter, time range, line limit, whether they are
  cut (`truncated`) and whether the traces were read in full (`partial`).
- The page shows what it read: request lines, megabytes, seconds, peak memory.
- `cli/seed_request_trace.php` writes a day of traces for the interface test;
  `docs/dev/logviewer-speicher.md` documents cause and before/after profile.

### #121 — Every download works, and is tested by pressing it

- The reproducibility package ended in "Call to undefined function
  send_file()": its branch ran before the page setup that loads the file
  library. It now runs after login and the capability check, with
  `filelib.php` loaded.
- The package carries, per run, the definition the run used, the effective
  parameters the provisioning derived from it and the stop rules they make.
  Anything that looks like a token, session key or password is redacted.
- An unknown experiment gives a page that says so, not a database error.
- The run page offers the debug ZIP of failed sittings only when there are
  any; otherwise the button is disabled and says why. It used to answer with
  "nothing to download".
- `tests/playwright/downloads.spec.js` presses every download on the results,
  experiment, compare, logs and run pages and opens the file: the package,
  every export level as CSV, JSON and metadata, every plot as SVG, CSV, JSON,
  PNG and PDF, both definition variants, the metrics, both log downloads, the
  debug export and the run ZIPs. Refusals: no session key, an unknown
  experiment, an unknown export level, a signed-in user without rights. A
  large export (4000 sittings, 24 000 steps) arrives whole.
- `cli/seed_plain_user.php` (a user without rights) and
  `cli/seed_results.php --persons=… --label=…` (a large experiment) for the job.
- `docs/dev/download-inventar.md`: every download, its endpoint, right, file
  and test.

### #122 — Factor menus switch freely

- Every factor menu offers every value of the experiment, whatever is
  selected. Choosing a strategy used to leave it the only one in its own menu,
  so switching meant resetting first. Beside each value: its runs under the
  other factors as selected; 0 means the combination has no data.
- A combination that was not run says so ("No observations match these
  filters … The combination was not run"), with a reset link — not
  "no results yet".
- Reset keeps the experiment; applying a factor keeps the validity choice and
  the replication.
- Back and forward show the selection of the address: the browser restored a
  changed menu over the page it went back to.
- `tests/playwright/filters.spec.js`: switch without reset, back/forward,
  reset, validity kept, keyboard, accessible names.

### #110

- The worker end-to-end job plays one long attempt: the classical test over
  120 questions in one sitting, without a single failed execution.

No change to the database.

---

## [0.7.36] — 2026-10-07 — scale states: the format of local_catquiz#133

- The plugin reads the engine's record of scale-state changes in the format
  local_catquiz#133 specifies: `progress.scalestatetrace`, entries with `step`,
  `scaleid` and `event` (`activated`, `deactivated`, `locked`, `unlocked`,
  `dropped`). 0.7.34 and 0.7.35 expected other field names. An event the plugin
  does not know is left out, not guessed at. Nothing changes on screen until
  the engine writes the record: "N/A" per step and the states at the end.
- The description of a target definition for "relevant scales" that 0.7.34
  used is removed from the code and from this file; the mode has no target
  figures (0.7.35).
- CI (release workflow, no engine installed): `early_stop_validity_test` no
  longer needs local_catquiz. The engine-text checks are skipped there, the
  number-based checks still run; the 22-of-50 regression test gives its first
  sitting the engine status in the trace instead of a row in
  `local_catquiz_attempts`. Test-only, no version change.
- CI: the workflows use the actions that run on Node.js 24
  (`actions/checkout@v5`, `actions/setup-node@v5`, `actions/upload-artifact@v6`);
  the "Node.js 20 is deprecated" warning on every job goes away.

No change to the database.

---

## [0.7.35] — 2026-10-07 — #114: no invented definition of "relevant"

### What changed
For the mode "relevant scales" (`relsubs`) no set of true target scales is
defined in CatQuizLab. The strategy is after the scales relevant for the
person's competence band ("Skalen im Kompetenzbereich abprüfen"); which scales
those are for a simulated person has to be specified before recall, precision
or a ranking can be computed for this mode. The figures 0.7.34 showed there are
withdrawn.

### Now
- The mode has **no set of true targets** until one is defined: recall,
  precision, F1, coverage of targets and ranking are not computed and shown as
  "—" — not as 0. The page says so in the mode's own section.
- What does not depend on a target definition stays: valid sittings, included
  scale results, bias, RMSE, MAE and correlation on the scales the mode chose,
  and the paired comparison with "All sub" and "Classic testing".
- The detection export no longer has the columns `truerelevant` and
  `estrelevant`.
- Deficit oriented and strength oriented are unchanged.

### Not part of this plugin
The plugin reads the engine's record of scale-state changes
(`progress.scalestatetrace`) where a sitting has one, and shows "N/A" where it
has none. The engine does not write such a record today; nothing in this
release changes the engine, and nothing outside this plugin needs installing.
#106 and #109 keep their open criteria until the engine provides it
(local_catquiz#133).

### Upgrade
No change to the database.

---

## [0.7.34] — 2026-10-07 — #112 validity in one place, everywhere · #114 mode-specific detection · #115 what a figure is made of · #106/#109 scale states per step

### One place decides validity (#112)
`result_validity::evaluate_attempt()` is now the one function every view asks —
overview, global and local figures, detection, robustness, comparison, exports.
It returns `valid`, `reasoncode`, `reasons[]`, `played_items`,
`required_min_items`, `trace_complete`, `engine_complete`,
`technical_failure`, `strategy`, and both verdicts (uniform and the engine's).
The rules come from the run's effective definition and the engine's settings;
no number is written into the code:

- **a fixed form must be played in full**: a classical test with fewer items
  than its scale holds is `fixed_form_incomplete` — until now every classical
  sitting counted as "form complete", however it ended;
- **a time limit is neither valid nor invalid as such**: valid where the design
  allowed an end there, not where a form was left unfinished or the minimum not
  reached;
- running out of the pool and the maximum number of questions remain regular
  ends;
- **no final ability** and **an engine that ended on an error of its own**
  (`errorfetchnextquestion`, `emptyfirstquestionlist`, `errornoitems`) are no
  results;
- on top, as before, the engine's definitions: SE within its upper bound, the
  minimum of answered items, a response pattern that determines an ability.

For a scale, `result_validity::scale_reasons()`: an administered item (#113), a
unique mapping to a subscale of the design (new: `mapping_ambiguous`), and the
engine's definitions. `local_analysis::valid_rows()` is what every local figure
is computed from.

**This closes two gaps.** The detection tab and the local figures of the
robustness tab computed from every scale result of a valid sitting — also the
ones that were not valid themselves, and the ones without an administered item.
Both now use valid scale results only; the robustness table says how many.

### From what there was to what went in (#112 section 4, #115)
Above every results view, folded: **the analysis population** —

- sittings planned (the design), scheduled, started, ended by a technical
  failure, collected, valid; "valid of all started" and "valid of all finished";
  the invalid ones by reason code;
- on views made of scale results: scale results with an administered item → of
  those from valid sittings → of those with truth and estimate → of those valid
  → of those with a standard error (what the agreement within 1 and 2 SE is made
  of);
- active filters, strategies with their counts, how many simulated people have
  a valid sitting in every strategy, the run ids.

And above the figures, by name, **where the design lost something**: a strategy
without a collected sitting, a strategy or baseline without a valid one, a run
below the warning threshold, twins without a valid sitting in every strategy,
scale results below the threshold. The threshold is a new setting ("Warning
threshold for the analysis population", 80 %, 0 = off).

The exports carry the same as `metadata.population`, machine-readable, counted
by the pass that wrote the rows; each CSV has a "Metadata (JSON)" download
beside it. The subscale export now reads the rows of the analysis itself — what
a figure counts and what the file holds cannot differ — and has a `valid`
column.

### Spread before and after the filter (#112 section 5)
Subscales tab: per strategy, every collected scale result beside the valid
ones — n, SD(Δtrue), SD(Δ̂), their ratio, correlation, RMSE, bias. Described,
not explained: nothing on the page derives a "compression" from a correlation.

### Mode-specific detection (#114)
The tab "Deficit detection" is now **"Mode-specific detection"**. Each targeted
mode is evaluated on its own, for what it is after:

| Strategy | Role | True target |
|---|---|---|
| `relsubs` | Relevant scales | relevant for the person's competence band — not defined in the plugin yet, see 0.7.35 |
| `lowestsub` | Deficit oriented | Δs,true ≤ −threshold |
| `highestsub` | Strength oriented | Δs,true ≥ +threshold |
| `allsubs`, `classic` | baselines | — compared with, not a truth |

Other strategies have no role and are named as not evaluated. Per mode: its
definition with threshold and orientation; valid sittings of all, included
scale results of those with an administered item, true targets with a valid
result; bias, RMSE, MAE, correlation, RMSE on the true targets, recall,
precision, F1, Spearman, top-k agreement, NDCG. Recall counts every true target
of a person — also the ones the sitting has no valid result for.

Beside each baseline, **paired over the same simulated people**: both sides on
the pairs, both sides on the scales valid in both sittings, the mean difference
of the absolute local error, and a plot — one point per person. A twin without
a valid sitting in the baseline is not replaced by anybody; where nothing
pairs, the comparison is marked unpaired; a baseline that was not driven is
"not available in the selected experiment/filter". Nothing is pooled over
modes. Two new exports: every scale result with mode, twin, the twin's sitting
in each baseline, validity and items; and the summary as shown.

### Scale states per step (#106, #109)
Where a sitting carries the engine's record of every change of a scale's state
(local_catquiz#133 — the engine does not write one yet): the
single-test view shows active, locked and dropped scales after every step and
each scale's course ("steps 1–2 active; from step 3 dropped"); the comparison
has "Active scales" as a metric, for the test and for a selected scale, and
says the selected scale's course per sitting; the step export has
`scales_active`, `scales_locked`, `scales_dropped`. Without the record — an
engine before the change, or not in trace mode — nothing is made up: "N/A" and
the states at the end, as before.

### Found on the way
- Sittings collected of which none is valid were answered with "No attempts
  match this filter yet. Results appear once runs have been played." Now: how
  many were collected, that none is valid, why — and the switch to see them.
- `cli/seed_results.php` seeded sittings without responses and below the
  minimum number of questions: invalid since 0.7.31, so the plots it is there
  for were empty. It seeds valid sittings again.

### Changed behaviour to know
- Classical sittings that did not play their whole scale are no longer valid.
- Local figures on the detection and robustness tabs can change: invalid scale
  results no longer enter them.
- The subscale export in "invalid only" now holds every scale result that is not
  in the figures (it held the invalid scales of invalid sittings only).

### Tests
`result_validity_test`, `mode_detection_test`, `scale_states_test`; fixtures of
adaptive runs where a fixed form used to be assumed.

### Upgrade
No change to the database. One new setting.

---

## [0.7.33] — 2026-10-07 — #113: local error and local SE against the items administered on the scale

### The plots
0.7.32 left the two plots of #113 (section 4) out as "optional" and gave the
table per class of item count instead. They belong to the presentation of the
results, and are here:

- **Local error Δ̂s − Δs,true by items administered on the scale**, with the
  line y = 0;
- **Local standard error by items administered on the scale** — where the
  engine reported a standard error per scale.

One point is one subscale of one sitting; the item count is the one
reconstructed from the sitting's own steps. Both draw the same scale results as
every other figure of the tab: **only valid scale results of valid sittings**,
unless the switch above asks for the invalid ones or for all — and each plot
says beneath it which it is.

A scale result whose item count is not known has no place on an axis of item
counts: it is not drawn at zero, it is not drawn, and the number left out is
said beneath the plot. So is the number of results without a standard error
beneath the second plot. The points are spread a little sideways on the whole
numbers so that they do not cover each other; the tooltip gives the exact
count, the error and the SE. Axis settings, profiles and the exports (SVG, PNG,
PDF, CSV, settings) work as for every other plot.

### Decided
- The engine's `filter_semin` is not a rule of validity: it ends the test, it
  does not judge its result. The uniform rules stay as they are (#112).

### Tests
- `population_sweep_test` (#116, criterion 6): the observed experiment — fifty
  twins, six strategy cells — set up as on a real site, with the engine: scales,
  pool, course, people, test, readiness, access, sittings. Then provisioned
  again every way it happened or could: the whole setup a second time, the
  people stored once more, the sittings scheduled once more, and a second setup
  while one holds the run's lock. Fifty people, fifty different twins, fifty
  claims and fifty sittings per run before and after; 300 in all; the same
  twins in every cell. No sitting is played: the duplicates came from
  provisioning, not from playing.

### Upgrade
No change to the database.

---

## [0.7.32] — 2026-10-07 — #120: workers start one after another, retries are spread · #113: items per scale from the steps, unknown is not zero

### Why (#120)
The server's thermal events of 28.09. and 02.10. fall into exactly the minutes
of the HTTP 5xx waves, and each follows one to four minutes after a start of
load from nothing: every worker of a pool opened its browser, signed in and
began a sitting in the same second, and every sitting that failed in the same
minute was retried in the same minute (fixed backoff of 60 s × tries) — the
waves of 02.10. at 09:47 and 10:03. 78 % of the 623 worker 5xx lie within
fifteen minutes of such a start. The cooling was the cause; the plugin made the
load that reached its limit.

### Staggered start
- Workers started together begin one after another, **20 s apart** (setting
  "Interval between worker starts", 0 = all at once): the launcher gives each
  its own start time and passes it as `--start-delay`; the worker reports in at
  once — the handshake is unchanged —, then waits, reporting as "waiting" every
  20 s, and only then claims its first sitting.
- A second start, or the scheduler's next tick, continues after the workers
  still waiting instead of beside them (registry: `startsat`).
- A stop asked of a waiting worker is granted at once: it holds no claim.

### Spread retries
- A failed sitting waits its backoff **plus a random 0–300 s** (setting "Spread
  of retries", 0 = off). The history says how the wait is made up: "retry after
  353 s (backoff 60 s + spread 293 s), at …".

### Said on the page
- "Start workers" answers with when they begin: "Started 4 worker(s) now … They
  begin one after another, 20 s apart, so that the load rises gradually: the
  first at 14:02:10, the last at 14:03:10."
- A waiting worker is shown as "Waiting for its staggered start — begins to
  claim sittings at 14:02:50 (in 34 s)", not as idle; its run as "Workers are
  starting one after another", not as waiting for a worker.
- Every slot taken by workers still waiting: "… 3 of them still wait for their
  staggered start; the last begins at …".
- Beside the workers, how the load is spread on this installation (both
  settings, or that they are switched off — in red where both are); in the
  queue, the window of the retries: "40 sitting(s) wait to be retried, spread
  between 14:05:12 and 14:09:48".

### Items per scale (#113)
The subscale export said `items = 0` for scales of sittings that had played
dozens of questions. Since 0.7.31 the number was the engine's count of answered
items; where the engine had none, the trace's — and where nothing mapped,
still 0. Zero means "no question of this scale was administered"; "could not be
determined" is something else.

- **Source of truth: the sitting's own steps** — the questions of its question
  usage as Moodle recorded them, each filed under exactly one scale by the
  run's item table (new: `scale_exposure`). Direct counts per scale, cumulative
  counts as the engine counts (a scale and everything below it), and a
  checksum: the direct counts add up to the administered items assigned.
- **Unknown, not zero**: no steps, no item mapping, or an administered item
  that is not in the mapping (every count is then a lower bound) → the count is
  `null`; `0` only where the mapping is complete and no item of the scale was
  administered. In the export `items` is empty for unknown, with new columns
  `itemssource` (steps / engine / unknown), `itemsreason`, `itemclass` and
  `itemsanswered` (the engine's count of answered items, which its rules use).
- **The engine's counts are checked, not trusted**: compared scale by scale
  where there are steps — fewer (pilot or unanswered items) and more are each a
  diagnosis, counted per sitting on the page; used in place of the steps only
  where there are none and the counts are consistent in themselves (the
  subscales' add up to the test's).
- **Validity and coverage**: the denominator "scale results with at least one
  administered item" counts `items > 0` only. Unknown counts are neither in it
  nor in the figures; they are counted beside it ("36 scale result(s) with an
  unknown item count — not counted as 0, not in the figures") and carry their
  own reason ("item count on the scale unknown") instead of "no answered item on
  the scale". Scales estimated without an item of their own are counted too.
- **Diagnosis by item count**: local bias, RMSE, correlation Δtrue ↔ Δestimated,
  mean local SE and agreement within 1 and 2 SE per class — 0, 1, 2, 3–4, 5 or
  more items, unknown — with the number of scale results in each. The classes
  say how much was asked, not whether it is enough.

### Not in this release
- The rules of validity keep the engine's own count (answered items, pilots
  excluded) for "fewer items than the minimum": that is the engine's definition
  (#112). The administered count is beside it in every row.
- Scatter plots of error and SE against the item count (#113, section 4,
  "optional"): the table per class carries the same four quantities.

### Tests
- `load_spreading_test` (start plan, registry, cards, start message, spread and
  history, the notes), worker `--start-delay` (wait, reports, stop while
  waiting); `scale_exposure_test` (real zero, counted items, missing mapping,
  missing debug information, reconstruction from steps, engine counts checked,
  evaluation, page and export).
- `worker_start_feedback_test` no longer depends on the time of day.

### Upgrade
One new field (`local_catquizlab_worker.startsat`). The worker script changes:
workers already running keep the old behaviour until they are replaced.

---

## [0.7.31] — 2026-10-07 — #112: valid by the engine's definitions, not by "did not stop early"

### What "valid" meant until now, and why that was wrong
Since 0.7.28 the results showed "valid sittings" — and valid meant only "not
ended before the minimum number of questions, not failed technically". A
standard error above the upper bound, too few items on a scale, an answer
pattern of all correct or all wrong: none of it was checked. The local plot
took every scale the engine had a value for, whatever its number of items —
which was always 0 in the data, because the trace's questionsperscale was empty.

### The engine's definitions, taken over
local_catquiz decides validity in one place, attempt_result_validator, with the
rules of feedbacksettings and its strategies:
- SE above the test's catquiz_standarderror_max (filter_semax);
- fewer answered items on a scale than catquiz_minquestionspersubscale
  (filter_nminscale), or in the test than catquiz_minquestions (filter_nmintest);
- a share of points not strictly between 0 and 1 — all correct or all wrong;
- no answered item on the scale in this sitting.

The measures are the engine's too, read with its own functions: N and share of
points per scale from its progress (answered items, pilots excluded, a question
counted for its scale and every ancestor), the SE from its stored result, the
thresholds from the settings of the test as provisioned. Where the engine has
nothing to read, the trace is measured the same way (its responses, the items'
scales and their ancestors); a sitting without any responses cannot be judged
and is not valid.

### Two verdicts
The engine applies its rules per strategy, and not every one everywhere: the
classical test, allsubs and relsubs never check the response pattern; fastest
never checks the SE or the items per scale. Hence:
- **uniform** — every rule for every strategy: the default of every figure;
- **engine** — attempt_result_validator's verdict word for word, beside it.

Switches above every view: valid only / invalid only / all, and uniform rules /
engine verdict. Both verdicts are columns of the sitting and subscale exports.

### Per scale
The local figures — the deviation plot, its metrics, the subscale export — use
only valid scale results of valid sittings, and say what went in against all
there was: "Scale results in these figures: 842 / 1,126 with at least one
answered item (74.8 %)", with every reason for the rest — from an invalid
sitting, answered but not estimated, SE above the bound, too few items, all
correct or all wrong — and the engine's own verdict beside it. The item count of
a scale is now the engine's (#113 in part).

### Found on the way
- local_catquiz_attempts carries two spellings of the component —
  'mod_adaptivequiz' from the start of a sitting, 'adaptivequiz' once its result
  page saved it (the engine's catquiz::component_names()). The collector and the
  engine-status lookup of 0.7.28 asked for 'adaptivequiz' only: a sitting whose
  result page was never saved had no engine data. Both spellings now.

- The trace keeps responses in two forms — the collector's (question id =>
  fraction) and the engine's progress (question id => questionid, fraction) —
  and both are read.
- **The JSON download read every sitting three times.** Its metadata, written
  first, counted the sittings in a pass of their own and the rows of the level
  in another, before the rows were written. The metadata now comes last, from
  the pass that wrote the rows: at fifty thousand sittings the subscale JSON
  takes 34 s instead of 62 s, the sitting JSON 3.7 s instead of 10.6 s. The order
  of keys in the file changed ("columns", "rows", "metadata"); their content did
  not.
- Caches of the engine's thresholds and of the questions' scales are emptied
  by every new evaluation: between tests run ids repeat, and a static map of an
  earlier run measured the wrong scales.

### Tests
The rules one by one; a sitting measured with the engine's own progress and
judged both ways, where they differ (a subscale all correct: not valid by the
uniform rules, valid by the engine's verdict, which does not check the pattern
for that strategy); the trace measured the same way; only valid scale results
in the subscale tab, with "12 / 24" and the reason said. Test data that had no
responses — and could not be judged — were given mixed answer patterns.

---

## [0.7.30] — 2026-10-06 — The experiment form follows the choice; "Start workers" says what it did

### The form (reported 06.10., with screenshots)
Three faults, each visible in the browser and in none of the tests:

- **The classical test's question budget came back to life.** PHP disabled the
  fields of its own row; the form's script enabled them again at once — it knew
  only subscale fields as "not applicable". The shared budgets were never
  hidden, only greyed when no strategy in play used them.
- **The strategy chosen above counted although the sweep replaced it**, in the
  script and in the server's check alike. The sweep's help says its strategies
  replace that choice; now both read it so.
- **The check of a budget against the pool never ran.** It took the model's
  number of response categories for the number of domains and a field that
  does not exist for the subscales per domain: the product was zero, and the
  check skipped itself. "Cover all subscales" over the default pool of
  10 × 10 subscales needs 3 × 100 = 300 questions; 25 were allowed, and the
  form saved it. Its test passed because it fed the check the names it read,
  not the names the form sends.

Now:
- A field no strategy in play uses is **hidden and disabled**, with a sentence
  where it was. The classical test alone: no question budget, no subscale
  budget. A strategy's own row is shown only while it is in play; the classical
  test's row has no question budget, whatever the sweep.
- With strategies in the sweep, the choice above is disabled and says which
  strategies replace it.
- **The budgets are checked against the pool as they are typed**, and again on
  submit, by one set of rules (`budget_feasibility`): a minimum per subscale
  that the maximum cannot cover (allsubs); more questions per subscale than a
  subscale has; a maximum per subscale × subscales below the global minimum —
  the engine removes a subscale at its maximum in every strategy's selection,
  so every sitting would run out of questions before its minimum (#118, #134);
  a pool smaller than the minimum; a minimum above the maximum.
- Checked in a browser (`tests/playwright/experiment_form.spec.js`, part of the
  interface end-to-end job): the reported form shows "300" while typed and is
  refused on submit; a ceiling below the minimum is said; the classical test
  alone hides its budgets.

Two Behat scenarios relied on the check not running — one saved allsubs over
the default 10 × 10 pool with a maximum of 25 — and were given a pool allsubs
can cover. A minimum above the maximum stays with the definition's own message
on submit; the browser says it while typed.

### "Start workers"
- The buttons on the run card and in the situation were **links to the setup
  tab** — clicking them opened a page and started nothing. They are the action
  now.
- Every button comes back to the page it was pressed on — not the setup tab —
  with a **sentence** instead of a code: how many workers started and that they
  are claiming the sittings now; that workers are already running; why there is
  nothing to play (being played, waiting for a retry and until when, waiting for
  their run, paused) and when the scheduler, which starts workers by itself,
  looks again; which settings are missing, by their labels; that a start did not
  report back, with the end of its log.

---

## [0.7.29] — 2026-10-06 — #110: a line per worker request, with the exception behind a 500

### Why
The server's logs from Experiment 12 held 623 answers of HTTP 500 to the
worker's sittings and not one entry about them: Moodle catches an exception,
turns it into an error page with status 500, and logs it nowhere unless
debugging is on. The access log's default format has neither the duration nor
the sitting. Two kinds of failure looked alike there: an overloaded server
(answers taking 10 to 60 seconds, connections not accepted for 10 seconds) and
waves of errors on a server that answered in one to three seconds.

### What
- **One JSON line per worker request**, in `moodledata/catquizlab/requests/
  YYYY-MM-DD.jsonl`: time, method, path (session keys and tokens redacted),
  status, duration, what became of the connection (`normal`, `aborted`,
  `timeout` — the access log's `%X`), peak memory, process, correlation id,
  sitting and execution — and what the web server cannot know: **the exception
  Moodle turned into an error page** (class, message, error code, debug info,
  file, line, first frames) or a PHP fatal error. Through the `after_config`
  hook, for requests carrying the worker's header only; real users' requests are
  not touched. A file, not the database, because a failing request most often
  fails there. Kept as long as the artefacts.
- **The server adopts the worker's correlation id** for the request, so every
  entry it leaves carries it. The header was sent since 0.7.24 and read nowhere.
- **The worker sends `X-CatQuizLab-Attempt`** (`attemptid.execution`) beside the
  correlation id — **with its web service calls too**, not only the browser's:
  the oracle's answers were among the requests that timed out. A report still
  carries the headers of the sitting it reports.
- **The logs page shows the requests** as the source `request`: an error for a
  status of 500 and up, an exception, a fatal error or a broken connection; a
  warning from 10 seconds or a 4xx; filtered by experiment, run and sitting.
- **README:** the Apache `LogFormat` with `%D %X` and both headers, and what the
  plugin's lines cover and do not (exceptions before Moodle's configuration is
  complete — for those, debugging NORMAL with display off).

Checked in a real web request besides the tests: a request with the headers
left one line, one without left none; a request for a course that does not
exist left `dml_missing_record_exception [invalidrecord]` with its place.

### Also
- **`engine_dryrun` left a database transaction open** when the engine threw an
  exception of its own: the server's error log had it four times ("active
  database transaction detected during request shutdown", from
  `diagnose_attempt`). It is rolled back now.

---

## [0.7.28] — 2026-10-05 — #118: an end before the minimum is not a regular one

### What Experiment 12 showed, and more
22 of 50 `fastest` sittings ended after 5 to 14 questions — the minimum was 15 —
with the engine out of questions, many with a standard error below the target.
The results counted them as precision successes. Checking the cause found more:

- **"No remaining questions" was not recognised in any language.** The engine's
  text is "You ran out of questions" in English, "Keine weiteren Fragen" in
  German; the patterns matched neither. Every such end fell to the SE target, a
  subscale or pool rule, or "finished_other".
- **The classification knew no minimum number of questions** and asked the SE
  target before the engine's own reason.
- **`results_query` dropped two filters without a word:** `runid` — a query for
  one run read every run (107 sittings instead of 15 locally) — and the new
  `validity`.

### The engine's code, not its text
The engine keeps a language-independent end code beside its stop text, in
`local_catquiz_attempts.status` (1 = out of questions, 4 = maximum reached, …).
New traces carry it; for traces collected before, the results read it from the
engine's table, batch by batch — so existing results, Experiment 12 included,
are classified anew without collecting again. Where there is no number, the
text is matched against the engine's strings in every installed language.

### The classification
Before the minimum number of questions no end is a regular one: not a standard
error at its target, since the design does not allow a stop there. Out of
questions before it is `no_eligible_item_before_minimum`, any other end
`ended_before_minimum`; both make a result invalid. Strategies without a
minimum — the classical test — are not held to one.

### Three things kept apart
Per sitting: did the engine finish it, did it end as the design planned (a stop
rule met), may its result go into the figures (`result_validity`). In the
export and the raw data as `enginefinished`, `designstopreached`, `valid`,
`validityreason`, appended.

### The results
Every aggregated view uses valid sittings only by default; the raw data shows
all, marked; `validity=valid|invalid|all` chooses. Above every view: "Valid
sittings: 28 / 50 (56.0 %) · excluded — No eligible item left before the
minimum number of questions: 22 / 50 (44.0 %)". The test-length plot says what
it leaves out. The success of the stop rules is a share of all sittings — in the
overview, per strategy and per cell — so 22 ends before the minimum can no
longer read as 100 %. The aggregator and the collector classify the same way;
the aggregator stores `validshare` with the reasons.

### Stop-rule success keeps its meaning
"Stopped on a criterion, not on exhaustion", as documented: the standard error
at its target, a subscale rule, the full fixed form — not the maximum number of
questions, not running out of items. A first version of this release counted the
maximum as a success, changing a documented metric silently; it was taken back.
What #118 adds is kept apart: `designstopreached` marks any planned end, the
maximum included.

### Found while making the existing tests pass
- The stop keys of older traces (`standarderror`, `maxquestions`, `nomoreitems`,
  …), which the old list of stop texts knew, are recognised as aliases — without
  them they would have fallen to "finished_other".
- The aggregator now reads its sittings from the same place as every view; per
  stratum it keeps the person's stratum, as before, and the item count falls
  back to the item list where a trace has no count.
- Test data whose runs had a minimum of 10 questions and traces of 2 or 3 items
  — invalid under the new rule, rightly — were given a minimum they meet, and a
  test run with an adaptive test's stop reasons an adaptive strategy; the rule
  itself was not softened for them.

### Tests
The issue's cases (SE 0.20 after 7 of 15 and after 15, out of questions after
17, maximum after 35); the engine's text whatever its language; and Experiment
12's run as a regression test — the observed lengths of the 22, one of them
from before with its code only in the engine's table: 28 valid, 22 excluded,
stop rules met in 56 %, said above the figures.

---

## [0.7.27] — 2026-10-02 — #117: people, twins and sittings, apart; plan against actual

### The plan, before anything is created
The preview shows three numbers instead of "estimated test attempts": simulated
DigiTwins per replication (or "differs by cell"), expected run-person rows and
expected test sittings — each derived from the definition, and the sweep's own
count checked against it. The field is "Simulated DigiTwins per replication",
with help: the same twins in every cell, which pairs the comparison — not the
number of sittings, which is twins × cells × replications.

### The actual, run by run
`population_plan::actual()`: per run the planned people, the rows stored, the
distinct twins and the sittings, with a state — as planned, twins more than
once, people missing or extra, sittings not one per person. The progress page
and the results' provenance say the same sentence from the same numbers, and
where the experiment is not as planned, a warning above everything else names
the runs and what is wrong — on the results even before there are any.

### No execution when it does not match
- The attempts stage: one sitting per planned person, no more, no fewer, or it
  fails.
- The claim: a run with a twin more than once is failed with its reason instead
  of handing out its sittings — runs damaged before 0.7.26 included, rather than
  left to look as if they hang.

### Experiment 12's case, as a regression test
Six strategies of fifty twins, relsubs with every twin stored twice and each
copy given a sitting — 350 sittings for 300 planned: recognised as inconsistent
without anybody looking, with relsubs named as the one run (100 rows for 50
twins, 100 sittings) and every other run as planned.

### #116, the rest
A test that an interrupted people stage is continued — the rows already there
kept, the missing ones added — and the worker end-to-end test now checks every
run's population after scheduling: planned people, each twin once, one sitting
each.

---

## [0.7.26] — 2026-10-02 — #116: each digital twin once per run

### The cause: two setups of one run at once
A run's log showed two complete setups interleaved within the same second —
scales, materialise, people, twice over. A run is set up by the queued task (from
cron) or by "provision now" (from a page); neither held a lock, and the status
check before them is not atomic. Both people stages stored every twin: five
planned, ten people, ten sittings. The local installation had eight runs like
that, among them the interface end-to-end run of the morning — the "ten sittings
for five people" read then as twins twice was this. Experiment 12's
"relsubs = 100 instead of 50" fits the same pattern.

### What prevents it now
- **One setup of a run at a time:** `run_orchestrator::setup()` takes a lock per
  run. Whoever does not get it does nothing — no second setup, no failed run —
  and the log says so (`setup_skipped`); under the lock the status is asked
  again, and a run another process has just set up is left as it is.
- **The database's guarantee:** a new table `local_catquizlab_twinclaim` with a
  unique key on (run, twin). Every person claims its twin first; a second claim
  fails in the database itself, whichever process makes it. A twin already
  claimed is reused — if its ground truth is the same; a different one is
  refused, never changed silently. The upgrade claims every (run, twin) present,
  so that damaged runs grow no further. (A unique key on the person table
  itself would make the upgrade fail wherever duplicates exist, and removing
  them is not the plugin's to do.)
- **The people stage's postcondition:** person rows = distinct twins = planned
  people, or the stage fails and no sitting is scheduled. A run with a twin twice
  is refused before anything is stored.
- **The scheduler:** no sittings for a run with a twin twice.

### Existing duplicates
Not deleted — that is an operator's decision, and their sittings may hold
results. The run page says how many twins are there more than once, how many
extra rows and which twins; `person_integrity::runs_with_duplicates()` lists
every such run with the sittings on the extra rows.

### Tests
Storing twice stores once; a different ground truth is refused; the database
refuses a second claim; a concurrent setup does nothing and does not fail the
run (with file locks, which within one process behave as two processes do —
PostgreSQL's advisory locks are re-entrant within a session); a damaged run is
blocked and diagnosed; fewer people than planned fails the postcondition.

---

## [0.7.25] — 2026-10-02 — #109: remaining TI per scale

"For the selected scale: estimate, SE, TI@n, remaining TI min/max, status"
(#109, criterion 10): the remaining TI was there for the test as a whole only.
The comparison offers "Remaining TI (max)" and "(min)" as metrics now, globally
and for a selected scale — the scale's own pool from the engine, the items of
its subtree played so far, and as many as may still be played: a single
subscale is bounded by its questions per subscale, a category of several by
the items left in it. Checked on a real sitting: values on exactly the steps the
engine has an estimate of the scale for, the minimum never above the maximum.
Where every item left may still be played the two are equal — not a fault; the
comparison says so beneath the plot.

The status of a scale (active, locked, dropped) and "active scales" as a metric
per step wait for the engine (ralferlebach/moodle-local_catquiz#133), as for
#106; the status at the end is shown.

---

## [0.7.24] — 2026-10-02 — #107: a correlation id from claim to artefact

"Artefacts are referenced by experiment, run, sitting, execution, worker,
correlation id and time" (#107, criterion 2): the correlation id was missing.
The server already records the start of an execution under the id of the claim
request; `job_claim` now returns it. The worker writes it into its artefacts'
metadata and sends it with every request of the sitting as
`X-CatQuizLab-Correlation` — the hook for finding a server-side error by it
(#110). Tested: the id returned is the one the start was recorded under.

#106: criteria 16, 17, 18 and 29 — active, dropped and locked scales per step —
wait for the engine to record when a scale's state changes; filed as
ralferlebach/moodle-local_catquiz#133 (`scalestatetrace`).

---

## [0.7.23] — 2026-10-02 — #106: what checking its criteria found missing

- Remaining TI (min) beside the maximum (#106, criterion 19): the least the
  items still allowed could add — the weakest of them, by the same engine
  arithmetic. Column in the single-test view, `ti_remaining_min` in the step
  export, tested against the sum of the weakest unplayed items.
- Final TI@n in the sitting export (#106, criterion 23): `finaltiatn`, the n
  most informative pool items at the final estimate, from the engine — appended,
  no column moves. `finalti` is the information of the items played. Checked on
  a real sitting: the export's value equals the last step of its test flow.
  Found on the way: the observation carries the plugin's model key ("2pl"), the
  engine its own name ("raschbirnbaum"); without the catalogue's mapping the
  value came out empty, silently.
- Dropped / locked scales per step: N/A on every step, as the engine records
  them at the end only — now with their numbers on the last step, where the
  engine's values are known.

---

## [0.7.22] — 2026-10-02 — #111: a failed report no longer hides the failure

"A secondary reporting error no longer hides the original attempt failure"
(#111): with the parameters in the body, the 414 is gone — but a report can
still fail for other reasons, the network for one. The report was sent in a
`finally` block, and an exception thrown there replaces the one it was
reporting: the worker's log said only that the report failed. Now the report's
failure is caught: the worker logs the attempt's own outcome first and the
report's failure after it, keeps both beside the artefacts as
`report-failed.json`, and the error it raises names both. The lease then
expires, and the retry is recorded with its reason (0.7.19).

---

## [0.7.21] — 2026-10-02 — #111: reports in the body, never cut silently

### Every web service parameter in the body — HTTP 414 gone, the token out of URLs
The worker POSTed to `webservice/rest/server.php` but put every parameter into
the query string: the token, the function and the failure report with its
diagnosis. A large diagnosis made the request line too long; the web server
answered 414, and the report of a failure failed in turn — the original failure
never reached Moodle. The token, meanwhile, stood in every access log line.
Everything now goes in the body as `application/x-www-form-urlencoded` — Moodle's
REST server reads token, function and parameters from POST (checked against the
real endpoint); the URL is the same for every call.

### Never cut silently
The diagnosis used to be cut at 60,000 bytes in the middle of its JSON — leaving
text that is not JSON, which the server then dropped entirely — and the message
at 2,000 characters without a word. Now: the message is cut at 4,000 characters
with a marker saying how much was cut; the diagnosis is cut by its structure —
long strings shortened, the oldest browser events dropped — stays valid JSON,
says in `truncated` how large it was, and the full one is written beside the
artefacts as `diagnosis-full.json`, its path sent along. The server keeps the
`truncated` entry. Limits documented in `worker/README.md`.

### The token not on a command line
Moodle's launcher already passes it in the environment; the CI workflow passed
it as `--token=…`, visible in every process listing, and the worker's usage
text recommended that. Both use `CATQUIZLAB_WORKER_TOKEN` now.

### Tests
Worker: the request carries everything in its body and its URL nothing; values
escaped; a 400 KB diagnosis cut to the limit, valid JSON, newest events kept; a
long message cut visibly; against a server with Apache's request-line limit the
old way gets 414 and the new one arrives whole. Moodle: a failure report with a
large diagnosis is stored whole, with its failure message and the path of the
full diagnosis.

### #105 — a test for the plot that is not drawn
The local-deviation plot is suppressed when the true deviation does not vary; no
test said so. `local_deviation_variation_test`: without variation the note and
no plot, with variation the plot with y = x.

---

## [0.7.20] — 2026-10-02 — #90: from a worker into its log

"An error link from a run, a sitting or a worker opens the Logs tab with its
filter" (#90, criterion 26): runs and sittings had one, workers had none. Every
worker in the progress view now links to the log filtered to it — the last
criterion of #90 found missing while checking them against the code.

---

## [0.7.19] — 2026-10-02 — #90: every status change, every retry decision

### Every change of a run's status is recorded — from, to, why
A run's status was written in more than a dozen places — `set_field`,
`update_record`, one SQL update — and only some of them recorded it. There is
one way now: `run_lifecycle::set_status()`, `update_run()` for a record that
carries other fields too, and `set_status_if()` for the conditional
ready → running of the first claim, which stays atomic and records only the call
that made the change. Each records `status_changed` with from, to and why
(`cancelled_by_user`, `failed: <reason>`, `circuit_breaker_tripped`,
`first_sitting_claimed`, …), which the Logs tab shows in its chronology. A test
guards the source: a run's status written anywhere else fails it.

### Every retry decision is recorded
A failed execution was recorded; what was decided about it was not — and a
sitting whose lease expired or was released left no trace at all. The decision
is recorded where it is made: requeued, with the reason, the retry delay and
when, or given up after its tries (`abandoned`, shown as an error in the
Logs tab, and kept apart from `failed` so that failures are not counted twice).

---

## [0.7.18] — 2026-10-02 — The classical test plays every item (#104)

The classical test plays every item of the chosen scale; only its evaluation is
by IRT — ability and standard error, not points. It has no number of questions.
Since 0.7.3 it could be given its own maximum, and a swept question budget
reached it: both were wrong. Now:

- the catalogue: `classic` uses no question budget;
- the engine always gets "every item" (`maxquestions = -1`), whatever budget is
  named for it — shared, swept, per strategy, per cell;
- the form: its question fields — in the per-strategy row and in the cell
  budgets — are disabled and say "all items"; the shared question budget is
  disabled when the classical test is the only strategy in play; values sent
  for it anyway are not taken;
- the manifest and the run's parameter table say "all items of the scale", the
  stop rules "every item of the scale (classical test)";
- a definition sweeping the question budget over the classical test is warned
  that its cells are alike.

Found on the way: a first minimum of 0 for the classical test made every one of
its sweep cells invalid ("must be a positive integer"); it is 1 — with no
maximum the engine plays every item either way. Tests that held the old
behaviour were changed to the right one; two tests that read the engine's
strategy catalogue now reset the database, since the catalogue records the
engine's fingerprint in the plugin's config on its first read.

---

## [0.7.17] — 2026-10-01 — #100 and #102, found while ticking

### #100 — a navigation after the login is no longer swallowed
"Navigation timeouts are not swallowed wholesale" (#100, criterion 4): the
login still caught the navigation after submitting with `.catch(() => {})` — the
one place left in the worker. Click and navigation are now settled together as
everywhere else; a navigation that does not come is recorded
(`navigation-failed`) and named in the error should the login fail.

### #90 — exceptions with their root cause; form submissions recorded
`debug_trace::exception()` existed but was called nowhere. It now records the
whole chain — the outer exception and the innermost cause — and for Moodle's
own exceptions the errorcode and debug information. It is called where an
exception is turned into a state: a provisioning stage that throws, an
aggregation that fails, and the oracle's question lookup, which fell back to 0
without a trace. Saving the experiment form, the import form and the settings
was not recorded — only actions with an `action` parameter were; every
submission now is, with what was entered, the session key, passwords and
tokens redacted.

Not yet: "every status change is recorded" (#90, criterion 18). A run's status
is written in more than a dozen places, and only some of them record it; that
needs one place all of them go through, and comes next.

### #102 — the export says how the true abilities were drawn
"Manifest and export contain the distribution and the effective scale bounds"
(#102, criterion 8): the manifest did, the export did not. Every sitting row now
carries its run's `abilitydistribution`, `abilitymean`, `abilitysd`,
`abilitymin`, `abilitymax` — so that a CSV without metadata says it — appended
after the existing columns, none of which moves. The JSON metadata carries each
run's full ability block as in its manifest, with the engine's scale range.

---

## [0.7.16] — 2026-09-30 — #96 completed, #97 test, #99 JSON measured

Found while checking the issues' criteria against the code, before ticking them.

### #96 — budgets per concrete cell, editable in the preview
The effective CAT parameters could be set per strategy, not per cell of a sweep,
and the run preview could not be edited; it also lacked the model and the SE
bounds. Now:

- "Budgets per cell" in the experiment form: one row per cell of the saved
  experiment's sweep, named by its factors (strategy, model, …), with fields for
  questions min/max, per subscale min/max and SE min/max. Empty follows the
  strategy's and the shared budgets, shown as placeholders; a value applies to
  that cell alone — over its strategy's budget, and over the classical test's
  "unlimited". "n/a" where the cell's strategy does not use a parameter.
- The preview lists every cell with its factors, strategy, model, question and
  subscale budgets and SE bounds, marking a cell's own budget.
- Validated: numbers, "unlimited" for a maximum, no minimum above its maximum.
- Reproduction moved from the page into `run_lifecycle::reproduce()`, and tested:
  a reproduction is provisioned with exactly its original's effective
  parameters, however the experiment was changed afterwards.

### #97 — a historic strategy refused by name, tested
The code refused a definition naming a strategy the engine no longer plays; no
test said so. `test_a_historic_strategy_is_refused_by_name`: as the strategy and
as a sweep level, with the strategy's name in the error.

### CI: the interface end-to-end test, red since 0.7.2
`experiment.spec.js` filled the subscale budget fields, which #101 switched off
when no strategy in play counts by subscale — the test's strategy, "fastest",
does not. It waited 60 s on a disabled field. The workflow runs only when
started by hand, so this surfaced only now. The test now checks what #101
intends — subscale fields disabled and marked not applicable, SE fields enabled —
and fills the SE bounds. Run locally against real pages from the form to the
results: passed (11.6 min, no failed execution). The plot checks of #105 passed
in CI already.

### Worker: a transient "Invalid login" is retried once
A sitting's first execution failed with "Invalid login" while its password was
correct — verified against the account — and the same credentials succeeded on
the retried execution minutes later. Moodle logs reason 3 (AUTH_LOGIN_FAILED),
which it gives for a wrong password and for a login token the session no longer
holds; the second is transient. The worker now:

- retries the login once with a freshly loaded login page (a fresh token); a
  second refusal is reported as before, so a wrong password is not hidden;
- sets the username and password fields instead of typing into them — typing
  appends to a value the page put there (Moodle refills the username after a
  failure) and follows the focus, which the page's own script may move;
- records the retry as a browser event (`login-retried`).

Tested against a login page that refuses once, and one that refuses always.

### Load test: every failed execution by reason
The CI load test of #100 passed — 264 of 300 sittings collected in 30 min, 305
executions — with 37 failed executions, none of them navigation or transport.
What they were, it did not say: it only counted navigation failures. It now
lists every failed execution by reason code, with examples.

### #99 — JSON export measured
Attempt and subscale level as JSON in the scale benchmark, checked to be one valid
document with every row: 1.2 MB at 50,000 sittings for both.

---

## [0.7.15] — 2026-09-30 — #99 for everything added since: memory and time at 50,000 sittings

The scale benchmark (#99) covered the overview, raw data and exports; the paths
added since 0.7.7 had never been measured. Added to it: the export tab, the step
export, the global tab and the test-flow tab. Two of them failed.

### The global tab held every sitting — 230 MB for 50,000
One pass now, as the overview: figures (bias, RMSE, correlation, cell table) from
every sitting, streamed; the two ability plots from a random sample of at most
2,000 tests, said beneath them; values outside the scale range counted in the
same pass. Item exposure is counted as the sittings pass instead of holding them
and a copy of every item list. Same numbers — the same pairs, the same function.

### The test-flow tab held every sitting — 152 MB for 50,000
One pass: feasibility as counts, the first 300 sittings for the pickers, the
chosen and the first sitting, twin families as sitting ids. The comparison fetches
the members of the chosen family — or the tests picked — as themselves
(`results_query::observations_of()`, restricted in SQL), not by reading all.

### TI@n: the same values, at less than half the cost
`engine_information::step()` computes TI@n and the remaining potential from one
pass over the pool per step — each item's own model and `fisher_info()`, sorted
descending, summed — instead of two engine calls, a copy of the pool and a linear
search per played item. Identical to `catscale::get_testpotential()` (800
comparisons, largest difference 0), 2.4 times faster. The items played are
carried from step to step, not rebuilt at each: that was quadratic in the test
length.

### What a step export with TI@n would take, said before it starts
TI@n means every pool item's information at every step: for 50,000 tests with a
pool of 500 items about nine minutes. The export tab estimates it from the
selection — steps × pool size × the measured cost per item — and above one minute
offers the step export without TI@n by default and with TI@n explicitly, with
the estimate; above the download's time limit it does not offer it and says to
narrow the selection, rather than ending in half a file.

### Measured, 50,000 sittings (35 items, 12 subscales each)

    overview          12.1 MB  10.7 s
    raw data           2.0 MB   2.0 s
    subscale csv       1.2 MB  13.2 s
    export tab         1.8 MB   3.4 s     new
    step csv           1.3 MB  19.7 s     new
    global tab        13.3 MB   8.0 s     was 230 MB
    test flow tab      2.0 MB   8.9 s     was 152 MB
    csv download       1.2 MB   0.7 s

The benchmark prints these per step now, not only whether they stay below the
bound.

---

## [0.7.14] — 2026-09-30 — The optional parts of #102, #105, #108, #109

### #102 — local deviations set by the experiment
"Category SD" and "Subscale SD": empty follows the stratum and the severity, a
number sets it outright. The severity factors for mild, medium and strong are
editable (0.5 / 1 / 2 by default). The manifest records the SDs in force, whether
set or derived. Measured: an explicit category SD of 0.8 is drawn as 0.8 ± 0.03
over 2000 people.

### #105 §5 — values outside the scale range, said in the plot
Beneath estimated-against-true: how many tests have a true ability outside the
scale range of their own run — each run with its own range.

### #105 §6 — a robust range
"Robust range (1st–99th percentile)" in every plot's axis settings. Points outside
the displayed range — robust or set by hand — are not drawn at the edge, where
they would read as values there; they are counted beneath the plot ("2 of 202
points lie outside the displayed range"). Recorded in the metadata.

### #105 §10 — Playwright
`tests/playwright/plots.spec.js`, on data from `cli/seed_results.php`: symmetric
axes with 0 as the middle tick, the same ticks on x and y, integers or halves,
the identity line at 45° measured on the drawing, an integer step axis, all five
exports, small multiples on the same axes. Passed locally against real pages;
seeded and run by the interface workflow, which stays manual.

### #108 — PNG and PDF, profiles per experiment
PNG: drawn in the browser from the plot's own SVG, at twice the size. PDF: on the
server with Moodle's TCPDF, the drawing as vectors (tested: no embedded image).
The PDF endpoint renders only drawings the plugin made for the user in this
session, kept under a key — never SVG sent by a browser. Axis profiles can be
saved for an experiment ("for this experiment"), for everyone working on it;
built-in profiles stay untouched.

### #109 — small multiples, saved comparisons, local deviations
Small multiples: one plot per test, every one on the axes the overlay of all of
them would have. A comparison — metric, colouring, subscale, layout, axes — can be
saved by name and loaded again. The overview shows the simulated local deviations
(true subscale − true global ability, the quantity the local-deviation plot
compares) with n, mean, SD, min, max, or says that there are none by design.

---

## [0.7.13] — 2026-09-29 — Issue #90, the remaining criteria

### Sittings in the same chronology
The sittings' histories (#98) are a fourth source of the Logs tab, channel
`attempt`: every execution — started, failed with its reason code, collected,
put back — beside worker, task and lifecycle lines, in one order.

### Filter by sitting
A "Sitting" filter. The sitting id used to be filed under `attemptno`, which is
the lifecycle attempt of a run — another thing, now kept apart. The link on the run
page that opens the log filtered to a failed sitting passed the sitting as
`attemptno`; it passes `attemptid` now — an existing test caught that it would
otherwise have found nothing, and a Behat step now follows the link.

### Filter by experiment, for worker and debug lines too
Filtering by an experiment used to drop its worker and debug lines: the debug
log records the experiment, but it was not asked. It is now, directly or through
the run.

### A line as the start or end of the time filter
Click a line; "Use as from" or "Use as to" sets the filter to its time and
applies it. The log stays one block of text: what is copied is the text.

### Live tail without a reload
"Live" polls every three seconds for lines newer than the last one shown — same
filters, same redaction — appends them, and scrolls along while the reader is at
the end.

### Redaction in free text
`sesskey=…` was removed only after `?` or `&`, as in a URL. In a parameter list
or free text it went through; so did JSON fields like `"sesskey":"…"`. Both are
redacted now — and `mysesskey=` is left alone.

### CI: the end-to-end job has never run for these releases
The worker end-to-end job of `worker-e2e.yml` runs only when started by hand
with `run_e2e` — on every push it is skipped. Its steps for #100 (load test),
#101, #102 and #104 were therefore not run in CI, contrary to what the notes of
0.7.2 to 0.7.11 said; they were checked locally against real activities only.
The token used here may not start workflows (HTTP 403): Actions → "Worker CI" →
"Run workflow", branch `development`, with `run_e2e`.

---

## [0.7.12] — 2026-09-29 — TI@n corrected (#106, #109)

### What TI@n is
TI@n is the test information of the n most informative items of the item pool
at the current ability estimate — what n items could at most contribute there.
Since 0.7.8 this plugin showed under that name something else: the information
of the n items actually played. That quantity was computed correctly and agrees
with the engine; its name was wrong.

### Now, from the engine
`engine_information` uses the engine's own methods: the run's item pool through
`model_item_param_list::get()` (the scale and its subscales), and
`catscale::get_testpotential()` — the same method the engine's
test-information filter uses — with the Fisher information of each item's own
model:

- TI@n (global): the n most informative items of the pool at θ̂ₙ.
- Remaining TI (max): the most the items not yet played could still add, up to
  the number still allowed — as the engine's filter computes it.
- Information of the items played: the former "TI@n", correctly named.

Checked on real sittings: TI@n is at or above the information of the items
played on every step (80 of 80 rows); the ratio shows how close the item
selection came to the best possible (80–98 % in the local runs). With a maximum
of 20 items the remaining potential is 0 after item 20.

### Where
The single-test view (columns and head: "Final TI@n"), the comparison (TI@n as a
metric, globally and for a subscale — n being the items of that subscale), and
the step export: `ti_global` is renamed `ti_played`, and `ti_at_n` and
`ti_remaining_max` are added. Anyone reading step exports of 0.7.8–0.7.11:
their `ti_global` is the information of the items played, not TI@n.

---

## [0.7.11] — 2026-09-29 — Issue #108

Every plot exportable as SVG, and axes under the reader's control.

### SVG export — every plot
All eight plots — test length against precision, recovery, error over truth,
a single test, strength, local deviation, item exposure, comparison — and the
people histogram: "Download graphic (SVG)", "Download data (CSV)" and
"Download plot settings (JSON)" beneath each. The SVG is a file of its own
(xmlns set), text as text, points and lines as vectors, nothing rasterised. Its
settings are embedded as `<metadata>`: plot type, data source, filters, and per
axis the mode, range, ticks and tick spacing, the manual ranges and the profile.
File names: `catquizlab-<plot type>-<context>-<YYYYMMDD-HHMMSS>`, e.g.
`catquizlab-recovery-exp12-20260929-163012.svg`.

### Axis control, per plot
"Axis settings and export" beneath each plot: auto scale (the conventions of
#105), manual scale (x/y min and max, tick spacing), or the shared scale for
compared plots — one scale saved once and used by every plot set to it, so plots
of different strategies, runs or experiments share their axes. "Force symmetry
around 0" makes y — and x, unless it counts items — symmetric. Settings of the
other plots on the page are kept when one is changed. On a comparison plot a
manual range applies to both axes at once, keeping y = x the diagonal (tested).

### Axis profiles
Saved per user; the four from the issue built in: "Ability symmetric [-4, 4]",
"Error symmetric [-2, 2]", "Integer test length", "Shared comparison axes".
Built-in profiles cannot be overwritten.

### Found on the way
A manual tick spacing was ignored whenever a manual range was also set: the
range recomputed the ticks afterwards. The spacing is applied last. The
comparison plot of #109 would have shown its downloads twice; it now passes its
richer data to the common export instead.

### Not done
PNG and PDF (optional in the issue); profiles per experiment (optional; per user
is done).

### Release names
From here on counting 0.7.10, 0.7.11 … 0.7.99. The release delivered as 0.8.0
(#109) is listed as 0.7.10.

---

## [0.7.10] — 2026-09-29 — Issue #109 (delivered as "0.8.0"; the release names count on as 0.7.x)

Related tests side by side, and the simulated people behind the numbers.

### Twin families
A twin family is one simulated person — same replication, same index — in
several runs, typically under different strategies. The Test flow tab compares
them: a family (the first with more than one test is chosen by default) or tests
picked one by one, coloured by twin family, strategy, run or replication, with a
legend naming each group once, one plot.

### Metrics, globally or for one subscale
Ability, SE after each step, TI@n, or scales estimated. For a selected subscale:
its estimate after each step, and its SE and information from the items in its
subtree at that estimate — checked against the engine: for a leaf the engine's
scale SE is exactly that from its own items, for a parent from every item below
it (verified on real sittings for a leaf, a category and the root). Where the
check fails, SE and information are withheld. The scale's status is the engine's
at the end of the test, said as such. For a strategy without subscales:
"Not applicable for this strategy/run".

### Axes
The comparison follows the plot conventions of #105; x and y ranges can be set by
hand to put several plots on one scale.

### The simulated people
The overview shows the true global abilities of the selection — each twin family
once — as a histogram with the ability bounds as dashed lines: n, mean, SD, min,
max and the distribution they were drawn from. Read as a stream.

### Export
Comparison and people: the graphic as SVG and the data as CSV — attempt, twin
family, run, strategy, replication, metric, scale, step, value.

### Found on the way
The first version of the Behat step that creates twins changed the wrong line —
in the step the stop-rule scenario uses — which left the twin unset and a
variable undefined there. Both scenarios run together now.

### Not done
Small multiples (optional); saving comparison templates; remaining TI min/max
and per-step scale status, which the engine does not record.

---

## [0.7.9] — 2026-09-29 — Issue #105 §3–9, #106 completed

Plots a reader can use: symmetric logit axes, integer counts, a real 45°
diagonal, and what each plot is based on.

### Axis conventions (§3, §4) — `axis_scale`
Axes used to run from the data's minimum to its maximum plus 5 %, with five
evenly spaced ticks: "−6.65 −2.99 0.66 4.32 7.98" for an ability, "4.55 12.53
20.5 28.48 36.45" for a number of items. Now:

    ability −6.65 … 7.98        −8 −6 −4 −2 0 2 4 6 8
    error −0.8 … 0.6            −1 −0.5 0 0.5 1
    test length 4.55 … 36.45    0 10 20 30 40

Logit quantities symmetric around 0 with 0 as the middle tick, ticks integers
or halves, counts integers only (with a slight reproducible jitter on the test
length axis). Ability axes cover at least the configured ability range (#102).
"Test length (number of items)".

### Comparison plots (§5, AXIS-003)
Estimated against true ability, and estimated against true local deviation: one
symmetric range for both axes and a square plotting area. The area had been
560 × 310, so y = x stood at about 29°; it is 45.0° now (tested).

### Local deviation (§7) — the vertical line explained
Verified against the data: in the conforming stratum the simulated people have
no local deviation by design (category and subscale variation 0), so Δs,true is 0
on every subscale and every point sat on x = 0. The values were read correctly.
The plot is shown only where Δs,true varies; otherwise the page says so and why.
Every point carries a tooltip: person, subscale, true and estimated deviation.

### A single test in detail (§8, and #106's optional plot)
"Step (items administered)" as an integer axis, the estimates joined in order,
the simulated truth as a labelled line, the estimate ± its standard error as a
shaded band where the SE per step is known (#106), and a sentence above the plot
saying what it shows.

### What each plot is based on (§9)
Beneath every plot: experiment, runs, strategy, model, sittings, the simulated
abilities (distribution, μ, σ, range), the filter, and the stop rules in force —
effective item budget and SE rule per strategy.

### #106 completed
A Behat scenario opens a single test with a full engine-shaped trace and checks
the end reason with its code, final SE and test information, the SE and TI@n
columns, the N/A column, and the statement that the computation agrees with
the engine.

### Not done in #105
§6's optional robust range for outliers; §5's optional note on values outside
the engine's range (the validation and the run log carry it since 0.7.7); §10's
Playwright checks.

---

## [0.7.8] — 2026-09-29 — Issue #106

A single test in detail: standard error, test information and why it ended.

### SE and TI@n per step — computed, and checked against the engine
The engine keeps the parameters of every item played and the estimate after
every step, but neither the information nor the standard error per step. Both
follow from those: TI@n = Σ Iᵢ(θ̂ₙ) over the items so far, SE = 1/√TI@n, with
the Fisher information of the logistic models (Rasch, 2PL, 3PL). Checked against
six real sittings from two runs: the computed final information agrees with the
engine's to within 0.0003 %. Every sitting is checked the same way; where the
last step does not agree — a model not computed here, a missing estimate — no
computed value is shown, only "N/A" and the engine's own final numbers.

### The view
A diagnostic head: sitting, digital twin and person, run, strategy, model, items
administered, final ability, final SE, final test information, active scales at
the end, technical retries, and the end reason — "Test finished because …" or
"Test failed because …", with its code — followed by every execution in the
history. The step table adds "SE after this step", "TI@n (global)", "Scales
estimated after this step", and "Dropped / locked after this step" as N/A: the
engine records that only at the end, and the column says so rather than being
left out. The response column was always empty — the score is kept with the
responses, not with the question; it is read from there now.

### End reasons from facts
The engine reports "maximum reached", "time exceeded" — spelt "Time exeeded" —
or "no remaining questions", which covers several ends. They are told apart from
what is known: the classical test → `fixed_form_complete`; final SE at or below
the run's lower SE bound → `target_se_reached`; a subscale strategy that dropped
scales → `subscale_rule_satisfied`; every pool item played → `pool_exhausted`;
otherwise `no_eligible_item_remaining`. `subscale_rule_blocked` is not claimed:
the engine does not record it.

### Export
Attempt level: `endreasoncode`, `endreasonlabel`, `finalti`, `activescalesatend`
(final ability and SE were there). New step level, CSV and JSON: attempt, run,
strategy, step, question, subscale, score, estimate, SE, TI@n, scales estimated
— streamed row by row. The attempt level had two column lists, one per path; the
second drifted at once and the rectangular-export test caught it. One list now.

### Not done
A second line for SE or TI@n in the ability plot (optional in the issue); the
values are in the table and the export. Information of a selected scale
(`ti_scale`) and remaining TI min/max: not recorded by the engine, not computed.

PHPUnit 750 tests, worker 18, Behat 42 scenarios / 354 steps, phpcs and PHPDoc
clean — one run.

---

## [0.7.7] — 2026-09-29 — Issue #102, Issue #105 §1–2, #107 completed, CI without Moodle 5.0

### The finding (#102, #105)
The simulated abilities came from N(μ = 0, σ = 2), unbounded, while every CAT
scale this plugin provisioned was hard-wired to [−3, +3]. Measured with 5000
people: 13.4 % of the global abilities — and 73,590 category and subscale
abilities — lay outside what the engine could estimate. The results' saturation
of estimates at about ±3 is that, not a property of any strategy.

### The distribution is part of the experiment
`ability_distribution`, one place for: the distribution (truncated normal,
normal, uniform), mean (μ), standard deviation (σ), and one ability range used
twice — the simulated abilities are drawn within it, and every provisioned CAT
scale gets it as its minimum and maximum scale value.

- Truncated means drawn again, never clamped: no value lies on a bound.
  Category and subscale abilities stay within the range too.
- σ is the parameter before truncation: a truncated N(0, 2) within ±3 has a
  realised standard deviation of about 1.48.
- A normal distribution may leave the range. Validation names the expected share
  before anything is generated ("About 13.4 % … outside [−3, 3]"), and the run's
  log records the actual count as a warning.
- New experiments start with truncated normal, μ = 0, σ = 1, within [−3, 3].
  Definitions saved before keep what they did — normal, μ = 0, σ = 2, ±3 — so
  their results stay reproducible, now recorded explicitly and warned about. The
  first person of such a definition is drawn exactly as before (tested).

### Visible and recorded
The experiment form has the fields, named "Mean (μ)" and "Standard deviation
(σ)" — never "N(0, 2)". The manifest records distribution, mean, standard
deviation, both bounds, the engine scale range and the expected share outside.
The results name the distribution of the selected runs beside the stop rules.

### End to end
`provisioning_check` reads the root scale's range back from
`local_catquiz_catscales`. `smoke.php --case=102` provisions a truncated
N(0, 1.5) within [−4, 4]; the engine's root scale is [−4, 4]. A step of the
worker end-to-end workflow.

### #107 completed
The ZIP download is built through one method that requires the debug
capability. Tested both ways: a manager with debugging prohibited gets an
exception from the method, and no download button on the run page.

### CI
Moodle 5.0 is out of the matrix: out of support upstream. It was the only job
running the plugin without an engine; that condition is no longer covered by CI.

---

## [0.7.6] — 2026-09-29 — CI: the plugin without an engine

The CI's Moodle 5.0 jobs, which since 0.7.5 run without an engine (the 1.3 set
requires Moodle 5.1), were red: ten PHPUnit tests and five Behat scenarios. The
Moodle 5.2 jobs against local_catquiz 1.3.0 were green.

### A regression of #103, found by it
Since 0.7.1 the strategy catalogue asks the engine what it can play. Without an
engine the answer was "nothing": the experiment editor offered no strategy at
all, every historic strategy was labelled "not available", and an installation
without the engine — which the plugin explicitly supports — could not define an
experiment. Without an engine there is nobody to ask, so the catalogue now falls
back to the reference set: strategies 1, 3, 4, 5, 7, 8 with the names both
local_catquiz 1.2.1 and 1.3.0 give them. With an engine, the engine answers, as
before.

### Readiness: the definition before the engine
Without an engine the readiness check answered "fine" before it had looked at
the run's definition. A missing definition is a verdict with or without an
engine; it is checked first now.

### Tests that need an engine say so
Five tests created an adaptive quiz through mod_adaptivequiz's generator, one
read an engine table, one expected the setup to switch the pipeline on — none of
which exists or applies without an engine. They skip there, by name.

### Reproduced before delivery
The 5.0 condition locally: engine, mod_adaptivequiz, its catmodel and
wunderbyte_table set aside, PHPUnit and Behat initialised and run without them,
then restored.

    without engine   PHPUnit 741 tests (40 skipped), Behat 39 / 324 — green
    with engine      PHPUnit 741 tests, Behat 39 / 324 — green

---

## [0.7.5] — 2026-09-28 — Issue #107

Debug artefacts: why every execution ended, kept in moodledata, downloadable.

### Normalised reason codes
`reason_catalog`: one code per kind of end, for failures and for the ends a test
is designed to reach — `target_se_reached`, `max_items_reached`,
`pool_exhausted`, `execution_context_destroyed`, `navigation_error`,
`fetch_failed`, `http_error`, `login_failed`, `engine_exception`,
`worker_timeout`, `circuit_breaker_pause`, `manual_stop`. Each execution in the
history carries its code: a failure when it is reported, a finished sitting once
the collector knows its stop reason. The run page filters by code, with how
often each occurs, and shows it on every history line. Classified from the real
reports of the live installation; a test holds them.

### In moodledata
Beside the worker's screenshots, DOM and events, every failed execution gets a
`reason.json`: sitting, run, strategy, model, variant, stratum, reason code and
label, the raw message, the correlation id and a lifecycle log excerpt. Every
execution — failed or finished — adds a line to its run's `reasons.jsonl`.

### As a ZIP
"Download debug ZIP" for one sitting, a whole run, or a run's failed sittings,
for the debug capability only:

    manifest.json
    attempt-<id>/attempt.json     metadata and history
    attempt-<id>/logs.json        history and run log excerpt
    attempt-<id>/screenshots/     execution-<n>-screenshot-previous.jpg, -last.jpg
    attempt-<id>/html/            execution-<n>-dom.html
    attempt-<id>/network/         execution-<n>-events.json, -error.json, -reason.json

The run page lists which artefacts exist per try and when they were written.

### Redaction
Every text in a download passes through redaction; session keys are removed from
HTML as well — Moodle embeds the sesskey in `M.cfg`, in hidden form fields and in
logout links — and the worker already writes the page snapshot that way. HTML
snapshots can be left out of downloads by a setting.

### Retention
A setting, 14 days by default, 0 to keep; the pipeline tick removes older
executions. A second setting captures successful executions too, for debugging.

### CI: the engine set follows the Moodle release
The PHPUnit and Behat jobs fetched the engine from `ALiSe-v-1.2.0-legacy` for
every Moodle release. On 5.0 and 5.2 they therefore ran local_catquiz 1.2.1 and
its host activity — the set built for Moodle 4.5, never deployed on 5.x. The
failure of 0.7.3's test on 5.x was that mix, not the plugin.

`.github/scripts/fetch-engine.sh` now picks the set by release:

    Moodle 4.5   local_catquiz 1.2.1   ALiSe-v-1.2.0-legacy (all three)
    Moodle 5.0   none — the 1.3 set requires Moodle 5.1; the plugin is tested stand-alone
    Moodle 5.2   local_catquiz 1.3.0   migration-zu-moodle-5.x; mod_adaptivequiz and catmodel v-3.0

Run for all three releases against the real repositories. The release table in
the script also had Moodle 5.1's version (2025100600) under 5.2; corrected.

The 5.2 job now tests this plugin against local_catquiz 1.3 for the first time.
A failure there is a real finding about 1.3 — the CI could not show one before.

PHPUnit 741 tests / 4098 assertions, worker 18 tests, Behat 39 scenarios / 324
steps, phpcs and PHPDoc clean — one run.

---

## [0.7.4] — 2026-09-28 — Issue #100, Issue #107 (capture), CI fix

The worker no longer races the page it is driving.

### The race (#100)
The worker clicked "submit" and only then started waiting for the navigation
the click caused. Moodle sometimes answers a submission with an intermediate
page that forwards on its own: the worker's wait ended on that page, and the
answer loop — "while a question is visible" — took it for the end of the test.
That is the reported "did not reach the finish page"; reading the page while
the second navigation replaced it is "Execution context was destroyed".

Reproduced in `worker/test/navigation.test.js` with a server that imitates an
attempt, random delays of 0–400 ms and an intermediate forwarding page on every
other submission. Three runs:

    old pattern (until 0.7.3)   1 of 40 questions answered, finish page not reached
    new pattern                 40 of 40, finish page reached

### The fix — `worker/navigation.js`
- `clickAndSettle()`: the wait for the navigation is registered before the
  click, then exactly one expected state is awaited — a question, the finish
  page or a Moodle error page. The document clicked on is marked, and only a
  state on a new document counts: a question read on the old one is the
  question just answered.
- `withContextRetry()`: a lost execution context during an expected navigation
  is retried once; anything else, or the same error twice, is reported.
- Navigation timeouts are no longer swallowed: the outcome is recorded and
  reported when no expected state follows.
- The answer loop follows the state each click leads to.
- `fetch failed` now says which web service, where (without the token), HTTP
  status, network error code (ECONNRESET, ETIMEDOUT, …), cause, duration,
  worker and sitting.
- Browser events — navigations, console errors, page errors, failed requests,
  lost contexts — and the last response statuses go with every report into the
  sitting's history, and show on the run page.

### Artefacts of a failed execution (#107, capture)
On a technical failure the worker writes to moodledata, under
`local_catquizlab/artefacts/experiment-…/run-…/attempt-…/execution-…/`: the
screenshot before the failure and the one at it, the DOM, the events and
response statuses, and the error with URL, title and stack. The path goes into
the history. Tried in earnest: a single "Invalid login" during a local run was
placed in seconds from its screenshot and DOM.

`job_claim` now returns the experiment and the execution number the path needs.
Its return description had first lacked them, and Moodle removes undescribed
fields; the test called `execute()` directly and missed it. It goes through the
web service's return cleaning now.

### CI: PHPUnit on Moodle 5.0 and 5.2
A test of 0.7.3 created an adaptive quiz through `mod_adaptivequiz`'s generator,
which needs a question category Moodle 5.x no longer provides that way. The test
only needs a course module and the engine's record: it writes those directly.

### Tests
Worker: 17 tests, among them the navigation race against a real browser and the
artefacts written. Local end to end with the new worker: fastest 3 and allsubs 4
sittings, each at least 20 questions, no failure. The load test — 300 sittings,
four workers, every execution counted — is a step of the worker end-to-end
workflow and runs in CI.

### Still open in #107
The correlation id in the artefact metadata, the ZIP download in the interface,
configurable retention and cleanup, and a switch in the interface for capturing
successful executions too (`--capture=all` exists as a worker option).

---

## [0.7.3] — 2026-09-28 — Issue #104, with the rest of #101

Effective parameters reach the created activity, provably — and the classical
test has no artificial ceiling.

### The classical test plays every item (#104, criterion 1)
A shared maximum of 35 in a sweep over the classical test and adaptive
strategies turned the fixed form into a 35-item test, and the comparison into
one of lengths. The classical test's maximum is now unlimited by default; a
maximum given to it in its own budgets still applies. Where the global budget is
itself a swept factor, it is the variable under study and applies to the
classical test too — otherwise its levels would be identical cells (two existing
tests caught that first version of the rule).

### Postcondition: the engine holds what the run defines (criteria 4, 5)
After the test stage creates — or reuses — the activity, `provisioning_check`
reads the engine's record back from `local_catquiz_tests` and compares it field
by field with the run's definition. A difference fails the stage with the field,
the expected and the found value:

    stage:test (engine-settings-differ: Engine setting maxquestions:
    expected 80, found 35.)

### Visible per run (criteria 3, 8)
The run page shows the run's parameters twice — as defined, and as the CAT
engine holds them — with "n/a" where the strategy does not use one, and says
whether the two agree. The results list the stop rules in force per strategy,
with how many runs each covers.

### An experiment with runs is read-only, visibly (criteria 6, 7)
The form was editable, and saving was refused only afterwards — the situation
the issue describes. It is frozen now, with a notice that the settings document
what the runs did and that changing them would not change the runs, and a
"Duplicate and change settings" button that opens an editable copy.

The browser test found that the button, first placed inside the notice, was
never shown: a notification's text is cleaned, and cleaning removes forms. It
sits under the notice.

### End to end (criterion 9)
`smoke.php --case=104 --provisioning-only`: a sweep over classic, allsubs and
relsubs with a shared maximum of 35 and 80 and 40 given to the latter, prepared
into real activities and read back:

    allsubs  engine maxquestions 80   (expected 80)
    classic  engine maxquestions -1   (expected -1)
    relsubs  engine maxquestions 40   (expected 40)

Run as a step of the worker end-to-end workflow.

### #101, criterion 8 in the browser
A Behat scenario with collected sittings opens the results and checks, line by
line per strategy, which stop rules are listed. Each line carries its
strategy's key for that.

### Tooling
The test runner's lock was held by PostgreSQL, which inherited its file
descriptor when started by the runner; every later run was refused. Services
are started with the descriptor closed.

PHPUnit 727 tests / 4029 assertions, Behat 38 scenarios / 311 steps, phpcs and
PHPDoc clean — one run.

---

## [0.7.2] — 2026-09-28 — Issue #101

Parameters apply only where the engine uses them.

A budget a strategy never reads is not a harmless extra: stored, it reads as a
design decision; provisioned, it can become a limit the engine applies after
all; reported, it describes a stop rule that did not exist.
`strategy_parameters` is now the one place that decides, from
`strategy_catalog::CAPABILITIES`, what is stored, what the engine receives, and
what a run and its results report.

### Capability matrix
Accessors named as in the issue: `uses_global_min`, `uses_global_max`,
`uses_subscale_min`, `uses_subscale_max`, `uses_standard_error`,
`supports_pilot_items`, `uses_first_question_policy`, `fixed_form`.

### Stored
A saved definition drops what none of its strategies uses; each run's own
definition holds exactly what its strategy uses, with per-strategy budgets
applied and then removed. For a sweep over fastest, classic and allsubs:

    allsubs  subscale and SE kept
    fastest  no subscale budget; its SE target kept
    classic  neither

### Sent to the engine
Neutral stand-ins where a strategy does not use a parameter: 0 / −1 per
subscale, SE 0.00 / 1.00 for the classical test (whose strategy replaces the
SE filter with a no-op; the engine's form requires numbers there). The run's
manifest records each as `N/A (neutralised)`.

### Shown
In the form, fields a chosen strategy does not use are switched off and say so:
"Not applicable: none of the chosen strategies works with subscales" — for
subscale budgets, standard-error bounds and pilot questions, following the
selection as it changes. The budget preview shows "n/a" instead of an empty cell.
The results show, per strategy, only the stop rules in force.

### Read back from the engine
`provisioning_check` reads a run's test from `local_catquiz_tests` and compares
it field by field with what the run defines. `cli/smoke.php` runs it after
preparing and fails on any difference; `--provisioning-only` stops there.
Checked locally against real activities for all six strategies: all match.
The CI's worker end-to-end job plays all six with the same check before each.

### Found on the way
- An early `return` in the new SE validation skipped every check after it for
  the classical test — a definition with a minimum above its maximum passed.
- The budget preview lost its "own budget" badge once runs stopped carrying
  their per-strategy block.
- The stop rules would have looked for the run's definition at the manifest's
  top level instead of `config.definition`, and shown nothing.

### Tests
`strategy_parameters_test` (matrix accessors, what a run stores, neutral engine
values, manifest markers, stop rules in force, a classical test without SE
bounds); a Behat scenario for the "not applicable" notes. Four existing tests
pinned the old behaviour — a classical test with a subscale budget, "fastest"
sending per-subscale limits — and now pin the new one.

PHPUnit 725 tests / 4015 assertions, Behat 36 scenarios / 286 steps, phpcs and
PHPDoc clean — one run.

---

## [0.7.1] — 2026-09-28 — Issue #103

The strategy catalogue comes from the engine: no phantom strategies, no names of
our own in their place.

### What the engine says a strategy is called
`strategy_catalog::label()` returns the engine's `get_description()`: "CAT",
"Infer all subscales", "Infer lowest skill gap", "Infer greatest strength",
"Classical test", "Infer relevant subscales". The names this plugin used —
"Estimate global ability (MFI)", "Fixed-form baseline" and so on — were a second,
independent source; they remain only as `alias()`, marked as such.

### A stale cache cannot bring a strategy back
The engine caches its strategy list and keeps it until its own invalidation
event fires. The catalogue now:
- computes a fingerprint from the engine version and its strategy classes, and
  purges the engine's cache when it differs from the one stored;
- drops any cached object whose class the engine no longer has, even where the
  fingerprint matches;
- checks each class's `ACTIVE` flag itself (see the engine finding below).

### Readiness compares the two catalogues
A new step lists the engine's release and version and every strategy with id,
class, engine name, key and CatQuizLab alias, and turns red when the engine plays
a strategy this plugin has no key for, or when the form would offer one the
engine does not play. It compares against what the form actually offers — the
place where "balanced" and "pilot" had survived.

### Historic definitions
A strategy the engine no longer plays is shown as its alias with "not available
in the installed engine", not renamed and not hidden.

### Pilot questions, separately
An option of their own — include, and a share of 0–100 % — provisioned as
`catquiz_includepilotquestions` / `catquiz_pilotratio`. For the classical test,
which cannot include them, they are switched off and the run records
"N/A (neutralised)".

### Capability matrix
`strategy_catalog::CAPABILITIES`: global min/max, subscale min/max, standard
error, pilot questions, first-question policy, fixed form — per strategy, read
from the engine's own form code. A test compares it against
`local_catquiz/classes/teststrategy/info.php`, so it cannot drift unnoticed.
This is the basis for #101.

### Finding in the engine
`info::return_available_strategies()` caches under the key `all` whatever
`$onlyactive` was when the list was built. A first call with `false` puts
inactive strategies into the cache, and every later call with `true` returns
them. Handled here by checking `ACTIVE`; in the engine the key should include
`$onlyactive`.

### Tests
`strategy_engine_catalog_test`: a stale cache with a changed fingerprint and a
poisoned cache with a matching one; readiness turning red on an unknown engine
strategy; names from the engine; the matrix against the engine source; pilot
questions provisioned, neutralised and validated. Label assertions elsewhere read
the expected name from the catalogue rather than hard-coding it.

PHPUnit 719 tests / 3978 assertions, Behat 35 scenarios / 270 steps, phpcs and
PHPDoc clean — one run, freshly built environment (Moodle 4.5.14+, local_catquiz
aede4c2 / 2026092616).

---

## [0.7.0] — 2026-09-28

The experiment form, checked in a browser this time.

### Two phantom strategies in the sweep
0.6.94 filtered `strategy_catalog::menu()` down to what the engine can play.
The form does not use that function: it builds both selects — the strategy and
"Vary strategy" — with its own `experiment_form::strategy_menu()`, which still
listed all eight. "balanced" and "pilot" stayed on offer in the sweep, came
preselected, and validation then refused them against the main strategy —
a form that offered a choice and rejected it on submit. Both selects offer only
what the engine can play now.

### A subscale budget demanded of a strategy without subscales
"fastest" with 0 per subscale was refused: "budgets.subscale.minitems must be a
positive integer" — for a number that strategy never reads. Subscale budgets are
required only where a strategy in play uses subscales; for one that does not, an
empty maximum reaches the engine as -1, no ceiling per subscale, rather than 0.

### Per-strategy budgets, labelled and live
Each row now says what its fields are — "Questions per sitting [from] – [to] ·
per subscale [from] – [to]" — instead of four boxes and an order given in a
paragraph above. Empty fields show in grey what they inherit from the shared
budgets. A row is active only while its strategy is chosen above or in the
sweep; subscale fields only for strategies that use subscales. All of it follows
the selection as it changes, and the server enforces the same rule.

### Browser tests for exactly this
Three Behat scenarios: both selects without "balanced" and "pilot"; "fastest"
saved with the subscale fields switched off; rows and subscale fields switching
with the selection. Writing them found that a check on a collapsed section's
options passes for nothing — hidden options have no text — so the sections are
opened first and options are checked by value as well as by text.

PHPUnit 714 tests / 3934 assertions; Behat: the full run green except the two
test-wording steps fixed since, the experiment feature (29 scenarios / 235
steps) green after them; phpcs and PHPDoc clean.

---

## [0.6.99] — 2026-09-27

#98 finished: the interface test, and what it found.

### The interface test (criterion 11, Playwright)
`cli/seed_failed_attempt.php` creates a run with one sitting that failed the way
the live installation's did; `tests/playwright/recovery.spec.js` opens it in the
real interface, checks the diagnosis field by field, retries every incomplete
sitting, and checks the history afterwards. The UI end-to-end workflow seeds
the run before Playwright starts, so the test runs on every CI push.

### What it found
- **A session key on the run page and in the database.** The worker reports the
  URL of the page it was on, and some carry `sesskey`. 0.6.98 stripped it from
  the history; the sitting's own last error, shown in the table, still had it.
  `attempt_history::redact()` now removes session keys and tokens when an
  error is stored, when a history entry is written, and when either is shown.
- **A retried sitting vanished from its own diagnosis.** The "needed attention"
  filter read the fields a retry clears — status, tries, last error — so the
  moment a sitting was put back, the page that exists to show its history no
  longer listed it. It reads the history now: ever failed, or ever put back.

### On catquiz 1.2.1 aede4c2
0.6.97 reported that `progress::save()` could not find its CAT attempt because
the attempts are stored as `adaptivequiz` and looked up as `mod_adaptivequiz`.
The current branch resolves both names (`catquiz::component_names()`); that
report is settled upstream.

PHPUnit 714 tests / 3934 assertions, Behat 32 scenarios / 235 steps, Playwright
recovery test passing locally, phpcs and PHPDoc clean.

---

## [0.6.98] — 2026-09-27

#98: a failed sitting, diagnosed, retried and completed.

### Structured diagnosis (criterion 3)
Every recorded execution now carries its failure taken apart — phase, answers
given, question slot, page, error, Moodle error code, exception, file and line —
plus the worker and the correlation id of the request it was reported in. Tried
on the real reports from the live installation:

    {"phase":"answering","answers":1,"slot":2,"page":"attempt.php",
     "error":"Fehler: Division by zero","exception":"DivisionByZeroError",
     "file":"local/catquiz/classes/local/model/model_raschmodel.php","line":734}

Two things the parsing found about the reports themselves: the worker sends the
text of Moodle's "more information about this error" link as `errorcode` — it
is discarded, and a real code in brackets is taken instead — and one form of the
report carries the page URL **with its session key**, which is now stripped
before anything is stored.

The worker id comes from the sitting's lease, read before the lease is cleared:
`job_complete` has no worker parameter, and the history had it empty.

### Every incomplete sitting at once (criteria 6, 7, 9)
"Try every incomplete test sitting of this run again": failed ones and ones
stuck on an expired lease go back, ones waiting out a retry delay are brought
forward. Collected sittings are not touched — a test compares them before and
after. A sitting that has been put back three times and failed the same way each
time is left alone and counted: the failure is deterministic, and a bulk action
must not loop on it. It can still be retried on its own.

### Complete is one rule (criterion 8)
`run_lifecycle::is_complete()`: every planned sitting collected, none failed,
none open. The finished card uses it.

### Log links (criterion 10)
Each entry of a sitting's history links to the log by its correlation id.

### Found by the scenario test
A requeued sitting in a run whose last sitting had just ended **waited for
ever**. The run goes to AGGREGATING at that moment, every requeue reopened it
only from FINISHED or FAILED, and an aggregating run hands out nothing. All
requeues now go through `reopen_for_work()`, which covers all three.

### The scenario (criterion 11, PHPUnit)
Three sittings through the real web services: two finish, one fails with the
live installation's report; the diagnosis is checked field by field; every
incomplete sitting is retried with the collected ones unchanged; the retry
finishes; the run is complete; the history still holds the failure, the retry
and the success. A second test runs four failure cycles and asserts the fourth
is refused.

PHPUnit 714 tests / 3934 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.97] — 2026-09-27

The engine's longest progress retention — and why it does not help yet.

### Correction to 0.6.93
0.6.93 said catquiz 1.2.1 empties `debug_info` and deletes the progress row
when an attempt ends. Both are defaults, not the engine's design:
`store_debug_info` is off unless switched on, and `progressretention` is
`minimal` (issue #56, data minimisation). The `trace` level exists precisely so
an ability path can be rebuilt without `store_debug_info`.

### What this release does
- **The setup sets the engine to `trace` with unlimited retention** (0 days).
  Site-wide, because the engine asks the site level when it records —
  `set_ability()` calls `should_trace()` without a test level — and a test's own
  level is capped by the site's. It is a step of its own in the preparation
  checklist, so an installation that discards the path does not report ready.
- **Every provisioned test asks for `trace`** in its own settings too.
- **The collector reads the engine's `abilitytrace` first**: every scale's
  estimate after every answer, turned into the same step → abilities shape the
  debug_info path had. It had been read from the progress row and thrown away,
  because it was not in the list of keys kept.
- **The collector looks the progress row up by the CAT attempt**
  (`local_catquiz_attempts.id`), which is what `local_catquiz_progress.attemptid`
  holds in 1.2.1, and no longer by the activity's attempt id.

### Found on the way: the engine does not persist progress at all
Measured with `trace` set and a sitting played to the end: no progress row, no
trace. The reason is not retention. The CAT attempts are stored with
`component = 'adaptivequiz'`; `progress::save()` resolves its CAT attempt with
`get_cat_attempt_id($attemptid, 'mod_adaptivequiz')`, finds none, keeps
`catattemptid` null, and therefore only ever caches the progress — the database
branch is never reached. The one progress row on the test installation has
`attemptid = 0`.

This is in `local_catquiz`, not here, and is reported rather than patched. Until
it is fixed, the collector falls back to the attempt summary
(`graphicalsummary_data`), which is complete for steps and gives each step the
ability of the question's own scale.

PHPUnit 711 tests / 3903 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.96] — 2026-09-27

#99's two open points, as tests the CI runs on every push.

### The message on a real exhaustion
0.6.95 said the shutdown message was the right mechanism but had not been
seen to work under a real out-of-memory error. It has now, and on every CI run.

`resource_guard` is the handler, with its classification free of Moodle calls
so that it can run in a process that is already dying. `resource_guard_test`
starts a child PHP process with a 16 MB limit that loads the real class, grows
until PHP stops it, and reads what it wrote:

    PHP Fatal error:  Allowed memory size of 16777216 bytes exhausted
    <div class="alert alert-danger mt-3">… limit=16M</div>

The texts are resolved while there is memory to resolve them; at shutdown there
is only the small reserve PHP keeps.

### The subscale export under load
The scale test now builds a real scale map — three categories of four
subscales — and people whose profiles name them, and counts the subscale rows
the CSV export actually writes: **exactly twelve per sitting plus a header**,
600 001 lines at fifty thousand sittings, within the same memory and time
budget. That also proves the fix to 0.6.79's empty subscale export.

### What it found
Run on its own the test passed; in the full suite twelve rows were missing —
one sitting's subscales. `results_query::detail()` cached the last sitting by
its id alone, and PHPUnit resets id sequences between tests: a sitting of this
test got the profile of a sitting from the test before. In a single request
that cannot happen, but a cache that answers for the wrong record is worse
than none. It is keyed by sitting and person, and cleared when a stream begins.

Both tests run in the existing PHPUnit jobs, on PostgreSQL and MariaDB, whose
drivers buffer differently — which is what the memory budget is about.

PHPUnit 709 tests / 3894 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.95] — 2026-09-27

#99: the evaluation at the size of a real experiment.

Measured with fifty thousand sittings of thirty-five items and twelve subscales,
each page in its own process:

                  before              after
    overview      174 MB              59 MB
    raw data      built the export    28 MB   (the same at 9 000)
    export tab    154 MB              24 MB
    CSV           the export twice    32 MB
    JSON          186 MB              54 MB   (most of it the test holding the output)

### What held the memory
- **The observations**, all of them, for every tab. `results_query` now yields
  them one at a time (`each_observation()`), reading run by run and in batches
  of five hundred: a single recordset over everything is not a stream, because
  the database drivers buffer it.
- **A person cache with every profile.** The rows read two fields of a person;
  the cache held the three-kilobyte profile of every person of every run. It
  holds the two fields now, per run.
- **The overview's tables.** Grouped by strategy and by cell, each group a copy
  of its rows, each quantile a sorted copy of those. `stream_summary` keeps a
  group's numbers packed as eight-byte floats and its running sums for bias,
  RMSE and correlation; medians and quartiles come from the same function as
  before, so the figures do not change.
- **The scatter chart** drew a point per sitting. It draws a reservoir sample of
  two thousand; the summary beside it is computed from every sitting.
- **Provenance and metadata** materialised the selection to count it.

The raw data view reads one page from the stream and counts the rest in passing.
The export tab counts rows by count query or by stream. Downloads write rows as
they are produced.

### A regression of mine, found on the way
Since 0.6.79 the subscale rows were built from observations that no longer carry
the profile and the trace, so the **subscale tab and the subscale export were
empty on real data**. They fetch both per observation again.

### When a limit is hit anyway
A fatal error is not catchable, but it reaches the shutdown handlers. The
results page says what happened — memory or time, the limit, and what to do —
instead of stopping after its tabs.

### Criteria as tests
`results_scale_test` builds nine thousand and fifty thousand sittings and fails if
the overview, the raw data, the export sizes or the CSV download exceeds its
memory or time budget, measured from a reset peak. Both pass in fifteen seconds.

PHPUnit 706 tests / 3871 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.94] — 2026-09-27

Issues #97 and #98, checked criterion by criterion against GitHub.

### #97 — the strategy catalogue follows the engine
- Validated against `\local_catquiz\teststrategy\info::return_available_strategies(true)`,
  the engine's own API, rather than a scan of its classes. It also leaves out
  strategies an administrator has switched off, which a class scan cannot know.
- The menu offers only the strategies the engine can play. 0.6.85 kept the
  other two in the menu with a note; the issue asks for them not to be offered,
  and it is right: a choice that can only fail is not a choice.
- A stored definition naming `balanced` or `pilot` — from before this was
  checked, or from another installation — fails validation with the reason,
  for the chosen strategy and for every level of a swept one.

Measured on catquiz 1.2.1: the engine reports 1, 3, 4, 5, 7, 8; the menu offers
fastest, allsubs, lowestsub, highestsub, classic, relsubs.

### #98 — filters and a way into the log
- The run's sitting table filters by what is wrong: needed attention, failed,
  waiting out a retry delay, being played, lease expired, waiting, without an
  engine attempt, collected without a trace.
- Each sitting's number links to the execution log, filtered to that run and
  that sitting.

### Still open on these issues
#97: pilot questions modelled separately from selection strategies; one
catalogue verified across import, manifest, filter and export.
#98: structured exception fields (errorcode, phase, URL, slot) instead of the
reported text; a bulk retry of *all* incomplete sittings rather than failed
ones; the completeness rule `collected == planned && failed == 0 && open == 0`
as a tested invariant; the Playwright path error → diagnosis → retry → success.

PHPUnit 704 tests / 3854 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean, all 1290 string identifiers present in both languages.

---

## [0.6.93] — 2026-09-27

catquiz 1.2.1 and the worker CI.

### The engine changed under the collector
catquiz 1.2.1 on `ALiSe-v-1.2.0-legacy` (2026092612) dropped
`local_catquiz_attemptscale`. This plugin never touched that table — the break
was indirect. In 1.2.1 `debug_info` is empty, and the progress row is deleted
when an attempt ends; those were the two sources of the step count and the
ability path. Sittings were played and collected with fifteen items, a step
count of zero and an empty path, and the smoke test refused them with
"answered fewer than 15 questions (shortest: 0)".

The engine now keeps the path in `graphicalsummary_data`: one entry per
question with `personability_after`. The collector reads it where the old
sources are empty and gives it the shape the old path had — step, and a
scale → ability map — so the test-flow view and the export read it unchanged.
Measured: fifteen steps, ability from −0.40 after the first question to −1.86
after the last.

The step count now falls back in order of trust: the engine's summary, its
debug step count, and last the items read back from the question usage, which
exist whatever the engine version because they are Moodle's own record of what
was asked.

### The worker CI
- It cloned `main` (9 September) while the live installation runs
  `ALiSe-v-1.2.0-legacy`. Both workflows clone that branch now, overridable
  through `CATQUIZ_BRANCH`.
- The engine's two hub subplugins are git submodules. A plain clone leaves
  their directories empty and Moodle fails on a plugin without a `version.php`.
  The workflows clone with `--recurse-submodules`.
- `smoke_all.sh` carried a fixed list with `balanced` in it, which this engine
  has no class for; readiness refused it, correctly, and the job failed. The
  list is now asked of the engine: `smoke.php --list-strategies`.

Against the legacy engine:

    fastest PASS   allsubs PASS   lowestsub PASS
    highestsub PASS   classic PASS   relsubs PASS

A regression test builds an engine row the way 1.2.1 writes it — no
debug_info, no progress row, a per-question summary — and asserts the path and
the step count come from it.

PHPUnit 704 tests / 3852 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean, both workflows parse.

---

## [0.6.92] — 2026-09-23

#90: what the log could not do because the data did not allow it.

0.6.82 said plainly that millisecond timestamps and worker or task filters
needed schema changes rather than filters. They are made.

**Milliseconds.** The debug and lifecycle tables gain `timecreatedms`, and the
merged log sorts by it. Two entries of the same second used to keep only the
order their sources happened to be merged in; a heartbeat and the failure it
preceded could appear the wrong way round.

    2026-09-26 23:23:36.501  heartbeat      exec-7
    2026-09-26 23:23:36.506  job_complete   exec-3  error
    2026-09-26 23:23:36.511  heartbeat      exec-7

**Structured ids.** The debug table gains `attemptid`, `workerid` and
`experimentid` as indexed columns, lifted from the parameters every entry
already carried. A worker or a sitting was findable before only as words inside
a JSON blob, by free-text search. The log page filters by worker, task id and
sitting.

**Retention.** A site setting, seven days by default, zero to keep everything.
It governs the debug log, as the fixed seven days did, and now the run
lifecycle too, which was kept forever — a year of runs is a table nobody reads
and every log page has to filter through.

**A channel filter that filtered.** Choosing "worker" also showed the whole run
lifecycle; the lifecycle source ignored the channel. It answers only to
"lifecycle" or to no channel at all.

PHPUnit 703 tests / 3846 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.91] — 2026-09-23

Audit section 7: what was tried on a sitting, kept.

### The critical finding
`requeue_failed()` cleared `tries`, `nextruntime` and `lasterror`. The
diagnosis of the try before it was therefore gone — exactly when somebody
needs it, which is after the retry did not help either.

A sitting's executions are now recorded append-only in
`local_catquizlab_attemptlog`: one row per execution, written when a worker
claims it, when it finishes or fails, and when anybody puts it back. Measured:

    before the retry: lasterror = "Division by zero at model_raschmodel.php:734"
    after the retry:  lasterror = (cleared)

    history:
      try 1  started                w-1
      try 1  failed                 w-1   timeout after 33 answers
      try 2  started                w-2
      try 2  failed                 w-2   Division by zero at model_raschmodel.php:734
      try 3  put back in the queue        Division by zero at model_raschmodel.php:734

Both failures stay readable, and they differ — which is the whole point: a
timeout and an engine exception on the same sitting are two different problems.

### The diagnostic view
A run's page lists the sittings that needed more than one try, with the columns
the audit asked for: sitting, person, status, tries, engine attempt, worker,
last change, what happened, and an action. Sittings that simply worked are not
listed; a thousand collected rows have nothing to say.

### Selective retry
"Try this one again" puts a single sitting back — its own diagnosis recorded
first — without touching the run's other sittings. Collected sittings are never
affected, which is the recovery goal stated in the audit.

### Two missing strings, found by Behat
`export:sizeunknown` from 0.6.89 and `results:run` from the worker overview:
both written into the code, neither into the language files, and the unit tests
do not render those templates. A scan of all 935 identifiers used across PHP,
templates and JavaScript now comes back clean.

PHPUnit 702 tests / 3833 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.90] — 2026-09-23

RESULTS-003: a download no longer exists twice.

`send_file()` takes a finished string, so an export held the dataset and the
formatted file at the same time — the export twice over in memory, to send it
once. `results_export::stream()` writes rows to the output as they are
formatted; the JSON form is assembled piece by piece rather than through one
`json_encode()` of everything, which would build the very string this exists to
avoid.

Measured on five thousand sittings:

    assembled  20.8 MB
    streamed   13.5 MB

The remainder is the dataset itself, which is RESULTS-001 and still materialised.

The method writes; `results.php` sends the headers. That keeps one job in one
place and makes the writing testable — a test asserts the CSV has a header and
one line per sitting (a stream that goes wrong produces a prefix, not a short
file), that the columns match the assembled dataset, and that the JSON parses
and carries all its rows.

PHPUnit 701 tests / 3824 assertions, phpcs and PHPDoc clean.

---

## [0.6.89] — 2026-09-23

Audit section 8: the export tab, and a selection nobody can analyse.

**RESULTS-002.** Opening the export tab built all four datasets — run, sitting,
subscale, item — so that four row counts could be printed beside four download
links. On a large experiment that is the whole export, four times over, to
answer "how big is it". `results_export::row_count()` answers from the
observations instead; where a level's size cannot be known cheaply, the table
says "known when exported" rather than building megabytes to find out.
Measured: **155 ms and 16 MB** for the tab, where it used to be four exports.

**RESULTS-004.** "All experiments" had no ceiling. The page counts the
selection first — one query, before anything is read — and declines above fifty
thousand sittings with the number and a way forward: pick an experiment, narrow
the filter, or export per experiment and combine. Rendering until the memory
runs out looks like a page that simply stops after the tabs, which is exactly
what was reported.

Still open from this section: `observations()` materialises the selection
(RESULTS-001) and the downloads hold dataset and formatted string at once
(RESULTS-003). The ceiling bounds both for now; streaming is the real answer
and it is not in this release.

PHPUnit 700 tests / 3817 assertions, phpcs and PHPDoc clean.

---

## [0.6.88] — 2026-09-23

A budget a strategy cannot satisfy is refused while it is typed.

Readiness has caught this since 0.6.72 — but only once the run is being
provisioned, by which time a course, two and a half thousand questions and a
thousand accounts exist for a run that was never going to start. The reported
run 21 went exactly that way.

The form does the same arithmetic on submit, for every strategy the experiment
would run — the chosen one and every level of a swept strategy factor — against
whichever budget each will actually use, its own or the shared one. Measured:

    allsubs, 10×10 subscales, min 3, max 35     refused: "300 questions … above 35"
    the same with max 400                       accepted
    the same, allsubs' own maximum unlimited    accepted
    classic (serves no subscale floor), max 35  accepted
    swept: classic + allsubs, 3×3, min 5, max 20  refused: "45 questions …"

The error lands on the field that can fix it: the strategy's own maximum where
one is set, the shared maximum otherwise.

PHPUnit 700 tests / 3816 assertions, phpcs and PHPDoc clean.

---

## [0.6.87] — 2026-09-23

The per-run budgets are editable, and the preview shows what each run will use.

0.6.86 put per-strategy budgets and "unlimited" into the schema and the sweep,
and said plainly that the form did not edit them. It does now.

**Editing.** A collapsed section, one row per strategy the installed engine can
play, four fields each: fewest and most questions overall, then per subscale.
An empty field means "use the budgets above", so a strategy nobody touched
does not gain an override. A maximum accepts the word `unlimited`. Measured
through the form and back:

    classic  global 20..unlimited     → perstrategy_classic_globalmax = "unlimited"
    allsubs  global   ..80, sub ..5   → two fields, nothing else
    fastest  (left empty)             → no override at all

**Preview.** The plan already said how many runs there would be. It now also
says what each of them will use, computed the same way provisioning will
compute it — after the factors, after the per-strategy budgets:

    Cover all subscales       10..80         subscale 3..5   own budget
    Fixed-form baseline       20..unlimited  subscale 3..4   own budget
    Cover relevant subscales  10..250        subscale 3..4

A count of runs does not answer "did classic keep its unlimited ceiling",
which is the thing somebody is checking before pressing the button.

Still open from audit section 5: refusing a budget a strategy cannot use —
`allsubs` with a hundred subscales and a global maximum of 35 is caught by
readiness, but only once the run is being provisioned, not while it is being
typed.

PHPUnit 699 tests / 3809 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.86] — 2026-09-23

Audit section 5: CAT parameters per run, and "unlimited".

### A maximum that does not apply
The engine has understood `-1` as "stop applying this ceiling" all along;
this plugin refused it, because every budget had to be a positive integer. A
definition writes the word — `"maxitems": "unlimited"` — because a definition is
read by people, and it reaches the engine as -1.

### Budgets that belong to one strategy
A sweep is a cartesian product, so a budget swept as a factor is applied to
every strategy. "Classic without a ceiling, allsubs at eighty, relsubs at
forty" could not be said: saying it produced six more cells nobody asked for.

An optional block says it directly:

    "budgetsbystrategy": {
        "classic": {"global": {"minitems": 20, "maxitems": "unlimited"}},
        "allsubs": {"global": {"maxitems": 80}, "subscale": {"maxitems": 5}},
        "relsubs": {"global": {"maxitems": 40}, "subscale": {"maxitems": 8}}
    }

It is applied to the cell after the factors, so it narrows rather than
multiplies. Measured — three strategies, three runs:

    allsubs   global 10..80        subscale 3..5   engine maximum 80
    classic   global 20..unlimited subscale 3..4   engine maximum -1
    relsubs   global 10..40        subscale 3..8   engine maximum 40

Only the levels named are replaced; the rest of the cell keeps what it had. The
cell's own definition carries the result, so the manifest and the
reproducibility package document the values the run actually used.

What this does not yet include, from the same audit section: an editable
per-run preview in the interface, and refusing a budget a strategy cannot use.
The schema and the sweep carry it; the form does not edit it yet.

PHPUnit 698 tests / 3801 assertions, phpcs and PHPDoc clean.

---

## [0.6.85] — 2026-09-23

Audit 2026092303: #94 closed, and a strategy that could never have run.

### #94 — the last three site-wide places
`progress_view` took the situation without the experiment, so the first render
could describe the installation while the first poll two seconds later
described the experiment. Inside `situation::assess()`, `running` and
`failedruns` stayed site-wide whatever scope was asked for.

All three follow the scope now, and the first render uses the same count the
first poll will. Measured against the audit's acceptance case — A idle, B with
five sittings in flight and a held run:

    Experiment A: running=0  "Nothing is queued and nothing is wrong."
    Experiment B: running=5  "5 attempt(s) in progress"

A regression test asserts A's snapshot mentions nothing of B's, and that the
render and the poll agree.

### Six strategies, eight offered
`local_catquiz` defines eight strategy constants and this fork ships six
classes. The compatibility check asked whether the **constant** was defined —
which it always is — so "balanced" and "pilot" could be chosen, provisioned
completely, and then fail every single sitting, because nothing on the engine
side answers to strategy 2 or 6. Run 27 of the reported installation was a
`pilot` run.

The catalogue now reads the engine's own classes, the same way the engine does:

    Engine can play: 1, 3, 4, 5, 7, 8
      fastest, allsubs, lowestsub, highestsub, classic, relsubs  runnable
      balanced (2), pilot (6)                                    not runnable

They stay in the menu, marked "not available in the installed engine" — a
strategy vanishing without explanation is its own puzzle — and readiness
refuses them by name before a single course is built. A fork with more
strategies is described correctly too, because nothing is hard-coded.

PHPUnit 697 tests / 3793 assertions, phpcs and PHPDoc clean.

---

## [0.6.84] — 2026-09-23

The worker end-to-end job: the last open step was cron.

0.6.83's smoke test prepares its own installation, and the job's log shows it
doing so — course, worker account, token, browser, pipeline. One step stayed
open: "Cron has run recently". On a fresh CI installation cron has never run,
and the script stopped there.

The honest fix is to run one cron pass, not to write the timestamp readiness
looks at. `cli/smoke.php` does that, once, only while something is still open:
the first strategy pays the minute it takes and the four after it find the
timestamp already there.

Measured from factory state — cron timestamps deleted, plugin switch and worker
switch off:

    == CatQuizLab smoke test: classic ==
      Setup: course, pipeline
      Cron: one pass run.
      …
    PASS: 2 attempts played, 2 with estimates, 28 result rows.

PHPUnit 695 tests / 3772 assertions, phpcs and PHPDoc clean.

---

## [0.6.83] — 2026-09-23

Measured at fifty thousand queued sittings, because small runs prove nothing.

The end-to-end tests show the chain works on a handful of sittings. They say
nothing about an installation with a real experiment on it. Measured here, on
50 000 queued sittings with 200 in flight:

    claim a sitting     4843 ms  →    39 ms
    live poll           6916 ms  →  1060 ms
    queue counts        1338 ms  →   480 ms
    run status card     1296 ms  →   477 ms

A claim took nearly five seconds because every question about "queued and due"
or "is this person busy" read the whole table. With six workers claiming and a
browser polling, that was the server's capacity spent on finding work rather
than doing it — and it is the shape of the collapse the reported installation
saw at 112 workers.

- Four indexes on the sitting table: (status, nextruntime), (personid, status),
  (status, leaseexpires), (status, runid).
- The person-busy exclusion reads the two hundred people currently playing
  once, instead of asking per candidate row.
- One count per poll, threaded into the situation, the queue card and the run
  cards, instead of each taking its own.
- One grouped query for the terminal states instead of three full counts.

What is still not fast: the queue counts themselves, about half a second at
this size, because counting fifty thousand rows is counting fifty thousand
rows. With a two-second poll that is a quarter of a core per open browser. If
you leave a page open overnight on a large experiment, close it.

### Does it keep running when you switch your computer off?
Yes. The pipeline is a Moodle scheduled task and the workers are server-side
processes started detached by it — nothing here depends on a browser being
open. Your own log is the evidence: `pipeline tick: started 112 worker(s)` at
02:18. The interface only reads state; progress is there the next morning.

PHPUnit 695 tests / 3772 assertions, phpcs and PHPDoc clean.

---

## [0.6.82] — 2026-09-23

Two workers played the same person.

    Attempt did not reach the finish page after 1 answer(s).
    error="Während der Verarbeitung Ihrer Antworten ist ein Fehler aufgetreten
    (adaptivequiz/uniquenotpartofattempt)"

Two workers logging in as the same simulated person open the same adaptive quiz
attempt, and Moodle rejects the second one's answers. Claiming excluded nothing
about people: with a thousand people, two sittings each and — as the reported
installation's log shows — a hundred and twelve workers, this was not a race
that might happen, it was the normal case. It cost a night of results.

A sitting is no longer handed out while that person has another in flight. The
claim query excludes them, so there is no window between checking and claiming.
Measured: the second sitting of a busy person is not handed out, a free
person's is, and the moment the first sitting ends the second becomes
claimable. A test asserts all three.

This is also what the experiment assumes. A simulated person sits the test
alone; two of their sittings overlapping would share an ability estimate
between observations that are supposed to be independent.

### Also in this release, from the audit
**#94** — the live snapshot answers for one thing. `queue_breakdown()`,
`situation::assess()` and the queue card take the experiment in view;
`live_status` passes it through to all of them. The worker pool and the
pipeline stay site-wide, and the page now says so: "Queue of this experiment"
against "Execution environment (whole installation)".

**#56** — the worker overview shows every worker, not only the live ones, with
its slot, what it is playing, sittings done, last heartbeat, uptime and last
error; STOPPED, CRASHED and stale are visible states. Ad-hoc tasks waiting out
a failure delay can be tried again from the page. The event history stays on
step 5 on purpose — one log surface, not two — and step 3 links into it.

**#90** — the log gained an explicit from/to window, a severity on every line
with a "at least this severe" filter, filters for action or event, correlation
id and attempt number, a newest-first toggle, a JSON download of exactly what
is filtered, and a copy-to-clipboard button.

What #90 asks for and the stored data cannot give: millisecond timestamps, and
worker or task id filters. The log tables have second resolution and no such
columns; adding them is a schema change and a writing change, not a filter, and
I have not made it. That part of the issue is still open, and I would rather
say so than ship a filter that quietly matches nothing.

PHPUnit 695 tests / 3770 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.81] — 2026-09-22

One card, two queues.

    7074 claimable, 90 in progress        Claimable now: 7134
    Waiting for a retry delay: 60         Waiting for a retry delay: 86

The headline and the list three lines below it counted the queue separately, a
fraction of a second apart, and on a queue with twenty workers moving through
it they disagreed by sixty sittings. Both were right when they were taken;
neither matched the other.

The count is taken once now and handed to the card that describes it —
`status_report::queue($breakdown)` — on the progress page and in the live poll.
A test asserts the card reports the count it was given, and that a queue moving
between the two reads cannot make them disagree.

### A correction to what 0.6.80 said
I wrote that runs stop short because sittings fail for good. On the reported
installation they do not: "Failed: 0". The sittings that are missing from a
run's total are waiting out a retry delay after a failed try, and they come
back by themselves. What 0.6.80 added — naming sittings that gave up, and the
button to try them again — is right for runs that do have failures, and it was
not the explanation for these.

PHPUnit 694 tests / 3764 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.80] — 2026-09-22

Runs that stop short, and a CI job that reported its own setup.

### "896 of 1000 collected" on a run that will never reach 1000
A sitting that fails three times is failed for good. It stays that way, nothing
requeues it, and its run never reaches the number it was designed for. The
status card showed only what had been collected, so the hundred-odd sittings
that had given up were invisible: the card read as work still in hand.

The card names them now — "104 gave up after repeated failures" — a finished
run with failures is amber rather than green, and it offers **"Try the 104
failed sittings again"**. That clears their counters, so they get their three
tries afresh, and puts the run back to ready. Measured on a thousand sittings:
104 requeued, run ready, no sitting left failed.

This is deliberately not the same action as continuing a held run. A held run
was stopped by the circuit breaker and needs its cause dealt with; these runs
were never held, they simply lost sittings along the way — a browser that died,
a server under load — and the observations are recoverable by trying again.

### The worker end-to-end job
The smoke test only checked whether the installation was ready and relied on
whatever the surrounding job had arranged. That stopped being enough when
readiness grew to cover the worker switch, the PHP binary and the browser
cache: the job reported fifteen open steps and stopped, which is a report about
the job's setup rather than about the plugin.

`cli/smoke.php` prepares its own installation now: base URL and Node path from
the environment (`CATLAB_BASE_URL`, `CATLAB_NODE`, or whatever is on the path),
then the setup itself, then the worker runtime — packages and browser into the
dataroot, where the worker looks for them.

PHPUnit 693 tests / 3760 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean, both workflows parse.

---

## [0.6.79] — 2026-09-22

The evaluation still ran out of memory, further along.

0.6.78 stopped the page reading every row. What it did not stop was what each
surviving row carried: every observation held the **decoded** trace and the
**decoded** person profile. A hundred-subscale profile is three kilobytes as
JSON and about thirty as PHP arrays, so an observation weighed 54 kB and 577 of
them weighed 30 MB — on a page whose overview computes means.

Measured per tab before: 46 MB peak. After: **16 to 24 MB**, all tabs, at a
128 MB limit.

The two heavy structures left the row. `results_query::detail()` reads them for
the one observation being looked at and caches that one, so the tabs that need
them — subscales, deficits, robustness, test flow — hold one decoded pair at a
time instead of all of them. The row keeps the two ids it takes to fetch them.

The page also asks for the headroom Moodle gives its own reports
(`raise_memory_limit(MEMORY_EXTRA)`). An evaluation over every sitting of a
large experiment is a report, and a default web request is not sized for one.

The regression test now also asserts that observations carry neither structure,
that `detail()` supplies both for a row, and that a hundred observations
serialise to under half a megabyte.

PHPUnit 692 tests / 3752 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.78] — 2026-09-22

The evaluation ran out of memory on a real experiment.

    Allowed memory size of 134217728 bytes exhausted
      in lib/dml/mysqli_native_moodle_database.php on line 1368

Nine runs of a thousand people each: `results_query::observations()` read every
sitting of every run — nine thousand rows, trace JSON and all — and then every
person, profile JSON and all, before computing a single figure. Measured on the
same shape of data: **54 MB for the two reads alone**, on top of everything a
Moodle page already holds. It died before the first mean.

Both reads are now proportional to what is actually reported:

- The sittings come through a recordset, one row at a time, restricted to those
  that were collected and carry a trace. What stays in memory is one small
  array per observation, not one database row per sitting.
- People are fetched as they are needed and cached. A person who never sat the
  test is never read. In the reported experiment that is 8423 of 9000.

Measured after the change, same data, PHP's memory limit left at 128 MB:
**577 observations, 44 MB peak, 0.1 seconds.** Before: no answer at all.

A test builds two hundred people of whom ten sat the test, and asserts that the
evaluation returns ten observations and reads fewer than forty times — a count
that cannot grow with the people who did not sit.

PHPUnit 692 tests / 3745 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.77] — 2026-09-22

Debug recording switched itself off.

It never switched on. The settings form offered the setting and read it back,
but the code that saves the form iterated a hand-written list of field names
that did not include `debuglevel`. Choosing a level, saving, and finding "Off"
again was the form discarding the choice in silence — on every save, for
everyone.

There is one list now, `settings_form::saved_fields()`, used both to save the
form and to fill it, so the two cannot drift apart. A test walks the form's
own elements and asserts that each one is in that list: a field added to the
form and forgotten in the saving code fails the test rather than the user.

PHPUnit 691 tests / 3743 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.76] — 2026-09-22

Division by zero, the second cause — and the worker that held its slot while
dead.

### It never needed the seeding. Fifty people are enough.
`updatepersonability::calculate_sd_from_past_attempts()` takes the standard
deviation of the abilities already in the CAT context as the prior for the next
estimate, once **fifty** of them are there (`NUM_ESTIMATION_THRESHOLD`).
`model_raschmodel.php:734` then divides by its square.

Simulated people all start from the same value. The engine writes one ability
per person as each sitting begins, so a run with fifty people fills the context
with fifty identical numbers, and their standard deviation is zero. Removing the
seeding in 0.6.71 removed one source of identical values; the engine's own were
the other. A run that was provisioned, played, reset and provisioned again kept
the previous round's fifty — which is why every sitting after the reset failed
immediately.

My own fifty-person run had reached twenty-nine collected sittings when I
called it a success. It would have failed at the fiftieth. That was luck, not
evidence.

**The fix is not a workaround.** The engine's person parameters for a simulated
person are removed once their sitting has been read back into this plugin's
tables — on collection, and on terminal failure. Person fifty-one being
estimated partly from persons one to fifty is a dependency between observations
that an experiment must not have: each simulated person sits the test once,
alone. Provisioning clears the run's contexts entirely for the same reason.

Recommended to the engine, and not changed here: a standard deviation of zero
is not a prior. A floor in `calculate_sd_from_past_attempts()` would have made
this a biased estimate rather than an error page.

### A crashed worker held the only slot for five minutes
The worker died on a web service error without reporting anything. Its registry
row kept a fresh heartbeat, so the page said "1 worker running", the run card
said "waiting for a worker", and the tick answered "all-slots-busy" — all three
true of the row, none true of the machine.

The worker now hands its slot back before exiting, with `fatal-error` as the
reason. And the registry checks whether the process still exists on this host
rather than waiting out the timeout: signal 0, this host only, a pid that
belongs to somebody else left alone. Measured both ways — a dead pid releases
the slot at once, a live one is untouched.

### `job_complete` refused the diagnosis it had asked for
The reply's `message` was `PARAM_TEXT` and the replayed exception carries angle
brackets, so the worker crashed while reporting why it had failed. `PARAM_RAW`,
as the request side already was.

### Verification
PHPUnit 690 tests / 3734 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean, worker JS syntax clean.

What is measured: the mechanism (fifty identical abilities produce a standard
deviation of zero), the cleanup (per person on collection, whole context on
provisioning), and the slot release. What is not: a complete fifty-sitting run
past the threshold. One sitting of that experiment takes about two minutes here
and fifty of them exceed the time I had. The threshold is 50; it is now
impossible to reach, but I have not watched it not happen.

---

## [0.6.75] — 2026-09-22

The reset preview asked for a string that did not exist.

    Invalid get_string() identifier: 'purge:countactivity'
      line 586 of run_lifecycle.php: reset_preview_message()

The run reset preview counted the test activity under `activity`; the
experiment preview, written earlier, counted it under `activities`, and only
that string existed. Every reset of a run with a test showed the notice.

It was one of six places that turned a set of counts into text, each with its
own idea of which keys existed. The other five — reset and deletion results in
`runs.php` and `experiment.php` — printed the internal keys to the person:
"3 enginescales, 50 enrolments". `purger::count_label()` and `counts_line()` are
the one place now; the reset preview uses `activities`; and the sixteen keys that
had no name have one in both languages. An unknown key reads as itself rather
than failing.

### Checked across the plugin, not only here
All 886 string identifiers used literally in PHP, templates and JavaScript
exist. The 31 places that build an identifier from a variable were enumerated
against their actual value sets: this family was the only one with a gap.

A test names every count key, asserts each renders as its translated name, and
renders the reset preview of a run with a test activity — a debugging notice
fails a PHPUnit test by itself, so the reported notice cannot come back
unnoticed.

PHPUnit 688 tests / 3724 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.74] — 2026-09-22

Everything green, nothing running, no logs — and why.

### "Stalled" was the wrong word
Every run on the reported installation had been held by the circuit breaker
after "Division by zero" (the seeded starting abilities fixed in 0.6.71). Held
runs keep their sittings queued and out of reach. The situation counted those
sittings as waiting for a worker and said "stalled — start workers"; the
launcher knew there was nothing a worker could take, answered
`no-claimable-work`, and started nothing. Both were right. Only the page was
wrong, and nothing anywhere said so.

Reproduced here, then: "5 attempts waiting, no worker running → Start workers",
with 0 claimable and 5 blocked.

The situation now counts only claimable work as waiting, and when queued work
belongs to a held run it says so, with the cause:

    Run #215 was stopped after repeated failures; 5 test sittings are held back.
    Cause: … Division by zero                                [Show and continue]

It comes before the not-ready check: held runs prove the installation has run.

### One press for all held runs
Step 3 offers "Clear the errors of all N runs and continue" when more than one
run is held. The reset removes the seeded starting abilities as well, so runs
held by the old Division by zero are repaired by the same press. Measured: five
held runs continued, 37 sittings claimable, and the situation moves on.

### The pipeline says what it decided
Each tick keeps its decision — workers started, sittings claimable, reason —
where step 5 shows it, whether or not debug recording is on. It used to exist
only in cron's output, which is exactly where the person looking at a page that
says nothing is happening cannot look. An empty log window now names the time
of the most recent entry and offers to show everything.

### Audit finding: live status for the whole site
The site-wide poll passed `:experimentid` to SQL that had no such placeholder.
Only the parameters the query uses are passed now; a test calls the poll with
and without an experiment and validates both against the return structure.

### Verification
PHPUnit 687 tests / 3670 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.73] — 2026-09-22

"No npm found" on a server where npm was installed.

`/usr/bin/npm` existed and ran in the administrator's shell, and the plugin said
there was no npm next to Node. The candidate was checked with `is_executable()`,
which on a symlink answers for the link and not for where it points. An npm
linked into a personal home directory — nvm puts it there — works for that
person and not for the web server user, who cannot enter that home directory.
Telling that administrator to install npm sent them to apt, which refused
because npm was already there.

Each candidate is now actually run as the web server user, with the Node it will
be run with, and only a version answer counts. When none works, the message says
what was found and why it did not count:

    /usr/bin/npm exists, but points to /home/…/.nvm/…/npm, which the web server
    user "www-data" cannot read. This is typical of an npm installed with nvm in
    a personal home directory.

followed by how to install Node and npm system-wide as a pair. Reproduced as
`www-data` with a link into a mode-700 home directory; the search reports it and
falls back to a working npm where one exists.

The same fault a second time, for npx: the browser installation looked for npx
beside the Node binary with `is_executable()`, and its "no npx found next to the
configured Node binary" is the message that looks exactly like the old npm one.
It no longer uses npx at all. Puppeteer's own command line comes from the
packages npm has just installed and is run by Node directly, from the runtime
directory — where the previous version, running in the plugin directory, would
have downloaded Puppeteer a second time. Measured with no npx and no packages in
the plugin directory: `npm ci` 10 s, then the browser in 5 s.

PHPUnit 685 tests / 3665 assertions; phpcs and PHPDoc clean.

---

## [0.6.72] — 2026-09-22

Setting up the worker runtime on a server nobody prepared for it.

### Before anything is downloaded, the server is asked
The preparation step shows, and "Set up the worker runtime" checks first:

- **Writable directories.** Every directory the installation and the worker
  write to is created if missing and actually written to — not just checked
  with `is_writable()`, which answers for permission bits and not for a full
  disk, a read-only mount or an ACL. The message names the operating-system
  user and gives the command:

      The PHP process runs as user "www-data" and cannot write to: …/worker-runtime,
      …/worker-home, … Ask your server administrator to run:
      sudo chown -R www-data /…/moodledata/local_catquizlab

  Measured by running the check as `www-data` against directories owned by root.
- **Disk space.** About 600 MB for the packages and a browser.
- **The npm registry and the browser download**, through Moodle's own HTTP
  client so that the site's proxy settings apply. Checked only while something
  still has to be downloaded, and cached for ten minutes so a page load does
  not wait for the network.

If any of it fails, the setup stops before npm starts — measured: refused in
0.0 s, rather than two minutes of npm followed by an error written for npm's
developers.

### Moodle's proxy reaches npm and Puppeteer
It was not passed on at all. A server behind a proxy — the normal case at a
university — could reach the internet from Moodle and not from the installation
Moodle started, and the failure read as npm's network error. `HTTPS_PROXY`,
`HTTP_PROXY`, the npm equivalents and `NO_PROXY` now come from the site's web
proxy settings. The proxy password never appears in a message.

### From the round before, also in this release
The setup button crashed on `implode()`: it read a key `ensure()` never
returned, and the crash hid npm's output. Node 18 was refused although Puppeteer
24 supports it — it is what Ubuntu 24.04 ships; 18.19.1 now plays a full
sitting (measured, fifteen questions). npm is looked for on the path as well as
beside Node, and its absence says `sudo apt install npm`. "Knoten.js" is Node.js
again in the four strings about the runtime.

The dependencies install into the dataroot and the worker finds them through
`NODE_PATH`. I had a development `node_modules` in my plugin directory that hid
every fault in this path; it was removed for these measurements, and a fresh
setup through the button installed 98 packages and a browser in 10 seconds, after
which a worker started by the pipeline played sittings of a fifty-person
experiment on MariaDB.

### Verification
PHPUnit 685 tests / 3665 assertions, Behat 32 scenarios / 235 steps, phpcs and
PHPDoc clean.

---

## [0.6.71] — 2026-09-22

The Division by zero, found and removed. It was mine.

### Where it was
Reproduced on a fresh MariaDB installation with the reported experiment —
fastest, ten by ten subscales of 25 items, fifty people — and located by both
the browser with debug display and the server-side replay, independently:

    DivisionByZeroError at local/catquiz/classes/local/model/model_raschmodel.php:734
      ← model_raschmodel::get_ability_tr_jacobian()   catcalc.php:188
      ← mathcat::newton_raphson()                      catcalc.php:200

Line 734 divides by the square of a standard deviation: the prior of the trusted
region around the ability estimate. That standard deviation comes from
`updatepersonability::calculate_sd_from_past_attempts()`, which — once a context
holds **fifty** person parameters — takes the standard deviation of their
abilities as the prior. Fifty identical values have a standard deviation of
zero.

### Where the identical values came from
This plugin. `seed_person_parameters()` wrote one row per simulated person per
scale, all at 0.0, before any sitting — on the belief, documented in the code,
that the engine needed a value before it could choose a first question. Fifty
people, 111 scales: 5550 rows, all 0.0000, in every context of every run.

Every experiment I tested had one to five people. Below fifty, the engine
answers 1.0 and never computes the standard deviation. The reported experiment
had exactly fifty. The hunt through subscale counts, database families and
engine versions was a hunt in the wrong place: it was the head count.

### The fix
Provisioning writes no starting abilities. The engine chooses a first question
without them — verified server-side and in a browser — and writes its own
parameters as it measures. A person nobody knows anything about should have no
prior; the engine's default for an empty context is sd = 1.

`remove_seeded_parameters()` strips the rows an earlier version left in a run's
contexts — status 0, no standard error, nothing measured — and leaves anything
the engine wrote. It runs during provisioning and inside "Clear the errors and
continue", so a run prepared by 0.6.70 or earlier is repaired by the same button
that resumes it. Measured on MariaDB: 5527 seeded rows removed, then nine of ten
sittings with fifty people finished at 7–14 questions, no division. The tenth
was the first after a cache purge and fails a different, retried way.

A regression test seeds fifty people at 0.0 beside one measured parameter and
asserts the fifty go and the one stays.

### Recommended to the engine, not changed here
`calculate_sd_from_past_attempts()` should never return 0 — a prior with zero
variance is not a prior. A floor at line 528 would have turned this into a
biased estimate rather than an error page. That is a one-line change in the
`ALiSe-v-1.2.0-legacy` branch, and it is not made in this plugin. No file under
`local/catquiz` or `mod/adaptivequiz` is modified by this repository; I checked.

### Two CI jobs, both mine
The structure job: one `</div>` too many in the recovery section of
`progress.mustache`, left from wrapping the card in a `<details>` — every tag
now balances. The worker end-to-end job: `--verify` counted attempts with
`registry::STATUS_FINISHED`, a run status whose value means "validated" for an
attempt, a state no worker reaches. The job played its sitting to the end and
was counted as having finished nothing. Attempt statuses now.

### Also
`job_complete`'s message is `PARAM_RAW`: the replay trace contains `<` and
`PARAM_TEXT` refused it, which would have discarded exactly the information the
replay exists to keep.

### Verification
PHPUnit 684 tests / 3657 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, every template tag balanced. Fifty
people, MariaDB, real browser: nine of ten sittings finished, none divided.

---

## [0.6.70] — 2026-09-21

Why no run ever started on any installation but mine.

### The switch nothing flipped
`worker_exec_enabled` ships as 0. Nothing in the setup checked it and nothing
set it — not the wizard, not the self-test, not "Start workers". The pipeline
tick called `launch_pool()`, got `null`, and printed nothing. That is the whole
of "stalled": every fresh installation, and every CI job, prepared experiments
that could never be played, and no line anywhere said which switch was off.

On my installation the switch was on. I had set it by hand at some point and
forgotten. Every smoke test and every interface run I reported passed on a
machine in a state the product cannot reach by itself. Those reports were true
of that machine and worthless for yours.

### One press, now
`enable_pipeline()` sets `worker_exec_enabled` and detects `pathtophp` along with
the plugin switch and the scheduled task. Measured from factory state — every
switch off, no token, no PHP path, task disabled, six blockers:

    run(true): changed [course, storedtoken, pipeline]   0.3 s
    after:     ready, nothing open
    worker_exec_enabled=1   pathtophp=/usr/bin/php

The wizard lists the switch as a step, so an installation with it off cannot
report itself ready. A regression test starts from factory state and asserts
all of it.

### Nothing is silent any more
`launch_pool()` never returns `null`: a launch that cannot happen names what it
is missing — `not-configured: worker_exec_enabled, worker_token` — the tick
prints it, and the "stalled" card says which switch is off and points at the
button that flips it, instead of offering "Start workers" for a start that
cannot happen.

### The interface run, from factory state
The Playwright test used to press whatever setup buttons it found, up to six
times, and never checked whether any of it had worked — which is how it walked
past an installation that could not run and blamed the plugin. It presses the
one setup button once now and then asserts readiness: not "closer", ready.
And it waits until every sitting is collected rather than moving on at the
first.

Run with every switch off first: **1 passed (2.6 min)** — setup, self-test,
definition, preparation, start, sittings collected, results shown. That is the
run that was missing.

### `php -S` answered one request at a time
The self-test makes an HTTP call to the site it runs on, from inside a request.
PHP's development server serves one request at a time, so the call waited for
itself and reported the token as not answering — red in CI, green on a real
web server, for the same code. `PHP_CLI_SERVER_WORKERS=4` in both workflows.

### Carried from 0.6.69, now with 685 tests green
Readiness refusals block provisioning; typed floats are localised and validated;
`run.lasterror` exists; the circuit breaker is wired where the worker reports;
rotation carries its reason and a stop is never replaced; the runtime survives
upgrades; the live page swaps the visible card; `engine_dryrun` replays a failed
selection server-side and returns the exception with file, line and trace.

### Verification
PHPUnit 685 tests / 3654 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, both workflows parse, interface run from
factory state passes.

---

## [0.6.69] — 2026-09-21

The four audit findings, four defects found on the way, and a diagnostic for
the failure on the live installation that this plugin could not see.

### The failure it could not see
Six runs on a live installation failed every sitting with "Division by zero"
for two days. Every check this plugin had said they were ready — the checks
read configuration, and the failure was in what the engine did with it. The
browser saw an error page; the site shows no debug information; so the worker
reported the words and not the place.

Why the words reached a Moodle error page at all: the engine's own error
handling catches `Exception`, and `DivisionByZeroError` is an `Error`. It falls
through every catch block the engine has.

**`engine_dryrun`** asks the engine for a question exactly as the attempt page
does, in PHP, inside a transaction it rolls back, and catches `Throwable` — with
file, line and trace. It runs as the last part of readiness, so a run that
would fail on its first sitting is held before one is queued. And the worker
calls `local_catquizlab_diagnose_attempt` on every page error, which replays
the selection for that sitting server-side and appends
`DivisionByZeroError at local/catquiz/…/x.php:123` to the failure. The next
failure on that installation will say where it is.

I could not reproduce the failure here: the same configuration — ten by ten
subscales, three hundred items — plays twenty-five questions and finishes, on
an engine identical to that installation's `main`. The diagnostic is the honest
answer to that.

### A readiness refusal that did not refuse
The run log for that installation shows `stage_failed stage=readiness` — "300
questions, over the global maximum of 25" — followed by `provisioning_ready`.
`stage_failed()` looked for a `failed` key that only the container stage set;
readiness and access answered `ok => false`, were logged as failed, and were
then ignored. Any stage answering `ok => false` stops provisioning now.

### "0,3" was 0
The experiment form used `PARAM_FLOAT` for twelve typed numbers. Moodle's own
documentation says not to: on a site whose language writes decimals with a
comma, "0,3" becomes 0 and "2,5" becomes 2. A standard-error floor of 0 is a
different experiment from the one designed, silently. `PARAM_LOCALISEDFLOAT`
now, with the form rejecting what it cannot read rather than storing zero, and
values written back the way the person's language writes them.

### The breaker wrote the cause into a column that did not exist
`local_catquizlab_run` had no `lasterror`; Moodle dropped the field without a
word, so the cause was never on the run. The column exists now, and a test
reads it back.

### The audit findings
**Circuit breaker, wired where it fires.** The worker reports through
`job_complete`, which reached an older streak check that paused the run. The
breaker is there now, and the old method delegates to it. A regression test
reports ten terminal failures through `job_complete` itself and asserts the
run held, the five waiting sittings untouched and unclaimable, the ten causes
grouped as one, and the experiment BLOCKED.

**Rotation with a reason.** The worker's last heartbeat carries why it stopped.
A replacement is launched only for `max-jobs`; a worker that stopped because it
was asked to is not replaced — which it was, for a release, undoing the stop
somebody requested. `fatal-error` is recorded as a crash; the other three as a
worker doing what it was told. `launch_pool()` is called with the one argument
it takes.

**A worker the launcher did not start is adopted, not stopped.** It
authenticated; it takes a free slot. Telling it to stop made every CI worker
play nothing, reported as "played 1 attempt, 0 finished".

**The runtime survives an upgrade.** `node_modules` install into the dataroot
and are found through `NODE_PATH`; `package-lock.json` is versioned; the
pipeline task ships enabled and the upgrade restores it where the plugin is
enabled; the `enabled` switch is checked before the execution queue moves.

**The live page updates what is visible.** The poll returns each run's status
card rendered, and the page swaps it in — there is no status logic in
JavaScript to disagree with the server's. Counts are scoped to the experiment
in view and say so. An interrupted poll offers to resume.

### Preparing needs the engine; running needs the rest
`Prepare experiment` refused on any installation without a browser installed.
Preparation builds courses and questions and needs neither. It requires the
engine and somewhere to build now; the browser, worker and pipeline are checked
when an experiment is queued — with what is missing named — and again when its
turn comes.

### Verification
PHPUnit 683 tests / 3634 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, both workflows parse. Run against this
instance: all five strategies pass the 15-answer smoke test; the interface
end-to-end run passes (6.7 minutes, three people).

---

## [0.6.67] — 2026-09-19

Both end-to-end jobs, run locally until they passed.

### The interface run: two passwords in one file
    Sign-in failed for admin: Invalid login, please try again

The workflow installed Moodle with `Admin123!` and told the test to sign in with
`Admin#12345`. Two literals in one file drift apart the moment either is
touched, and these already had. There is one now, named in `env:` and used by
both the installer and the test.

Worth noting that the failure said what it was. The sign-in check added in
0.6.61 turned this from "the plugin's page does not contain the words it should"
— which sends somebody looking at the plugin — into "the sign-in failed", which
is where the problem actually was.

Run locally afterwards: **1 passed (2.6m)**.

### The worker run: four faults, one behind the other
Reproduced locally by running the workflow's own steps in order, which is the
only way each of these became visible — every one of them was hidden behind the
one before it.

**The service account was incomplete.** `create_user_record()` makes an account
with no name and no address, which Moodle calls "not fully set up" and for which
it refuses every web service call — reported as `Access control exception`, the
same words it uses for a missing capability. So the search went to the service
list and the plugin's capabilities and found nothing wrong with either. It never
showed before because the worker's only heartbeat was inside an attempt, wrapped
in error handling that swallowed it.

**`webservice/rest:use` was never granted.** Without it the account may not speak
the protocol at all, and every call is refused before the function is looked at.
Proved by calling `job_claim` — a function nobody had touched — over HTTP and
getting the identical message.

**The run stayed SCHEDULED.** Attempts of a run that is only scheduled count as
blocked rather than claimable, so the worker connected, authenticated, asked for
work and was correctly told there was none. That reads as an empty queue rather
than as a run nobody released.

**And a real one, found on the way:** `job_claim` fetched fifty candidate
attempts and then skipped the unusable ones. That works while unusable ones are
rare; on an installation with a few failed runs behind it, their attempts fill
the window and a perfectly good new run is never reached. The worker reports an
empty queue — true of what it was shown, false of the installation. Runs that
cannot hand out work are excluded in the query now.

### The end-to-end box is ticked by default
Somebody starting the worker workflow by hand almost always wants the end-to-end
job. Having to remember the box means the run that would have caught something
is the one that skipped it.

### Verification
PHPUnit 679 tests / 3599 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, both workflows parse, and the interface
run passes locally.

---

## [0.6.66] — 2026-09-18

The interface end-to-end job skipped itself.

### A condition for an input that does not exist
    if: github.event_name == 'workflow_dispatch' && inputs.run_e2e

I built this workflow from the worker job's scaffolding, which is how the
installation steps stay identical between the two — and the condition came with
it. The worker workflow has a `run_e2e` input; this one does not, so
`inputs.run_e2e` was always empty and the job skipped every time it was started.

It runs only on `workflow_dispatch`, so starting it is the consent the condition
was there to check. Removed rather than reproduced.

### Two inputs that did nothing
`persons` was offered on the form and never read by the test, which filled in
five whatever the person had chosen. It reaches the form now.

`keepvideo` controlled nothing and is gone. Video and trace are kept for every
run, with a comment saying why there is no switch: a recording that only exists
after a failure cannot answer "does the interface still work", which is the
question somebody starts this job to ask.

---

## [0.6.65] — 2026-09-18

Issue #85: everyday operation and technical recovery, kept apart.

### Five equal buttons asked the reader to diagnose
The progress step offered *start workers*, *reap*, *release orphans*, *kill
tasks* and *kill pipeline* side by side, all the time. That asks somebody to
know that a lease is not a claim, that reaping is not releasing, and which of
the five applies today — before they can act at all. Running an experiment
should not require learning the plumbing.

### One problem, one action
`recovery_advisor::advise()` looks at the installation and names the first thing
standing in the way, in the words of the thing that is not working:

    Run #195 was stopped after repeated failures. Nothing else will run
    for this experiment until it is dealt with.
    [ Show the error and the log ]

Others it recognises: sittings stuck because a process took them and stopped
reporting; sittings waiting with no process running; Moodle's task runner not
having run — that one recommends setting up cron rather than starting a worker
by hand, because starting one fixes this minute and not the next.

Ordered deliberately: a held run comes before a worker problem, since
everything else is downstream of it and restarting a worker would not help.

Nothing here is new capability. Every action it recommends already existed; what
it adds is the judgement about which one applies, which was being left to the
reader.

### Folded
The recovery section is a `<details>`, closed on an ordinary day and opened by
the page when the advisor has something to say. The five technical actions live
behind a second fold inside it, for whoever actually wants them. Measured: four
technical actions present, all behind the folds, one recommended action visible.

### Verification
PHPUnit 679 tests / 3599 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

---

## [0.6.64] — 2026-09-18

Issue #78: live progress at experiment, run and sitting level.

### One source, so nothing can disagree
`live_progress::snapshot()` computes the lot: the operational state, the overall
figures, a row per run, and what is happening this second. The page renders from
it and the poll serves it, so the first paint and every update after it come
from one place. The header saying one thing while the table said another was two
correct answers to two different questions, asked seconds apart.

There is no arithmetic on the JavaScript side any more. It sets text and widths.

### The states are narrower than "running"
`draft`, `starting`, `running`, `waiting`, `paused`, `blocked`, `aggregating`,
`finished` — and the ones that need a reason carry one:

    BLOCKED — Run #195 was stopped after repeated failures.
    Overall: 0 / 25 (0%)
    #195  0 / 25  0% (held)
    Right now: 0 workers, 0 in progress, 15 waiting, 0 done, 10 failed

**RUNNING requires sittings actually in flight**, not a worker existing
somewhere. A worker that has been launched and has not reported is STARTING. A
run with work queued and nobody playing it is WAITING, with the reason named —
no worker running, or workers busy elsewhere. "Simulation running" beside "0 in
progress" is the contradiction all of this exists to prevent.

**And 99% is the ceiling until it is really done.** Rounding 249 of 250 up to
100% tells somebody the run is over while a sitting is still playing.

### Polling
Two seconds while the tab is being looked at, thirty when it is not, and an
immediate poll on coming back — so returning to a tab shows the current state
rather than one up to thirty seconds old. A hidden tab polled at full rate costs
the server requests nobody reads and, on a laptop, battery.

### Verification
PHPUnit 679 tests / 3599 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, AMD built, 1141 strings per language.

---

## [0.6.63] — 2026-09-18

Issue #92, and the CI failure my last fix caused.

### The CI job, again — and this one was mine
The reported log:

    Invalid format '# experiment course: 2'

That line is mine. I added it last release as a diagnostic, and the step
redirects the script's entire output into `$GITHUB_OUTPUT`, where anything that
is not `key=value` is a parse error. I fixed a job and broke it with the fix.

Diagnostics go to stderr now. But the real correction is in the workflow: it
filters with `grep -E '^[a-z_]+='` instead of trusting the script, because
Moodle's own fatal errors also go to stdout and no amount of care inside the
script makes that safe. The full output is logged in a separate step, so
nothing is lost.

**And the failure hiding behind it:** `local_catquizlab_e2e_token()` called
`create_role()` unconditionally. It worked exactly once per installation; the
second run hit the unique shortname and died with "Error writing to database" —
a message that says nothing about a role, and which then went into the output
parser too. The role and the service membership are reused when they exist.
Verified by running it twice in a row.

### #92 — a run that fails ten times the same way now stops
A run whose sittings all fail for one reason keeps failing for that reason.
Retrying the eleventh produces an eleventh identical failure and some more
minutes of a browser's time, while the experiment goes on reporting itself as
running — so somebody watching sees progress that is only the failure counter
moving.

After ten consecutive failures the run is held, the experiment goes to
**BLOCKED**, and the remaining sittings stay queued and out of reach rather than
being spent on a known failure. Measured: ten failures, run held, five sittings
held back, experiment blocked.

**The cause, once:** errors are normalised — attempt ids, paths, hashes and
timestamps stripped — and grouped, so ten reports of one fault read as

    Division by zero (×10)

rather than as ten separate problems burying the one line somebody needs.

**Reading comes before retrying.** The card's action is *Show the error and the
log*, which links into step 5 filtered to that run. *Clear the errors and
continue* sits after it, because pressing it without looking produces the same
ten failures. Measured: 10 sittings requeued, run back to READY.

The trip and the reset are both recorded as `run_autopaused` and `run_resumed`,
with the failure count and the last error.

### Verification
PHPUnit 679 tests / 3599 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1120 strings per language.

---

## [0.6.62] — 2026-09-18

Issues #93 and #94 — both consequences of my own earlier changes.

### #93 — a rotation limit was stopping experiments
A worker plays a set number of sittings and exits. That is a resource setting:
how long one browser process lives. It says nothing about the experiment, and
until now it stopped one — the next worker came with the five-minute scheduler
tick, so an experiment with hundreds of sittings queued sat idle because a
browser reached its configured limit.

A worker reporting that it is stopping now triggers an immediate replacement,
but only when one is actually needed: work still claimable and nobody left to
claim it. Two workers started because one rotated would be a different bug.

**And rotation no longer reads as a stall.** `summary()` counts `starting`
separately from `live`, so the run card can say *Simulation running, worker being
replaced* rather than *waiting for a worker* — which would have somebody
investigating a setting that is working exactly as configured.

### #94 — the header and the table disagreed by construction
The live poll asked about the whole installation (`args: {}`) while the table
beside it showed one experiment. They were answering different questions a few
seconds apart, and the difference looked like a bug in the numbers.

The poll takes the experiment in view and returns one snapshot: the experiment's
own figures, and a row per run carrying `state`, `done`, `total`, `percent`,
`open` and `failed`. Every verdict comes from `status_report::run()` — the same
service that renders the page — so a row updated by a poll and a row drawn by a
page load say the same thing because they came from the same place. There is no
second opinion about a run's state on the JavaScript side.

    Experiment: finished 10/10 (100%)
    Run 186: Run finished  10/10 (100%)

**A failed poll is now said rather than swallowed.** It used to stop silently
after one error, leaving somebody watching a page that had quietly stopped being
live — reading stale numbers as current ones. After three consecutive failures
it says so and stops.

### Verification
PHPUnit 679 tests / 3598 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, AMD built, 1113 strings per language.

---

## [0.6.61] — 2026-09-18

An interface end-to-end run, and the defect it found on its first honest pass.

### Two buttons that did nothing
`runs.php` guards its action handling with:

    if ($action !== '' && $runid > 0) {

The experiment-level actions added in 0.6.56 — **Prepare experiment** and **Run
experiment** — sit inside that block and carry an experiment id and no run id.
They were never reachable. The buttons rendered, the forms posted, the page came
back without a word, and the experiment stayed a draft with no runs.

Called through the façade the same preparation worked perfectly:

    prepare: ok=true state=ready 1/1

Code correct, interface dead. No unit test and no CLI smoke test could see
that — which is the entire argument for this run existing.

Moved ahead of the run-scoped block. Measured through a real POST:

    Experiment prepared: 1 of 1 runs ready.
    Runs afterwards: 1

### The run
`.github/workflows/ui-e2e.yml`, **manual only**: it installs Moodle, provisions
an experiment and plays five people's sittings through a real browser, which is
minutes of runner time for a question nobody asks on every push.

Everything happens through the interface. No CLI script sets anything up, no SQL
seeds the queue. The parameters are entered in the form: 15–20 questions per
test, 3–5 per scale, standard error 0.3–2.5, no time limits, five simulated
people.

    1 passed (7.2m)
    UI smoke: finished | attempts: {"planned":10,"collected":10}

Video, trace and screenshots are kept for **every** run, not only failures: a
passing run is what somebody wants to watch when they are asking whether the
interface still works, and a recording that only exists after a failure cannot
answer that. All of it, plus the HTML report and the Moodle, cron and worker
logs, is uploaded as one artifact.

### Eleven runs to get there
Each failure was a real obstacle: collapsed form sections, CAT-engine links
matching the same words, two `.nav-tabs` on one page, a navigation button caught
by `.first()` when submitting, a swallowed sign-in error, the experiment never
selected in the shell, and finally no cron — without which a queued experiment
correctly waits forever and the test times out on a system that is working.

Two were fixed in the plugin rather than in the test: the step tabs now carry
`data-region="catquizlab-steps"`, because matching on a class name is matching
on a coincidence.

### The worker end-to-end job
Both failures from the reported logs are fixed. `e2e_prepare.php` creates the
experiment course when none is configured — on a fresh CI installation the
setting points nowhere, and the job died at `stage:container`. And its errors
are emitted as a single-line `setup_error=…`; the previous message contained
colons and broke `$GITHUB_OUTPUT`, so the job reported a parse error instead of
the cause.

### Verification
PHPUnit 679 tests / 3598 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, both workflows parse, and the interface
run passes against this instance.

---

## [0.6.60] — 2026-09-18

Issue #90, and a counting mistake in the smoke test that was mine.

### The thirteen questions were never thirteen
Raising the smoke test's bar from 2 answers to 15 made every strategy fail at
exactly 13, against every budget, every standard-error floor and every pool
size. That stability is what a real constraint looks like, so I went looking for
one: through `maximumquestionscheck`, through `filterbystandarderror`, through
the per-subscale minimums, through the engine's test configuration.

All of it was configured correctly. The attempt had answered **twenty**
questions:

    adaptivequiz_attempt: questionsattempted = 20
    QUBA slots:                                20
    catquizlab trace:                          13 "steps"

Thirteen is the number of fields the trace records about an attempt —
`finaltheta`, `finalse`, `items`, `responses`, `nitems`, `stopreason`, and so
on. I had counted the keys of the trace object instead of reading its `steps`
field. The engine was right, the plugin was right, and the test was wrong in a
way that looked exactly like a defect in both.

Worth the detour: the investigation confirmed that the per-subscale floor
protects only the main scale from being dropped, which is real and worth knowing
even though it was not the cause here.

### The gate, with 15 answers required
    classic   20 questions   Reached maximum number of questions   PASS
    allsubs   20 questions   Reached maximum number of questions   PASS
    balanced  20 questions   Reached maximum number of questions   PASS
    fastest   15 questions   You ran out of questions              PASS
    relsubs   20 questions   Reached maximum number of questions   PASS

`--minanswers` is a parameter now, defaulting to 15, and each run reports **why**
the attempt stopped. `fastest` stopping at exactly the minimum because it ran
out of suitable items is the kind of thing that is worth seeing rather than
inferring.

### #90 — the fifth tab
**Logs.** One chronological list from the four places this plugin records: the
debug trace, the per-run execution log, Moodle's ad-hoc task table and the
worker reports. Each was correct and none was complete, so answering "what
happened" meant reading all four and merging them by hand.

    2026-09-18 10:54:56  lifecycle  run=108 attempt#1 stage_started stage=attempts
    2026-09-18 10:54:56  lifecycle  run=108 attempt#1 stage_completed queries=4
    2026-09-18 10:55:48  task       queued aggregate_results run=108 due=due now

Filterable by time window, channel, run and free text. The filtered selection is
rendered as a single `<pre>` block so that selecting it gives the text rather
than the markup — a log somebody has to reformat before sending is a log that
arrives incomplete — with a download for selections too long to select by hand.

### Verification
PHPUnit 679 tests / 3598 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1111 strings per language. All five
strategies pass the 15-answer gate against this instance.

---

## [0.6.59] — 2026-09-18

Issue #89: an experiment played from definition to results, as a gate.

### Why this and not another unit test
Every part of this plugin was tested and the whole did not work. A worker that
played exactly one attempt, a heartbeat refused since 0.6.14, a status card
claiming a simulation that was not running: none of those were visible to a unit
test, and all of them were obvious the moment anybody watched an experiment try
to run.

`cli/smoke.php` watches. It defines an experiment, prepares it, starts a worker,
waits for real attempts against Moodle's own question engine, aggregates, and
checks the numbers — failing at the first step that does not hold.

### Measured, on this instance
    == CatQuizLab smoke test: classic ==
      Setup complete.
      Prepared 1/1 runs.
      2 attempts queued.
      Worker started and reported.
      2 collected, 0 failed. (65.0s)
      Every collected attempt answered at least 13 questions.
      28 result rows.
      bias 0.0545 · mae 0.4220 · correlation 1.0000 · meanlength 12.0000

    PASS: 2 attempts played, 2 with estimates, 28 result rows.

**Thirteen questions per attempt**, not one: the second question is the first
that depended on how the first was answered, which is the mechanism under test.
Answering one and stopping would pass a naive check and prove nothing about an
adaptive test.

All five strategies, run one after another:

    classic  PASS    allsubs  PASS    balanced PASS
    fastest  PASS    relsubs  PASS

### A failure that was mine, not the plugin's
`allsubs` failed the first time I ran it — because I had started two smoke tests
at once. They defer each other's queues and compete for worker slots, so each
waited out its timeout on the other's work. A strategy got an undeserved FAIL
and I nearly went looking for a defect that was in the test.

The script takes an exclusive lock now and refuses to run beside itself, and
`cli/smoke_all.sh` runs the strategies sequentially for the same reason.

### In CI
Added to `worker-e2e.yml` after the existing single-attempt check, with the
smoke logs and the worker logs collected on failure — the Moodle exception, the
attempt and the stage, which is what the issue asked to keep.

### Verification
PHPUnit 677 tests / 3595 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The readings above are from real runs
against this instance, not from the test suite.

---

## [0.6.58] — 2026-09-17

Issues #86, #87 and #88. #89 is not done — see below.

### #88 — the one that was mine
0.6.36 added `request_stop()` so that deleting an experiment asks a worker to
finish and leave. It never cleared the flag. Reusing a worker id reset the
status, the pid and the heartbeat and left `stoprequested` standing, so the new
worker was granted a stop it had never been asked for, at its first heartbeat —
and finished after one attempt with hundreds waiting.

`acquire_slot()` now clears everything belonging to the process that held the
identity before: the stop flag, the current attempt, the worker state. Measured:
stop requested, released, restarted, flag gone.

The worker also says why it stopped — `queue-empty`, `max-jobs`,
`stop-requested`, `fatal-error`. "Finished; played 1 attempt(s)" beside 250
waiting is alarming or routine depending on the reason, and the log said nothing
either way.

### #87 — a stopping worker was recorded as running
`report()` wrote `STATUS_RUNNING` whatever the worker said about itself, so a
process that had reported `stopping` and exited showed as idle and live with its
slot apparently taken — and the next start could be refused by a worker that no
longer existed. A worker reporting that it is stopping is now recorded as
stopped, holding no attempt. Measured: `live=1` while working, `live=0` after.

### #86 — the error message, not the navigation
`describePage()` took the first 200 characters of the body, which on a Moodle
error page is the skip link, the site name and the breadcrumb. The failure
reported `page="Zum Hauptinhalt Client01 Startseite…"` and said nothing about
what went wrong.

It now reads `.errormessage`, `.core-error-message`, `#region-main .alert-danger`
and the rest before falling back, and reports the error, the error code and the
debug block separately. Tokens, session keys and anything that looks like one
are redacted, because an error report is a thing people paste into issues.

### #89 — not done
The end-to-end gate over a multi-question attempt across every strategy is not
built. A worker run against this instance did play attempts through to
collection, and the `played 1 attempt` pattern is gone — it played three — but
that is an observation, not the gate the issue asks for. It stays open.

### Verification
PHPUnit 677 tests / 3595 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, worker JS syntax clean.

---

## [0.6.57] — 2026-09-17

Issues #80 and #81 — and the reason both were possible.

### #80 — "started" meant a shell command returned
`launch_pool()` counted a launch the moment `exec($command . ' &')` returned.
That means the shell was asked to start something. It does not mean Node ran,
that Puppeteer found a browser, or that the worker reached Moodle — and counting
it anyway is why **"1 worker started"** appeared beside **"250 claimable, 0 in
progress"**.

The worker says so itself now: it registers as soon as Node, Puppeteer and the
web service have all worked, and the launcher waits up to eight seconds for that
before counting anything. A worker that never reports has its slot released and
its last output kept, because a worker that dies on startup has already said
why.

Measured: a deliberately broken worker returns `launched=0, no-handshake` and
leaves no registry row. A working one returns `launched=1` in 0.8 seconds.

### The heartbeat had never worked
Making the handshake explicit exposed why this was possible at all.
`local_catquizlab_worker_heartbeat` was declared as an external function in
0.6.14 and **never added to the worker's service**, so every heartbeat a worker
ever sent came back `Access control exception`. The worker's own error handling
swallowed it — a missed heartbeat is not worth abandoning an attempt over — so
nothing ever looked wrong.

The consequence: workers never reported, and their liveness was read from the
registry row the launcher itself had written. Every "worker is alive" this
plugin has displayed was the launcher agreeing with itself.

### #81 — "Simulation running" now means simulation is running
The run card showed *running* whenever any worker was live, so a run could read
`running, 0%` beside `250 claimable, 0 in progress` — which cannot both be true,
and the one a person acts on is the second.

It asks whether **this run's** attempts are being held by a worker right now.
When none are, it says `Prepared, waiting for a worker`, which is true whether
the workers are busy elsewhere, still starting, or about to pick this up.
Measured both ways.

### Verification
PHPUnit 677 tests / 3595 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, worker JS syntax clean.

### Still open
#78 — live progress at experiment, run and sitting level.

---

## [0.6.56] — 2026-09-17

Issues #76, #77 and #83: the two actions, in the interface.

### #83 — one start, and the machinery below it
Step 3 leads with a single card: the experiment's state, its progress, and
whichever of the two buttons applies — **Prepare experiment** or **Run
experiment**. The per-run and per-worker controls are all still there, below it.
They are recovery, and offering them as peers of the one action anybody normally
wants is what made operating an experiment feel like operating machinery.

### #76 — preparation as one process
The button runs `experiment_runner::prepare()` over every run of the experiment
and reports one verdict. Blockers name the run, the cell and the stage — the
first three, because a wall of thirty is not more informative than three and a
count.

### #77 — a queue that survives cron
`local_catquizlab_execqueue`: experiments waiting their turn, in the order they
were asked for, advanced by the pipeline tick.

Measured:

    queue 36 → position 1
    queue 69 → position 2
    queue 36 again → already-queued
    advance → started 36
    advance → started 0 (busy)

**A table, not a list in memory**, because a queue a task holds forgets
everything the moment cron restarts, and somebody who lines up five experiments
before going home would find none of them had run.

**Strictly one at a time**, because two experiments running together share the
worker pool: each takes twice as long and neither had the machine to itself,
which for a timing-sensitive simulation is a measurement error rather than a
scheduling preference.

Readiness is checked again when an entry reaches the front, not only when it was
queued — an experiment can be reset or fail while it waits, and one that has is
skipped with a reason rather than stalling the line behind it.

### Verification
PHPUnit 677 tests / 3595 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1098 strings per language.

### Still open
#78, #80 and #81 — live progress at three levels, and the status-truth pair.

---

## [0.6.55] — 2026-09-17

Issue #75: two actions, and the state model they need.

### The premise
Everything this plugin does for a person reduces to *prepare this experiment*
and *run it*. Which background task advances which run, which worker claims
which sitting, what state a queue is in — all of that the plugin has to know and
nobody should have to decide. The interface asked anyway, one button per
internal step, so operating an experiment meant understanding its machinery.

### `experiment_runner::prepare()`
One call takes an experiment from a definition to queued sittings: validate,
create the runs, provision each one, enrol the people, check access, queue the
attempts. Measured on a two-run experiment: **2 of 2 ready, 4 attempts queued,
5.4 seconds** — and a second press changes nothing, because pressing a button
twice is what people do when the first press seemed not to work.

**Validation happens before any mutation.** A definition that cannot be read
leaves nothing half-built: tested with broken JSON, zero runs created.

**Blockers name the run and the stage.** A bare "provisioning failed" for an
experiment of thirty runs is not something anybody can act on.

### Three states instead of thirty
`draft`, `preparing`, `ready`, `running`, `finished`, `blocked` — for the
experiment, derived from its runs. The per-run statuses stay exactly as they
are; they are the plugin's bookkeeping, and reporting them as the experiment's
state is how somebody ends up reading a table of thirty rows to answer one
question.

A failure anywhere blocks the whole experiment, deliberately: a result over the
runs that happened to work is a different quantity from the one that was
designed.

### What this is not
The internals are untouched — same services, same tasks, same stages. This is a
façade over them. It is also not yet wired into the interface: that is #76, #77
and #83, which come next.

### Verification
PHPUnit 674 tests / 3579 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

---

## [0.6.54] — 2026-09-17

Issues #79, #82 and #84.

### #79 — the self-test that had never run
`operations.php` had **two** handlers for `action=selftest`. The first, older
one ran the browser launcher and returned; the end-to-end self-test added in
0.6.35 sat thirty lines below it and was never reached. PHP does not warn about
this and a reader does not notice it.

Removing the first exposed a second fault in the second: it called
`\core\session\manager::restart()`, which does not exist. The handler threw on
its first real use — 0.6.35 said the self-test was measured, and it was, from
the CLI. Through the button it had never worked.

Both fixed. Measured through the browser: the button now runs the six real
checks and reports what it finds.

A third thing fell out of it: installing a browser and running the self-test
shared one session slot and produce different shapes, so whichever ran last was
read as the other. Separate slots now.

### #82 — two times, now labelled
The task table showed the last run and the next run side by side with no
headings. They say opposite things about whether something is wrong, and a
reader had to guess which was which. `Task | Last run | Next automatic run`.

### #84 — nothing is a state, not an empty page
With no results the overview returned an empty string, leaving filter controls
above nothing — which reads as a broken page rather than as "there is nothing
yet", and those need different responses. It now says so, explains what produces
results, and links to step 3 where the answer to "why is there nothing" actually
is.

### Verification
PHPUnit 669 tests / 3565 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1083 strings per language.

### Still open
#75, #76, #77, #78, #80, #81 and #83 — the two-step execution architecture and
the status-truth issues. Those are a redesign of how a run is started and
watched, not corrections, and they are not started here.

---

## [0.6.53] — 2026-09-17

Issues #63, #64 and #65 — the last three from the audit.

### #63 — the recording is governed, not just switched on
**Its own capability.** `local/catquizlab:debug`, `RISK_PERSONAL`, managers only.
The recording holds what every operator did, with parameters; running
experiments is not a reason to read that. An operator with `:execute` and
without `:debug` sees no console — tested.

**Bounded by age as well as count.** Seven days, beside the 2000 entries. A quiet
installation kept two thousand entries for months, and a record of what somebody
did in June is not diagnosis, it is a log of colleagues nobody asked for.

**A download.** The console answers "what just happened" on screen; the export
answers "here is what happened" to somebody who is not at the screen — with the
site, the versions, the level and the retention policy beside the entries. Same
redaction, because the secrets were removed on the way in.

### #64 — the PHP path, chosen or typed
Several PHP versions on one server is the normal case after an upgrade.
`php_cli_candidates()` finds them all and reports what each says it is:

    /usr/bin/php      PHP 8.3.6 (cli)
    /usr/bin/php8.3   PHP 8.3.6 (cli)

Non-CLI binaries are left out rather than offered, because an FPM binary runs
and then behaves differently enough that a task using it fails in ways nobody
traces back here.

A typed path is validated before it is stored — absolute, present, executable,
answering, and actually CLI — each with its own message. An unvalidated path
becomes a scheduled task that quietly does nothing, which is the failure the
whole check exists to prevent.

### #65 — deep deletion takes its own accounts
A hundred simulated students left in the user list is something, and deep
deletion promises to leave nothing. Enrolments and accounts now go with it.

**Only its own.** Ownership is read from the run number this plugin stamps into
the usernames it creates. Tested in both directions: `catlab_r82_p1` goes,
`a_real_person` enrolled in the same course stays. Deleting a real user because
they happened to be in an experiment course would be unforgivable.

### Verification
PHPUnit 669 tests / 3565 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1077 strings per language.

Every issue from the 2026091703 audit is now addressed.

---

## [0.6.52] — 2026-09-17

Issues #66, #67 and #61.

### #66 — a root existing is not a tree being sound
`existing_scales()` checked that the root scale still existed and reused the
tree on that alone. A run whose subscales were half deleted has a root, and
reusing it means materialising into a shape the engine cannot serve — which
surfaces much later as items it will not hand out.

It runs the same consistency check the interface does, and rebuilds when the
tree fails it. Measured: a healthy tree is reused; deleting one subscale from
the engine makes the next call refuse and rebuild.

**Structure only, not the blueprint comparisons.** `scale_health` reads the
expected shape from the run's manifest while provisioning is handed a blueprint
as an argument, and the two can legitimately differ. The first version compared
everything and broke idempotency for exactly that reason — the existing test
caught it, and the fix is to check what is actually broken (one root, one
context, engine scales present, unique nodes, valid parents, no cycles) rather
than what merely differs.

### #67 — the contexts went with the generations
`scale_inventory::cleanup()` deleted the abandoned scales and left their CAT
contexts standing. A context with no scales is invisible in every list and still
counts as a context — the engine's own selection walks them.

They are removed now, and **only when empty**: another run may share one, and a
shared context deleted from under it is a worse failure than a leftover.
Measured: two generations cleaned, one context removed, the shared one left.

### #61 — what the log says about a task
Every ad-hoc task now reports its task row id, its retry delay and its remaining
attempts. A failure on a third attempt waiting out an eight-hour delay is a
different situation from a first attempt, and the log said the same thing about
both. The id is stored on the run log row; the delay and attempt count travel
with the trace.

### Verification
PHPUnit 666 tests / 3544 assertions, Behat 32 scenarios / 235 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

---

## [0.6.51] — 2026-09-17

Issues #52, #54 and #55: each step shows its own step.

### The plan step showed three other steps
`manage.mustache` carried the experiment course, an environment listing and the
run table. All three describe a different part of the process, and a reader on
the plan could not tell which step they were on because the plan answered
questions belonging to two others. Removed — the plan is now experiments, and
the actions that create them.

### Preparation had six cards, four of them second copies
Workers, tasks, the queue and the active runs were on the preparation tab **and**
on step 3. Not misplaced: duplicated, and competing with the originals. Whoever
changed one would have had to remember the other.

Preparation is two cards now — the wizard and the self-test — which is what
"can this installation run anything" needs, and nothing else.

### The experiment course moved rather than vanished
Taking the container block out of the plan removed the only way to set the
experiment course, which is not a tidy-up but a loss. It lives in preparation
now, beside the wizard that creates it: `Experiment course: … Change` when one
is set, `Choose an experiment course` when none is.

The Behat suite caught this, not me.

### The scenarios moved with the content
Six scenarios asserted the old layout. They assert the new one — following the
tab to where the thing now lives — rather than asserting what the interface used
to look like. The one that looked for an "All runs" link out of the plan now
uses the tab, because the plan no longer lists runs and has nothing to link out
of.

### Verification
PHPUnit 666 tests / 3544 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1069 strings per language.

---

## [0.6.50] — 2026-09-17

The 2026091703 audit: #71, #58, #74, #73, and #53/#72.

### #71 — the last broken action path
`status_report::pipeline()` still handed the bare `tasks.php` URL to a card that
renders an action with no `command` as a link — so the one button on the card
that says "nothing is running" led to a request `tasks.php` rejects for want of
an action. It carries the full posted contract now, and the card passes
`classname` through for task actions.

### #58 — a table that never existed
The audit found `local_catquizlab_subscale` missing from the reset, and it was
right that it was missing. It is also not in `install.xml`, not in any upgrade
step and not in the database: four places named it, each behind a
`table_exists()` guard, so they had always been dead.

Dead code that makes an audit believe a reset leaves results behind is worse
than no code. All four references removed.

### #74 — one layer fewer, and the declensions
`Auftrag zur Testbearbeitung` was still a second name for a Testbearbeitung, so
the layer is gone. `geclaimt` became `übernommen`. And the declensions the blunt
pass left: `Anteil der simulierte Testbearbeitungen`, `Für diesen simulierten
Testbearbeitungen`, `einen simulierte Testbearbeitung`.

### #73 — the CLI hint is gone from the interface
    Noch keine Versuchsdurchläufe definiert. Mit dem CLI (cli/sweep.php) …

Sending somebody to a shell, from a GUI whose whole point is not needing one,
contradicts the process model printed three inches above it. It now says where
in the interface runs are made.

### #53/#72 — order, fallback, and dead calls
The shell reads **title → tabs → selector → status**: the status describes the
experiment the selector chose, so it follows it.

An `experimentid` for an experiment that no longer exists falls back to all
experiments, rather than scoping the reader to nothing and looking like a broken
query instead of a stale bookmark.

And the second `shell::render()` calls in `experiment.php` and `compare.php` are
gone. The render guard made them harmless, which is exactly why they were worth
removing: a call that only works because something else suppresses it is a trap
for whoever removes that something.

### Verification
PHPUnit 666 tests / 3568 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, every template example context
parseable.

---

## [0.6.49] — 2026-09-17

The 2026091701 audit: #71's three remaining faults, and #74's.

### #71 — the method was fixed, the targets were not
Three faults, all mine, all from converting links to forms without following
each one to its handler:

**Pause and resume posted to the wrong controller.** The form's action was
`index.php?tab=setup` while `pauserun` is handled in `operations.php`. Correcting
the verb and leaving the target is half a fix.

**"Run now" was still a link in `operations.mustache`.** I converted the copy in
`progress.mustache` and not this one — and since the URL had deliberately lost
its `action` parameter, the link now led to `tasks.php` demanding a parameter it
was no longer given. The visible button was broken in a way it had not been
before the fix.

**The status card's data contract was one-sided.** The template expected `url`,
`command`, `runid` and `sesskey`; `status_report` still supplied only `label`
and `url`, so the forms posted no action at all. It supplies the full set now
for the two actions that change state, and the card renders a plain link for the
two that only navigate — a form for a navigation would post nothing and mean
nothing.

Measured in a browser: pressing "Run now" returns **"The task ran."**

### #74 — one object, one name
`Arbeitsauftrag` was my own coinage for what the glossary calls a
Testbearbeitung, and two names for one object is the defect a glossary exists to
prevent. Gone, along with the last `Sweep`.

**And one bad translation worth naming: `Node` had become `Knoten`.** Node.js is
a proper noun; `Knoten` is what a scale tree has. Somebody reading "Knoten muss
vorhanden und ausführbar sein" would look for the wrong thing entirely. Three
strings fixed.

Plus the grammar the blunt pass left: "eine Teilversuch", "alle eingereihten
simulierte Testbearbeitungen", "die Simulationsprozess-Registry".

### Verification
PHPUnit 666 tests / 3568 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1069 strings per language. Every form
on the operations and progress views posts to the file that handles it —
checked by rendering them and reading the targets.

---

## [0.6.48] — 2026-09-17

Issue #62: the queries, taken apart and reduced where they are mine.

### Where they actually go
Measured per item, separately:

    Moodle's save_question():   27 queries
    question category lookup:    1
    setting the ID number:       4
    registering with the engine: 4
    the rest of materialising:  ~3

Twenty-seven of about thirty-nine are Moodle's own question API. That is the
half of this that is not a defect here, and knowing it stops the effort going
into the wrong place.

### What was reducible, reduced
The **category lookup** fetched the same row once per item; it is the same
category for every item on a scale. Held for the request.

The **ID numbers** cost four queries each — two lookups and a uniqueness check
per item — to write a label. They are now written together once every question
exists: one join for all the entries, one read of the labels already taken, then
the writes.

The **engine verification** moved from once per item to once per scale, and the
answer names the items the engine cannot see, so nothing about locating a
failure was traded away.

    before: 38.9 queries per item
    after:  35.3 queries per item

A ninth, not a tenth of what was reported. Against fourteen thousand items that
is roughly 545,000 → 494,000 — an improvement, and not a solution.

### A regression, caught by measuring the right thing
The first version of the batching wrote no ID numbers at all: 0 of 120. The
query count looked better precisely because the work was not being done. The
flush had been inserted at an anchor that no longer existed and silently did
nothing. Measured again after fixing it: 120 of 120, at 35.3 per item.

Worth stating plainly, because "faster" and "not doing it" produce the same
number.

### The budget
Now 40 per item, just above the measured 35.3. The previous rate of 38.9 would
fail it, which is the point: this plugin's share is caught growing rather than
absorbed into core's.

### What is not done
The 27 queries inside `save_question()` are untouched. Reducing them means
writing question rows without Moodle's question API — plausible for synthetic
items, and a decision about coupling to core's schema rather than an
optimisation. It is not made here.

So #62 is better and not finished. If it is closed, it should be closed on the
measurement and the reduced share, not on the total.

### Verification
PHPUnit 666 tests / 3568 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Both rates above are readings from this
instance on a 120-item pool.

---

## [0.6.47] — 2026-09-17

The 2026091617 audit, worked through. #58, #71, #53/#72, #73, #74, and an honest
answer on #62.

### #58 — reset and rerun never reported success
`start()` returns `started`; `reset_and_rerun()` read `ok`. Every successful
restart came back as a failure — while the run had in fact restarted, so the
message and the database disagreed. Measured after the fix: `ok=true`, status
SCHEDULED.

### #71 — six state changes sat behind links
Pause and resume, run-a-task, and the action on every status card were `<a
href>` with `action=` in the URL. A state change behind a GET is one a
prefetcher, a crawler or a back button can make on somebody's behalf, and
pausing a run somebody is watching then looks like a bug in the plugin.

All posted now, the handler refuses `pauserun`/`resumerun` over GET, and a test
renders every template and fails on any `<a href>` carrying an action. Measured:
6 such links before, 0 after.

### #53/#72 — one place to start an experiment
`+ New experiment` now appears on the plan step and nowhere else — measured
across all four steps — and the separate primary button in `manage.mustache` is
gone. Two places to start one is two places to check when somebody cannot find
it.

### #73 — the real position, not the open tab
`here` was set by tab, so the progress step marked five stages at once as "you
are here" — which tells somebody nothing they did not know from the tab they
clicked. `reached_stage()` derives it from the runs: scheduled means preparing,
ready with nothing collected means queued, running means simulating, all
finished means evaluating. Measured: exactly one stage marked, and the right
one.

### #74 — the rest of the glossary
36 more strings: Versuchszelle → Teilversuch, provisionieren → technisch
vorbereiten, and Draft, Stage, Blueprint, Root-Scale, CAT-Context, Queue,
Preflight, Readiness and Recovery out of the German interface.

### #62 — what the queries actually are
Moving verification from per item to per scale changed the rate by almost
nothing, so the parts were measured separately:

    registering one item with the CAT engine:  4 queries
    purging the engine cache:                  0 queries
    asking the engine for a scale's items:     3 queries

Of about 39 queries per item, **4 are this plugin**. The rest is Moodle's own
question creation. The reported 549,727 against fourteen thousand items is
therefore very largely core's cost and not a defect here — worth knowing before
anybody optimises the wrong thing.

The budget is now 45 per item rather than 60: just above the measured rate, so a
change in this plugin's share is caught instead of being absorbed. That is not a
reduction of the number, and the issue should not be closed as one. Reducing it
further means going around Moodle's question API, which is a decision, not a
tidy-up.

### Found by the tests, not by me
Restricting `+ New experiment` to the plan step put it inside the
`hasexperiments` block, so an installation with no experiments had no way to
make one. The Behat scenario that caught it is called "The empty registry offers
a way forward instead of a dead end", which is exactly what I had broken.

### Verification
PHPUnit 666 tests / 3568 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1069 strings per language.

---

## [0.6.46] — 2026-09-17

Issue #70: the audit, re-run against what is there now.

The audit judged 0.6.29 and found one issue closeable. It set the right
standard — "practical functionality and usable operation, not the mere presence
of classes or strings or changelog claims" — so this does not answer it with a
changelog. Every claim was measured against the running code.

Fifteen of sixteen held. Two did not, and both are fixed here.

### `+ Neues Experiment` was never in the selector
#53 asked for it beside the experiment dropdown and it was never added. Looking
for it on another tab is how somebody ends up making their second experiment by
editing their first.

### A verdict without its codes
`scale_health::check()` returns machine-readable failure codes — except on the
early path for a run with no scale tree, which returned no `codes` key at all.
A caller branching on them would have to know which return path produced the
verdict, and "no codes key" is not the same as "no failures". Every path carries
them now.

That one is worth noting: it was added in 0.6.37, the focused tests passed, and
it took a check written from the outside to find it. Which is the argument for
writing checks from the outside.

### The audit is a test now
`tests/audit_test.php` checks the promises at the seam where each would break:
one shell per request, the selector under the tabs, six preparation stages, the
PHP path gating the pipeline and not the engine, the database refusing a second
root, health verdicts carrying codes, one correlation id across both logs, and
deleting having its own `RISK_DATALOSS` capability.

Deliberately shallow — one check per claim — because its job is to notice a
promise regressing, not to re-test what the focused suites cover.

### Verification
PHPUnit 658 tests / 3561 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, every template example context
parseable.

---

## [0.6.45] — 2026-09-17

Issue #73: the process, explained where somebody is standing in it.

### The gap
The interface shows a queue, a task, a worker and a run without saying how they
follow from one another. Somebody can read every panel on every tab and still
not know what happens first, what produces what, what runs by itself, or when
results appear.

### Eight stages, folded away
On every tab, behind "How does this work?":

    1. Define the experiment              waits for you
    2. Create the variants                waits for you
    3. Prepare each run technically       runs by itself   ← you are here
    4. Queue the test sittings            runs by itself   ← you are here
    5. Simulate the test sittings         waits for you    ← you are here
    6. Collect the data                   runs by itself   ← you are here
    7. Combine the results per run        runs by itself   ← you are here
    8. Evaluate the experiment            waits for you

Each says what it produces — "two strategies by three pool variants is six
sub-experiments; at five replications that is thirty runs" — and whether it is
waiting for a person. Those two are what somebody needs from a status they do
not recognise, and neither was anywhere in the interface.

It is closed by default: a reader who knows the process should not scroll past
it, and one who does not should not have to go looking.

### Verification
PHPUnit 652 tests / 3548 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

### A note on testing this one
Checking it in a browser produced `Section error!` on every page. That is what
Moodle says when a plugin's `settings.php` has not been loaded — which happens
when the version in version.php is ahead of the version in the database. The
plugin was fine; the upgrade had not been run. Worth writing down, because the
message names a section and the cause is a pending upgrade.

### Still open
#70 — the code and issue audit.

---

## [0.6.44] — 2026-09-17

CI fixes for 0.6.43.

### A duplicated upgrade block
`moodle-plugin-ci savepoints` failed:

    ERROR: Detected multiple 'savepoint' calls for version 2026091604

A whole upgrade block had been pasted in a second time. It is idempotent, so it
did no harm on a site that ran it — but two savepoints for one version means a
step that can run twice, and the check exists because that is usually not
harmless.

Removed, and a test pins it: one savepoint per block, each matching its own
condition, ascending, none claiming a version the plugin has not reached. Run
against a deliberately duplicated block it reports
`Duplicate savepoint versions: 2026091604` and fails.

### PHPUnit on Moodle 5.x
Six access-readiness tests failed on every 5.x job and passed here:

    null value in column "questioncategory" violates not-null constraint

The adaptive-quiz generator builds its own question pool when none is given, and
what that produces is null on 5.x. The tests pass an explicit category now.

This is the second finding this month that a one-version local environment
cannot see, and both surfaced only in CI. Worth remembering when a change looks
green locally.

### Verification
PHPUnit 648 tests / 3514 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, all templates pass the Mustache linter,
upgrade savepoints unique and ordered.

### Still open
#70 (code and issue audit), #73 (explaining the process), #74 (German
terminology).

---

## [0.6.44] — 2026-09-17

CI fixes, and #74: the agreed German terminology.

### CI — two real defects, not flaky runs
**PHPUnit on every matrix leg but the local one.** The access-readiness tests
let the activity generator build its own question pool. On 4.5 that works; on
5.x `questioncategory` is NOT NULL and the insert fails. The tests now create
the category and pass it in — the kind of difference a one-version local
environment cannot see.

**`moodle-plugin-ci savepoints`.** A whole upgrade block had been pasted in
twice, so two savepoints claimed version 2026091604. A site running that step
twice does whatever the step does twice. The duplicate is gone, and a test now
checks that every block has exactly one savepoint, at its own version, in
ascending order — verified in the failing direction by re-inserting the
duplicate and watching it go red.

### #74 — The glossary, applied
310 German strings rewritten to the agreed terms:

    Worker            → Simulationsprozess
    Worker runtime    → Ausführungsumgebung des Simulationsprozesses
    Worker access     → Moodle-Zugang des Simulationsprozesses
    Pipeline          → automatische Ausführungssteuerung
    Task              → Hintergrundaufgabe
    Run               → Versuchsdurchlauf
    Attempt           → simulierte Testbearbeitung
    Job / Claim       → Arbeitsauftrag / Reservierung
    Heartbeat         → Lebenszeichen
    Sweep / Cell      → Versuchsplan / Teilversuch
    Provisioning      → technische Vorbereitung

and the run statuses as the glossary words them: `Technische Vorbereitung
eingeplant`, `Bereit zur Simulation`, `Simulation läuft`, `Ergebnisse werden
zusammengeführt`.

Three passes, because a blunt substitution is not a translation. English
pluralises with a bracketed s and German does not, so `Versuchsdurchlauf(s)`
became `Versuchsdurchläufe`. English compounds two nouns freely, so
`simulierte Testbearbeitung-Arbeitsaufträge` became `Arbeitsaufträge für
Testbearbeitungen`. And an adjective is capitalised at the start of a sentence
and nowhere else, so `Versuchsdurchläufe und Technische Vorbereitung` became
`… und technische Vorbereitung`.

The English strings are untouched: the technical terms are the right ones there,
and the glossary is about what the German interface says.

### Verification
PHPUnit 648 tests / 3514 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1047 strings per language with
identical keys.

### Still open
#70 (code and issue audit) and #73 (explaining the process to a newcomer).

---

## [0.6.43] — 2026-09-16

Issues #71, #72 and #69.

### #71 — "Your session has most likely timed out" (P0)
Two buttons on the preparation tab posted an empty `sesskey`, so Moodle answered
with its session-timeout message — and the reader concluded their login was the
problem, or that experiments are tied to a browser session. Neither is true:
experiments are rows, and only the CSRF check is session-bound.

The cause was `{{../../sesskey}}`, one template level short of where the key
sits. Counting levels is right until somebody adds a wrapper, so the key now
travels inside the action it belongs to and no template reaches for it across
levels.

Measured before and after: 13 sesskey fields, 2 of them empty → 0 empty. A test
now renders every template from its example context and fails on any empty one.

### #72 — The experiment selector belongs under the tabs
Above them it read as a filter on the whole plugin. It scopes what the current
step shows, so it sits under the step it scopes.

### #69 — The last raw seconds
Attempt runtimes in the results were printed as `5400 s`. They read as spans of
time now, like every other duration since 0.6.30: four seconds stays four
seconds, and an hour and a half reads as an hour and a half. The reader is
asking how long it took, not counting.

### Verification
PHPUnit 647 tests / 3513 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

### Still open
#70 (code and issue audit), #73 (explaining the process to a newcomer) and #74
(consistent German terminology) — all three about what the plugin says rather
than what it does.

---

## [0.6.42] — 2026-09-16

Release gate, RG-002 — the last one.

### A form that asks for everything answers nothing
The editor is one long form. That is honest about the data and unhelpful about
the work: somebody defining their first experiment cannot tell which fields
belong together, which are still empty, or whether what they have is enough to
run.

The same fields, described as the eight decisions they are, above the form:

    ✓ 1. Name and purpose
    ✓ 2. Model and strategy
      3. Item pool
      4. Simulated people
      5. CAT budgets
      6. Design and replications
      7. Validate
      8. Create runs

    Next: 3. Item pool

Nothing is hidden and no field moves. The form stays what it is; this says where
in it somebody stands.

Validating is not a seventh ceremony — it follows from the six decisions above
it, and a spinner that checks what is already known would be theatre. Creating
the runs is the eighth, because it is the thing the whole form is for, and
leaving it off the list made the form feel like it ended before the work did.
Once the runs exist, the plan points at step 3, where they can be watched.

### The release gate is complete
RG-001 through RG-015, over seven releases:

    001 one shell per page          002 the plan as a process
    003 a self-test that tests      004 PHP CLI gates one path of three
    005 reset without leftovers     006 purge with its own authority
    007 the invariant in the DB     008 nine consistency checks
    009 access as the user sees it  010 one id through every layer
    011 task metadata in the log    012 regions patched, not reloaded
    013 completeness and a package  014 rate measured, reduced, gated
    015 durations read as time

### Verification
PHPUnit 640 tests / 3497 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 1042 language strings per language.

---

## [0.6.41] — 2026-09-16

Release gate, the rest of RG-014: the query budget is a gate, not a reading.

### Measuring did not stop it getting worse
0.6.34 found where 549,727 queries went and reduced the pool check from 39 to
1.17 per item. Nothing stopped the next change from putting them back.

Four budgets now fail the build:

    twenty engine lookups of one scale        ≤ 5 queries
    breaking down a queue of 60 attempts      ≤ 15 queries
    reading 50 debug entries                  ≤ 3 queries
    the per-stage rates this codebase has

They gate the **rate**, which is the only part of the number that is
actionable. A large pool costing many queries is arithmetic; a small pool
suddenly costing twice as many per item is a defect. So the budget passes the
reported 549,727 against fourteen thousand items and fails 1,900 against
twenty-four.

The thresholds are generous on purpose: a gate that fires on noise gets raised
until it fires on nothing.

### Verified in the failing direction
The engine-lookup cache was disabled and the test run:

    Twenty lookups of one scale cost 21 queries
    Tests: 1, Failures: 1

restored, and green again. A gate nobody has seen fail is a gate nobody knows
works.

They run inside `moodle-plugin-ci phpunit`, so they are in every CI run already.

### Verification
PHPUnit 634 tests / 3479 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

### Still open from the release gate
RG-002 — the experiment plan as a guided eight-step process. It is the last one,
and the largest.

---

## [0.6.40] — 2026-09-16

Release gate, RG-013: what a result is worth, stated with it.

### Completeness, above the analyses
A number from a simulation is worth what the reader can check about it, and the
first thing to check is how much of the design actually ran. That was below the
charts, or nowhere.

    Incomplete: 0 of 3 attempt(s) collected, 1 run(s) not finished.
    The analyses below cover what was collected, which is a different
    quantity from what was designed.

A mean over 40 of 120 planned attempts is not a worse version of the same
number; it is a different number, and the reader has to know before reading it.
The unfinished runs link to step 3, where they can be dealt with.

### A reproducibility package
One JSON file: the definition as typed, the definition as the plugin understood
it, every run with its seeds and manifest and execution log, the versions of all
four plugins and of Moodle, and the completeness statement.

The seeds are the whole claim: without them the design is a description and not
an instruction. The versions matter for the same reason — a result from a
version nobody can name is a result nobody can reproduce.

### Found while testing
The package normalised the *decoded* definition, so a definition that does not
decode arrived as an empty array and normalised to defaults — a package that
looked complete and described something that never ran. It reads the stored text
now, and says plainly when that text can no longer be understood.

### Verification
PHPUnit 630 tests / 3468 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The completeness reading above is from
this instance.

### Still open from the release gate
RG-002, and the CI query budget from RG-014.

---

## [0.6.39] — 2026-09-16

Release gate, RG-012: the page updates instead of reloading.

### What a reload costs
The first live updater reloaded the whole page whenever the overall verdict
changed — and that is the thing somebody watching a run notices most. The scroll
position goes, an open detail closes, and a form half filled in is gone. Two
minutes of watching a queue drain meant two or three of those.

### Patched in place
The service returns the text of each region, and the module writes it:

    running: 1 → 0, navigations: 0

Text rather than markup: the page already has the elements, and sending HTML
for them would put two places in charge of what a status card looks like.

A reload is kept for the one change that cannot be patched honestly — the page
gaining or losing rows. Adding a run row from JavaScript would mean a second
renderer deciding what a run row looks like, and two renderers disagree
eventually. A fingerprint of the row counts decides which case it is.

The interval is two seconds on a visible tab, and polling stops on a hidden one
and after a long idle.

### Found while measuring
The page this exists for did not have it. The updater was wired into the
overview and never into step 3 — the page somebody actually watches while a run
plays. The first two measurements showed no change at all for that reason, which
is a better outcome than shipping it and being told.

### Verification
PHPUnit 626 tests / 3447 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, all six template example contexts
parseable. The reading above is from this instance, with an attempt completed
from outside the page.

### Still open from the release gate
RG-002, RG-013, and the CI query budget from RG-014.

---

## [0.6.38] — 2026-09-16

Release gate, RG-010 and RG-011: one click, one id, one sequence.

### The problem with a list
The debug trace recorded actions, state changes, tasks and worker reports, in
order — and nothing said which of them belonged together. On an installation
where two people work, or where a task runs while somebody presses a button, the
entries are a list of things that happened near each other, and reading a defect
means guessing.

### A correlation id, carried
Every entry now carries one id, and a task adopts the id of the click that
queued it:

    ui         resetrerun             —                c3627cf2
    lifecycle  run_failed             —                c3627cf2
    lifecycle  orchestration_started  orchestrate_run  c3627cf2
    task       orchestrate            orchestrate_run  c3627cf2

Filtering on it turns the list into the sequence of one action. The run log
carries the same id, so the two logs read as one.

Tasks announce themselves rather than being guessed at: asking Moodle from
inside a run answers "something is running", not "this is". A failure inside a
task otherwise reads as a failure from nowhere.

### Four levels instead of a switch
`off`, `action`, `verbose`, `trace`. `action` keeps what a person did and what
changed because of it — the rest is volume that makes those two harder to find.
`verbose` adds services, tasks and workers; `trace` adds the exception detail.

### Fixed while testing
The task context is static and survived between tests, so one scenario's task
was recorded against another's entries. A web request ends and takes it with it;
a test process does not. There is a reset for that now.

### Verification
PHPUnit 626 tests / 3447 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The sequence above is a real recording
from this instance.

### Still open from the release gate
RG-002, RG-012, RG-013, and the CI query budget from RG-014.

---

## [0.6.37] — 2026-09-16

Release gate, RG-008: the scale tree check, completed.

### Four more questions
The check asked five things and stopped where the reported failure had been. It
asks nine now:

    ✓ Exactly one root scale
    ✓ Exactly one CAT context
    ✓ Every mapped scale exists in the engine
    ✓ No duplicate nodes
    ✓ Every parent reference points into this run      ← new
    ✓ No cycles in the tree                            ← new
    ✓ Every node the blueprint calls for is present    ← new
    ✓ No nodes beyond the blueprint                    ← new
    ✓ Node count matches the blueprint

A node whose parent is not in this run's map belongs to a tree the run does not
own, and the engine will walk it anyway. A cycle makes every walk of the tree a
hang rather than an error. And a missing subscale and a stray extra one are
separate defects with separate repairs, so they are separate checks — the node
count alone reports both as "the wrong number".

### Machine-readable, and naming the objects
The verdict carries the failing check ids for anything that has to branch on it,
and the root and context ids rather than only their counts. A report that names
the objects beats one that counts them.

Measured against a deliberately broken tree — one subscale removed, one node
given a parent outside the run:

    × Every mapped scale exists in the engine      8 of 9 present.
    × Every parent reference points into this run  Nodes with a parent outside: c9s9
    × Every node the blueprint calls for is present  Missing: c1s1
    × No nodes beyond the blueprint                Unexpected: c9s9

    codes: enginescales, parents, expectedkeys, nounexpectedkeys

### Verification
PHPUnit 623 tests / 3437 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Both readings above are from this
instance.

### Still open from the release gate
RG-002, RG-010 to RG-013, and the CI query budget from RG-014.

---

## [0.6.36] — 2026-09-16

Release gate, RG-006: deleting, made production-safe.

### Its own authority
`local/catquizlab:purge`, carrying `RISK_DATALOSS` and granted to managers. It
was `:execute` before — the same capability as starting a run and stopping a
worker. Someone who may operate the lab can now do their whole job without ever
being able to destroy a measurement, and whoever may destroy one was given that
deliberately. Tested: an operator with `:execute` and without `:purge` is
refused.

### The name, typed
A button that only needs a click is a button that gets clicked, and this one
removes runs, attempts, people, generated questions and adaptive quizzes. The
confirmation names what goes and asks for the experiment's name in a field; a
mismatch deletes nothing.

### A worker is asked, not overruled
`force` used to mean "delete anyway". Forcing past a worker mid-attempt strands
the claim it holds and leaves a browser playing a quiz whose questions are being
deleted underneath it.

The delete now asks every worker holding a live claim on the experiment to
finish its attempt and stop, and refuses:

    Löschen: ok=false, Grund=workers-stopping, gebeten=1
    Stopp angefordert nachher: ja
    Experiment existiert noch: ja

The stop request is the mechanism already built for graceful shutdown: the
worker reads it at its next heartbeat, finishes the attempt it is playing,
reports it and exits.

### Verification
PHPUnit 620 tests / 3428 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The refusal above is a reading from
this instance.

### Still open from the release gate
RG-002, RG-008, RG-010 to RG-013, and the CI query budget from RG-014.

---

## [0.6.35] — 2026-09-16

Release gate, RG-003: a self-test that tests.

### The readiness step added up flags
Every check on the preparation tab reads configuration: a token exists, a path is
executable, a plugin is installed. All six can be green on an installation where
nothing runs, because "the browser is installed in the cache the worker reads"
and "the browser starts" are different claims and only the second matters.

### Six things done rather than read
    ✓ Worker access is configured
    ✓ Web service answers the stored token      — called, with the stored token
    ✓ Node and the worker dependencies
    ✓ Browser starts                            — started and closed cleanly
    ✓ Experiment course is usable
    ✓ Pipeline task executes                    — run, in this request

It is slow — seconds, because it starts a browser and runs a task — which is why
it is a button, and why the result is kept for the page rather than recomputed
on every load.

### What it found immediately
Run against an installation whose six configuration checks were green, it
reported two blockers: the scheduled task was disabled, and the web service did
not answer.

The second was the more interesting one. Moodle's own `curl` blocks local
addresses, which is right for a URL a user supplied and wrong here — this is the
site calling itself at the address the worker is configured to use. Without the
exemption the check reports "The URL is blocked" as a service failure, which
sends somebody looking at the token. The response text is now included in the
failure, because "The URL is blocked" and an HTML login page are different
problems and the text is what tells them apart.

### Verification
PHPUnit 618 tests / 3419 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The six-green reading above is from
this instance, after fixing the two the test found.

### Still open from the release gate
RG-002, RG-006, RG-008, RG-010 to RG-013, and the CI query budget from RG-014.

---

## [0.6.34] — 2026-09-16

Release gate, RG-014: where the queries go, and where they stopped going.

### Found
`is_visible()` asks the engine for a scale's item list, and the pool check calls
it once per item — while the items of a run sit on a handful of scales. That is
the thirty-nine queries per item, and the half million against a pool of
fourteen thousand.

The engine's answer is held for the request now. Measured on a pool of 120
items:

    checking an existing pool:  4680 queries  →  140 queries
                                39 per item   →  1.17 per item

### Not fixed, and why
Creating items is unchanged, at about 41 queries each. The verification there
deliberately runs per item and against a freshly purged cache — it exists to
catch an engine snapshot taken while a scale held one item fewer, which is a
real defect this codebase has had. Holding an answer across the write that
changes it is exactly what that check is for.

Reducing that path means batching the verification to the end of the stage,
which trades a per-item error location for speed. That is a decision about
diagnostics, not an optimisation, and it is not made here.

### A regression I introduced and measured
The first version of this cache did hold the answer across the write. The run
failed with `engine-item-not-visible`: 120 items planned, 6 visible — each scale
answering from the list it had when its first item was written. The invalidation
now sits beside the engine's own cache purge, where it belongs, and a test pins
both halves.

### Verification
PHPUnit 618 tests / 3418 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Both numbers above are readings from
this instance, before and after.

### Still open from the release gate
RG-002, RG-003, RG-006, RG-008, RG-010 to RG-013, and the CI query budget from
RG-014.

---

## [0.6.33] — 2026-09-16

Release gate, RG-007: the database refuses a second root.

### Why the old key could not
`UNIQUE(runid, catscaleid)` prevented the same physical scale appearing twice
under one run, and that was never the problem. Two generations have two
different scale ids, so as far as that key is concerned both are perfectly valid
roots — which is exactly how run #4 came to own roots 334 through 1444.

A logical key expresses what was meant: `nodekey` — `root`, `c1`, `c1s2` — with
`UNIQUE(runid, generation, nodekey)`. Measured: the second root insert is
refused by the database rather than by any code that has to remember to check.

### Ambiguity blocks, it does not get resolved by guessing
`current_root()` returns nothing when a run owns several generations, rather
than picking the newest. Picking the newest looks reasonable and is a guess: the
run's items were materialised into one of them, and which one is not knowable
from the map alone. An attempt played on the wrong tree produces a wrong answer
nobody can detect, which is worse than no answer.

So such a run hands out no work at all — `is_runnable()` refuses it, the test
stage refuses it, and the interface says what to do about it.

### A dead end, removed
A run in that state hands out no work, so any attempt already claimed on it can
never finish. The cleanup refused to run while attempts were open — which made
repair impossible for exactly the runs that needed it.

It now asks the right question: is a worker *alive and holding* one. Stranded
claims are handed back, and the repair proceeds. A live worker still blocks it,
because which of the trees it is reading from is not worth guessing.

### Verification
PHPUnit 616 tests / 3414 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Measured end to end: two generations →
not runnable → cleanup → one generation → runnable.

### Still open from the release gate
RG-002, RG-003, RG-006, RG-008, RG-010 to RG-014.

---

## [0.6.32] — 2026-09-16

Release gate, RG-005: a reset that leaves nothing behind.

### The problem
`reset()` cleared the lab rows — attempts, people, items, the scale map — and
left the engine objects standing. That is worse than leaving both: clearing the
scale map while leaving the scales behind loses the record of which scales
belonged to which run, and an engine object nobody owns is not a leftover. It is
a scale a later selection can still find.

### The reset now takes what provisioning made
Measured on a freshly provisioned run:

    removed: activity 1, questions 24, engine scales 4, tasks 1,
             attempts 2, people 2, items 24, scale map 4

    engine scales afterwards: 0 of 4
    questions afterwards:     0 of 24

Its queued tasks go too — one that wakes up to provision a run that has been
reset would provision it a second time.

**Kept, on purpose:** the execution log, the cell key and the seed. The first is
what went wrong last time, which is what somebody needs while looking at the next
attempt; the other two are what make this run this run.

### A preview, and one action instead of two
The confirmation names what would go and what would stay, rather than warning
that it cannot be undone.

**Reset and run again** is one action. The two halves were always done together
and never as one thing, so a reset that succeeded and a start that was forgotten
looked exactly like a run nobody had touched.

### Fixed while testing
The preview refused what the reset itself would have allowed — it checked for
open attempts where the reset checks for open attempts *on a running run*. A
preview that refuses what the action permits teaches people to ignore the
preview.

### Verification
PHPUnit 611 tests / 3391 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

### Still open from the release gate
RG-002, RG-003, RG-006 to RG-008, RG-010 to RG-014.

---

## [0.6.31] — 2026-09-16

Release gate, RG-009: access asked as the simulated person would ask it.

### The failure this ends
Provisioning enrolled people, created an activity and checked that the objects
existed. They did. The course was hidden, so every enrolled student was told the
course was unavailable — and the worker logged in correctly, reached the
activity and found that sentence where the start button belonged.

What came back, ninety seconds later, was:

    No question was presented; the attempt never started.

True, and three steps from the cause. An access failure and a missing question
need completely different responses, and only one of them is about the test.

### Added
`access_readiness` asks Moodle the questions the user's own browser will ask,
before the run is called READY, through one of its simulated people — one, not
all of them, since they are provisioned identically and asking the same six
questions two hundred times answers nothing the first did not:

    ✓ Simulated user account is active
    ✓ Experiment course is visible to students
    ✓ Simulated user is enrolled and active
    ✓ Course is accessible to the simulated user
    ✓ Adaptive quiz is visible to the simulated user
    ✓ Simulated user may attempt the quiz

Eight codes rather than one failure, because each has its own repair:
`course-hidden`, `course-not-accessible`, `user-not-enrolled`,
`enrolment-suspended`, `user-inactive`, `activity-not-visible`,
`availability-restricted`, `missing-attempt-capability`.

On the reported shape:

    course-hidden — The experiment course is hidden. Its enrolled students are
    told it is unavailable, and the worker finds that sentence where the start
    button belongs.

It runs as a provisioning stage between readiness and the attempts: a run whose
people cannot open the activity should not have attempts made for them.

**Repair** undoes what this plugin caused — a course it made and hid, an
activity it hid — and reports the rest. A removed capability or an availability
restriction is a decision somebody made, and undoing a decision quietly is worse
than reporting it. Tested in both directions.

### Verification
PHPUnit 608 tests / 3382 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Measured on this instance: hidden
course → `course-hidden` → repaired → reachable.

### Still open from the release gate
RG-002, RG-003, RG-005 to RG-008, RG-010 to RG-014.

---

## [0.6.30] — 2026-09-16

Release gate, first three: RG-001, RG-004, RG-015.

### RG-001 — One shell per page, structurally
`experiment.php` rendered the frame three times, `compare.php`, `import.php` and
`report.php` twice: several pages call it from more than one branch — a
confirmation dialogue and the main output — and a branch that falls through to
another produced two tab rows and two experiment selectors, giving the reader
two places to answer the same question.

Fixed in the frame rather than per page, because per page is a fix that comes
undone the next time somebody adds a branch: it renders once per request and
returns nothing after that.

The experiment editor now takes the experiment it is editing as its context,
rather than whatever the URL happened to carry. Opening an editor is choosing an
experiment.

### RG-004 — The PHP CLI path gates one path of three
Treating it as a hard engine prerequisite was too strict. A task can be made to
run three ways, and they do not fail together: Moodle cron runs everything it
needs without it, this plugin's own "run now" executes the task in-process, and
only Moodle core's run-now shells out.

So it sits beside the pipeline now, reported for what it actually gates, and
readiness no longer refuses over it. It is also validated rather than merely
found: the binary is asked for its SAPI and version, because a path to the FPM
or CGI binary runs and then behaves differently enough that a task using it
fails in ways nobody traces back to here.

    /usr/bin/php (PHP 8.3.6, CLI)
    /usr/bin/php-fpm runs, but reports itself as "fpm-fcgi" rather than CLI

### RG-015 — Durations read as time
    failed before, retrying in 30720 s      →  ... in 8 hours 32 mins

`format_time()` is gone from every call site, replaced by a `duration` helper
that wraps it for the two cases it handles badly: a measured step below one
second, where "0 secs" loses the measurement, and zero, where the reader wants
words rather than a count. Applied to retry delays, task due times, cron age,
heartbeats, claim ages and stage durations.

### Verification
PHPUnit 602 tests / 3369 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The retry delay above is a real reading
from this instance with `faildelay` set to the reported value.

### Still open from the release gate
RG-002, RG-003, RG-005 to RG-014. The three closed here were chosen for being
defects with a definite shape; the rest are substantial pieces of work — a
guided plan process, a real end-to-end selftest, ownership-complete reset,
production-safe purge, a database-level scale invariant, access readiness from
the simulated user's view, debug correlation, region-level live updates, the
results package, and the query-rate reduction with a CI budget.

---

## [0.6.29] — 2026-09-14

Issue #68: the scale tree answers for itself.

### The old message was about a database call
    mdb->get_record() found more than one record!

That is a DML warning, arriving at the test stage, about a query. What it meant
was: run #4 owns several root scales and several CAT contexts — a statement
about the run, true since the moment the second tree was created, and available
long before anything tried to build a test on top of it.

### Added
`scale_health` asks the whole question rather than the part that happened to
throw, per run, and reports it in the plugin's own terms:

    Scale tree consistent: 1 context, 1 root, 4 nodes
      ✓ Exactly one root scale
      ✓ Exactly one CAT context
      ✓ Every mapped scale exists in the engine
      ✓ No duplicate nodes
      ✓ Node count matches the blueprint

and on the reported shape:

      × Exactly one root scale                  2 root scale(s) found.
      × Exactly one CAT context                 2 context(s) found.
      × Every mapped scale exists in the engine  0 of 2 present.
      × No duplicate nodes                      1 duplicate node(s).
      × Node count matches the blueprint        2 nodes, blueprint calls for 4.

Each check is separate because each has a different answer: a missing subscale
and a stray extra one are not the same problem, and a map row pointing at a
deleted scale is worse than a missing row — everything downstream then
materialises into a scale nobody can select from.

It runs **before** the test stage, where the fact was already true, rather than
being discovered while building on top of it. The run view shows it beside the
scale generations.

### Verification
PHPUnit 599 tests / 3362 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Both outputs above are real: the
inconsistent one from the reported shape staged here, the consistent one from a
fresh provisioning.

---

## [0.6.28] — 2026-09-14

Issue #63: one recording instead of seven logs.

### The problem
Diagnosis was spread over Moodle notifications, ad-hoc task logs, worker logs,
the run manifest, the operations page, database state and Moodle's own
debugging. Each holds a fragment; none holds the order. So a defect could not be
read as what it is — somebody pressed a button, a handler ran with certain
parameters, something changed, an error came back.

### Added
`debug_trace`, a switch on the settings tab and a console on step 3. Five
channels — `ui`, `service`, `task`, `worker`, `lifecycle` — in one sequence:

    ui         provision        ok      {"runid":39,"sesskey":"(hidden)"}
    lifecycle  start_requested  ok
    lifecycle  run_failed       ok      {"reason":"pool zu klein"}
    task       orchestrate      error   moodle_exception at run_orchestrator.php:214

Every run state change already went through `run_log`; it now appears on the
debug channel too, so the console shows a run's transitions interleaved with the
actions that caused them. That interleaving is the point: it is the order
somebody reads a defect in.

Three things keep the recording from becoming its own problem:

- **Off by default.** An installation that records every action all the time is
  one where nobody reads the recording.
- **A ring buffer of 2000.** The question is "what just happened", and a table
  that grows without limit answers it worse the longer it runs.
- **Secrets recorded as present, not as their value.** Knowing a token was sent
  is diagnostic; knowing which token is a liability. Tested.

Recording can never be why something fails — a plugin that breaks while writing
about itself is worse than a defect nobody can reconstruct. Verified with an
action name far longer than its column and a non-scalar parameter.

### Verification
PHPUnit 596 tests / 3353 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The sequence above is a real recording
from this instance, including the redaction.

---

## [0.6.27] — 2026-09-14

Issues #66 and #67: one run, one scale tree — and the installations that already
have more.

### #66 — The ambiguity is reported where it is
`root_scale()` used `get_field()`, which throws when a run owns more than one
root. The failure arrived at the test stage, long after the second tree was
created, with a message about a database call rather than about the run:

    mdb->get_record() found more than one record!

`scale_inventory` answers the question instead of assuming it away. It names the
generations a run owns, picks the newest as current — chosen the same way
everywhere, because picking by iteration order would make "the root" mean
whatever came back first — and records the ambiguity in the run log where it is
found rather than where it happens to be noticed.

### #67 — Cleaning up what is already there
0.6.19 stopped new duplicates appearing and did nothing for installations that
already had them. Your run #4 owned generations from root 334 to root 1444.

Reproduced here and cleaned:

    root 556  context 7  2 nodes   <- current
    root 445  context 6  2 nodes      abandoned
    root 334  context 5  2 nodes      abandoned

    cleaned: 2 generations, 4 nodes, 4 engine scales
    afterwards: one tree, root 556

The engine rows go with the abandoned generations: a scale nobody points at is
worse than no scale, because a selection that finds it draws items from a tree
the run left behind. A run being played is refused — which tree its worker is
reading from is not worth guessing.

Step 3 lists affected runs across the installation; the run view inventories its
generations and offers the cleanup, with the preview naming what would go.

### Verification
PHPUnit 590 tests / 3334 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The reported shape — three generations,
roots 334/445/556 — was reproduced, cleaned, and checked back to one.

---

## [0.6.26] — 2026-09-14

Issues #64 and #65.

### #64 — The PHP CLI path, checked where it matters
Moodle's scheduled task administration needs `$CFG->pathtophp`, and when it is
empty a task that shells out simply does nothing — indistinguishable, from the
outside, from a task that is disabled.

Step 1 checks it now, using Moodle's own canonical setting rather than a second
one of ours: two fields for one path is how they come to disagree. The three
cases get three answers, because they need three different responses:

    not configured, and a usable PHP found at /usr/bin/php
    configured as /opt/php, which does not exist
    configured as /opt/php, which the web server user cannot run

Where it is unset and a binary was found, the step carries a button that sets
it — guarded by `moodle/site:config`, because it is that person's setting.

### #65 — Deleting an experiment, with a preview
`purger::delete_experiment` existed since 0.6.19 and had no way into it from the
interface. It has one now, and it says what it will do first:

    Delete experiment "Smoke Test 2" with all of its runs and results?
    1 run(s), 3 attempt(s), 2 simulated person(s), 24 item(s), 1 adaptive quiz

An irreversible action should be able to name the things it takes rather than
only warn that it cannot be undone. A run being played is named in the preview
too — before the button, not after it.

Deleting a run now takes its execution log with it. That is the opposite of the
reset case deliberately: a reset must keep the log, because the run survives to
be looked at again; a delete must not, because keeping a history of something
nobody can open is not keeping anything.

### Verification
PHPUnit 585 tests / 3315 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. The PHP path was measured through its
own action: empty, detected, set, and green on the next check.

---

## [0.6.25] — 2026-09-14

Issues #61 and #62: what happened to a run, kept — and where the queries go.

### #61 — A persistent execution and recovery log
A failed run's story was spread across the Moodle task log, the run manifest,
the worker log, the interface and the database. A reset destroyed most of it,
which is the wrong moment to lose it: what went wrong on the last attempt is
exactly what somebody needs while looking at this one.

`local_catquizlab_runlog` is append-only and numbered by execution attempt.
Resetting a run starts attempt 2 rather than erasing attempt 1 — measured: 17
entries before, all 17 still readable after, and the new attempt beginning
beside them.

Sixteen events are recorded across a normal provisioning, from
`start_requested` through each stage to `provisioning_ready`. Logging can never
be why something fails: a missing table or a bad write returns quietly, because
a run that completes without its story is worse than one with it and far better
than one that dies trying to write it.

### #62 — The 549,727 queries have an address
Every provisioning stage is now measured. On this instance:

    scales              13 queries    0.01 s
    materialise        937 queries    0.70 s
    container           18 queries    0.01 s
    people              89 queries    0.15 s
    test               163 queries    1.12 s
    readiness            6 queries    0.00 s
    attempts             7 queries    0.00 s

`materialise` is the whole story: about 39 queries per item. The reported
549,727 is that same rate against a pool of some fourteen thousand — a big
number, and not a different problem.

So the budget is per stage and per unit where the stage scales, and it exists to
notice a change in the rate rather than to police a total: 937 queries for 24
items passes, 5,000 for the same 24 does not, and 900 queries to create one
course is flagged where the same number materialising a pool is not.

The run view shows the log with its costs, over-budget steps marked.

### Verification
PHPUnit 582 tests / 3305 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

---

## [0.6.24] — 2026-09-14

A CI failure of my own making, and issue #57.

### CI — the emptiness test failed because it ran
`schema_test` refuses empty directories in the plugin tree, added in 0.6.18
after 123 foreign ones shipped in every release. On Moodle 5.x, PHPUnit places
`.phpunit.cache` inside the plugin — so the test failed because the run that
executed it had created a directory for itself.

The check now skips what the tooling makes while it works: `node_modules`,
`vendor`, `.git`, and the PHPUnit caches. Verified in the failing direction by
creating `.phpunit.cache` first.

Moodle 4.5 does not put it there, which is why nothing here caught it. That is
the cost of a one-version local environment, and the reason your CI runs matter.

### #57 — One experiment selector, not two
The results page carried its own experiment dropdown while the shell carried
another, on every step. Two selectors for one thing invite each other to
disagree, and make "which experiment am I looking at" a question with two
answers on one page.

The shell's selector is the only one now; the results page receives the choice
through the URL and keeps it in a hidden field so its own filters — tier, model,
strategy, variant, stratum, severity — submit against the current experiment
rather than resetting it. Those filters stay: they are the experimental
coordinates, which is a different question from which experiment.

### Verification
PHPUnit 577 tests / 3287 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Confirmed in the browser: the results
page has exactly one `experimentid` selector, and it is the shell's.

---

## [0.6.23] — 2026-09-14

Issue #56: step 3 becomes the operations view it was supposed to be.

### The problem
A tab for "what is happening" did not exist. The parts of an answer were spread
across four pages — runs on one, tasks and workers on another, the queue on a
third, recovery actions on a fourth — so answering "why is nothing moving"
meant visiting all of them and holding the pieces together yourself.

### Added
`progress_view` and its template, on step 3, in the order things block each
other:

    1. Runs and provisioning   what should be happening
    2. Tasks and pipeline      what carries it
    3. Workers                 who does it
    4. Queue                   what is waiting
    5. Recovery                what to do when it is stuck

Every row uses the same state–reason–action contract, so a run, a worker and the
queue say their piece the same way. The run section shows only what is not
finished — this section answers "what is happening", and a finished run is not —
while the filterable list below it still covers everything.

What it reads like on this instance, with cron off and no worker:

    Run #6                     ✓ Run finished
    Tasks and pipeline         × Pipeline not running — cron has never run
    Workers                      No worker is registered
    Attempt queue              × 2 attempt(s) cannot be claimed
                                 Their runs are failed, cancelled or not ready

### Caught while building it
- The new template's example context contained `}}` inside a nested object,
  which is exactly the trap described in 0.6.21 — the linter cuts the docblock
  there. My own test caught it before the CI did, which is what it was for.
- A recovery button posted `release`, an action nothing handles; the real name
  is `releaseorphans`. Every action in the template is now checked against what
  `operations.php` answers.
- Replacing the run list with the new view would have taken the status filters
  with it. Behat noticed. The view sits above the list rather than instead of
  it.

### Verification
PHPUnit 577 tests / 3287 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean, 888 language strings per language, all
six template example contexts parseable by the linter's own extraction.

---

## [0.6.22] — 2026-09-14

Issues #54 and #55: the first two steps become processes.

### #54 — One process, six steps, each thing said once
Tab 1 showed the wizard and then six diagnostic cards that repeated it. Node,
dependencies, browser and base URL appeared in the wizard and again below —
technically more complete, and harder to read for it.

It is one process now:

    1. Systemvoraussetzungen   2. Experimentumgebung   3. Worker-Zugang
    4. Worker-Runtime          5. Pipeline             6. Startbereit

The eleven access checks and the four runtime checks are steps of it rather than
summaries with cards restating them. Step 6 is not a check: it answers the
question somebody came to the tab with, because five green rows are an argument
for readiness and not a statement of it.

**The action belongs to the step it fixes.** Removing the cards nearly removed
the only way to set up worker access with them — the button lived in the card,
not in the step it was about. Each incomplete step now carries its own action,
which is where it belonged.

Verified in the browser: Node.js, Worker access and Base URL appear exactly
once each.

### #55 — Tab 2 asks one question
The quick-action bar offered five buttons, two of which — "All runs" and
"Results" — led into steps 3 and 4 that the tabs above already reach. A row of
buttons leading out of a step is not process guidance; it is a second navigation
disagreeing with the first.

One primary action remains: define an experiment. Presets and import stay as
secondary offers, because they are ways of *starting* a definition rather than
peers of it.

The worker fleet and attempt queue panels moved out: this step answers "what
shall be run", and a panel about what is running now answers something else. The
setup warning and the state line went too — the shell says both on every page,
and two identical banners one above the other is how a reader learns to skip
both.

### Verification
PHPUnit 575 tests / 3277 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean. Nine Behat scenarios navigated through
the removed buttons and now go through the shell tabs, which is the navigation
they should have been using.

---

## [0.6.21] — 2026-09-14

CI made green locally, and the navigation rebuilt around the work: #52, #53.

### The CI tooling now runs here
Two things I had been unable to reproduce locally are reproducible now:
PHP_CodeSniffer 3.13.2 with the real Moodle standard, and the mustache linter
from moodle-local_ci.

**phpcs reports nothing.** The violations the CI found were in 0.6.17; the ones
still left in the working tree are fixed, including three that came from a stray
frame render my own edit script had dropped into a confirmation branch.

**The mustache failure is explained.** `moodle-plugin-ci mustache` reads the
docblock non-greedily — everything between `{{!` and the *first* `}}`. An
example context that parses perfectly here can be cut short there, which is a CI
failure with no local symptom. `templates_test` now reproduces that extraction
exactly, so the next one fails here instead.

### #52, #53 — one frame, four steps, everywhere
The navigation existed on `index.php` and nowhere else, so opening a run dropped
the reader out of the process they were in the middle of. And it was cut by
object — "experiments and runs", "settings" — so no place meant "what is
happening right now".

`output\shell` renders on every page:

    1. Vorbereitung   2. Experimentenplan   3. Verlauf   4. Ergebnisse

Settings is not a step; it is a link in the header, reached from preparation
where somebody setting an installation up is already looking. The chosen
experiment travels with the reader through a selector on every step, so moving
between them does not mean choosing it again. The state line sits above the tabs
on every page, with the same state–reason–action contract as everything else.

Verified in the browser on index, setup, runs, results and presets: four steps
each, the right one active.

### Verification
PHPUnit 575 tests / 3284 assertions, Behat 32 scenarios / 232 steps, phpcs with
the Moodle standard clean, PHPDoc clean.

The end-to-end run was not repeated after this change — the built-in web server
this container uses for it did not survive the test sequence. Provisioning was
confirmed after the rebuild (4 scales, 24 items, 2 persons, 2 attempts); the
worker leg was not.

---

## [0.6.20] — 2026-09-14

The chain runs end to end.

### The last blocker: the experiment course was hidden
0.6.9 created it with `visible = 0`, which looked tidy and was the reason no
attempt could ever be played. A hidden course tells its enrolled students *"this
course is currently unavailable"* — and the simulated persons are enrolled
students. The worker logged in correctly, reached the activity, and found that
sentence where the start button should have been.

Every symptom above it was a consequence: "no question was presented", the page
reported as the dashboard, attempts cycling back into the queue. The course is
visible now and kept out of the way by its category and its name instead, which
costs nothing.

### Measured, not asserted
A full run on this instance, from an empty installation:

    Setup            all four stages green in one action
    Experiment       1 experiment, 1 run
    Provisioning     4 scales, 24 items, 2 persons, 2 attempts
    Worker           1 started (1 claimable attempt, concurrency 1)
    Attempts         2 played, 12 items each
    Traces           theta -0.003 (SE 0.603) and -2.146 (SE 1.054)
    Aggregation      28 result rows
    Evaluation       true -0.479 → -0.003 (error +0.476)
                     true -1.778 → -2.146 (error -0.368)
    Run status       FINISHED
    Status card      [good] Run finished — 2 of 2 attempt(s) collected

### Also fixed on the way
`gotoSettle()` swallowed both navigation attempts, so a failed navigation left
the page where it was and the next step reported what it failed to find there.
It now names the URL it wanted and the one it landed on.

### Verification
PHPUnit 563 tests / 3236 assertions, Behat 32 scenarios / 232 steps, PHPDoc
clean. One existing test asserted the course was hidden; that expectation was
the defect, and it now asserts the opposite with the reason.

---

## [0.6.19] — 2026-09-14

Three P0 defects that stopped provisioning working at all: issues #60, #59, #58.

### #60 — Readiness threw on every provisioning
`run_stage()` reached for an undefined `$runid` in the readiness stage, so the
stage I added in 0.6.15 raised a fatal error every time a run was provisioned.
It uses the shared context now, like every other stage.

The tests did not catch it because they call `cat_readiness` directly rather
than through the stage that uses it. There is now a test that dispatches the
stage.

Behind it, a second one: `cat_readiness` threw when a run had no usable
definition. A readiness check that throws is worse than one that fails — the
caller gets an exception where it expected a verdict. It returns a stated
verdict now.

### #59 — Provisioning built a second scale tree each time
`scale_provisioner::provision()` created scales unconditionally. A retried
ad-hoc task, a "provision now" after one, a recovered run — each produced
another root and another set of subscales, and items materialised into whichever
map was named later. It reuses what the run already has, and checks that against
the engine rather than trusting its own map: a map row pointing at a deleted
scale is worse than no map, because everything downstream then materialises into
a scale nobody can select from.

### #58 — No way back from a stuck run
Re-checking suits a run whose cause was fixed outside it. **Reset to draft** is
for the other case: a run that is wrong in itself. It removes what provisioning
made — attempts, people, scale map, items, results — and keeps what the run *is*:
its cell and its seed. A run being played is refused, because resetting
underneath a worker strands the claim it holds.

### Also
`gotoSettle()` in the worker swallowed both of its navigation attempts, so a
failed navigation left the page wherever it was and the next step reported what
it failed to find there. The symptom was "no question was presented" on the
dashboard — true, and three steps from the cause. It now reports the URL it
wanted and the one it landed on.

### Verification
PHPUnit 562 tests / 3235 assertions, 11 worker tests. Each defect measured
against the running instance: the readiness stage dispatches, provisioning twice
yields one root scale, and a failed run resets to draft with its cell and seed
intact.

---

## [0.6.18] — 2026-09-14

Directories that were never ours, shipped in every release.

### The finding
`catmodel/` and `catquizcentralhub/` are subplugin directories of
`local_catquiz`. Empty copies of their whole tree — model folders, `classes`,
`tests`, `lang`, `host`, `client` — sat in this plugin's root and rode along as
**123 empty entries in every zip I delivered**.

They arrived through a source archive and came back after a restore, because I
removed them once by hand and nothing stopped them returning. A directory named
after a subplugin type, sitting in a plugin root, is also an invitation to be
scanned as one.

Twelve further empty directories went with them: leftovers of a removed AMD
module, of template folders, of a `doc/` beside the real `docs/`, and a
`downloads/` holding nothing. Git does not track empty directories, so these
existed only where somebody unpacked a zip — and then travelled into the next
one.

### Added
`schema_test` now refuses both: the two foreign names explicitly, and any empty
directory anywhere in the tree. Verified in both directions — recreating
`catmodel/rasch/classes` fails the test with "belongs to local_catquiz, not to
this plugin".

Removing them by hand is what I did the first time, and it lasted until the next
archive.

### Verification
PHPUnit 557 tests / 3219 assertions.

---

## [0.6.17] — 2026-09-14

Issue #51: one shape for every stateful thing.

### The problem this fixes is one I made
Ten issues of point repairs left each component saying its piece its own way: a
run showed a status word, the queue a number, a worker a count, a task a class
name. Every one more accurate than before, and the reader still had to hold four
vocabularies at once to answer "is anything wrong". "Scheduled", "1 worker",
"150 waiting", "0%" — all true, none actionable.

### Added
- **`status_report`**, one contract for runs, workers, the queue and the
  pipeline:

      state   — what it is, in words that mean something on their own
      reason  — the evidence: which task, which attempt, since when, how many
      action  — the one thing to do, or nothing

  The contract is deliberately narrow, because one that allows exceptions is a
  style guide. A healthy component has no action, and that is a statement rather
  than a gap: buttons on healthy things teach people to press buttons.

- **`statuscard.mustache`** renders it, so the shape is the same everywhere by
  construction rather than by discipline.

### What it reads like now
A scheduled run was "Scheduled". It is:

    Provisioning pending
    Waiting for Run provisioning, due now. Cron has never run on this site.
    [ Provision now ]

A ready run with work and no worker was "Running, 0%". It is:

    Waiting for a worker
    3 attempt(s) claimed by nobody.
    [ Start workers ]

A worker was "1 worker". It is `Attempt #57 of run #4, heartbeat 2 secs ago`, or
`Worker idle — no claimable attempts`, which answers the question the first
version invited.

A queue of attempts belonging to failed runs was "150 waiting", which reads as
"a worker will get to it". It is `5 attempt(s) cannot be claimed — their runs
are failed, cancelled or not ready`.

### Verification
PHPUnit 556 tests / 3216 assertions, Behat 32 scenarios / 232 steps, PHPDoc
clean. Seven of the new tests check the contract itself: every card carries all
three parts, lands in exactly one level, and a healthy one offers nothing to
press.

---

## [0.6.16] — 2026-09-14

Issue #46: the tasks everything waits on, in the plugin's own terms.

### The problem
Six Moodle tasks carry this plugin, and all of them are visible in Moodle's task
administration — which is the problem. An ad-hoc task there is a class name
beside a blob of JSON, so answering "is run 4 waiting for something, and for
what" meant reading `{"runid":4,"options":[]}` out of a list of identical rows.

### Added
- **A tasks and pipeline section** on the setup tab: the scheduled task with
  when it last ran and when it is next due, and the queued ad-hoc work named
  after its subject — `Run #2 (strategy=classic)` rather than its custom data.

- **Cron is reported beside them.** A task that is enabled and never runs looks
  exactly like a disabled one from every angle except its last-run time, and
  cron not running is the most common reason a pipeline sits still. A scheduled
  task more than fifteen minutes overdue is called out: that is not slow cron.

- **Run now**, for this plugin's own scheduled tasks only — a general "run any
  task" button on a plugin page is a way to run somebody else's task by
  accident. The task's `mtrace()` output comes back with the result, since that
  is how these tasks say what they did.

- A link to Moodle's task administration, as the supplement it should be rather
  than the normal route.

### Fixed
The tasks panel first rendered with its headings and no rows: the view supplied
no `tasks` key, so every section was skipped and the page looked correct. A
missing key in Mustache renders as nothing at all, which is a failure mode that
shows up as a page that seems fine.

`templates_test` now checks that the operations context provides every top-level
name its template uses, following the section nesting so a name belonging to a
section's own data is not demanded of the context.

### Verification
PHPUnit 548 tests / 3181 assertions, Behat 32 scenarios / 232 steps, PHPDoc
clean. Measured against the running instance: two queued ad-hoc tasks rendered
as `Run #2` with their due times, and the scheduled task with its run button.

---

## [0.6.15] — 2026-09-14

The run lifecycle, from three directions: issues #50, #45, #47, #49 and #48.

### #50 — The claim did not move the run (P0)
The documented lifecycle is READY → first attempt claimed → RUNNING, and the
call that performs it was missing from `job_claim` entirely: a run stayed READY
while its attempts were being played. It happens inside the claim's transaction
now — a run whose attempt is being played must not look READY to anything
reading in between, and a rolled-back claim must not leave a run marked running.

The transition is conditional on READY, so a scheduled run cannot skip the state
that says its pool was checked, and it reports whether *this* call moved the run
rather than whether the run is running — a later claim repeating a first claim's
side effects was the failure waiting behind the old shape.

### #45 — A scheduled run was a dead end (P0)
"Scheduled, 0%, workers idle beside it" with no action that moves it is
indistinguishable from work in progress, and a run can wait for an orchestrator
task that was never queued or was queued while cron was down. **Provision now**
runs the same orchestrator the task would have run and lets it reach its own
conclusion — READY is not settable by hand, because it stands for a check that
passed.

### #47 — Workers started with nothing to do (P0)
Dispatch knew nothing about whether work was claimable. Starting a worker
without any costs a Node and a Chrome process, shows "workers running" beside 0%
progress, and ends as an apparent crash when the process exits having found
nothing — three misleading signals, multiplied by the configured concurrency.

The pool now starts no workers when nothing is claimable, and no more workers
than there is work for. Measured: one claimable attempt with concurrency 4
starts one worker; none starts none.

### #49 — `QUEUED` was read as "waiting for a worker" (P0)
It is a storage state, and an attempt in it can be claimable now, not due yet
after a failure, blocked because its run hands out no work, or held by a paused
run. Four things needing four responses, reported as one number — which invited
waiting for attempts that would never be picked up. `queue_breakdown()` splits
them, grouped by run so a queue of 1600 is not 1600 lookups.

### #48 — A working worker was indistinguishable from a dead one (P0)
It spoke only when claiming and when finishing, and an attempt takes minutes: a
working worker went quiet for exactly as long as the timeout that declares it
dead. It reports every twenty seconds now, with the attempt it is playing, and
the reply carries a stop flag.

Stopping is a request, not a kill: the worker is mid-attempt in a browser, and
ending the process there leaves a claim with nobody to finish it — the state the
leases exist to prevent. It finishes the attempt, reports it, and exits. A
worker the registry no longer knows is told to stop, because its slot may
already have been given away.

### Verification
PHPUnit 545 tests / 3162 assertions, Behat 32 scenarios / 232 steps, PHPDoc
clean. Each change measured against the running instance: READY 15 → RUNNING 20
on first claim, one worker for one claimable attempt, `no-claimable-work` when
there is none, and the heartbeat's stop flag answering true after a stop request
and for an unknown worker.

---

## [0.6.14] — 2026-09-14

Live updating, a four-stage front end, and the test environment rebuilt.

### The environment
The container was reset between releases and 0.6.13 had to ship on inspection
alone. Moodle 4.5.14, PostgreSQL, the engine on `ALiSe-v-1.2.0-legacy`, PHPUnit,
Behat with ChromeDriver and Puppeteer are all back, and everything below was
exercised against them.

**What that immediately caught:** the `situation` ranking added in 0.6.13 could
only be tested by building a whole installation into each state, which is a
ranking nobody tests. Gathering the facts (`assess()`) and judging them
(`rank()`) are separate now, and two cases are pinned that were only assumptions
before: an unready installation outranks a failed run, while work already in the
queue outranks an unfinished setup — attempts in the queue mean the installation
ran at some point, so the setup warning is the stale one.

### #42 — The overview keeps itself current
`local_catquizlab_live_status` returns counts and the one-line verdict, and the
`livestatus` module updates them in place. Measured in the browser: the queue
figure went from 7 to 5 with zero navigations while attempts were completed from
outside the page.

The page reloads itself only when the *verdict* changes, because that is where
the run rows, their progress and the buttons stop matching the counters —
patching all of that from JavaScript would be a second renderer.

**A defect only the browser test could show:** the service was declared in
`db/services.php` and never registered, because Moodle re-reads that file only
when the plugin version changes. The page polled, Moodle answered `Can't find
data record in database table external_functions`, and nothing on the page said
so. A test now checks the registration, not just the declaration.

Polling stops when the tab is hidden and after a long idle period: a tab left
open overnight should not keep a server busy.

### #44 — Tabs follow the work
`1. Set up`, `2. Experiments and runs`, `3. Results`, `Settings`.

Not included deliberately: sending an unready installation straight to the setup
tab. It was written, and Behat showed what it costs — 28 scenarios went red
because the page moved out from under them. Somebody who opens the plugin to
look at their experiments should find their experiments; the banner at the top
already says what is missing and links to where it is fixed.

### Verification
PHPUnit 534 tests / 3132 assertions, Behat 32 scenarios / 232 steps, PHPDoc
clean, 790 language strings per language, the AMD module built with Moodle's own
grunt. phpcs could not run here: the Moodle standard needs a PHP_CodeSniffer
version this container cannot resolve without Composer — 3.7 is too old for its
dependencies and 4.0 too new for the standard itself. Style was checked by hand
across the changed files (line length, docblocks, trailing whitespace, comment
form); CI will have the final word.

---

## [0.6.13] — 2026-09-14

Two defects introduced in 0.6.12, and the overview's one-line verdict.

### #40 — An empty worker log broke the operations page
`log_tail()` computed a read window from the file size and called `fread()` with
it. A worker that has just started has a log file and nothing in it — the normal
state for the first seconds of every run, not an edge case — and reading zero
bytes threw, taking the whole page with it. That page is the one somebody opens
when a worker is not behaving.

Fixed, and a second defect found while testing it: `filesize()` reads PHP's
cached stat data, and this file is written by a different process. Without
`clearstatcache()` the log of a worker that had just written its first lines
still looked empty. Both are covered by tests now.

### #41 — The run view overwrote its own data
`$detail` holds the run's data from `run_registry::detail()` and is read further
down for the reproducibility manifest. The failure-reason block added in 0.6.12
assigned an HTML string to the same name, so every later access read a character
out of that string instead of an array.

Renamed. `page_scripts_test` now checks every page script for the general shape
of this mistake — a variable used as an array that is also assigned a plain
string — because these files are long, procedural and share one scope, which
makes exactly this easy.

### #43 — The overview said four correct things that disagreed
It could show, at once: 150 attempts queued, no worker running, one crashed, the
experiment "running", its run "scheduled" at 0%. Every figure right; together no
picture. The reader had to work out that nothing was progressing, that the
crashed worker was why, and that starting one was the thing to do.

`situation` assesses the installation as a whole and says one sentence with one
action. The states are ranked by how much they need doing about them and the
first that applies wins — an overview that reports three problems makes the
reader rank them, which is the work this class exists to do. Waiting work with
nobody on it outranks a failed run, because somebody is waiting on the first.

A healthy state gets no button: an action on a healthy state trains people to
press buttons that do not need pressing.

### Not included: #42
Live updating needs a web service and an AMD module, and this container no
longer has the Moodle installation to exercise them in. Shipping an untested
AJAX layer into the page somebody watches during a run is the wrong trade, so it
waits for an environment where it can be verified.

### Verification
Reduced: the working tree was lost with the container, and the plugin was
restored from the 2026091311 release archive. PHP syntax is clean across all
files, language files match at 789 strings each, template example contexts parse
and carry every key the new block uses, and both defects were reproduced and
fixed against isolated runs of the affected logic. PHPUnit and Behat could not
be run.

---

## [0.6.12] — 2026-09-14

Five findings from real operation: issues #35 to #39.

### #35 — Readiness was strategy-blind (P0)
A valid run was refused before a worker ever started: 100 subscales at 3
questions each against a global maximum of 25, under `fastest`.

The multiplication is only correct where a strategy makes the per-subscale
minimum binding on every subscale, and in the engine exactly one does —
`inferallsubscales` overrides `filterbyquestionsperscale()`, the base class
returns the candidates unchanged. For every other strategy the minimum bounds
what may be taken from a scale the selection visits, not what must be taken from
all of them. The same correction applies to per-subscale caps and to empty
subscales: an empty scale among ninety-nine full ones is a scale `fastest` will
not pick.

The refusal now names the strategy it applies to, because a number that is wrong
under one strategy and right under another should say which.

### #37 — Failed runs left claimable work (P0)
Readiness ran after provisioning, so a run that could not start had already had
its queue built: 3 failed runs and 150 attempts still claimable. Three changes,
each sufficient on its own and all three kept:

- Readiness is a provisioning stage between the test and the attempts, so the
  queue is not built for a run that cannot use it.
- `fail()` closes the run's queued attempts with the run's reason. Closed, not
  deleted: what was planned is worth knowing.
- `job_claim` checks the run's status server-side. Only `READY` and `RUNNING`
  hand out work — however attempts got into the queue.

### #38 — The failure reason was recorded and never shown
`lifecycle.failedreason` had been written since 0.6.1 and read by nothing, so a
run said FAILED and the reason sat in its manifest where only database access
found it. The run view shows it now, with the readiness counts beside it: "2
usable items against a minimum of 4" is actionable, "not ready" is not.

### #39 — Worker output went to /dev/null
A worker that died on startup wrote its reason to stderr and it went nowhere;
the registry then showed a slot held by a process that no longer existed, with
nothing to say why. Output goes to a per-worker log now, and the last lines are
on the operations view next to the worker they belong to.

### #36 — Recovery without reproducing
A run that failed readiness because a pool was too small is not broken for ever.
"Re-check and resume" re-runs the check, and on success puts back the attempts
that were closed when the run failed — only those: an attempt that failed while
a worker played it keeps its history, because reopening it would discard a real
result.

### Verification
PHPUnit 498 tests / 3013 assertions, Behat 32 scenarios / 232 steps, phpcs and
PHPDoc clean, 780 language strings per language, all templates rendering from
their example context. The reported configuration measured directly: `fastest`
passes, `allsubs` is still refused with the arithmetic.

---

## [0.6.11] — 2026-09-13

One page, and the CI failures that followed it.

Everything an operator does was spread over three: experiments on the landing
page, setup and diagnosis on an operations page, settings in the Moodle
administration tree. Each one was reachable, and using the plugin meant knowing
which of the three held which half. Adding a link between them, as 0.6.10 did,
treats the symptom.


### CI fixes on top of the one-page change

- **The Mustache lint failed on seven empty form actions.**
  `moodle-plugin-ci mustache` renders every template against the example context
  in its docblock, and `formurl` was not in it — so the rendered HTML had
  `action=""`. The same omission in the real context is what made the setup
  buttons inert: an empty action posts to the current page, where no handler
  lives, so the button looks right and does nothing.

  `manage.mustache` had the same gap for `resultsurl` and `settingsurl`.

  `templates_test` now renders every template from its own documented example
  and fails on any empty href or action, so this is caught before CI rather than
  by it.

- **One PHPUnit failure, only on Moodle 4.5.** `make_writable_directory()`
  reports a failure through `debugging()`, which PHPUnit counts as an unexpected
  call. The directory is created directly with `0700` now — which it wanted to
  be anyway, since that helper uses `$CFG->directorypermissions`, defaulting to
  `0777` across a dataroot. The warning is suppressed and immediately replaced
  by an exception carrying the path: nothing is swallowed, and the diagnostic
  channel is not used to report something the caller is told about properly.

### Changed
- **The plugin's own page carries three tabs**: Experiments, Setup and
  operations, Settings. The setup view renders inside it rather than on a page
  of its own, and `operations.php` remains only as the handler its forms post
  to, redirecting anyone who arrives there.

- **The settings that an operator turns are on the Settings tab**: experiment
  course as a chooser rather than an id, master switch, base URL, Node path,
  concurrency, maximum jobs. They stay in the Moodle settings tree as well —
  that is the right place for a site administrator configuring a plugin once,
  and the wrong place for somebody running an experiment.

  The node path is checked on save rather than discovered later by a worker
  that cannot start: the error is the same, but here it arrives while somebody
  is looking at the field. The token is shown read-only with its state, because
  an operator who can see it is empty understands why nothing runs — and typing
  one in by hand is what this page exists to make unnecessary.

### Fixed
- The setup forms posted to an empty action, so the buttons did nothing. Found
  by pressing them through the browser and then checking the database rather
  than reading the page: the page's own text said `token, storedtoken`, which
  was the list of what was *missing*, and could be read as a report of success.

### Verified along the path a person takes
Token cleared, then only the plugin's page: landing page → Setup tab → "Set up
worker access" → "Worker access is complete. Changed: token, storedtoken", 32
characters in the database, and that token calls `local_catquizlab_job_claim`
successfully. No detour through the Moodle administration at any point.

### Verification
PHPUnit 490 tests / 2981 assertions, Behat 32 scenarios / 232 steps, phpcs and
PHPDoc clean, every template rendered from its example context.

---

## [0.6.10] — 2026-09-13

The setup was built and not signposted.

0.6.8 made the worker access creatable in one click, and left the button on a
page an administrator has to already know about. Somebody standing in the plugin
settings in front of an empty token field saw nothing suggesting the plugin
could fill it — which is exactly where the ten-step manual sequence used to
begin. A capability nobody can find is not a capability.

### Added
- **The settings page states the access status above the token field**, and
  when it is incomplete says plainly not to create a token by hand, with a link
  to the page that creates it.
- **The token field's own description** names where it comes from.
- **The landing page warns when the installation is not ready**, lists what is
  missing and links to the setup. That is the first page anyone opens, and it
  was silent about an installation that could not run anything.

### Verified along the path a person actually takes
Token cleared to reproduce a fresh installation, then: the settings page shows
the notice and a link, the operations page's button runs the setup, the field
holds a 32-character token, and that token calls `local_catquizlab_job_claim`
successfully.

### Verification
PHPUnit 487 tests / 2960 assertions, Behat 32 scenarios / 229 steps, phpcs and
PHPDoc clean, 757 language strings per language.

---

## [0.6.9] — 2026-09-13

Issues #32, #33 and #34 — a fresh installation made ready from its own pages.

### #34 — A setup and readiness view
The pieces existed but were spread across the settings page, the operations
page and Moodle's own administration, so a fresh installation needed somebody
who knew the internal dependencies and the order to satisfy them in. That is
knowledge about this plugin's implementation, not about experiments.

`setup_wizard` answers one question in one place, in four stages ordered by what
depends on what: engine, experiment environment, worker, pipeline. Each step
says whether it holds and what would fix it; `run()` performs the fixes it can
and stops at the first stage it cannot complete — setting up a worker against a
missing engine produces a second failure that hides the first.

The pipeline stage is last on purpose. `pipeline_tick` ships disabled, which is
right: a task that hands out work should not start the moment a plugin is
installed. That is an argument for enabling it knowingly, not for making
somebody find it in the scheduled task administration — so it is offered here,
and only once the three stages it depends on are green. Cron itself is checked
beside it, because a task that exists and never runs looks exactly like a task
that is disabled.

### #33 — The experiment course creates itself
It is not a course in the ordinary sense: one section per experiment, one
adaptive quiz per run, everything generated, nobody teaching in it. Its
shortname, format and visibility follow from that role, which made asking an
administrator to create it first a question with one right answer.

`ensure_course()` adopts before it creates — an installation that already has
the course, from an earlier setup or a restore, must not end up with two, and
the second would silently hold half the experiments. A hidden category is
created alongside it, falling back to any category rather than failing the whole
setup over where a technical course sits.

### #32 — The worker runtime sets itself up
`worker_runtime` finds a usable Node, installs the npm dependencies (`npm ci`
where a lockfile exists, so the worker is the one that was tested), fetches the
browser into the cache the worker actually reads, and defaults the base URL to
`wwwroot`. Each through the same runtime environment as the worker, or they
install something nobody will find.

What is left for a shell is the operating system itself: Node has to exist and
be runnable by the web server user. The wizard says so in those words rather
than appearing to work on it.

An empty `chrome/` directory is not a browser — an interrupted download leaves
one behind, and the worker then fails as if nothing were installed — so the
check looks for an executable.

### Tests
Eight more: the four stages in dependency order, the wizard stopping without an
engine, the pipeline refusing to start over a broken setup, the course created
once and adopted when present, Node discovered without configuration, a wrong
Node path repairing itself, and a half-downloaded browser not counting as
installed.

### Verification
PHPUnit 487 tests / 2960 assertions, Behat 32 scenarios / 229 steps, phpcs and
PHPDoc clean, 752 language strings per language. Exercised on this instance from
an unset course and an empty browser cache: both were created, and the wizard
went from four blockers to one — cron, which does not run in this container.

---

## [0.6.8] — 2026-09-13

Issue #31: the worker's access to Moodle, set up by the plugin that needs it.

### The problem
Getting a worker running took ten steps across four areas of the Moodle
administration: enable web services, enable REST, enable the external service,
create a technical user, create a system role, grant two capabilities, assign
the role, authorise the user for the restricted service, mint a token for
exactly that pair, and paste it back into the plugin setting.

Any one of those missing produces the same symptom — a worker that claims
nothing — and there were thirteen listed ways to get it wrong. None of it is a
configuration decision: the service exists for this worker, its three functions
are this plugin's, and `local/catquizlab:worker` is granted to no role by
default precisely because it is not meant to be handed around.

### Added
- **`worker_access`** with two entry points, and the distinction matters:
  `verify()` only looks, so it runs on every page load, and `ensure()` changes
  the site when somebody asks. Idempotent by construction — every step checks
  before it acts, so running it after a partial manual setup completes that
  setup rather than duplicating it.

- **The access panel on the operations page** lists all eleven checks with an
  individual verdict, and offers one button when anything is missing.

### Notes on two decisions
- **A dedicated account, not the administrator's.** The token carries exactly
  the three functions the worker calls; if it leaks it is worth exactly that.
  An administrator's token is worth the administrator.
- **`auth = 'webservice'`, not `'nologin'`.** The first version used `nologin`,
  which looks equivalent and is not: the call came back
  `wsaccessusernologin`, which reads as a permission problem and is an
  account-type problem. Found by calling the web service with the token rather
  than by inspecting the rows — the setup verified as complete either way. The
  authentication plugin is enabled as part of the setup, since an account whose
  type is disabled is refused however correct everything else is.

### Tests
Five more: the whole access created in one operation, a second run changing
nothing, the token belonging to the technical account rather than to whoever
pressed the button, a partial setup completed without a second account or role,
and the role carrying both capabilities in the system context only.

### Verification
PHPUnit 479 tests / 2946 assertions, Behat 32 scenarios / 229 steps, phpcs and
PHPDoc clean, 716 language strings per language. End to end on this instance:
the setup ran from nothing to complete, and the resulting token then called
`local_catquizlab_job_claim` successfully.

---

## [0.6.7] — 2026-09-13

Issues #26, #27, #28, #29 and #30 — two of them defects in code written earlier
the same day.

### Security
- **The web service token no longer reaches the command line (#29).** It was
  passed as `--token=…`, where a process listing shows it to anyone who can run
  `ps`, and it opens every web service function the worker is allowed to call.

  The first fix was incomplete and the test caught it: moving the secret into an
  `env NAME=value` prefix only moves it from the worker's argv into env's own,
  which is just as visible. It is exported into the PHP process now and
  inherited by the child — `/proc/<pid>/environ` is readable by the owner and
  root, argv by anyone. The worker reads `CATQUIZLAB_WORKER_TOKEN` and still
  accepts `--token` for a manual run, where the person typing it already has the
  token in their shell history.

- **Runtime directories are no longer created world-writable (#30).** They were
  made with `@mkdir(…, 0777)`. They are now created through Moodle's own helper
  and then tightened to `0700` explicitly, rather than left to
  `$CFG->directorypermissions` — which defaults to `0777` across a dataroot.
  That default is reasonable for files a site serves and is not reasonable for
  a browser profile, its cookies and its cache.

  The error suppression is gone with it: a directory that cannot be created or
  written now fails where it happens, naming the path. Suppressed, it surfaced
  later as an EACCES from inside Puppeteer, and the reader debugged the browser
  instead of the file system.

### Changed
- **The engine is a declared dependency (#26, #27).** The note in `version.php`
  promised this — *"promote local_catquiz and mod_adaptivequiz to declared
  dependencies once the attempt runner exists"* — and the runner exists. The
  suite creates `mod_adaptivequiz` instances, writes `local_catquiz` test
  environments, materialises items into engine scales and plays attempts
  through the real activity; an installation without those plugins cannot do
  any of it. Versions are the ALiSe-v-1.2.0-legacy set, which is also the
  newest line that still supports Moodle 4.5.

### Added
- **The zero-question failure says what the page said (#28)**: url, title, the
  Moodle error or notification if there is one, otherwise the main region's
  text, plus the engine attempt id. "No question was presented" names the
  symptom and nothing else, and the cause is almost always on the screen the
  worker was looking at.

### Tests
Three more: the token absent from both argv and the assembled command while
present in the environment, the runtime directory not world-writable, and an
unusable runtime directory reported where it happens (skipped as root, which
ignores permission bits — saying so beats passing on a false premise). One
existing expectation was inverted: `worker_launcher_test` asserted the token
*was* in argv.

### Verification
PHPUnit 474 tests / 2918 assertions, Behat 32 scenarios / 229 steps, 11 worker
tests, phpcs and PHPDoc clean. Runtime directories verified at `0700` on disk.

---

## [0.6.6] — 2026-09-13

Issue #25: engine attempts that were created but never started.

### The defect
When the CAT selection fails before item one, `mod_adaptivequiz` throws and the
attempt row it had already written stays behind — `inprogress` with
`uniqueid = 0`, no stop reason, no finish time. It is neither a running attempt
nor a finished one; it is a record of a start that did not happen.

One is a curiosity. This instance had **20 of them among 167 attempts**, because
every retry of a failing attempt makes another: they accumulate rather than
appear. They distort attempt counts, resume paths can find them again, and where
an activity limits attempts they consume the allowance.

### Added
- **`engine_hygiene`** removes them, on the operations page and automatically in
  `pipeline_tick`. Scope is deliberately narrow: only attempts belonging to this
  lab's simulated persons, and only those with no question usage at all. A row
  with a `uniqueid` has answers attached and is somebody's data whatever state
  it is in — a plugin that deletes rows it did not create is worse than the
  defect it cleans up after.

  Deleted rather than closed: a closed empty attempt still counts as an attempt
  wherever attempts are counted, and it carries nothing worth keeping. The
  reason the start failed is on the lab attempt, where the worker put it.

- **`docs/design/issue-adaptivequiz-empty-attempt.md`** — the fix belongs
  upstream, and this is a workaround. The draft offers both designs: roll the
  attempt back before the exception, or close it explicitly with a stop reason
  and `resultvalid = 0`. Where the attempt count is limited, the rollback is the
  better of the two. The existing comment at that line already names the problem
  correctly — a leftover empty attempt should not be completed — but the branch
  then does nothing at all, while the branch beside it handles the normal case
  in full.

### Verified on this instance
20 empty attempts found and removed, the 147 real ones untouched.

### Verification
PHPUnit 471 tests / 2916 assertions, Behat 32 scenarios / 229 steps, 11 worker
tests, phpcs and PHPDoc clean, 694 language strings per language.

---

## [0.6.5] — 2026-09-13

Two P0 defects from real operation: issues #23 and #24.

### #24 — Runs are queued only once the CAT test can actually start

A structurally complete preflight passed — scales present, person parameters
present, enrolments present — and 1600 attempts were queued against a test that
could never select item one. Every job was going to fail identically before the
first question.

`cat_readiness` checks the arithmetic that decides this, before attempts are
queued:

- a test cannot ask more questions than its pool can answer;
- per-subscale minima multiply — twenty subscales at three questions each is
  sixty questions, whatever the global maximum says;
- per-subscale maxima cap the total the same way, so a global minimum above
  that sum is unreachable;
- an item the engine still treats as a pilot contributes nothing to the
  estimate, so a pool of pilots is an empty pool as far as selection goes.

Item counts come from the engine's own tables rather than from the lab's record
of what it created: the question is what the selection will see, not what was
intended. A run that fails the check goes to FAILED with the arithmetic in its
manifest — "2 usable items against a minimum of 4" is actionable where "not
ready" is not.

### #23 — The browser runtime is pinned, and fixable from the interface

A self-test passed as the interactive user while the worker failed as the web
server user with `Could not find Chrome`. Puppeteer resolves its cache from the
runtime of whoever runs it, so the two were never looking in the same place.

- `worker_launcher::runtime_environment()` pins `HOME`, `PUPPETEER_CACHE_DIR`
  and the three XDG paths, and creates the directories rather than assuming
  them — the failure they cause otherwise is an `EACCES` deep inside Puppeteer
  that reads as a plugin problem. Both launch paths and the self-test use it,
  which is what makes a green self-test mean something about the worker.
- **Run worker self-test** and **Install browser for the worker** on the
  operations page. The self-test now prints the user, uid and paths it ran
  with, so a run by hand and a run from cron are distinguishable in a report.

Verified end to end on this instance: the self-test first reproduced
`FAIL browser starts (Could not find Chrome …)`, the install action placed
Chrome in the worker's own cache, and the same self-test then reported
`ok browser starts (Chrome/148.0.7778.97)`.

### Tests
Eight more: a run whose pool cannot serve its minimum never reaching ready, the
refusal naming the arithmetic, a pool of pilot questions counted as empty,
subscale caps checked against the global minimum and floors against the global
maximum, a sound configuration passing, and the runtime being explicit rather
than inherited.

### Verification
PHPUnit 469 tests / 2910 assertions, Behat 32 scenarios / 229 steps, phpcs and
PHPDoc clean, 689 language strings per language, upgrade path replayed from the
previous version.

---

## [0.6.4] — 2026-09-13

Operating the suite from the plugin. Completes issues #14, #15 and the
circuit-breaker half of #17.

### The rule this release is about
Running, diagnosing and recovering an experiment has to be possible from the
plugin's own pages. A shell and a database client are how one investigates a
defect, not how one operates a plugin — and the reported installation needed
both to find out why 1600 queued attempts were not moving.

### Added
- **An operations view** (Reports → Operations) with four sections: system
  health, workers, the attempt queue and the runs in flight. Every question
  that previously needed SSH is answered there: is the worker ready, is one
  running, how many attempts wait, which one is stuck and since when, which run
  it belongs to, how many tries it has had, what the last error was, and
  whether the pipeline is blocked or merely slow.

- **`system_health`** — eight checks, each reporting three things: whether it
  passes, what it found, and where to go to fix it. A check that only says
  "failed" moves the work to the reader rather than doing it. Among them the
  Node major version, because a worker that starts on Node 18 and dies on its
  first dependency is worse than one that refuses to start: the queue looks
  served.

- **`worker_setup::ensure_token()`** — the worker token was the one piece that
  forced an operator out of the workflow entirely. It now enables web services
  and REST, authorises the account in the restricted service, mints the token
  and writes it into the plugin setting, so the worker command the interface
  shows is complete as it stands.

- **Recovery actions in the interface**: start workers, check for dead workers,
  release orphaned claims without waiting out a timeout, and pause or resume an
  individual run.

- **A circuit breaker.** Ten consecutive failures pause a run by themselves. A
  run whose attempts all fail the same way does not improve by being retried
  1600 times — it exhausts the queue and leaves nothing to diagnose. The streak
  is counted over the most recent attempts, so a run that failed early and
  recovered is not punished for its history, and a paused run hands out
  nothing: a pause that still gives work away is not a pause.

### Tests
Six more in `worker_registry_test`: a paused run handing out no work, a failing
run pausing itself at the limit and not one attempt earlier, a recent success
breaking the streak, every operational question having a health check, the
stalled pipeline named as a blocker rather than left to inference, and the
token created from the plugin without minting a second one.

### Verification
PHPUnit 461 tests / 2884 assertions, Behat 32 scenarios / 229 steps, phpcs and
PHPDoc clean, 675 language strings per language. The operations view rendered
against the live instance with real figures.

---

## [0.6.3] — 2026-09-13 (part 2)

Worker operation: slots, leases, heartbeats and visible failure reasons.
Addresses the reported issues #13, #16, #17 and #18, and the observable half of
#15.

### The reported failure
A site limited to `worker_concurrency = 1` ended up with two attempts claimed
at once, and nothing in the installation could say that a worker had gone.
Concurrency that only holds while nobody interrupts anything is not a limit.

### Added
- **`local_catquizlab_worker`, a worker registry.** Without it a worker exists
  only as an operating-system process: nothing can say how many are running,
  whether a slot is already taken, or when one last reported in.

  A **slot** is a concurrency place, so `worker_concurrency = 1` now means one
  live worker installation-wide rather than one job per process that happens to
  be started. Claiming a slot is an insert against a unique index, so two
  simultaneous dispatches cannot both win — the database decides, not a
  read-then-write in PHP that two processes can interleave. A worker restarting
  into its own slot is not treated as a collision.

  A **heartbeat** is the difference between slow and gone. A busy worker keeps
  reporting; a dead one stops. Declaring a live worker crashed is the expensive
  mistake — its attempt would be played twice — so the timeout is generous.

- **Leases on attempts.** A claim now names its holder and says when it lapses.
  Recovery reads the lease instead of `timemodified`, which a worker refreshes
  while it works: a genuinely stuck attempt and a slow one used to look
  identical. Attempts claimed before leases existed keep the timeout fallback,
  so none of them is stranded.

- **Failure reasons are kept.** The worker sends its own reason with the
  completion report, and it is stored on the attempt. A retried attempt used to
  offer nothing but a rising try count.

- **A worker and queue panel on the landing page**: live workers, crashed
  workers, the queue split by state, the five most recent failure reasons, and
  a named warning for the one combination that never resolves itself — attempts
  waiting with no worker running.

### Fixed
- **`launch_pool()` started the configured number of workers on every call.** It
  now starts only workers for slots nobody holds, and takes the slot before
  starting the process rather than after — starting first leaves a window in
  which a second dispatch sees the slot free. Workers are launched detached:
  the blocking `exec()` is why interrupting the caller used to leave a claimed
  attempt with nobody to finish it.
- **`pipeline_tick` reaps dead workers before falling back to the timeout.**
  Reaping hands attempts back with a known reason; the timeout can only guess
  that something went wrong somewhere.

### Tests
`worker_registry_test`, 13 tests: one worker per slot, a restart into its own
slot, free-slot accounting, a silent worker reaped while a reporting one is
left alone, the attempts of a dead worker released, release scoped to its
owner, recovery following the lease rather than the clock, the leaseless
fallback, the recorded failure reason, and a crash told apart from a clean stop.

### Verification
PHPUnit 455 tests / 2853 assertions, Behat 31 scenarios / 219 steps, 11 worker
tests, phpcs and PHPDoc clean. The reported case measured directly: with
`concurrency = 1`, the first dispatch takes slot 1 and a second attempt on the
same slot returns nothing.

---

## [0.6.3] — 2026-09-13 (part 1)

The engine comes from one coordinated branch again.

### Changed
- **`fetch-engine.sh` uses `ALiSe-v-1.2.0-legacy` for all three CAT plugins.**
  Checked rather than assumed: the branch exists in all three repositories, the
  highest Moodle requirement across them is 2024100700 (so Moodle 4.5 upwards),
  `local_catquiz`'s declared dependencies on the other two are satisfied within
  the set, `mod_adaptivequiz` carries its `subplugins.json`, and the branch
  contains the fixes for catquiz#59, #62 and the #64 stage counts. Verified by
  installing it and running the suite: all five engine pins pass.

  The `v-3.0` line is unusable here — `mod_adaptivequiz` requires 2025100600
  there, which only Moodle 5.2 meets, and Moodle aborts the whole installation
  rather than skipping the one plugin.

### Fixed
- **Nine tests failed with the engine installed, on a missing `version.php`.**
  `catquizcentralhub/client` and `/host` are Git submodules; a plain clone
  leaves them as empty directories, and because `local_catquiz` declares
  `catquizcentralhub` as a subplugin type, Moodle scans them and fails. Not with
  a warning — it aborts whatever asked for the plugin list, which is why
  ordinary tasks and tests died with it.

  `fetch-engine.sh` removes unpopulated submodule directories. They are not
  needed to drive the engine, and a half-materialised subplugin shell is worse
  than none. This is also the warning that appeared in the earlier CI logs.

### Verification
Installed locally on Moodle 4.5 with this branch: upgrade clean, PHPUnit 442
tests / 2811 assertions, Behat 31 scenarios / 219 steps, phpcs and PHPDoc
clean, all five engine pins passing, and an end-to-end run provisioning
`planned=24 questions=24 items=24 params=24 visible=24 failed=0` with a played
attempt whose trace carries scale abilities, standard errors and the ability
path.

---

## [0.6.2] — 2026-09-13

CI fix: the engine outgrew the Moodle releases this suite supports.

### Fixed
- **Every PHPUnit and Behat job failed before a single test ran.**
  `mod_adaptivequiz` on the `v-3.0` branch now declares
  `requires = 2025100600`, which only Moodle 5.2 meets. Moodle aborts the whole
  installation with `pluginrequirementsnotmet`, so the 4.5 and 5.0 jobs died
  during setup — not on anything this plugin does.

  `fetch-engine.sh` now reads the requirement out of the engine's own
  `version.php` files and compares it with the release the job is installing.
  Where the release cannot carry the engine, the directory is left empty and the
  job proceeds without it: the suite installs stand-alone by design, and its
  engine-facing tests skip when none is present. The check is made across all
  the engine's plugins at once, because they depend on each other — installing
  some of them is not a smaller engine, it is a broken one.

- **Three lifecycle tests assumed an engine.** They called
  `run_lifecycle::start()`, which the preflight correctly refuses without one —
  a run queued without an engine would look started and never move. Those three
  now skip where no engine is installed; the transition tests were rewritten to
  set up the post-start state directly, so the lifecycle itself stays covered on
  a site without an engine. Verified both ways by removing the engine and
  running the suite: 442 tests green with it and without it.

- `phpcs.xml` excludes `.github/`. CI helpers run before Moodle exists and
  cannot satisfy the `MOODLE_INTERNAL` check the Moodle standard requires of
  plugin code.

### Verification
PHPUnit 442 tests with the engine (12 skipped) and without it (11 skipped),
Behat 31 scenarios / 219 steps, phpcs and PHPDoc clean. `fetch-engine.sh`
exercised for both `MOODLE_405_STABLE` (engine skipped, with the reason stated)
and `MOODLE_502_STABLE` (engine placed).

---

## [0.6.1] — 2026-09-13

The web workflow closed end to end, from the reported lifecycle report.

### Fixed
- **"Choose an experiment course" led to `sectionerror`.** `settings.php`
  registered `local_catquizlab_settings` while the landing page linked
  `local_catquizlab` — two literals that had to agree, in two files. Both read
  `registry::SETTINGS_SECTION` now. It was the one link a fresh installation
  needs, and it was broken.
- **An experiment read "Executed" while every run was a draft at 0%.**
  `create_sweep()` set the status directly. Creating runs is not running them.
  There are now `EXPANDED`, `RUNNING` and `FAILED` states, and the experiment
  status is **derived** from its runs rather than stored, so the two can no
  longer tell different stories.
- **The web interface had no way to start a run.** Backend and task existed;
  nothing called them. There are now start actions per run, per experiment
  ("start all draft runs") and combined ("create sweep and start"). The
  interface implements no orchestration of its own — it calls
  `run_lifecycle::start()`, which queues the existing `orchestrate_run` task.
- **The handover from the last attempt to the result was never closed.** No
  status moved a run to aggregation, and nothing set it to finished afterwards.

### Added
- **`run_lifecycle`** — the one place that decides what state a run is in.
  Before this the same decision was made in the interface, in the worker's claim
  and complete calls and in the tasks, and they could disagree. The path is
  `DRAFT → SCHEDULED → READY → RUNNING → AGGREGATING → FINISHED`, with failure
  reasons recorded in the run manifest rather than only in a log.
- **`preflight`** — engine, host activity, experiment course, capability and
  worker are checked before a start, and what is missing is named. A missing
  worker warns rather than blocks: the run provisions and its attempts wait. A
  missing course or engine blocks, because a run queued without them looks
  started and never moves.
- The results view now says **why** it is empty: "No run has been started yet"
  plus the run tally, instead of blaming the filter for a run that never ran.
- `docs/design/issue-status-2026-09-13.md` — every one of the ten open issues
  checked against the code and the tests, with the places to verify each claim.

### Tests
- `run_lifecycle_test`, 18 tests: the full path as a status sequence, the
  aggregation queued exactly once across repeated completion callbacks, a run
  whose attempts all failed never reaching aggregation, the deleted experiment
  course, and a regression test that makes the reported state unreachable.
- Behat: four scenarios covering the settings link without `sectionerror`,
  "created is not executed", starting drafts from the web, and the results view
  explaining itself.
- `phpcs.xml` excludes `.github/`: CI helpers run before Moodle exists and
  cannot satisfy a `MOODLE_INTERNAL` check meant for plugin code.

### Verification
PHPUnit 442 tests / 2811 assertions, Behat 31 scenarios / 219 steps, phpcs and
PHPDoc clean, 618 language strings per language.

---

## [0.6.0] — 2026-09-03

**Beta.** `MATURITY_ALPHA` → `MATURITY_BETA`.

The whole chain has been exercised end to end against a real CAT engine, not
only against guard paths: a simulated person sits an adaptive test through the
`mod_adaptivequiz` interface, the trace is collected, and the recovered ability
is compared with the ground truth that person was generated from. A study of 90
attempts across three pool variants has been run through it, and all eight tabs
of the results interface render on it.

What beta means here, stated so nobody has to guess: the function is complete
and measured; what is missing is field use. Replication counts in a real study
need to be well above the five used so far — at 30 attempts per cell the
confidence intervals of the pool variants still overlap almost completely.

### Note on the engine
Checked at release time: `local_catquiz` `main` is at 2026083025 and does not
yet carry the fixes for catquiz#59, #62 and the #64 stage counts — the last
commit there is `fc76efb`. The version-gated pins in
`tests/engine_defects_test.php` therefore skip against `main` and take effect
by themselves once the merge lands, without a change here.

### Verification
PHPUnit 424 tests / 2753 assertions, Behat 27 scenarios / 187 steps, worker
check and 11 worker tests, phpcs and PHPDoc clean, 600 language strings per
language, all test classes loading under PHPUnit 11.5, savepoint below the
version ceiling.

---

## [0.5.1] — 2026-09-03

CI fix for the engine pins added in 0.5.0.

### Fixed
- **The pins failed in CI because they assumed an engine version.** They were
  written against `local_catquiz` 2026090204, where the fixes for catquiz#59,
  #62 and the #64 stage counts landed, but CI installs the engine's `main` —
  currently 2026083025, which predates all three. Every PHPUnit job in the
  matrix went red reporting a regression that had not happened, which is the
  worst kind of red build: it trains people to ignore the colour.

  The pins now read the engine's version and skip below 2026090204 with a
  message saying so. A guard on a repair can only speak about a release that
  has the repair.

### Verification
Both directions measured with the engine's version switched by hand: on
2026090204 all five pins run and pass; on 2026083025 the three version-gated
ones skip and the suite stays green. PHPUnit 424 tests, phpcs and PHPDoc clean,
all test classes loading under PHPUnit 11.5.

---

## [0.5.0] — 2026-09-03

Verified against `local_catquiz` 2026090204 (`improve-performance-testadministration`).

### The claim that was overtaken
> "`$CFG->debug = DEBUG_DEVELOPER` schließt `local_catquiz | store_debug_info = 1`
> derzeit aus."

**No longer true.** With both active, an attempt now plays 16 items, writes
10,954 characters of `debug_info` across 17 rows, and the ability path is
collected (`path: 17`). Both engine defects this suite reported are fixed in
2026090204: `get_ability_range()` declares `int` (catquiz#59) and `debuginfo.php`
reads `$newdata['lastquestion'] ?? []` (catquiz#62).

The pins in `tests/engine_defects_test.php` did their job: they failed on the
new engine and their messages named what to update. They now hold the repairs
in place instead of the defects — a signature that loosens again would bring
back an abort that points at the wrong place.

### Reproduction of catquiz#64, and what the new diagnosis shows

1. `local_catquiz` 2026090204 installed.
2. Reproduced with `maxquestionspersubscale = 1`: the attempt stops after **2
   answered questions** of a required minimum of 10, with 22 unplayed items
   left in the pool. `mod_adaptivequiz` records `attemptstopcriteria = "An error
   occured"`.
3. From the attempt's cache: **both keys are absent.**

```json
{"available": false, "error": null, "stagecounts": null,
 "reason": "stage-counts-not-recorded-by-this-engine"}
```

The engine's own attempt row explains why: `catquizerror = false`. The
selection never reported a failure, so `after_error()` — the only place that
writes `catquizerror` and `catquizstagecounts` — does not run. **The diagnosis
added for #64 is not set for the abort #64 describes.**

That is the finding, and it is a useful one: without it, any statement about
which stage empties the pool would be guesswork, which is exactly what the
counts were meant to end. Writing them on every completed selection, not only
in the error path, would close the gap.

### Added
- **`enginediagnosis.php`** reads `catquizerror` and `catquizstagecounts` from
  the attempt's session cache. It has to run in the browser session of the
  person whose attempt it was — the cache is session-scoped, so a CLI script or
  a call under the worker's own token sees an empty cache. It distinguishes "no
  counts recorded" from "a stage counted zero", because those point at
  completely different things.

---

## [0.4.3] — 2026-09-02

Release documentation.

### Changed
- `docs/sessions/session-003.md` records the session end to end: issue #9 with
  its eleven sub-findings, the first real engine integration, the chain of
  defects between a queued attempt and a completed one, the study parameters,
  and the closing study.
- `docs/design/status.md` describes 0.4.2 and names what remains — two engine
  defects held by test, and a replication count that needs to grow well beyond
  five before the pool variants can be told apart.

---

## [0.4.2] — 2026-09-02

**A study at a size where the dispersion means something.** Three pool variants
× five replications × six persons = 90 attempts, all played through the
browser.

### Result

| variant | n | items | SE | bias | 95% CI |
|---|---|---|---|---|---|
| ideal | 30 | 16.0 | 0.913 | +0.706 | [+0.256; +1.156] |
| calibration error | 30 | 16.0 | 0.937 | +0.512 | [+0.044; +0.980] |
| depleted | 30 | 11.2 | 1.071 | +0.659 | [+0.173; +1.145] |

The three confidence intervals overlap almost completely, so **no disturbance
shows a demonstrable effect on the bias** at this size. That is the honest
reading, and it is why the interface reports the interval beside the point
estimate: the ΔRMSE of −0.039 and +0.065 against the ideal pool are a fraction
of a standard error apart and mean nothing on their own.

What the disturbances *do* show is elsewhere. A depleted pool cannot fill the
test — 11.2 items instead of 16 — and pays for it in precision: SE 1.071
against 0.913. That is a real, interpretable effect, and it appears in the
length and precision columns rather than in the bias.

Local diagnostics over 180 subscale observations: bias −0.030, RMSE 1.776,
1-SE coverage 52.2%, 2-SE coverage 80.6%.

### Verified
All eight tabs render on 90 attempts, including robustness with a full ideal
reference for the first time. Raw data lists 90 rows; the exports produce 16,
91, 181 and 299 lines.

---

## [0.4.1] — 2026-09-02

Engine updated to `main` (2026083025) and its defects pinned by test.

### Checked against the new engine

| Point | State |
|---|---|
| `progressretention` / `progressretentiondays` | **implemented** — progress-row retention is configurable now, which was the first thing this suite asked for upstream |
| catquiz#59, `get_ability_range(array_key_first(...))` | open, `feedbackgenerator.php:446` unchanged |
| `debuginfo.php` reading `lastquestion` unguarded | open, line 347 unchanged |
| `local_catquiz_personparams.standarderror` | still written empty |

Measured, not read: with `DEBUG_DEVELOPER` and `store_debug_info` both on, an
attempt still does not start on the new engine.

### Added
- **`tests/engine_defects_test.php`** pins each of the four points. Every pin
  fails once the engine is fixed — deliberately. A workaround that outlives its
  cause is not free: it hides the repaired behaviour and keeps a limitation in
  the documentation that no longer exists. Each failure message names what to
  remove. The tests skip where no engine is installed, so CI stays green.
- `docs/dev/environment-setup.md` records the state and the practical
  consequence: `DEBUG_DEVELOPER` and `store_debug_info` exclude each other
  until the `lastquestion` access is guarded, so collecting the ability path
  means setting `$CFG->debug = 0` for that run.

---

## [0.4.0] — 2026-09-02

The three remaining gaps, closed.

### Added
- **Standard errors computed from the items a person actually saw.** The engine
  records one on its own attempt row but leaves
  `local_catquiz_personparams.standarderror` empty, so nothing downstream could
  say how precise an estimate was — and a diagnosis without a precision is a
  number without a claim.

  The lab can compute it, because it knows the true item parameters it
  generated: Fisher information per item, summed over the administered items,
  SE = 1/√I. This is the identity the feasibility view already used in the
  other direction. Two limits are stated in the class: the information is
  evaluated at the *estimated* ability, which is what an operational test can
  do, and it assumes the model the items were generated under.

  Measured on the sweep: global SE 0.538 from I = 3.456 over 16 items;
  per-scale 0.752 and 0.768; 23 of 24 subscale observations now carry a local
  SE, giving 1-SE coverage 43.5% and 2-SE coverage 87.0%. The engine's own
  values are still preferred where it writes any — empty means "nothing
  usable", not "no rows", since it writes rows full of nulls.

- **`docs/design/issue-catquiz-debuginfo-lastquestion.md`**, short: the
  unguarded `lastquestion` access is a PHP notice, and only `DEBUG_DEVELOPER`
  turns it into an exception that aborts the attempt.

### Verified
- **The robustness tab, with data for the first time.** A sweep over three pool
  variants with everything else held constant — the only way a difference is
  attributable to the disturbance rather than to the strategy:

  | variant | items | RMSE | ΔRMSE vs. ideal | Δbias |
  |---|---|---|---|---|
  | ideal | 24 | 0.769 | — | — |
  | calibration error | 24 | 0.905 | **+0.136** | −0.118 |
  | depleted | 10 | 0.694 | −0.075 | −0.436 |

  A miscalibrated pool costs precision, which is what the design predicts. The
  depleted pool comes out slightly better, which at three attempts per cell
  says nothing — and the interface reports the dispersion beside it rather than
  the point estimate alone.

### Verification
PHPUnit 419 tests / 2748 assertions, phpcs and PHPDoc clean.

---

## [0.3.6] — 2026-09-02

**The results interface walked through with real data.** All eight tabs render
without an exception and without a missing language string, on the twelve
attempts of the two-strategy sweep:

| tab | tables | rows | charts |
|---|---|---|---|
| Overview | 3 | 6 | — |
| Global metrics | 4 | 13 | 3 |
| Subscales | 3 | 9 | 1 |
| Deficit detection | 4 | 10 | — |
| Robustness | — | — | — |
| Test flow | 3 | 24 | 1 |
| Raw data | 1 | 12 | — |
| Export | 1 | 4 | — |

Every tab names its aggregation: *"Aggregated over 12 attempts in 4 runs and 2
replications. Dispersion: 95% confidence interval over replications."*

The global tab reports bias 0.960 [0.257; 1.663], RMSE 1.5289 and a correlation
with ground truth of 0.7506, beside a scatter plot with labelled axes and a
y = x reference.

Robustness is empty on purpose and says why: *"Only ideal-pool runs match this
filter, so there is nothing to compare."* The sweep varied the strategy, not
the pool, so a robustness figure would have compared conditions that differ in
something else — which is exactly what the tab refuses to do.

### Note for operators
Every page returned "Section error!" until the plugin upgrade was run. A version
bump without `admin/cli/upgrade.php` leaves Moodle unable to load the plugin's
`settings.php`, so the admin page it registers does not exist and every URL
under it fails. Nothing in the plugin causes it, but it looks alarming and
costs time to trace, so it is written down here.

---

## [0.3.5] — 2026-09-02

### Changed
- The upstream issue on `lastquestion` is now a short one, and it leads with
  the condition rather than the symptom: the unguarded access is a PHP notice,
  and only `DEBUG_DEVELOPER` turns it into an exception. On a normal instance
  `(array) null` becomes `[]` and nothing happens.
- `docs/dev/environment-setup.md` states the consequence for this environment.
  The two settings do not currently combine, so a choice has to be made:

  | Purpose | `$CFG->debug` | `store_debug_info` |
  |---|---|---|
  | Play attempts, collect the ability path | `0` | `1` |
  | Work on the plugin, PHPUnit, Behat | `DEBUG_DEVELOPER` | `0` |

  The environment now sits on the first row, since without the path half the
  evaluation stays empty. The `config.php` line says why, so the next person
  does not switch it back and lose the traces.

### Note on collection runs
A sweep of four runs with three persons each provisions cleanly (24 items
engine-visible per run), but playing twelve attempts through a real browser
takes longer than a single command in this environment allows — roughly half a
minute per attempt against the built-in PHP server, which also drops
connections under parallel sessions. Collecting a full sweep needs either a
longer-running worker outside the session or a proper web server.

---

## [0.3.5] — 2026-09-02

**First sweep with real data.** Two strategies, two replications, three persons
each — twelve attempts played through the browser, then evaluated:

| strategy | items | error (mean) | runtime |
|---|---|---|---|
| Estimate global ability (MFI) | 8.0 | +0.84 | 16.0 s |
| Fixed-form baseline | 16.0 | +1.08 | 26.3 s |

MFI reaches a slightly smaller error with half the items and in two thirds of
the time, which is the behaviour the design predicts. Exposure: 63 of 96 items
used, 33 never shown, maximum rate 0.25, Gini 0.475. Local diagnostics: 24
subscale observations with true and estimated deltas.

The four export levels produce 5, 13, 25 and 97 lines respectively.

### Added
- `docs/design/issue-catquiz-debuginfo-lastquestion.md`, shortened to the point:
  the unguarded `lastquestion` access is a PHP notice, and only at
  `DEBUG_DEVELOPER` does Moodle turn it into an exception that aborts the
  attempt. On a normal instance `(array) null` becomes `[]` and nothing
  happens. Scope first, then cause, then the one-line fix.

---

## [0.3.4] — 2026-09-02

**The step-by-step ability path is collected.** A full adaptive test, one θ
estimate per step:

    step  1  question 880  ability -0.4600
    step  2  question 881  ability -0.4752
    step  3  question 882  ability -0.6992
    ...
    step 16  question 899  ability -0.2774
    true θ -0.4795

### Corrected
My previous finding was half right, and Ralf's counter-observation settled it.
The unguarded access to `lastquestion` in `debuginfo.php:347` is real, but it
only aborts an attempt on an instance running `DEBUG_DEVELOPER`, where Moodle
turns the PHP notice into an exception. On a normal instance `(array) null`
becomes an empty array and the test runs — which is why it works in a full
environment. Measured both ways with everything else identical. The upstream
issue now states the scope first, and its title says "at developer debugging"
rather than claiming attempts are broken in general.

### Fixed
- **The ability path was parsed as a map and is a rendered line.** The engine
  writes `"Scale: 0.5, Scale / K1: 0.4"` into each debug row — readable in a
  report, useless to a machine. Without translating the names back into scale
  ids the entire path was dropped silently, which is why `path: 0` persisted
  even where `debug_info` was present. A name the run does not know is skipped
  rather than guessed at.

### Verification
17 debug rows collected, 16 flow steps with an ability each, `scaleabilities`
4 per attempt. PHPUnit 414 tests, phpcs and PHPDoc clean.

---

## [0.3.3] — 2026-09-01

### Answered
**Why `local_catquiz_attempts.debug_info` stays empty even with
`local_catquiz | store_debug_info = 1`.** Measured in isolation on a fresh run:
with the setting on, no attempt starts at all — the first question never
appears and the activity reports "couldn't define the first question". With the
setting off and everything else identical, the same test plays 16 items.

The cause is in the engine and is the same shape as the colour-key defect fixed
in 0.3.0: an exception in the feedback path aborts the question selection, and
the visible message points somewhere else. `debuginfo.php:347` reads
`$newdata['lastquestion']` without checking it exists, while every neighbouring
field in the same structure is guarded with `isset()`. At the first question of
an attempt there is no last question, so the access throws, the exception is
caught in `return_next_testitem()` and turned into a general error.

`lastquestion` is also removed from the attempt data on purpose in
`catquiz.php:1874`, so the key is missing systematically rather than only on
the first call.

Drafted as `docs/design/issue-catquiz-debuginfo-lastquestion.md`. Until it is
resolved, `debug_info` is unreachable — the field is only written when the
setting is on — and the engine's ability path stays unavailable with it.

The engine tree was restored byte-identically after the measurement.

---

## [0.3.2] — 2026-09-01

The study's item-parameter distributions, one question category per experiment,
and the reason `store_debug_info` still breaks an attempt.

### Added
- **The declared item-parameter distributions.** Discrimination 0 < a ≤ 5 with
  its most likely value at 2, guessing 0 < c < 0.5 with its most likely value
  at 0.25. Both are stated as *modes*, so the parameters are derived from the
  mode and not from a mean — for a skewed distribution the two are different
  numbers, and taking one for the other would shift the whole pool.

  Discrimination uses a lognormal with `meanlog = log(2) + sdlog²`, which puts
  the mode exactly at 2. Guessing needed a new distribution: it is bounded on
  both sides *and* has an interior mode, which neither a normal nor a lognormal
  can express, and clamping either would pile probability onto the very
  boundaries the design keeps clear of. A symmetric beta on the interval puts
  the mode at the midpoint by construction. Drawn 20 000 times: a in
  [0.34, 5.00] with its mode near 1.8, c in [0.001, 0.499] with its mode near
  0.26.
- **One question category per experiment**, created in the course context and
  named after the experiment. A shared bank becomes unreadable after a few
  sweeps, and an item should be traceable to its study without consulting the
  lab's tables.

### Diagnosed
`store_debug_info` still prevents an attempt from starting, and it is not the
colour bug from 0.3.0. Instrumenting the chain again shows the selection
working and the debug feedback generator failing:

    select_question -> question 728
    update_attemptfeedback THREW: Undefined array key "lastquestion"
      @ feedbackgenerator/debuginfo.php:347

`debuginfo.php` reads `$newdata['lastquestion']` unconditionally, and at the
first question of an attempt there is none. That is the same shape as issue #59
— a feedback generator assuming state that does not exist yet — and it belongs
in the same report. The instrumentation was removed; the engine tree is
byte-identical to its checkout.

Until that is fixed the ability path stays unavailable, because it exists only
in `debug_info`.

---

## [0.3.2] — 2026-09-01

Study parameters, one question category per experiment, and a note on the trace
sources.

### Changed
- **The discrimination distribution is now a beta, not a lognormal.** The
  design states 0 < a ≤ 5 with the mode at 2. The lognormal met the mode but
  not the range: measured over 20,000 draws, **9.4% landed on exactly 5.0** and
  the modal bin was the top one. A clamp catching a tenth of the draws is not a
  guard, it is the shape — and it would have given a tenth of every pool an
  identical, maximal discrimination. `Beta(3, 4)` on (0, 5] cannot leave its
  range and has its mode exactly at 2. Measured: median 2.12, modal bin
  2.0–2.1, maximum 4.76.
- The guessing distribution was already `Beta(2, 2)` on (0, 0.5) with its mode
  at 0.25, which the same measurement confirms: median 0.251, modal bin
  0.24–0.25, maximum 0.497.
- **One question category per experiment.** Everything in a single category
  leaves a bank nobody can navigate after a few sweeps. The existing helper
  only resolved a category once the experiment had a course recorded, and
  materialisation runs before the container stage — so every run fell back to
  the shared category. It now uses the configured course until the experiment
  has its own.

### On the trace sources
`store_debug_info` was retested now that the colour-key defect is fixed, since
that defect lived in the same feedback path. It does not help: with the setting
on, the attempt still does not start. The engine's ability path therefore
remains unavailable until catquiz#59 is resolved, and the per-scale abilities
continue to come from the engine's attempt row, which every site writes.

`local_catquiz_progress.json` is archived with each trace and carries the item
sequence, the responses with their fractions and the scale lifecycle. What it
does not carry is a path: `progress::update_ability()` overwrites the value per
scale rather than appending, so only the final estimate survives there.

---

## [0.3.1] — 2026-09-01

**The full DPF evaluation runs against real data.** A person with subscale
deviations was measured, and the local diagnostics have something to work with:

    twin r001-t00001 (subscalevariation): true -0.4795  est -1.9777
      K1.1: true delta +0.1833   estimated +0.7677
      K1.2: true delta -0.5800   estimated -0.3823
    local recovery: n=4, bias +0.976, RMSE 1.178, r 0.369
    ranking: Spearman 1.0, top-1 agreement 1.0

### Fixed
- **The per-scale abilities never reached the trace.** They were read from
  `debug_info`, which a site only writes with debug information switched on, so
  a plain run collected nothing and every local diagnostic was left without
  data. The engine also records them on its own attempt row, and that is the
  fallback now — `scaleabilities` went from 0 to 4 per attempt.
- **Per-scale standard errors were looked up by attempt id only.** A completed
  attempt left its person parameters with a null attempt id, so the lookup
  found nothing at all. The user and context of the attempt identify the same
  rows.
- **"An error occured" counted as the stop rule succeeding.** The host activity
  reports it whenever the engine returns no question — including when every
  subscale has simply reached its own maximum, which is what ends a healthy run
  here. Counting it as a success would have inflated the stop-rule rate with
  runs that ran out of room.

### Note
A test ends after 16 items because `maxquestionspersubscale` is 8 and there are
two subscales. That is the configuration working, not a defect — but the
engine's stop reason does not say so, which is why the figure is now reported
as an unsuccessful stop rather than a successful one.

---

## [0.3.0] — 2026-09-01

**A simulated person completed an adaptive test.** Sixteen items, and the
estimate lands on the ground truth:

| | true θ | estimated θ | error |
|---|---|---|---|
| person 1 | −0.4795 | **−0.4552** | 0.024 |
| person 2 | −1.7780 | **−1.9777** | 0.200 |

### Fixed
- **The feedback colour keys were invented, not chosen from the engine's
  palette.** The palette depends on the number of bands — for two bands the
  valid keys are `3` and `6`, not `1` and `2` — and an unknown key made
  `comparetotestaverage` fail on an undefined index.

  The consequence was completely out of proportion to the cause. The failure
  happens in `update_attemptfeedback()`, which the engine calls *after* it has
  already selected the next question: `select_question` returned question 632
  with `iserr=false`, the exception was raised while rendering feedback, and
  the attempt ended holding a question it could not show. Every diagnosis until
  now therefore looked at the pool — which was never the problem.

### How it was found
By instrumenting the engine's preselect chain temporarily and counting
candidates after every step, as the analysis suggested. The counts settled the
question in one run:

    initial 24 → removeplayedquestions 23 → ... → filterbyquestionsperscale 23
    select_question -> question 632, iserr=false
    update_attemptfeedback THREW: Undefined array key 1

No filter ever emptied the pool. The instrumentation was removed afterwards;
the engine tree is byte-identical to its checkout.

### Still open
The trace records `stop="An error occured"` and carries no per-scale abilities,
standard errors or ability path, so the local diagnostics and the test-flow view
have no data yet. The global outcome — sixteen items and a recovered θ — is
there.

---

## [0.2.26] — 2026-09-01

### Fixed
- **The worker treated the absence of a question as a finished attempt.** A
  failure page, a redirect and a page that has not rendered yet all look alike
  from the browser's side, and treating them alike turns any of them into a
  successful run. It now requires the activity's own finish page and otherwise
  reports the URL, the title and what the page says.

### Ruled out for the one-question attempt
Measured against the real engine, not reasoned about:

| Hypothesis | Result |
|---|---|
| The worker's DOM handling | **Not the cause.** A manual browser run with no worker code involved ends identically, on `attemptfinished.php`, with "minimum number of questions was not reached". |
| `remove_uncalculated()` dropping items | **No.** The engine returns 24 items, all with a model, a difficulty and status 4. |
| `updatepersonability()` failing | **No.** The response arrives (`state: gradedright`, `fraction: 1.000`) and the abilities update from 0 to 0.330 on all three scales — the scale-selection fix of 0.2.25 did that. |
| Effective maxima being 1 | **No.** `maximumquestions` 250, `max_attempts_per_scale` 8, 24 items. |
| The SE stop rule biting immediately | **No.** Narrowing the window to 0.05/0.30 changes nothing. |
| Crossed question/item/param references | **No.** All links hold across 400 items, verified with the id sequences deliberately offset. |

The DOM id format the analysis describes is confirmed — `question-110-1` is
usage 110, slot 1 — and the worker has read it that way since 0.2.15, sending
usage and slot for the server to resolve.

What remains, for whoever picks this up: after one answered question the
abilities are updated and 23 unplayed items with known parameters remain, yet
mod_adaptivequiz ends the attempt regularly. The candidates left in the shared
path are `maximumquestionscheck`, `mayberemovescale` and `noremainingquestions`.

---

## [0.2.25] — 2026-09-01

### Fixed
- **The test's scale selection had a hole in the middle.** Only the leaves were
  reported as subscales, so a three-level tree (root → domain → subscale)
  reached the engine as root plus leaves with the domain missing — while the
  items hang on the leaves and a leaf is only reachable through its domain.
  Every scale below the root is selected now.

### Added
- **`run_verifier::link_report()`** and the `links` section of `cli/verify.php`
  check, per item, that `question.id = local_catquiz_items.componentid`, that
  `itemparams.componentid` names the same question, that `activeparamid` points
  at that parameter set, that `itemparams.itemid` points back at the item, that
  both share a CAT context, and that the scale lives in it. Row counts per
  table cannot catch a crossed reference — they agree while a pointer is wrong —
  so each link gets its own verdict and a failure names the item.

  Verified by crossing a reference on purpose: the report named exactly the two
  links that broke. The check was also run with the item-parameter sequence
  pushed ahead deliberately, so the ids could not coincide; without that, all
  three ids run in lockstep on a fresh site and the join proves less than it
  appears to.

### Measured
For the record, against the real engine: 24 distinct question ids, 24 engine
items, 24 parameter sets, all seven links holding across 400 items and 31 runs.
The root scale returns 24 items when subscales are included and none without,
and the attempt's own settings carry `includesubscales: true`.

---

## [0.2.24] — 2026-09-01

### Fixed
- **Questions did not carry their item name.** The name lived only in the lab's
  own table, so `<idnumber>` came out empty in an XML export and a question in
  the bank could not be traced back to the item it represents. The item name is
  now the question's ID number — which is where Moodle keeps exactly this kind
  of external identifier, and it travels through export and import — prefixed
  with the run, because several runs share one question category and an ID
  number has to be unique within it.
- **The question name did not mention the item either.** It read
  `CATLab CATLab run 183 / K1.2 #12`, repeating the scale and omitting the
  identifier. It now reads `Q-1-2-012 — CATLab run 183 / K1.2`.

### Note on question ids
High question ids in a demonstration export are accumulation, not a defect: 31
runs at 24 items each had produced 400 questions in this environment. Each run
does create exactly its planned items. They all land in a single question
category, though, which is worth revisiting — one category per experiment would
mirror the course sections and keep a bank usable after a few sweeps.

---

## [0.2.23] — 2026-09-01

### Added
- **`cli/export_pool.php`** exports a run's pool for inspection elsewhere:
  the questions as importable Moodle XML, the item parameters as CSV with the
  lab's ground truth beside the values the engine actually holds, and the scale
  tree with the item count per scale. The three belong together — questions
  without parameters are unusable for CAT, parameters without questions
  describe items that do not exist, and both without the tree carry scale ids
  that mean nothing on another site.

  The CSV includes `is_known_parameter`, which is the distinction that decides
  whether the engine learns from an item at all.

---

## [0.2.22] — 2026-09-01

Every lab item counted as a pilot question.

### Fixed
- **Item parameters were stored with status `CALCULATED` (1).** The engine
  treats an item as a pilot question while its parameter status is below
  `UPDATED_MANUALLY` (4) *and* it has fewer responses than the pilot threshold
  — and a pilot contributes nothing to the ability estimate. Every lab item met
  both conditions, so the engine administered one, learned nothing from it, and
  ended the attempt. `catquiz_includepilotquestions = "0"` did not help: the
  items were not excluded, they were simply uninformative.

  A lab item genuinely is a manually set parameter. Its difficulty and
  discrimination are the ground truth the simulation was built from, not an
  estimate from responses, which is exactly the case the engine calls "updated
  manually". Stored as status 4 now, and the progress snapshot confirms
  `is_pilot=false`.

### Verification
The engine's error on finishing an attempt is gone — the stop reason is empty
rather than "An error occured". PHPUnit 404 tests, Behat 27 scenarios, phpcs
and PHPDoc clean.

### Next thread
The attempt still ends after one item, now without an error. Two observations
from the progress snapshot, for whoever picks this up:

- `activescales` contains only the root scale (246); the two subscales that
  hold the items (248, 249) are not among them.
- `abilities` stays at `{"246": 0}` after the answer — the estimate is not
  updated, so the stop criteria cannot move either.

Both point at the same place: the scales that carry items are not the scales
the attempt considers active.

---

## [0.2.21] — 2026-09-01

Stale engine caches, and what the per-scale limits actually mean.

### Fixed
- **A freshly provisioned run could not present its first question.** The
  engine caches what it knows about scales, contexts and items; a run whose
  caches still described the previous one showed no question at all, and the
  engine's own message blamed the configuration. Provisioning now purges every
  store that describes the pool a test will be played from —
  `changesintestitems`, `changesincatscales`, `changesincatcontexts` plus the
  `adaptivequizattempt` and `catscales` stores — as its last act before the
  test is created. The earlier purge covered only the item stores, which was
  enough to make items visible and not enough to make a test playable.

### Learned
`min_attempts_per_scale` and `max_attempts_per_scale` are the number of
questions asked per scale, not a property of the pool. That makes the two
budgets a pair that has to add up: with two subscales and a maximum of four
questions each, a test can ask at most eight — while `minimumquestions` asked
for ten. The engine then ends with *"minimum number of questions was not
reached"*, and nothing in either setting looks wrong on its own.

Item counts per scale in the demonstration run: 12 for each of the two
subscales, none directly on the root or the domain, which is the intended
shape — items hang on the leaves.

### Verification
Both queued attempts of a run were played without any manual cache purge, and
engine attempts 81 and 82 were recorded. PHPUnit 403 tests, Behat 27 scenarios,
phpcs and PHPDoc clean.

### Not yet
Each attempt still ends after its first answered question. The engine selects
no second item although each subscale holds twelve, which is the next thing to
look at.

---

## Untersuchungsstand (Stand 0.2.20)

Beobachtungen aus dem Lauf gegen die reale Engine, festgehalten für die
Fortsetzung:

| Strategie | Verhalten |
|---|---|
| `classic` (engine 7) | Attempt startet, Frage 1 erscheint, Antwort wird angenommen. Danach Ende mit *„Test result can not be calculated because minimum number of questions was not reached"*, `skip_reason: lastquestionnull`. |
| `fastest` (engine 1) | Attempt startet nicht; die Seite bricht im Feedback-Pfad ab. |

Gemeinsame Rahmenbedingungen beider Läufe: 24 Items, alle über den
Engine-Abrufpfad sichtbar, Itemparameter mit Status `CALCULATED`,
Personenparameter auf allen Skalen gesetzt, `minimumquestions = 10`,
`maxquestionsscalegroup = 3/4`, `standarderrorgroup = 0.35/1.0`, Feedback mit
zwei Bändern je Skala.

Auffällig: Die Wurzelskala hat genau ein Kind (`164 → 165`), die eigentlichen
Subskalen hängen eine Ebene tiefer. `min_attempts_per_scale = 3` und
`max_attempts_per_scale = 4` beziehen sich möglicherweise auf eine andere
Ebene, als der Pool sie anbietet.

---

## [0.2.20] — 2026-09-01

The feedback configuration, which the attempt cannot start without.

### Fixed
- **The quiz settings described no feedback ranges.** The engine reads
  `numberoffeedbackoptionsselect` and the per-scale
  `feedback_scaleid_limit_lower/upper_<scaleid>_<n>` keys whenever it builds an
  attempt's feedback — including at the very first question — so without them
  the attempt could not start at all. Nothing about the word "feedback"
  suggests that a test which shows none still needs the settings, which is why
  this was missed for so long. Each scale now gets two evenly spread bands over
  the ability range, plus `catquiz_scalereportcheckbox_<scaleid>`, so the
  engine computes and reports a per-scale ability at all.

  The bands are spread evenly on purpose: the lab measures abilities rather
  than interpreting them, and any other split would state a judgement the study
  has not made.

### Verification
Attempts now start against the real engine: both queued attempts of a run were
played, engine attempts 12 and 13 were recorded and linked, and traces were
collected. PHPUnit 402 tests, Behat 27 scenarios, phpcs and PHPDoc clean.

### Not yet
Each attempt still ends after its first answered question with the engine's
"An error occured" and no ability path. That is the next step, and it is one
question further than the last release reached.

---

## [0.2.19] — 2026-09-01

The real error message, and what was hiding it.

### Diagnosis
With `local_catquiz | store_debug_info` enabled, the `TypeError` reported in
0.2.17 gives way to the message that actually explains the failure:

    Sorry, but couldn't define the first question to start the attempt,
    the quiz is possibly misconfigured.
        mod_adaptivequiz\cat_session::run_item_administration_locked

So the `TypeError` in `get_ability_range()` was never the cause — it is what
the engine raises while trying to render the feedback for a failure that has
already happened, and it replaces the diagnosis with a stack trace pointing at
the wrong place. The upstream issue has been extended accordingly: securing the
method restores the engine's own error message, which today depends on whether
debug information is switched on.

Checked and ruled out along the way: item status (`ACTIVE`), item-parameter
status (`CALCULATED`), engine visibility (24 of 24), person parameters (seeded
on all four scales in the right context), scale names, and the item budget
against the pool size. The remaining candidate is the first-question selection
itself — `firstquestionselector` takes a peer mean or the configured fallback,
and this is where the run stops.

### Verification
PHPUnit 401 tests, Behat 27 scenarios, phpcs and PHPDoc clean.

---

## [0.2.18] — 2026-09-01

Starting person parameters, and the upstream issue drafted.

### Added
- **Simulated persons are given a starting ability of 0.0 on every scale of
  their run.** The engine expects a person to have one before it chooses a
  first question; in normal use the activity's entry path establishes it from a
  peer mean or the configured fallback. A person the worker drops straight into
  an attempt has never been through that path, so the lab states the value
  itself. 0.0 is also the right value for an experiment: every simulated person
  starts at the scale midpoint, so an estimate is shaped by that person's
  answers rather than by whoever sat the test before them. An ability the
  engine has since measured is never overwritten — seeding is a starting point,
  not a reset.
- `docs/design/issue-catquiz-ability-range-null.md`: a short upstream issue for
  local_catquiz. `attemptfeedback::update_data()` returns before setting
  `catscales` when no person abilities exist, and `feedbackgenerator.php:419`
  reads the key regardless and passes `array_key_first()` — that is, `null` —
  to a method declaring `int`. The proposal is to fall back to the test's
  primary scale and to let the signature state the expectation, so a bad call
  reports where it originates rather than one layer down in a constructor.

### Verification
Provisioning writes eight parameter rows for two persons over four scales and
stays green end to end against the real engine. PHPUnit 401 tests, Behat 27
scenarios, phpcs and PHPDoc clean.

---

## [0.2.17] — 2026-09-01

Named scales, and the attempt failure traced to its source.

### Fixed
- **Scales had no names.** The root scale took its name from the run's cell key,
  which is empty when nothing is swept, so the engine recorded a nameless root
  and children called `" / K1.1"` — unreadable in the CAT manager and carried by
  the engine into its own feedback structures. Scales are now named after the
  run, with the cell key appended when there is one.

### Diagnosis
The one-item attempt of 0.2.15 and the silent start failure of 0.2.16 have the
same cause, and it is not in this plugin. Starting a fresh attempt raises, in
the engine:

    local_catquiz\catscale::__construct(): Argument #1 ($catscaleid) must be of
    type int, null given, called in .../teststrategy/feedback_helper.php:484

`feedbackgenerator.php:419` calls `get_ability_range(array_key_first($catscales))`
without checking that `$catscales` is non-empty, which it is at the very first
question of an attempt that has produced no abilities yet. A page that renders
an exception presents no question, so the worker correctly reports that the
attempt never started — the message is accurate, the cause simply lies one
plugin further down.

This wants an upstream issue of its own, alongside the progress-retention one.

### Verification
Provisioning stays green against the real engine with 24 items
(`planned=24 questions=24 items=24 params=24 visible=24 failed=0`) and scales
now read `CATLab run 77 / K1.1`. PHPUnit 398 tests, Behat 27 scenarios, phpcs
and PHPDoc clean.

---

## [0.2.16] — 2026-09-01

Three defects behind the one-item attempt of 0.2.15, found by reading what the
engine itself recorded.

### Fixed
- **A run could be provisioned that no test could finish.** The engine's own
  record showed `total_number_of_testitems: 6` against
  `minimumquestions: 10`: the test ran out of items, reported an error, and the
  run produced a single item and a stop reason that blamed the strategy. The
  arithmetic is knowable before anything is played, so the pool is now checked
  against the run's own minimum right after materialisation. The failure names
  the numbers: *6 items for a minimum of 10*.
- **The worker shared one browser session across attempts.** The second
  simulated person would have sat the test as the first; the only thing that
  prevented it was the already-authenticated login page no longer offering a
  username field, which made the worker fall over for an unrelated-looking
  reason. Each attempt gets its own browser context now, and a login page
  without a username field is reported rather than worked around.
- **A failed login was invisible.** The worker stayed on the login page, where
  its start-attempt selectors matched the login button itself: it clicked, found
  no question, and reported that the attempt never started. Wrong credentials
  never appeared anywhere. The login is now verified, and the page's own error
  message is passed through.

### Verification
With a pool of 24 items the chain provisions green end to end
(`planned=24 questions=24 items=24 params=24 visible=24 failed=0`) and the
activity now carries a readable name. PHPUnit 398 tests, Behat 27 scenarios, 11
worker unit tests, phpcs and PHPDoc clean.

### Not yet
With the larger pool the worker still reports that no question was presented,
although a browser session with the same credentials reaches the activity page
and sees its start button. That is the next thread: the start click, on a
single-threaded development server, against an activity that already has an
attempt in progress.

---

## [0.2.15] — 2026-09-01

**A simulated person sat a real adaptive test.** The chain runs end to end:
provisioning, queue, claim, browser login, question, oracle answer, submission,
engine attempt, trace collection.

### Fixed
- **The worker never saw the question it had just triggered.** After starting an
  attempt it waited for navigation and swallowed the timeout, then checked for a
  question before the page had rendered one. It waits for the question itself
  now — the thing the next step actually needs.
- **Every oracle call failed because the worker sent the wrong id.** Moodle
  renders `question-{qubaid}-{slot}`; the worker took the first number out of
  that and sent it as a question id, so the oracle looked up an item that could
  not exist and reported itself as not ready. The page identifies a question by
  usage and slot, and the server resolves the question id through the question
  engine.
- **The oracle could not identify the person.** It read `$USER`, but the worker
  drives the browser as the simulated user while calling the web service with
  its own token — so `$USER` was the worker account and never matched a person.
  The lab attempt now names the person; the logged-in user remains the fallback.
- **The engine attempt id was scraped from a page that does not always show
  it.** The server looks it up from the run and the person instead, which is
  information it already has. The worker no longer fails an otherwise good
  attempt over a value it could not read.

### Verification
Against the real engine on a live Moodle: attempt 44 played through the
adaptivequiz interface, engine attempt 3 recorded, one item administered
(question 112), the trace collected and the engine's own person parameters
written. PHPUnit 396 tests, Behat 27 scenarios, 11 worker unit tests, phpcs and
PHPDoc clean.

### Not yet
The test stops after one item rather than exhausting its budget, and the
recorded stop reason is the engine's "An error occured". That is the next
thread to pull, and it is now visible precisely because everything before it
works.

---

## [0.2.14] — 2026-09-01

First worker run against a real installation. Four more defects that only a
worker actually trying to log in could reveal.

### Fixed
- **The worker could never have logged in.** It derived the username as
  `catlab_user_<id>`, while the provisioner makes usernames unique per run and
  produces names like `catlab_r47_p-conforming-0001`. The username now travels
  with the claimed job: the worker no longer guesses a name the server is free
  to choose, and falls back to the old convention only against a server that
  does not send one.
- **Simulated users had no password at all.** `user_create_user()` was called
  without one, so every account was unusable. Nothing noticed because no worker
  had ever tried. The password is derived from the user id, mirroring the
  convention the worker already had.
- **An attempt that answered nothing counted as finished.** The worker reported
  success after a run in which the answer loop never executed once — the same
  failure shape as issue #10, one layer further out: the queue would drain,
  every job would report success, and no trace would ever be collected. The
  worker now refuses to report an attempt with no answered question or no
  engine attempt id, and `job_complete` refuses to record one as collected.
- A type error in the password fix itself: `get_config()` returns `false` for
  an unset setting, so the cast belonged after the fallback rather than around
  a false.

### Verification
Against the real engine and a live Moodle: the worker logs in as the simulated
user, the web-service claim hands out `catlab_r47_p-conforming-0001` with its
job, and a browser session confirms the login lands on the dashboard. The
attempt itself does not yet complete — the activity shows an attempt in
progress and no question is presented — but that is now reported as a failure
instead of being counted as a success, which is what the rest of this release
is about. PHPUnit 396 tests, Behat 27 scenarios, 11 worker unit tests, phpcs
and PHPDoc clean.

---

## [0.2.13] — 2026-09-01

CI fix for the engine step introduced in 0.2.12.

### Fixed
- **The engine step could not find its script.** The PHPUnit and Behat jobs
  check the repository out into `plugin/`, so `.github/scripts/fetch-engine.sh`
  is not at the working directory — exit code 127 before a single test ran.
- **`--extra-plugins ../engine` pointed one level above the workspace.** Both
  the script's target directory and the install option now use an absolute
  path, so neither depends on where a step happens to start.

### Verification
The corrected paths were reproduced locally in a copy of the CI layout: the
script places the four plugins with the cat model inside its host, and
moodle-plugin-ci resolves all three top-level directories to the components
`local_catquiz`, `local_wunderbyte_table` and `mod_adaptivequiz` — checked
against a real moodle-plugin-ci ^4 rather than assumed. Its installer scans the
extra-plugins directory at depth 0, which is why the subplugin has to travel
inside `mod_adaptivequiz` and not beside it.

---

## [0.2.12] — 2026-09-01

The CAT engine in the development environment and in CI.

### Changed
- The **PHPUnit and Behat jobs install the engine**:
  `.github/scripts/fetch-engine.sh` fetches `local_catquiz`,
  `mod_adaptivequiz` at `v-3.0`, the `adaptivequizcatmodel_catquiz` bridge and
  `local_wunderbyte_table`, and moves the cat model into its host activity
  before the install — installed side by side it would land in the wrong
  directory and never be found. The lint jobs stay engine-free, so a broken
  engine checkout can never make the coding standard look red.
- The development environment now runs the same versions rather than the
  raised ones the previous release had to fake: mod_adaptivequiz 2026082705 and
  adaptivequizcatmodel_catquiz 2026082704 from the `v-3.0` branches satisfy the
  engine's dependency declaration as it stands.

### Fixed
- An experiment without swept factors produced an activity called
  `Run #9 –  – Rep 1`, with a gap where the condition should be. A run without
  conditions simply has none.

### Verification
The full chain against the real engine versions, without any local
modification: `planned=6 questions=6 items=6 params=6 visible=6 failed=0`, all
stages green, `verify` 6/6/6/6/6 OK, the activity carrying `catmodel=catquiz`
and the engine reporting all six items through its own retrieval path.
PHPUnit 393 tests, Behat 27 scenarios, phpcs and PHPDoc clean.

---

## [0.2.11] — 2026-09-01

**First run against a real CAT engine.** Five defects that no amount of testing
without the engine could have found.

### Fixed
- **A correct engine was reported as too old.** `strategy_catalog::engine_id()`
  checked for the engine's strategy constants without loading the engine's
  `lib.php`, where they are defined. Moodle loads a local plugin's library only
  when something asks for it, and in a CLI run, a scheduled task or a web
  service nothing has — so provisioning refused to start on a perfectly good
  installation.
- **Materialising from the command line died on a missing class.**
  `question_bank` is autoloaded only where something has already pulled in the
  question library. A web request usually has; CLI, tasks and web services have
  not.
- **A run of six items reported two visible.** The engine caches
  `get_testitems()` in a store that listens for `changesinadaptivequizattempt`,
  not for the item-change event that assignment fires. Writing the parameters
  afterwards left a snapshot taken when the scale held one item fewer, so every
  scale kept the list from its first item. This is exactly the failure issue #10
  describes — and this time it was reported rather than hidden.
- **The adaptive quiz could not be created at all.** `attemptfeedback` and
  `attemptfeedbackformat` are NOT NULL without a default, and `add_moduleinfo()`
  writes the module info straight to the database.
- **Re-provisioning built everything twice.** The course and the section were
  idempotent, the pool and the activity were not: a second run added six more
  questions, six more engine items and a second adaptive quiz, leaving two
  activities for one run. A complete pool is now reused — judged by the same
  engine retrieval a fresh materialisation uses, so a half-surviving pool is
  rebuilt rather than trusted.

### Added
- `testcase_names_test` also rejects the sixteen assertions PHPUnit 10 removed.
  They are warnings on PHPUnit 9 and fatal from 10 on, so a suite green on
  Moodle 4.5 can still be dead on 5.0 — which is how `assertObjectHasAttribute`
  slipped into a test written minutes earlier.

### Verification
The full chain against local_catquiz 2026082152, mod_adaptivequiz and the
catquiz cat model: `planned=6 questions=6 items=6 params=6 visible=6 failed=0`,
container, people, test and attempts stages green, `cli/verify.php` reporting
6/6/6/6/6 OK, and a second provisioning adding nothing. PHPUnit 393 tests
(11 skipped, being the no-engine guard paths), Behat 27 scenarios, phpcs and
PHPDoc clean.

---

## [0.2.10] — 2026-09-01

Closing the session: the last two result filters and the documentation.

### Added
- **Budget and cell as result filters.** The item budget is offered as one
  condition ("global 20-25, subscale 3-5 items") rather than as four numbers
  that only mean something together, and a full factor combination can be
  selected directly. These were the two filters still missing from the
  specified set.

### Changed
- `docs/sessions/session-002.md` carries the whole session: thirty-one phases,
  the verification state, and a table of the ten issues and eleven sub-findings
  with their status.
- `docs/design/status.md` reflects 0.2.9 and names what actually remains — the
  first real run against an installed CAT engine, since every engine-facing
  path has so far only been exercised as a guard path.

### Verification
PHPUnit 390 tests / 2679 assertions, Behat 27 scenarios / 187 steps, phpcs and
PHPDoc clean, 595 language strings per language, all test classes loading under
PHPUnit 11.5.

---

## [0.2.9] — 2026-09-01

Issue #9, findings 8 and 9: the full sweep design in the editor, and a run
lifecycle that says what it means.

### Added
- **Composite sweep factors.** Model, global budget, subscale budget, the SE
  window and the disturbance strength can now be varied from the web interface.
  Budgets and SE windows are swept as pairs rather than as two independent
  ends: "10 to 15 items" is one condition, and varying the ends separately
  would also produce 40/15, which describes nothing.
- **Disturbance strength is its own factor**, so a study can vary the kind of
  disturbance and its size independently. A strength that does not apply to a
  cell's variant — an ideal pool takes no shift — is dropped for that cell
  instead of making a cell the author plainly meant to include invalid.
- **Three lifecycle states**: ready (provisioned but not queued), aggregating
  (attempts done, results being computed) and cancelled. Cancelled is
  deliberately not a kind of failure: one records a decision, the other a
  defect, and a list where both look alike hides the defects among the
  decisions. It is also not shown in the colour that means something is wrong.
- **Status-dependent actions.** A run offers only what its state allows,
  because a button that cannot work reads as a defect in the suite rather than
  as a property of the run. A reproduction records which run it came from and
  links back to it.

### Fixed
- **A budget swept as a factor produced invalid cells.** The normalised base
  definition still carried the schema-1 mirrors of the budgets, which then
  contradicted the level the sweep had just set — so the validator rejected
  cells for a disagreement the sweep itself had created. The mirrors are
  dropped when a budget level is applied and rewritten from the new value.

### Verification
PHPUnit 390 tests / 2679 assertions, Behat 27 scenarios, phpcs and PHPDoc
clean, all test classes loading under PHPUnit 11.5.

---

## [0.2.8] — 2026-09-01

The remaining findings of issue #9: outcomes 4, 7, 10 and 11.

### Fixed
- **The outcome pipeline computed but did not persist.** Stop-rule success,
  exposure concentration and runtime were shown on screen and never written to
  the result store, so nothing downstream could aggregate them across
  replications, export them or compare them between cells. All three are
  result rows now, with the stop reasons kept beside the success rate: a rate
  of 0.67 says nothing about whether the rest ran out of items or were cut
  short by another criterion.
- **A single configured k hid what a strategy achieved.** Finding the single
  worst subscale and finding the worst five are different results. Top-k,
  precision, recall and nDCG are evaluated at k = 1, 3, 5 and 10 at once, and
  a k larger than the number of subscales is left out rather than invented.
- **The local deviations themselves were not reported**, only their ordering.
  A strategy can rank the subscales perfectly and still be a logit out on every
  one of them; local bias and local RMSE are persisted alongside the ranking.
- **The editor declared the control condition on the author's behalf.**
  Choosing a constant discrimination set `allowdegenerate` automatically, which
  defeated the very check it exists for: a run labelled 2PL would quietly be a
  Rasch run and the validator, which would have said so, was answered before it
  could ask. The flag is now a deliberate tick box, and the default
  distribution is log-normal — a model called 2PL should describe a 2PL unless
  someone decides otherwise.
- **Import matched experiments on their display name.** Renaming a study lost
  its history, and two unrelated studies sharing a name collided. The
  experiment key is the identity now, the version distinguishes stages of it,
  and the conflict report says which of the two matched. A new version keeps
  the key and raises the patch level.

### Changed
- Manifest and JSON export carry the experiment key and version.
- README, the test-system guide and the CI header no longer describe a stub
  with a placeholder worker workflow; they describe the worker pipeline that
  exists, including which job needs a Moodle and which does not.

### Verification
PHPUnit 376 tests / 2621 assertions, Behat 26 scenarios, worker check and 11
worker unit tests, phpcs and PHPDoc clean, every test class loading under
PHPUnit 11.5.

---

## [0.2.7] — 2026-09-01

The three findings from issue #9 that invalidate results rather than annoy.

### Fixed
- **Every run executed the base definition, not its own cell.**
  `run_orchestrator::definition_for()` read the experiment's `configjson` back
  instead of the cell definition the sweep had persisted in the run manifest.
  A sweep over four strategy/variant cells therefore ran the same condition
  four times while the cell key and the manifest claimed otherwise — the
  recorded intervention and the executed one were different things. The cell
  definition is now authoritative; only a run predating manifested cells falls
  back, and a configuration that contradicts its manifest fails the run
  outright rather than producing results attributed to conditions that never
  held.
- **Ground truth leaked into the estimated diagnosis.**
  `subscale_evaluator` classified both true and estimated subscale values
  against the *true* global ability, so the diagnostic output being evaluated
  was partly built from the answer it was being scored against. True and
  estimated deviations now use their own reference — ground truth for the
  truth, the engine's own global estimate for the estimate — and both are
  persisted so the separation can be checked rather than trusted.
- **Replication spread was pooled across experimental conditions.**
  `trend_analysis::metric_series()` gathered every run of an experiment
  regardless of cell, so the resulting standard deviation mixed replication
  noise with the differences between conditions and grew precisely when the
  experiment had worked. Aggregation is per cell now, the experiment report
  names its aggregation level, and the old method is deprecated.

### Added
- `experiment_validity_test`: seven tests covering cell execution, manifest
  drift, the legacy fallback and the two reference systems. Each was verified
  by reintroducing the original defect — two tests fail per bug.
- `report_builder_test` gains the case from the issue: two tight cells far
  apart must not be reported as one wide spread.

### Verification
PHPUnit 362 tests / 2580 assertions, Behat 26 scenarios, phpcs and PHPDoc
clean, every test class loading under PHPUnit 11.5.

---

## [0.2.6] — 2026-09-01

Every PHPUnit job on Moodle 5.0 and above died before running a test.

### Fixed
- **A test helper named `result()`.** PHPUnit 10 and 11 declare
  `TestCase::result()` final, so the helper was not a failing test but a fatal
  error while the file was loaded — which takes the whole suite down. Moodle
  4.5 still ships PHPUnit 9, where the method is not final, so it passed
  locally and on the 4.5 matrix and killed 5.0 and 5.2. Renamed to
  `materialisation()`, which also says what it returns.

### Added
- `testcase_names_test` checks every test file against the 86 method names
  PHPUnit 10.5 and 11.5 declare final, taken from their sources rather than
  from memory. It names the offending file and method, so the next collision is
  a one-line failure instead of a fatal with no context.

### Verification
Verified against a real PHPUnit 11.5.56: every test class of the plugin loads
under it, and reintroducing the original helper name reproduces the exact
error from the CI log. PHPUnit 354 tests / 2555 assertions on 4.5, phpcs and
PHPDoc clean.

---

## [0.2.5] — 2026-09-01

Issue #8: one shared experiment course instead of a course per run.

### Fixed
- **A run could report success with no CAT activity at all.** The pipeline ran
  `test` before `people`, but `test_provisioner::create()` needs the run's
  course — which `people` created. So it returned null on every run, the null
  passed as success, and the CLI printed `Run N: ok` for a course containing no
  adaptive quiz. The pipeline is now scales → materialise → container → people
  → test → attempts, and a test stage without an activity fails the run.
- **A sweep of a hundred replications produced a hundred courses.** The suite
  no longer creates courses. A person configures one experiment course; every
  experiment gets one section in it, every run one adaptivequiz in that
  section. Without a configured course nothing is provisioned and the reason
  says so, rather than a course being invented.
- **Activities landed in section 0.** They go into their experiment's section,
  so a shared course stays readable after more than one sweep.
- **Run cleanup could have deleted a shared course.** It now refuses to delete
  the configured experiment course, or any course another run still points at.
- **The course picker broke every admin page.** Building the option list in
  settings.php ran during the admin-tree build, and formatting a course name
  there set up the filter subsystem, which asked for the tree again —
  surfacing as "Duplicate admin page name: adminnotifications" site-wide. The
  choices load lazily now, which is what `load_choices()` is for.

### Added
- `experiment_container` resolves the shared course and the experiment section,
  idempotently: provisioning the same experiment twice reuses its section.
- The landing page shows the configured course, or says that none is set and
  links to the setting.
- Section names carry the experiment's creation time rather than the
  provisioning time, so the same experiment always names its section the same
  way. Activity names lead with the run id, which survives truncation in course
  listings.
- Eleven container tests, including the original bug as an assertion about
  stage order.

### Changed
- `course_provisioner` no longer creates anything; it enrols a run's users into
  the resolved course, idempotently, since many runs share it.
- The former "creates a course per run" test is replaced by one asserting the
  shared-course behaviour, as the issue requires.

### Database
`local_catquizlab_experiment` gains nullable `courseid` and `sectionid`.
Existing runs keep their own course; the upgrade moves nothing. Savepoint
2026083109.

### Verification
PHPUnit 353 tests / 2554 assertions, Behat 26 scenarios, phpcs and PHPDoc
clean, fresh install without debugging output.

---

## [0.2.4] — 2026-08-31

CI fix.

### Fixed
- **Every matrix job failed at the install step.** Three CHAR NOT NULL columns
  declared `DEFAULT=""`. Moodle rejects an empty-string default on a character
  column, rewrites it to NULL and prints a debugging message — and
  moodle-plugin-ci treats any debugging output during installation as a
  failure. So `itemname`, `fingerprint` and `twinid` took the whole matrix down
  over three attributes that had no effect in the first place.
- **`twinid` could not have been added to a populated table.** It was NOT NULL
  without a usable default, which works on a fresh site and fails on every real
  one. It is nullable now, which is also the honest value: a person generated
  before the paired design existed has no twin.
- **Three capabilities had no language strings.** `:edit`, `:execute` and
  `:export` would have shown up in the roles UI as raw identifiers, and
  `moodle-plugin-ci validate` refuses a plugin in that state.
- The CI workflow header still described a plugin with no templates and a
  worker stub; both stopped being true.

### Added
Four schema tests that catch this class of mistake before CI does: no column
declares a default Moodle will reject, no upgrade step adds a NOT NULL column
without a default, every capability is named, and the two language packs
describe the same sorted set of strings. Each was checked by reintroducing the
original defect and confirming the test goes red.

### Verification
PHPUnit 341 tests / 2520 assertions, Behat 24 scenarios, phpcs and PHPDoc
clean, and a fresh PHPUnit install now runs without a single debugging message.

---

## [0.2.3] — 2026-08-31

Reusable building blocks, the rebuilt landing page and editor, and the results
views. The release number stays in the 0.2 line: the plugin has not been run
against a live CAT engine yet, so none of this is field-proven.

### Added
- **Reusable building blocks** (`preset_library`, `presets.php`): an item-pool
  structure or a person model is saved once and cited by any number of
  experiments. Each block carries a fingerprint over its sorted payload,
  recorded in the run manifest, so two experiments can be shown to have used
  the same blueprint rather than two that merely look alike. A block cited by
  an experiment that has runs is locked. Deliberately not part of a block: the
  pool variant and its recipe, which belong to the study rather than to the
  pool it disturbs, and the person count, which is a design decision.
- **Landing page rebuilt to the mockup**: overview panel counting experiments
  and runs by state, primary actions above the fold, experiment table with
  per-row actions, the ten most recent runs with progress bars. It previously
  put everything into collapsed sections, so a first-time visitor saw three
  closed triangles and no way in.
- **Editor rebuilt to the mockup**: numbered section navigation with a one-line
  summary of each section, and a validation panel that stays visible while
  scrolling — a definition can be invalid in eight places at once, and a list
  at the top of a long form leaves the author hunting for the field. Study
  metadata added: description, a stable experiment key, version, tags.
- **Results views** (`results.php`) with eight tabs, all reading through one
  data source so a figure in a chart and the same figure in the table below it
  cannot disagree: Overview, Global metrics, Subscales, Deficit detection,
  Robustness, Test flow, Raw data, Export.
- **`scatter_chart`**: Moodle's chart API has no scatter and the design needs
  several, so this draws static inline SVG with labelled axes, units, reference
  lines and an accompanying summary table, since an SVG alone is unreadable to
  a screen reader.
- **`metrics::concentration`**: exposure inequality as Gini and Herfindahl. A
  mean exposure rate cannot distinguish an evenly used pool from one where a
  tenth of the items carry every test; items never shown count as zero, so an
  unused remainder raises the concentration instead of vanishing.
- **`local_analysis`**: local diagnostics on deviations rather than absolute
  subscale abilities. A test that places every subscale one logit too high has
  recovered the local structure and missed the global level; comparing absolute
  abilities would report the local diagnostics as failing too.
- **`robustness_analysis`**: deltas against the ideal pool under otherwise
  identical conditions, with the disturbance strength as its own coordinate.
- **`test_flow`**: the step-by-step course of one attempt, and a feasibility
  verdict — a precision target implies an information I = 1/SE², and a budget
  that cannot deliver it would have ended on exhaustion however well the items
  were chosen.
- **`results_export`**: four flat levels (run, attempt, subscale, item) taking
  the filter that is on screen, with the filter, level and versions travelling
  in the file's metadata and name.
- **`schema_test`**: compares the installed schema against the columns the code
  actually touches.

### Fixed
- **install.xml and upgrade.php had drifted.** twinid, twinindex and severity
  were added to the upgrade only, so every freshly installed site lost the
  digital-twin identity — the thing the paired design rests on.
- **`parse_debug_info` read only the last step snapshot**, discarding the
  ability trajectory the test-flow view exists to show.
- **`stop_reached()` matched 'error' as a substring**, filing 'standarderror' —
  the precision criterion doing its job — as the test running out of items.
- **`json_encode` dropped zero fractions**, so a discrimination of 1.0 came
  back as int 1 and silently changed type between saving and reuse.
- **`$row + [...]` in index.php** left the status label unused, because the `+`
  operator keeps the left operand.
- Two dropdowns had only an aria-label, and two results tabs showed nothing but
  "no data" without saying what they would have contained.

### Corrected documentation
Earlier notes claimed the engine deletes `local_catquiz_progress` when an
attempt finishes. It does not: `progress::delete()` is never called in the
production path, and the row is removed only when the activity is deleted. See
`docs/design/issue-catquiz-progress-retention.md` for the upstream issue this
raised.

### Database
New tables `local_catquizlab_preset`; `local_catquizlab_person` gains twinid,
twinindex and severity in install.xml as well as in the upgrade. Savepoint
2026083102.

### Verification
PHPUnit 324 tests / 2439 assertions, Behat 24 scenarios / 167 steps with
accessibility checks enabled, phpcs and PHPDoc clean.

---

## [0.2.1] — 2026-08-31

Worker CI: the toolchain job no longer fails by construction.

### Fixed
- **The "Worker toolchain installs" job was red every single time.** It "smoke
  tested" the worker by starting it against `https://example.invalid` with
  dummy credentials. The worker does not read that as a self test: it started
  its normal polling loop, called `local_catquizlab_job_claim` and died on
  `getaddrinfo ENOTFOUND`. The failure was deterministic and said nothing about
  the worker. The job now runs `npm run check`, `npm test` and an offline self
  test, needs no Moodle instance, no token and no external host.

### Added
- **`--self-test`** in `worker/run_attempt.js` (`npm run selftest`): checks
  argument parsing, URL normalisation, the web-service URL builder, the
  dichotomous and polytomous option choice, that Puppeteer loads and that a
  browser starts — which is what the old step was really meant to prove. It
  claims no job and calls no web service. `--no-browser` skips the browser
  start on runners without a Chromium download.
- **A real end-to-end job**, separate from the toolchain job and opt-in via
  `workflow_dispatch`. It provisions PostgreSQL, Moodle, the CAT engine and its
  host activity, prepares an experiment and a queued attempt, issues a worker
  token, plays one attempt through the real UI and verifies the queue
  afterwards.
- **`cli/e2e_prepare.php`**: prepares and verifies such a run through the
  ordinary services, so the end-to-end job cannot drift into a second
  provisioning path. It prints `key=value` lines for `$GITHUB_OUTPUT`, exits 1
  when the engine is absent, and its `--verify` mode fails unless every queued
  attempt actually finished — a worker that played nothing is not a success.
- Three further worker unit tests (self-test export, choice clamping, parameter
  escaping); eleven in total.

### Changed
- `cli/orchestrate.php` loses its `--polytomous` switch. Since 0.2.0 polytomy
  follows from the model in the experiment definition, and a separate setup
  parameter meant a run was not reconstructible from `configjson + seed` alone.
- The worker workflow runs on pushes touching `worker/**` instead of being
  manual-only, since it no longer needs anything unavailable in CI.

### Verification
`npm run check`, `npm test` (11 tests) and `npm run selftest` all pass locally,
including a real browser start (Chrome 148). Each was also checked to fail on a
deliberately broken syntax, a failing assertion and a broken helper, so a red
pipeline still means a real defect. PHPUnit 249 tests, phpcs and PHPDoc clean.

---

## [0.2.0] — 2026-08-31

Session 002: the experiment definition now drives the run, and there is a web
interface for it. Closes issues #1–#7.

### Added
- **Catalogues as single sources of truth**: `strategy_catalog` (internal key →
  engine constant → publication label) and `model_catalog` (1PL/2PL/3PL/PCM/
  GPCM/GRM/GGRM → engine catmodel key, required item parameters, oracle family).
  Engine ids are read from the engine's own constants at runtime; an installed
  but too old engine is refused with a readable message instead of being mapped
  silently. (#1, #3, #5, #6)
- **`distribution`**: declarative, seed-deterministic distributions for the
  discrimination and guessing parameters a 2PL/3PL run needs. (#3)
- **`seed_domains`**: separate random sources for person base, person deviation,
  pool, mutation and response. The person seed no longer depends on the cell
  key, so twins survive a change of strategy or pool variant. (#4)
- **Definition schema 2**: split global and per-subscale budgets, separate
  SE_min and SE_max, model parameters, variant recipes, person severity and
  twin settings, explicit `schema`/`schemaversion`. Schema-1 definitions keep
  validating; their keys are normalised and mirrored. (#1, #2, #3, #4)
- **`local_catquizlab_item`**: per-item ground truth kept apart from what the
  engine was told, which is what makes calibration and tagging errors real
  robustness conditions. (#2)
- **`experiment_service`**: the layer CLI, web UI and API share — validate,
  save, duplicate, preview, expand. UI preview and CLI expansion provably yield
  the same cells. (#7)
- **`experiment_io`**: JSON export in a declarative and a normalised variant,
  import with size limit, schema check, deterministic schema-1 migration and
  explicit conflict resolution. An import never starts a sweep. (#7)
- **Web interface**: experiment editor with field-level validation and sweep
  preview, JSON import page, run overview with filters, run detail with the
  reproducibility manifest, and a cell comparison with mean, SD and a 95%
  interval. (#7)
- **`run_registry`**: resolves a run's experimental coordinates from its
  manifest and aggregates replications into comparable cells. (#7)
- **Capabilities** `:edit`, `:execute` and `:export`, separate from `:manage`.
  Every state change is POST + sesskey + the capability for that action. (#7)
- **Behat**: nine scenarios covering the editor, validation, sweep preview,
  sweep creation, run filtering, the manifest and the import page, plus a data
  generator and a step for sweep expansion. (#7)
- **From the plugin template**: `tests/coverage.php`, `tools/`, `pix/`,
  `db/removed_files.txt` and the session prompt templates.
- **`docs/dev/environment-setup.md`**: the verification environment as actually
  built, including the failure modes met along the way.

### Fixed
- **The definition did not reach the run.** `stage_test()` passed only the test
  name, so two experimentally different cells ran with identical CAT settings
  and an unconfigured run silently became a weakest-subscale run via the
  numeric default 4. Strategy, both budget levels and both SE bounds now come
  from the definition. (#1)
- **Pool variants had no effect.** `pool_mutator::mutate()` was never called at
  runtime: a robustness cell ran on the ideal pool and still reported success.
  It is now wired into materialisation, and a mutation that cannot be realised
  fails the run instead of passing as scheduled. (#2)
- **`gappy` and `depleted` were the same disturbance.** Gappy is now a fixed-N
  redistribution — the item count stays constant and a gap with a pile-up on
  each side appears; depleted remains the variant that removes items. Study
  values corrected to +1.0 logit and ×1.25. (#2)
- **Calibration and tagging errors cancelled themselves out.** True and stored
  difficulty, and true and assigned subscale, are now kept apart end to end.
  The oracle answers against the truth, the engine works from the stored value.
  (#2)
- **2PL and 3PL materialised as 1PL.** `plan_items()` hardcoded
  `discrimination = 1.0` and `guessing = 0.0`, and `item_registrar` fell back to
  `raschbirnbaum` whenever no model was passed. Item parameters now follow the
  declared model. (#3)
- **Stratum 3 removed the variation of stratum 2.** `subscalevariation` was
  `[0.0, 0.5]`, which made the strata alternatives rather than a progression;
  it is now cumulative. `chaotic` became its own generator mode whose subscale
  abilities hang off the global value, so the hierarchy assumption is genuinely
  stressed rather than merely noisier. (#4)
- **GPCM was materialised as `grmgeneralized`.** The model now selects the
  engine key, and the oracle picks its response family through the catalogue
  rather than by looking for the substring "grm". (#5)
- **Polytomous questions had a fixed four options.** With five categories the
  fifth was unreachable and the item silently truncated; the option count now
  follows the model. (#5)
- **The management page was a dead end.** It now offers "New experiment" and
  "Import settings" instead of pointing at the CLI. (#7)
- **`$row + [...]` in `index.php`** left the status label unused, because the
  `+` operator keeps the left operand; the overview showed the numeric status.

### Changed
- `test_provisioner::DEFAULT_STRATEGY` is deprecated and no longer consulted.
- The run manifest records the effective CAT parameters, the target information
  `I = 1/SE²`, the model with its engine key, the variant with its resolved
  recipe, and which factors each derived seed depends on. (#1, #6)
- Exports carry `twinid`, `stratum` and `severity`, and a new item dataset with
  true beside stored parameters. (#2, #4, #6)
- Severity and model are usable as sweep factors. (#4)

### Database
- New table `local_catquizlab_item`; `local_catquizlab_pool` gains `runid`,
  `poolseed`, `mutationseed` and `itemcount` and is now used in the run
  lifecycle; `local_catquizlab_person` gains `twinid`, `twinindex` and
  `severity`; `local_catquizlab_run` gains `masterseed`. Savepoint 2026083100.

### Verification
PHPUnit 249 tests / 1774 assertions, Behat 14 scenarios / 79 steps (with the
accessibility checks enabled), phpcs clean, PHPDoc without findings.

---

## [0.1.50] — 2026-08-11

Session close: documentation finalised and a testing guide.

### Docs
- **Architecture** lifted to Rev. 2.3 (as-built): the operations/hardening layer
  (attempt retry/reclaim/abort, full teardown, worker pool, `pipeline_tick`, events,
  deviance, PF(t) toggle, query measurement, `se_diagnostics`, worker login modes)
  is mapped, and the open points are updated to their resolved state.
- **Testing guide** `docs/dev/testen.md` (new): the pure-vs-engine testing model,
  the static checks (phpcs/phpmd/savepoints), PHPUnit, Behat, the Node worker tests,
  and an instance smoke test.
- **Operator guide** `durchfuehrung.md` extended: unattended operation via
  `pipeline_tick`, worker login modes, complete teardown, the PF(t) toggle.
- **Session document** `docs/sessions/session-001.md` finalised with a session close
  summarising all 52 phases (0.1.0 → 0.1.50) and what remains instance-dependent.

### Fixed
- **PHPUnit**: `external_test` still asserted the pre-0.1.49 behaviour where a
  failed job was marked failed outright. Since 0.1.49 a failure requeues the
  attempt while retries remain, so the test now asserts the requeue (the once-claimed
  attempt returns to queued). Test-only change; no version bump.

- `version.php`: 2026081049, release **0.1.50**. No new upgrade step
  (documentation + test fix; no runtime change). Session 001 is complete.

---

## [0.1.49] — 2026-08-11

Operational hardening: retries, teardown, concurrency, scheduling, events.

### Added
- **Attempt retry/staggering** (E3.1): new `tries` and `nextruntime` columns
  (upgrade 2026081048). `attempt_scheduler` gains `retry_status` (pure),
  `reclaim_stale` (requeue crashed running attempts with backoff, or fail when
  exhausted), `retry_or_fail`, and `abort`. `job_claim` respects `nextruntime` and
  counts a try; `job_complete` requeues a failed attempt instead of failing it
  outright.
- **Scheduled task** `pipeline_tick` (+ `db/tasks.php`, disabled by default):
  reclaims stale attempts and, when the exec worker is enabled, dispatches the pool.
- **Worker pool**: `worker_concurrency` is now consumed — `worker_launcher::launch_pool()`
  starts N workers (`worker_ids` pure), wired into `dispatch_worker`.
- **Lifecycle events** `run_scheduled`, `run_aggregated`, `run_aborted`, fired from
  the orchestrator, the aggregation task and `abort`.
- **Deviant patterns** (E3.4): `response_oracle::deviant_ability()` shifts effective
  ability on targeted subscales (the DPF stress mechanism); the oracle applies a
  person's `deviance` spec, which `person_generator` carries from the definition.
- **PF(t) toggle**: `test_provisioner::build_quizsettings()` sets
  `catquiz_lasttimeplayedpenalty` (default on; `timepenalty => false` to disable).
- **Query measurement**: `attempt_collector::collect_run()` reports `dbreads`/`dbwrites`.

### Changed
- **`run_cleanup` teardown is now complete**: besides the lab-store rows it removes the
  run's engine artefacts (test module, items, item parameters, scale tree/context) and
  the scale map — engine-guarded, so a no-op without the engine.

- `version.php`: 2026081048, release **0.1.49**. Upgrade step 2026081048 (attempt
  columns). Covered by new/extended tests (attempt_scheduler, run_cleanup, events,
  worker_launcher, response_oracle, person_generator, test_provisioner).

---

## [0.1.48] — 2026-08-11

Code polish: resolve the remaining PHPMD advisories by refactoring.

### Changed
- **Removed boolean-flag arguments** (real refactors, not suppressions — Moodle's
  phpcs rejects `@SuppressWarnings`):
  - `diagnostics::deficit_labels()` drops its `$below` flag; a deficit is always
    below the reference (the DPF definition). No caller used the other direction.
  - `exporter::to_json()` is now pretty by default with no flag; the compact form
    moves to the new `exporter::to_json_compact()`.
- **Split the diagnostics class**: the SE-aware measures (`deficit_labels_se`,
  `agreement_within_se`) move to a new cohesive `se_diagnostics` class, bringing
  the diagnostics class complexity back under the threshold. Tests split into
  `se_diagnostics_test.php` accordingly.

### Notes
- The only PHPMD items now reported anywhere are the growing `db/upgrade` function
  and the required `pluginfile` signature parameters — both standard Moodle
  patterns that moodle-plugin-ci does not flag, and PHPMD is non-failing in CI
  regardless.

- `version.php`: 2026081046 → **2026081047**, release 0.1.47 → **0.1.48**. No new
  upgrade step (code-only round; no behaviour change).

---

## [0.1.47] — 2026-08-11

Flexible worker login (password or pre-authenticated URL).

### Added
- **Login mode** for the worker: settings `worker_login_mode` (username/password
  convention, or a pre-authenticated URL template), `worker_login_url_template`
  (a URL with a {userid} placeholder) and `worker_login_suffix`. `worker_launcher`
  passes them through as `--login-mode`, `--login-url-template` and `--login-suffix`.
- **Worker** `login()` now dispatches by mode: it navigates to the substituted
  pre-authenticated URL (via the new pure `loginUrlFor()`), or falls back to the
  username/password flow. Covered by the Node harness and the launcher test.

- `version.php`: 2026081045 → **2026081046**, release 0.1.46 → **0.1.47**. No new
  upgrade step. This lets different test-instance auth setups (SSO/key login) be used
  without editing the worker.

---

## [0.1.46] — 2026-08-11

Worker robustness and a Node test harness (E3.3).

### Changed
- **Worker** `worker/run_attempt.js` is now defensive against theme variation:
  question detection, radio options, the submit button and the start button each
  try a list of fallback selectors (`firstHandle`/`allHandles`/`clickFirst`), and
  navigation waits tolerate slow network idles and fall back to domcontentloaded.
  `startAttempt` no longer clicks blindly, `answerQuestion` reports when no option
  is found, and a per-page navigation timeout is set.
- **Pure helpers extracted and exported** for testing: `parseArgs`,
  `normaliseBaseUrl`, `buildWsUrl`, `parseQuestionId`, `parseEngineAttemptId`,
  `usernameFor`, `passwordFor` (alongside `chooseOptionIndex`). The browser/network
  code still runs only when the script is executed directly.

### Added
- **Node test harness** `worker/test/run_attempt.test.js` on Node's built-in
  `node --test` runner (no external dependencies); `npm test` in `worker/` runs it.
  Seven tests cover the pure helpers.

- `version.php`: 2026081044 → **2026081045**, release 0.1.45 → **0.1.46**. No new
  upgrade step (worker-only round; no PHP changes).

---

## [0.1.45] — 2026-08-11

Polytomous UI mapping: ordered categories to concrete options.

### Changed
- **`question_template::default_polytomous()`** is now a single-select graded item
  with one option per ordered response category (ascending credit 0, 1/3, 2/3, 1),
  instead of a 3-of-6 multi-select. This matches the GPCM/GRM model: the engine's
  chosen category k is exactly the k-th option. Answer shuffling is already disabled
  on save, so the on-screen order equals the definition order.
- **Worker** `worker/run_attempt.js`: `answerQuestion()` now takes the full oracle
  decision and, via the new pure `chooseOptionIndex()`, clicks the category-th option
  for a polytomous item (clamped) and the correct/distractor option for a dichotomous
  one. Node-checked against the mapping.

### Fixed
- **Worker packaging**: `worker/package.json` declared `"type": "module"` while the
  script is CommonJS (`require`/`module.exports`), so it could not actually run.
  Removed the declaration; the worker now loads correctly and its pure helper is
  importable for testing.

- `version.php`: 2026081043 → **2026081044**, release 0.1.44 → **0.1.45**. No new
  upgrade step (code-only round). The polytomous path is now concrete end to end:
  engine category -> proportional fraction -> the matching on-screen option.

---

## [0.1.44] — 2026-08-11

Polytomous response wiring in the oracle (E3.4 completion).

### Added
- **`response_oracle::respond_item()`**: a pure dispatcher that scores a presented
  item by type — a polytomous item (flagged, carrying step/threshold parameters)
  draws an ordered category via GPCM/GRM and reports it as the chosen category with a
  proportional score fraction; a dichotomous item is scored right/wrong. Tested.
- **Item step parameters end to end**: `item_registrar::build_itemparam()` stores
  polytomous steps in the params json; `item_repository` reads them back and flags the
  item `polytomous` with its `steps`; `materialiser::polytomous_steps()` derives
  ascending thresholds around each item's difficulty when materialising polytomous
  items. All covered by tests.

### Changed
- **`oracle_answer`** now answers polytomous items: it resolves the item's step
  parameters and returns the chosen category in `choice` (with a proportional
  `fraction`), instead of always scoring dichotomously. Dichotomous items are
  unchanged.

- `version.php`: 2026081042 → **2026081043**, release 0.1.43 → **0.1.44**. No new
  upgrade step (code-only round). This closes the last open item from E3.4: the
  polytomous category choice is wired through the oracle.

---

## [0.1.43] — 2026-08-11

Documentation: as-built architecture and an operator guide.

### Docs
- **Architecture** `docs/design/architektur.md` lifted to Rev. 2.2 (as-built): new
  section 4 maps every epic (E0–E7) to the implemented classes, records the engine
  facts confirmed from the local_catquiz source (test context via
  `catscale::get_context_id`, automatic test-row creation, item/itemparam shape,
  live personparams columns), and updates the open points to their resolved state.
- **Operator guide** `docs/dev/durchfuehrung.md` (new): a step-by-step, end-to-end
  walkthrough — define/expand a sweep, orchestrate a run (CLI/task), run the worker,
  collect and aggregate, view reports, export, optional hub submission, and cleanup —
  plus the instance-specific fine-tuning points.

- `version.php`: 2026081041 → **2026081042**, release 0.1.42 → **0.1.43**. No new
  upgrade step (documentation-only round; no code changes).

---

## [0.1.42] — 2026-08-11

Experiment orchestration and tiering (E7) — the backlog is complete.

### Added
- **Run orchestrator** `classes/local/run_orchestrator.php` (E7): `plan_stages()`
  names the ordered setup pipeline (scales -> materialise -> test -> people ->
  attempts) — pure and tested; `setup()` runs it for a run, delegating each stage to
  its building block (scale tree, questions/items, CAT test, persons/users/course/
  enrolment, queued attempts) and advancing the run to scheduled. Each stage guards
  the engine, so without it setup reports every stage as skipped rather than failing.
- **Tier planner** `classes/local/tier_planner.php` (E7): orders experiments and
  their runs by study tier (baseline -> main -> robustness -> operative; unknown tiers
  last, ties by id). Pure and tested.
- **CLI + task**: `cli/orchestrate.php` sets up a single run, all runs of an
  experiment, or every run in tier order; `classes/task/orchestrate_run.php` does the
  same off the web request.

- `version.php`: 2026081040 → **2026081041**, release 0.1.41 → **0.1.42**. No new
  upgrade step (code-only round). With this, E7 — and the whole backlog (E0–E7) — is
  complete: from experiment definition through a materialised, DPF-sensitive CAT run
  to metrics, diagnostics, reports, export and hub aggregation.

---

## [0.1.41] — 2026-08-11

CI fix: update the stale hub test and reduce method complexity.

### Fixed
- **PHPUnit** (the only hard CI failure): `external_test::test_hub_submit_verifies_hash`
  still expected the old stub behaviour (`accepted = false`) and used a malformed
  payload (`run => 1`, which now trips a PHP warning under `--fail-on-warning`). Since
  0.1.40 the hub actually verifies and ingests, so the test now sends a well-formed
  package and asserts it is accepted, and that a tampered hash is rejected.
- **Complexity**: extracted `oracle_answer::resolve()`/`compute()` and
  `subscale_evaluator::pool_confusion()`/`rate()`/`f1()` to bring both `execute()` and
  `aggregate()` back under the cyclomatic/NPath thresholds. Removed unused locals
  (`scale_provisioner` `$index`, `transfer_package` `$USER`/`$offset`).

### Notes
- PHPMD runs with `|| true` in CI, so it never fails the build; a few pre-existing
  style advisories remain (two boolean-flag arguments, the diagnostics class
  complexity, the growing upgrade function, the required pluginfile signature). These
  are left as-is because Moodle's phpcs rejects `@SuppressWarnings` and refactoring the
  public signatures would ripple widely for no CI benefit.

- `version.php`: 2026081039 → **2026081040**, release 0.1.40 → **0.1.41**. No new
  upgrade step (fix-only round).

---

## [0.1.40] — 2026-08-10

Hub mode (E5) — run packaging, ingest and cross-instance aggregation.

### Added
- **Transfer package** `classes/local/transfer_package.php` (E5): `build()` bundles a
  run (metadata, persons by index, attempts with traces, results) into a JSON payload
  with a SHA-256 hash; `verify()` checks integrity; `ingest()` recreates the run on the
  hub under a dedicated "Hub ingest" experiment, re-mapping person references by index;
  `submit_to_hub()` posts the package to the configured hub (guarded by hub settings).
  Packaging, verification and ingest are testable (build -> verify -> ingest round-trip).
- **Hub settings**: hub URL and token for node -> hub submission.

### Changed
- **hub_submit_run** now verifies and ingests the package on the hub, then recomputes
  metrics and DPF on the hub copy (cross-instance aggregation), instead of only checking
  the hash.
- **hub_fetch_results** now returns a run's stored metrics (looked up by cell key) as
  JSON, instead of a stub.

- `version.php`: 2026081038 → **2026081039**, release 0.1.39 → **0.1.40**. No new
  upgrade step (code-only round). With this, E5 is complete.

---

## [0.1.39] — 2026-08-10

Export level/scope selection (E6.1 remainder) — E6 fully complete.

### Added
- **Export dataset** `classes/local/export_dataset.php`: the selection layer for
  exports. The level chooses the dataset — raw (answer matrix), ground truth (each
  person's true profile in tidy long form: global, category and subscale rows) or
  metrics (the stored result rows) — and the scope resolves the runs — a single run,
  all runs of an experiment, or all runs of a tier. Each builder returns a
  {columns, rows} table. Reads only the lab store; covered by `export_dataset_test.php`.
- **Generic dataset export** `run_exporter::export_dataset()` and `store_table()`:
  render and store any level/scope dataset in the requested formats, logging each.

- `version.php`: 2026081037 → **2026081038**, release 0.1.38 → **0.1.39**. No new
  upgrade step (code-only round). With this the export module (E6) is complete:
  formats (csv/json/xml/xlsx/ods) x levels (raw/ground-truth/metrics) x scopes
  (run/experiment/tier), plus the answer matrix and the export task.

---

## [0.1.38] — 2026-08-10

Complete E6: answer matrix (E6.2), spreadsheet export, export task (E6.3).

### Added
- **Answer matrix** `classes/local/answer_matrix.php` (E6.2): builds the
  persons-by-items response matrix of a run from the collected traces
  (responses: questionid => fraction). Columns are the union of presented items,
  rows are the persons, and cells are empty where an item was not presented (an
  adaptive test shows different items to different people). `build()` reads the lab
  store; `to_rows()` flattens it for export — pure and tested; CSV round-trips.
- **Spreadsheet export** `exporter::to_spreadsheet_file()`: writes rows to xlsx or
  ods via Moodle's dataformat writers (skipped when the dataformat plugin is absent).
- **Run exporter + task** `classes/local/run_exporter.php` and
  `classes/task/export_run.php` (E6.3): render a run's answer matrix to CSV/JSON/XML
  (and xlsx/ods when available), store each in the system context, and log it. Covered
  by `run_exporter_test.php` (stored CSV + export log).
- **File serving**: `local_catquizlab_pluginfile()` serves the stored export files,
  gated by `local/catquizlab:view`.

- `version.php`: 2026081036 → **2026081037**, release 0.1.37 → **0.1.38**. No new
  upgrade step (code-only round). With this, E6 is complete.

---

## [0.1.37] — 2026-08-10

Per-subscale DPF diagnostics wired end to end.

### Added
- **Subscale evaluator** `classes/local/subscale_evaluator.php`: evaluates how well
  the engine recovers a person's subscale profile. It aligns the trace's per-scale
  ability estimates (scaleabilities, from debug_info) with the ground-truth subscale
  abilities via the scale map, treats a subscale below the person's global level as a
  deficit (the DPF definition), and runs the diagnostics measures (Spearman, Top-k,
  nDCG, confusion, precision/recall). `evaluate_person()` is pure and tested;
  `evaluate_run()` aggregates across a run and stores dpf_* result rows (with a pooled
  confusion detail). Covered by `subscale_evaluator_test.php`.

### Changed
- The aggregation task now also runs the DPF subscale evaluation, so one task
  produces the global, per-stratum and DPF results for a run.

- `version.php`: 2026081035 → **2026081036**, release 0.1.36 → **0.1.37**. No new
  upgrade step (code-only round). This closes the DPF evaluation loop: the whole point
  of the suite — detecting differential subscale functioning — is now measured against
  the ground truth.

---

## [0.1.36] — 2026-08-10

Complete E3: exec worker (E3.2), capacity (E3.6), debug-info trace (E3.5).

### Added
- **E3.2 exec worker** `classes/local/worker_launcher.php` + task
  `classes/task/dispatch_worker.php`: the alternative to queue-polling. `build_command()`
  assembles the worker argv (pure, tested); `launch()` runs the Puppeteer worker on
  this host, but only when the exec worker is enabled and fully configured and the
  script is readable (so it never runs in CI). New settings: enable, Node path, base
  URL, token, max jobs, concurrency.
- **E3.6 capacity** `classes/local/capacity.php` (milestone M1): `plan_batches()`
  splits a queue into concurrency-sized batches, `stagger_offsets()` spaces starts in
  time, and `throughput()` turns collected runtimes into mean/median runtime and the
  estimated attempts-per-minute at a concurrency. All pure and tested.

### Changed
- **E3.5 debug-info trace**: `attempt_collector::parse_debug_info()` extracts the
  final per-scale ability estimates (personabilities) and per-scale exposure
  (numquestionsperscale) from the engine's debug_info, and `collect()` stores them on
  the trace (scaleabilities, questionsperscale, steps). This gives the DPF diagnostics
  the subscale-level estimates to compare against the ground truth. Pure parser tested.

- `version.php`: 2026081034 → **2026081035**, release 0.1.35 → **0.1.36**. No new
  upgrade step (code-only round). With this, E3 is complete.

---

## [0.1.35] — 2026-08-10

Question and item materialisation (E2.1, part 3) — E2.1 complete.

### Added
- **Item registrar** `classes/local/item_registrar.php` (E2.1): `build_itemparam()`
  assembles the local_catquiz_itemparams record for a known calibration
  (raschbirnbaum, difficulty, discrimination 1.0, guessing 0.0) — pure and tested;
  `register_item()` links a question to a scale via the engine
  (catscale::add_or_update_testitem_to_scale), stores the parameters and marks
  them active on the item. Engine-guarded.
- **Materialiser** `classes/local/materialiser.php` (E2.1): `plan_items()` walks
  the blueprint and maps each item to its subscale's engine scale via the run's
  scale map (pure, tested); `materialise()` renders each item into a
  multiple-choice question ({@see question_template}), creates it in a question
  category and registers it as a CAT item. Engine-guarded; the question-creation
  step is the most instance-specific and is validated in the target instance.

### Changed
- Polytomous default fractions now use 7 decimals (0.3333333 / -0.3333333) to
  match Moodle's accepted multiple-choice fraction set.

- `version.php`: 2026081033 → **2026081034**, release 0.1.34 → **0.1.35**. No new
  upgrade step (code-only round). With this, E2.1 (materialisation) is complete:
  scales → questions → items, all from the blueprint.

---

## [0.1.34] — 2026-08-10

Scale materialisation and profile mapping (E2.1, part 2).

### Added
- **Schema**: new table `local_catquizlab_scalemap` mapping a run's materialised
  engine scales to the ground-truth profile (level, category and subscale index),
  with an upgrade step at savepoint 2026081033.
- **Scale provisioner** `classes/local/scale_provisioner.php` (E2.1):
  `plan_scales()` turns a (categories, subcategories) blueprint into a flat scale
  plan with profile indices (pure, tested); `provision()` creates an engine CAT
  context and scale tree (local_catquiz_catcontext / local_catquiz_catscales) and
  records a scalemap row per scale; `mapping_for()` reads a scale's profile
  indices. Creating engine rows needs the engine, so provisioning is a no-op
  without it. Covered by `scale_provisioner_test.php`.

### Changed
- **Oracle** now resolves the **subscale** ability: it looks up the presented
  item's scale in the run's scale map and asks `response_oracle::ability_for()`
  for that category/subscale (falling back to the global ability when no mapping
  exists). This makes the oracle DPF-sensitive once scales are materialised.

- `version.php`: 2026081032 → **2026081033**, release 0.1.33 → **0.1.34**. Schema
  change → upgrade step 2026081033.

---

## [0.1.33] — 2026-08-10

Question templating for materialisation (E2.1, part 1).

### Added
- **Question template** `classes/local/question_template.php` (E2.1): renders a
  templated multiple-choice question from an item spec. A template carries a
  question-text template, a `single` flag (single-choice = dichotomous 1-of-4,
  multi = polytomous 1..4-of-6) and option templates with grading fractions
  (1.0 correct, 0 or a negative malus for distractors, partial fractions for
  graded options). Question text and options support placeholders — {scalename},
  {scalenumber}, {itemname}, {itemnumber}, {itemid}, {difficulty},
  {discrimination}, {guessing}. Ships sensible dichotomous and polytomous defaults
  (the polytomous one balances credit and malus to zero). Pure and testable,
  covered by `question_template_test.php`. The engine-side question and item
  creation will consume its output.

- `version.php`: 2026081031 → **2026081032**, release 0.1.32 → **0.1.33**. No new
  upgrade step (code-only round).

---

## [0.1.32] — 2026-08-10

Test provisioner (E2.4, create path) — create an adaptivequiz CAT test.

### Added
- **Test provisioner** `classes/local/test_provisioner.php` (E2.4): creates a new
  adaptivequiz activity with catquiz settings for a run and binds it
  (`run.testcmid`). `build_quizsettings()` assembles the catquiz fields the engine
  needs — `catmodel=catquiz`, `catquiz_catscales`, `catquiz_selectteststrategy`,
  the min/max question and per-subscale and standard-error groups, and a
  `catquiz_subscalecheckbox_<id>` per activated scale — mirroring a real test's
  JSON. It is pure and tested. `create()` builds the module info (adaptivequiz base
  fields + settings) and calls `add_moduleinfo`; the engine's catmodel handler then
  writes the `local_catquiz_tests` row. Needs the engine and host activity, so it
  is a no-op without them (CI stays green). Grounded in the uploaded engine source
  and a real quizsettings JSON. Covered by `test_provisioner_test.php`.

### Notes
- Confirmed against the live schema that `local_catquiz_personparams` carries
  `attemptid` and `standarderror`, so the attempt collector's SE read is correct
  (the older bundled install.xml lacked those columns).

- `version.php`: 2026081030 → **2026081031**, release 0.1.31 → **0.1.32**. No new
  upgrade step (code-only round).

---

## [0.1.31] — 2026-08-10

Fix: resolve the CAT context from the scale, not a (non-existent) test column.

### Fixed
- **`test_binder::read_test_config`** read `local_catquiz_tests.contextid`, but the
  engine schema has no such column — the CAT context is derived from the scale.
  It now resolves the context via `\local_catquiz\catscale::get_context_id()`
  (guarded by `class_exists`), matching the engine. Grounded in the uploaded
  local_catquiz source. This unblocks the oracle wiring, which reads item
  parameters in that context.

- `version.php`: 2026081029 → **2026081030**, release 0.1.30 → **0.1.31**. No new
  upgrade step (code-only fix).

---

## [0.1.30] — 2026-08-10

Report UI (E4.5) — results page with tables and charts.

### Added
- **Report builder** `classes/local/report_builder.php`: groups a run's stored
  results by scope (run and each stratum), exposes the key run-scope scalars, and
  assembles per-metric value series with stability across an experiment's runs.
  DB-only, testable, covered by `report_builder_test.php`.
- **Report page** `report.php`: for a run it shows a metric table per scope and a
  bar chart of the key metrics; for an experiment it shows a stability table and a
  line chart of each metric across runs — using Moodle's built-in chart API. Guarded
  by `local/catquizlab:view`. New `report:*` strings (en/de). Behat scenario in
  `tests/behat/report.feature`.
- **Management page links**: each experiment name and run cell now links to its
  report.

- `version.php`: 2026081028 → **2026081029**, release 0.1.29 → **0.1.30**. No new
  upgrade step (code-only round). This completes E4.

---

## [0.1.29] — 2026-08-10

Trend and stability analyses (E4.3).

### Added
- **Trend analysis** `classes/local/trend_analysis.php` (E4.3): `stability()`
  reports the dispersion of a metric across replications (mean, sample SD,
  coefficient of variation, min/max, range); `linear_trend()` fits a metric
  against an ordered parameter (slope, intercept, correlation, r²) — e.g. how RMSE
  rises with pool degradation; `convergence()` tracks the running mean and flags
  when it settles within a tolerance. `metric_series()` gathers a stored metric
  across an experiment's runs (ordered by replication) so the analyses run on real
  aggregated results. The statistics are pure/tested; only the reader touches the
  database. Covered by `trend_analysis_test.php`.

- `version.php`: 2026081027 → **2026081028**, release 0.1.28 → **0.1.29**. No new
  upgrade step (code-only round).

---

## [0.1.28] — 2026-08-10

Polytomous response models (E3.4).

### Added
- **Polytomous models in `response_oracle`** (E3.4): `gpcm_probabilities()`
  (Generalized Partial Credit Model — cumulative step scores through a softmax)
  and `grm_probabilities()` (Graded Response Model — successive differences of
  cumulative logistic thresholds) return category probability vectors, and
  `respond_polytomous()` draws a seed-deterministic category from either. Pure and
  covered by `response_oracle_test.php` (probabilities sum to 1, the modal
  category rises with ability, draws are deterministic, mean category increases
  with θ). Wiring these into `oracle_answer` follows once item step/threshold
  parameters are resolved from the engine.

### Docs
- Restored the CHANGELOG version headers, which a version-numbering collision (the
  working tree was ahead of a session summary) had stripped from intermediate
  entries; the history is now a continuous 0.1.28 → 0.1.0 sequence.
- Corrected a stale backlog note: the collector's ad-hoc task and `collect_run()`
  runtime measurement (E3.5) were already implemented and tested.

- `version.php`: 2026081026 → **2026081027**, release 0.1.27 → **0.1.28**. No new
  upgrade step (code-only round).

---

## [0.1.27] — 2026-08-10

Batch collection as an ad-hoc task (E3.5 rest).

### Added
- **Batch collection**: `attempt_collector::collect_run()` collects every attempt
  of a run that carries an engine attempt id and reports candidates, collected
  count and its own runtime in milliseconds; `attempt_collector::queue()` enqueues
  the new ad-hoc task `classes/task/collect_attempts.php`, which runs collection
  off the web request (useful for re-collection or when a completion did not carry
  the engine attempt id). Without the engine it is a clean no-op (zero collected).
  New string `task:collectattempts`. Covered by `attempt_collector_test.php`
  (candidate counting, timing, task execution).

- `version.php`: 2026081025 → **2026081026**, release 0.1.26 → **0.1.27**. No new
  upgrade step (code-only round).

---

## [0.1.26] — 2026-08-10

Worker job queue and the Puppeteer worker (E3.2 / E3.3).

### Changed
- **`job_claim`** now atomically claims the oldest queued attempt (inside a
  transaction so two workers can't take the same one), marks it running, and
  returns the run id, attempt id, adaptivequiz course-module id and the simulated
  user id for the worker to act on.
- **`job_complete`** now records the reported outcome on the attempt — collected
  or failed, with runtime and the engine attempt id — and, on a finished attempt
  with an engine attempt id, triggers `attempt_collector::collect()` to pull the
  trace (a no-op without the engine). New parameter `engineattemptid`; new strings
  `job:claimed`, `job:unknownattempt`. The queue logic is core-only and covered by
  `external_test.php` (oldest-first hand-out, running/collected/failed transitions,
  unknown-id rejection).
- **`worker/run_attempt.js`** is now a full reference worker: it polls
  `job_claim`, logs in as the simulated user, opens the adaptivequiz, and for each
  presented question asks `oracle_answer`, answers and submits, loops until the
  engine stops, then calls `job_complete` with the runtime and engine attempt id.
  Selectors are documented as theme-tunable.

- `version.php`: 2026081024 → **2026081025**, release 0.1.25 → **0.1.26**. No new
  upgrade step (code-only round).

---

## [0.1.25] — 2026-08-10

Item repository and a live response oracle (E2.1 / E3.4 wiring).

### Added
- **Item repository** `classes/local/item_repository.php`: reads the engine's
  active item parameters — `for_question()` for one presented item and
  `for_scale()` for a whole scale subtree (a recursive walk over
  local_catquiz_catscales joined to local_catquiz_items and its active
  local_catquiz_itemparams), following the Wunderbyte schema. `shape_params()`
  casts fields and applies the 1PL defaults (discrimination 1.0, guessing 0.0)
  and is pure/tested; the reads return null / [] without the engine (CI stays
  green). Covered by `item_repository_test.php`.

### Changed
- **Oracle web service** `classes/external/oracle_answer.php` is now wired: when
  the engine and a bound CAT test are present, it identifies the person from the
  logged-in simulated user, resolves the presented item's parameters via the item
  repository, and returns a **seed-deterministic, model-consistent** response
  (`response_oracle`, matching the engine's raschbirnbaum likelihood) with
  `ready = true`. Without the engine / bound test / person / item it returns the
  well-formed not-ready response as before. New string `oracle:computed`. The
  ability used is currently the global one; per-subscale resolution follows once
  materialisation records the catscale↔subscale mapping.

- `version.php`: 2026081023 → **2026081024**, release 0.1.24 → **0.1.25**. No new
  upgrade step (code-only round).

---

## [0.1.24] — 2026-08-10

Test binder (E2.4, reference path) — bind a run to an adaptivequiz CAT test.

### Added
- **Test binder** `classes/local/test_binder.php` (E2.4): `read_test_config()`
  resolves an adaptivequiz activity by course-module id (course_modules → modules
  → adaptivequiz) and reads its CAT configuration from `local_catquiz_tests`
  (component `mod_adaptivequiz`): scale id, engine context id and the quiz
  settings JSON — the same rows the Wunderbyte scripts read. `bind_existing()`
  records the test on the run (`run.testcmid`). This completes the "reference an
  existing CAT test" half of E2.4. Resolving the config needs the engine and host
  activity, so both methods return null when either is absent (CI and stand-alone
  stay green). Covered by `test_binder_test.php` (guard path). Creating a new
  adaptivequiz+catquiz test from a definition is the remaining half and needs the
  activity form fields.

- `version.php`: 2026081022 → **2026081023**, release 0.1.23 → **0.1.24**. No new
  upgrade step (run.testcmid already exists).

---

## [0.1.23] — 2026-08-10

Attempt collector (E3.5) — engine trace into a lab trace.

### Added
- **Attempt collector** `classes/local/attempt_collector.php` (E3.5): after a
  worker has played an attempt, `collect()` reads the finished attempt from the
  engine tables — the adaptivequiz_attempt's question usage
  (question_attempts / question_attempt_steps) for the played items and their
  response fractions, and local_catquiz_attempts / local_catquiz_personparams for
  the final ability estimate and standard error — and stores a compact
  `attempt.tracejson` (finaltheta, finalse, items, responses, nitems, stopreason),
  marking the attempt collected. The schema follows the Wunderbyte simulation
  scripts. Reading engine tables needs the engine and the host activity, so
  `collect()` returns null when either is absent (CI and stand-alone stay green);
  the trace assembly `build_trace()` is pure and unit-tested. Covered by
  `attempt_collector_test.php`.

- `version.php`: 2026081021 → **2026081022**, release 0.1.22 → **0.1.23**. No new
  upgrade step (the attempt table already carries tracejson/engineattemptid).

---

## [0.1.22] — 2026-08-10

E2.5 run cleanup, and an outdated management-page hint fixed.

### Added
- **Run cleanup** `classes/local/run_cleanup.php` (E2.5): `cleanup()` clears a
  run's lab-store residue (attempts, results, person rows), deletes the Moodle
  users the run provisioned, and resets the run to draft. Options delete a
  suite-created course (recognised by the `catlab_run_` short name — a referenced
  existing course is left intact) and/or the run row itself. Core-only,
  idempotent. Covered by `run_cleanup_test.php`.

### Fixed
- **Management page hint** wrongly said experiment editing "arrives with the next
  milestone (E1)"; E1 is complete. The `manage:createhint` string now describes
  the current CLI/API workflow (both languages).

- `version.php`: 2026081020 → **2026081021**, release 0.1.21 → **0.1.22**. No new
  upgrade step (code-only round).

---

## [0.1.21] — 2026-08-10

Completed E4.2 (diagnostics) and E4.4 (async aggregation), plus a status overview.

### Added
- **E4.2 completed** in `classes/local/diagnostics.php`: `deficit_labels_se()`
  (a subscale is a deficit only when it lies more than *k* standard errors below
  the reference — the 1·SE/2·SE definition), `agreement_within_se()` (share of
  subscales recovered within *k* SE), and `precision_recall_at_k()` (precision@k
  and recall@k against a variable relevant set of true deficits). Covered by new
  `diagnostics_test.php` cases.
- **E4.4 completed**: `classes/local/result_aggregator.php` now writes **per-stratum**
  result rows (`scope = stratum:<name>`) alongside the run scope, and a new ad-hoc
  task `classes/task/aggregate_results.php` (with `result_aggregator::queue()`)
  runs the aggregation off the web request so large evaluations cannot time out.
  The `result` table serves as the persistent result cache. Covered by new
  `result_aggregator_test.php` cases.
- **`docs/design/status.md`**: a project status overview (done vs. open per epic,
  milestones, and the CI-safe vs. engine-dependent split).

- `version.php`: 2026081019 → **2026081020**, release 0.1.20 → **0.1.21**. No new
  upgrade step (code-only round; the result table already exists).

---

## [0.1.20] — 2026-08-10

CI fix (privacy test: int-vs-string id comparison).

### Fixed
- **`privacy_test::test_contexts_and_userlist` failure (persisted).** The real
  cause was the assertion, not the provider: `get_contextids()` / `get_userids()`
  return ids as **strings** (from the DB), while `context_system::instance()->id`
  and the user id are **ints**, and PHPUnit's `assertContains` compares strictly,
  so `assertContains(1, ['1'])` failed. (`test_delete_for_user` passed because it
  uses `record_exists`, not a strict array check — which is why the provider
  looked correct.) The test now compares type-tolerantly (`assertCount` + an
  `(int)`-cast id, and `array_map('intval', …)` for the userlist). The
  `add_from_sql` provider implementation from 0.1.19 is kept — it is the standard
  pattern.

- `version.php`: 2026081018 → **2026081019**, release 0.1.19 → **0.1.20**. No new
  upgrade step (test-only fix round).

---

## [0.1.19] — 2026-08-10

CI fixes (PHPUnit failure and risky test).

### Fixed
- **`privacy_test::test_contexts_and_userlist` failure.** `get_contexts_for_userid`
  and `get_users_in_context` now use the canonical `add_from_sql` pattern to add
  the system context / users, instead of `add_system_context()` / a fieldset plus
  `add_users`. This resolves the empty context list and is the standard Moodle
  privacy implementation.
- **Risky test** `attempt_scheduler_test::test_task_respects_master_switch`: the
  ad-hoc task's `mtrace()` output is now captured (`ob_start`/`ob_end_clean`) in
  the test, so Moodle's strict "no output during tests" rule no longer flags it.
- **PHPMD advisory**: `xmldb_local_catquizlab_upgrade()` exceeded the cyclomatic
  threshold (11) after the E2.4 step; the run-column additions were extracted to
  a documented helper (`local_catquizlab_upgrade_add_run_course_columns()`), with
  the savepoint left inline so the savepoints check is unaffected. (The remaining
  two boolean-flag advisories are non-blocking and kept for API clarity.)

- `version.php`: 2026081017 → **2026081018**, release 0.1.18 → **0.1.19**. No new
  upgrade step (fix-only round; the highest savepoint is unchanged).

---

## [0.1.18] — 2026-08-10

Result aggregation — the bridge from traces to stored results (E4/E6).

### Added
- **Result aggregator** `classes/local/result_aggregator.php`: reads a run's
  attempts that carry a trace, pairs each with its person's ground-truth ability,
  computes the metrics summary and writes one `local_catquizlab_result` row per
  scalar metric (n, bias, rmse, mae, correlation, mean/min/max test length, mean
  SE) plus an exposure detail row, at run scope. Recompute is idempotent
  (run-scope rows are replaced). `results()` reads them back as flat, export-ready
  rows for the exporter. It parses the trace JSON the collect step stores, so it
  needs no engine and is fully testable with synthetic traces (expected trace
  shape: `finaltheta`, `finalse`, `items`). Covered by
  `result_aggregator_test.php`. This wires evaluation (E4) to export (E6).

- `version.php`: 2026081016 → **2026081017**, release 0.1.17 → **0.1.18**. No new
  upgrade step (the attempt and result tables already exist).

---

## [0.1.17] — 2026-08-10

Data export to CSV, JSON and XML (E6, core formats).

### Added
- **Exporter** `classes/local/exporter.php` (E6): serialises the tabular data the
  registry, metrics and diagnostics produce. `to_csv()` writes a header plus
  RFC 4180 quoting (commas, quotes, newlines) with an optional column selection;
  `to_json()` pretty-prints with unescaped slashes/unicode; `to_xml()` builds a
  well-formed document via DOMDocument, escaping values and sanitising element
  names. Booleans, null and nested arrays render consistently across formats.
  A pure, side-effect-free serialiser — no database or filesystem access — so
  gathering rows and writing files stay separate and testable. The spreadsheet
  formats (xlsx/ods) are a later step using Moodle's workbook writer. Covered by
  `exporter_test.php`.

- `version.php`: 2026081015 → **2026081016**, release 0.1.16 → **0.1.17**. No new
  upgrade step (code-only round).

---

## [0.1.16] — 2026-08-10

Diagnostic / ranking measures for deficit recovery (E4.2).

### Added
- **Diagnostics** `classes/local/diagnostics.php` (E4.2): measures how well the
  algorithm recovers a person's true ability deficits from aligned true/estimated
  per-subscale profiles. `spearman()` gives the rank correlation; `topk_agreement()`
  the overlap of the k most-deficient subscales; `ndcg_at_k()` the graded ranking
  quality of the deficit order; `confusion()` (with `deficit_labels()` at a
  threshold) the detected-vs-true matrix with precision, recall, F1, accuracy and
  specificity; `evaluate()` composes them. Ties get averaged ranks; undefined
  cases return null. Pure and side-effect-free — no engine — and covered by
  `diagnostics_test.php`.

- `version.php`: 2026081014 → **2026081015**, release 0.1.15 → **0.1.16**. No new
  upgrade step (code-only round).

---

## [0.1.15] — 2026-08-10

Evaluation metrics (E4, computational core).

### Added
- **Metrics** `classes/local/metrics.php` (E4): evaluates a run's collected
  attempts against the ground truth. `ability_recovery()` gives bias, RMSE, MAE
  and the true-vs-estimate correlation; `efficiency()` gives test length (mean/
  min/max) and mean standard error; `exposure()` gives per-item counts and rates,
  the maximum exposure rate and (with a pool size) the number of unused items;
  `summarise()` composes all three. Pure and side-effect-free — it evaluates
  against the ground truth the plugin already holds, so it needs no engine and is
  fully testable with synthetic traces. Empty and degenerate inputs are handled
  safely (correlation is null when undefined). Covered by `metrics_test.php`.

- `version.php`: 2026081013 → **2026081014**, release 0.1.14 → **0.1.15**. No new
  upgrade step (code-only round).

---

## [0.1.14] — 2026-08-10

Response oracle: the IRT answer model (E3.4, computational core).

### Added
- **Response oracle** `classes/local/response_oracle.php` (E3.4): computes how a
  simulated person answers an item. `probability()` is the logistic IRT model in
  its three-parameter form — `c + (1 - c) / (1 + exp(-a * (theta - b)))` — with
  defaults giving the Rasch/1PL model; `respond()` draws a seed-deterministic
  correct/incorrect answer from it; `ability_for()` resolves the relevant ability
  from a person's hierarchical ground-truth profile (global / category /
  subscale, with fallbacks), which is what lets the DPF conditions probe local
  deviations. Pure and side-effect-free — it computes against the ground truth
  the plugin already stores, no engine needed. Covered by
  `response_oracle_test.php`.

### Changed
- `oracle_answer` external function: note updated — its IRT computation now lives
  in `response_oracle`; the endpoint will call it once a presented question can be
  mapped to its ground-truth item parameters (after pool materialisation). The
  stub's "not ready" behaviour is unchanged until that mapping exists.
- `version.php`: 2026081012 → **2026081013**, release 0.1.13 → **0.1.14**. No new
  upgrade step (code-only round).

---

## [0.1.13] — 2026-08-10

Attempt scheduling (E3.1).

### Added
- **Attempt scheduler** `classes/local/attempt_scheduler.php` and its ad-hoc task
  `classes/task/schedule_attempts.php` (E3.1): for a run, the scheduler inserts
  one queued attempt row per provisioned person (skipping persons without a
  Moodle user and any already scheduled) and marks the run "scheduled". The timed
  ad-hoc task carries the run id in its custom data, respects the master switch
  (does nothing while runs are disabled), and calls the scheduler when cron runs.
  Pure lab-store/core-task work — no engine, no worker started here; the
  collect/execute steps act on the queued rows. Idempotent. Covered by
  `attempt_scheduler_test.php`.

- `version.php`: 2026081011 → **2026081012**, release 0.1.12 → **0.1.13**. No new
  upgrade step (code-only round; the attempt table already exists).

---

## [0.1.12] — 2026-08-10

Course provisioning and enrolment (E2.4, core half).

### Added
- **Course provisioner** `classes/local/course_provisioner.php` (E2.4): for a run
  it resolves the course — an existing one when specified, otherwise a new hidden
  course — enrols the run's provisioned users as students, and records the course
  on the run (2.6.C). Core-only (course + enrolment APIs), so it runs on any
  Moodle; creating the adaptivequiz CAT test in that course needs the host
  activity and is the engine-side follow-up (it will fill `run.testcmid`).
  Idempotent. Covered by `course_provisioner_test.php`.

### Changed
- **Schema:** `local_catquizlab_run` gains `courseid` (foreign key to course, the
  course the run's users are enrolled in) and `testcmid` (the adaptivequiz test's
  course-module id, filled later). `db/upgrade.php` adds both with a savepoint.
- `version.php`: 2026081010 → **2026081011**, release 0.1.11 → **0.1.12**. The
  bump and upgrade step are required by the schema change.

---

## [0.1.11] — 2026-08-10

Management page moved to a Mustache template with collapsible sections.

### Changed
- **`index.php` now renders from a Mustache template** instead of building HTML
  in PHP. The new `templates/manage.mustache` presents the environment,
  experiments and runs as **collapsible sections** using native
  `<details>`/`<summary>` (open by default) — accessible, no JavaScript, and
  free of the Bootstrap 4-vs-5 differences between Moodle 4.5 and 5.x. `index.php`
  now only assembles a template context; markup lives in the template. Table
  cells are Mustache-escaped, and labels come from `{{#str}}`.
- CI: added a `moodle-plugin-ci mustache` lint step, so the template is checked
  on every run. Locally it is covered by `make mustache` (via moodle-plugin-ci
  when present).

- `version.php`: 2026081009 → **2026081010**, release 0.1.10 → **0.1.11**. No new
  upgrade step (code/template-only round).

---

## [0.1.10] — 2026-08-10

Makefile fixes (screen clear + resilient PHPUnit), user provisioning (E2.3
part 2), and the privacy provider upgrade that goes with it.

### Fixed
- **`makefile`: `make check` no longer clears the screen / PHPUnit aborted on a
  stale env.** Restored `clear` as the first prerequisite of `all/fix/check/
  check-static/ci` (with completion echoes) like the mod_vimipad original, so
  the terminal is cleared first again. The `phpunit` target now mirrors the
  original's resilience: it skips cleanly when `phpunit_dataroot` is not
  configured, and **auto-reinitialises** the test environment
  (`php admin/tool/phpunit/cli/init.php`) when it detects
  "initialised for different version" instead of failing.

### Added
- **User provisioner** `classes/local/user_provisioner.php` (E2.3, part 2): for
  a run's persons without a linked user it creates a real Moodle user via the
  core user API (2.6.B), records `person.moodleuserid`, and optionally gathers
  them into a system cohort. Usernames and names derive from the naming-engine
  label, so users trace back to their ground truth. Core-only (no engine); course
  enrolment / CAT-test binding and login credentials are separate later steps.
  Idempotent. Covered by `user_provisioner_test.php`.

### Changed
- **Privacy provider upgraded from null to a full metadata/request provider.**
  Now that person rows link to real users, the provider declares the
  `local_catquizlab_person` table and its user link, and implements
  get_contexts_for_userid, get_users_in_context, export, and delete (per user,
  per userlist, and for the whole system context) at the system context.
  `privacy_test.php` rewritten accordingly; metadata language strings added.
- `version.php`: 2026081008 → **2026081009**, release 0.1.9 → **0.1.10**. No new
  upgrade step (code-only round).

---

## [0.1.9] — 2026-08-10

Restored the full local check suite, and the pool mutator (E2.2).

### Changed
- **`makefile`: full functional suite restored.** `make check` had been trimmed
  to PHP lint + worker only; it now mirrors CI (moodle-ci.yml): worker syntax,
  PHPCS, PHPMD, Mustache, Grunt/Gherkin, PHPDoc, structure `validate` and
  upgrade `savepoints`, plus PHPUnit. `make check-static` is the fast static
  subset, `make ci` adds Behat. The moodle-plugin-ci-only checks run through
  `moodle-plugin-ci` when present (exact CI parity) and fall back to a
  direct-tool equivalent or a clear skip note otherwise, so `make check` is
  meaningful with or without it. Compared against the mod_vimipad ancestor:
  every still-applicable check it ran (PHP style, PHPDoc, Mustache, PHPUnit) is
  back, plus the checks CI added (PHPMD, Gherkin lint, validate, savepoints);
  only the React/AMD and jMeter/k6 targets remain removed.

### Added
- **Pool mutator** `classes/local/pool_mutator.php` (E2.2): derives the design's
  pool variants from the ideal blueprint — shifted, stretched, gappy, depleted,
  calibrationerror, taggingerror and combined — as pure, seed-deterministic
  transformations that never touch the question bank. Per 2.6.A a variant is a
  genuinely different item set; the true difficulty stays ground truth
  (set/difficulty variants change items, import-error variants only add
  annotations). Covered by `pool_mutator_test.php`.

- `version.php`: 2026081007 → **2026081008**, release 0.1.8 → **0.1.9**. No new
  upgrade step (code-only round).

---

## [0.1.8] — 2026-08-10

Pool planner: the item ground-truth blueprint (E2.1, part 1).

### Added
- **Pool planner** `classes/local/pool_planner.php`: lays out the scale tree
  (categories × subcategories × items) and draws item difficulties from the
  design's nested distributions — category mean ~ N(0, 2), subscale mean ~
  N(category mean, 0.75), item difficulty ~ N(subscale mean, 0.5). Item names
  come from the naming engine (2.6.D). Seed-deterministic and side-effect-free;
  the default full ideal pool is 10 × 10 × 25 = 2500 items. The item counterpart
  to the person generator — it fixes the item ground truth as pure data.
  Materialising it into real questions via the engine importer and deriving the
  mutated variants (2.6.A, E2.2) are engine-dependent follow-ups that do not
  touch the question bank here. Distribution parameters are read from the
  definition with design defaults. Covered by `pool_planner_test.php`.

- `version.php`: 2026081006 → **2026081007**, release 0.1.7 → **0.1.8**. No new
  upgrade step (code-only round).

---

## [0.1.7] — 2026-08-10

Language-file ordering fix and the person ground-truth generator (E2.3, part 1).

### Fixed
- **`make check` (PHPCS) failure**: the `naming:unknownplaceholder` string was
  ordered after `navbarbutton`; the Moodle lang-file ordering sniff (present in
  moodle-cs ≥ 3.7) requires it before. Both `lang/en` and `lang/de` are now
  correctly ordered. (The container used an older moodle-cs that lacked this
  sniff; it has been updated so the check now matches the local `make check`.)

### Added
- **Person ground-truth generator** `classes/local/person_generator.php`
  (E2.3, first part): for a run's persons it draws a global ability and, by
  stratum, category/subscale deviations, producing the hierarchical θ profile
  the oracle will answer against; names come from the naming engine.
  Seed-deterministic and side-effect-free, with a `persist()` that writes the
  profiles to `local_catquizlab_person` (moodleuserid stays null — turning
  profiles into real Moodle users and enrolling them comes later, once courses
  and the CAT test exist). Distribution parameters are read from the definition
  with documented first-cut defaults, keeping the statistical design in the
  definition rather than hard-coded. Covered by `person_generator_test.php`.

- `version.php`: 2026081005 → **2026081006**, release 0.1.6 → **0.1.7**. No new
  upgrade step (code-only round; the person table already exists).

---

## [0.1.6] — 2026-08-10

CI fixes, an icon-only navbar button, and the naming engine (E2 groundwork).

### Fixed
- **PHPUnit failure** (`stub_test::test_generator_creates_related_records`):
  compared an `int` id with `$DB->get_field()`, which returns a `string`, under
  `assertSame`. The integer DB values are now cast to `int` before comparison.
- **PHPDoc check errors** in `sweep.php`: the Moodle PHPDoc checker rejects
  generic `array<K, V>` type syntax ("incomplete parameters list"). All generic
  `array<...>` annotations across the plugin were simplified to plain `array`
  with the structure described in words.
- **PHPMD advisories** cleared as well: unused `global $CFG` removed from the
  navbar callback, and `experiment_definition::validate()` and `sweep::expand()`
  refactored (extracted `validate_pool/persons/budgets` and
  `select_combinations`) to bring cyclomatic/NPath complexity under threshold.
  Behaviour is unchanged and covered by the existing tests.

### Changed
- **Navbar button is now icon-only** — a `fa-cat` glyph instead of the text
  label. The label is kept as the accessible name (title + aria-label), so the
  Reports entry and Behat coverage still work.

### Added
- **Naming engine** `classes/local/naming.php` (requirement 2.6.D): expands name
  patterns with `{key}` and zero-padded `{key:0Nd}` placeholders, plus a
  `sequence()` helper for numbered series (e.g. `P-{stratum}-{index:04d}`).
  Deterministic and side-effect-free; provisioning (E2) will use it to name
  simulated persons and generated items. Covered by `naming_test.php`.

- `version.php`: 2026081004 → **2026081005**, release 0.1.5 → **0.1.6**. No new
  upgrade step (code-only round).

---

## [0.1.5] — 2026-08-10

Run registry (E1.3): expanded sweeps become persisted runs, shown in the
management page and reachable from the CLI.

### Added
- `classes/local/registry.php`: persists a sweep expansion as one experiment
  plus one run per replication (all at status draft), stores the sweep spec on
  the experiment for reproducibility, and provides read helpers (run count per
  experiment, global status summary, recent runs joined with their experiment).
  No Moodle users/courses/questions are created here — that is provisioning
  (E2). Covered by `registry_test.php`.
- Management page (`index.php`) now shows a **Runs** section: a run-count column
  on the experiments table, a status summary, and a table of recent runs
  (experiment, tier, cell, replication, seed, status). Rendered with a core
  table so the plugin stays installable and CI-green without the engine;
  `local_wunderbyte_table` remains a later enhancement when the engine is
  present.
- `cli/sweep.php`: expands a JSON sweep spec and either reports it (`--dry-run`),
  persists it, or lists existing runs (`--list`); prints the capacity estimate.

### Changed
- `version.php`: 2026081003 → **2026081004**, release 0.1.4 → **0.1.5**. No new
  upgrade step (code-only round; existing schema already covers runs).

---

## [0.1.4] — 2026-08-10

Sweep expansion (E1.2) and a documentation convention.

### Added
- **E1.2 sweep expansion:** `classes/local/sweep.php` turns a factorial sweep
  spec (base definition + swept factors `variant`/`stratum`/`strategy`) into
  concrete runs: cartesian product, exclusion rules, optional deterministic
  cell cap (coarse fractionation), R replications per cell with a seed derived
  deterministically per (cell, replication), per-cell validation against the
  experiment definition, and a capacity estimate (cells, runs, attempts,
  expected duration). Pure logic, no database writes. Covered by
  `sweep_test.php`; input documented in `docs/design/experiment-format.md`.

### Changed
- **Documentation convention "1 session = 1 chat"** recorded in
  `docs/sessions/README.md`: each chat maps to exactly one session log, appended
  to over the chat rather than split into per-round files. The previous
  per-round logs (session-002…005) were consolidated into a single
  `session-001.md` for this chat.
- `version.php`: 2026081002 → **2026081003**, release 0.1.3 → **0.1.4**. No new
  upgrade step (code-only round).

---

## [0.1.3] — 2026-08-10

CI fixes and the declarative experiment format (E1.1).

### Fixed
- **Install failure on all PHPUnit and Behat jobs:** four CHAR NOT NULL columns
  (`run.cellkey`, `person.stratum`, `transfer.remotehost`, `transfer.payloadhash`)
  declared `DEFAULT=""`. Moodle rejects empty-string defaults on NOT NULL char
  columns during install (debugging output, which fails the CI install step).
  Removed the empty-string defaults; the columns stay NOT NULL with no default
  and are always set on insert. Existing installs are unaffected (the physical
  columns were already created).
- **PHP Mess Detector:** unused `$params` in `oracle_answer::execute` — now
  unset like the sibling stubs.

### Added
- **E1.1 declarative experiment format:** `classes/local/experiment_definition.php`
  parses a definition (from array or JSON), validates it (structure,
  enumerations, ranges, and the architektur.md 2.6 requirements — pool variant
  via scales, persons with count and naming rule, question template, specifiable
  courses and tests), fills defaults and reports all problems at once. Includes
  a bundled `example_baseline()`. Covered by `experiment_definition_test.php`
  (valid baseline, JSON round-trip, garbage rejection, one test per defect,
  defaults). Format documented in `docs/design/experiment-format.md`.

### Changed
- `version.php`: 2026081001 → **2026081002**, release 0.1.2 → **0.1.3**. No new
  upgrade step: the schema fix changes only install metadata, and E1.1 is
  code-only.

---

## [0.1.2] — 2026-08-10

Two things: the UI entry point (management page + navigation), and a design
correction to how item-pool variants are realised. The correction changes the
`pool` schema, so a version bump and an upgrade step are required.

### Added
- Management/edit page `index.php`: the plugin's UI landing page, rendered as an
  admin report page. Shows the engine environment status, the master-switch
  state and the list of defined experiments (empty-state notice for now).
- `lib.php` with the `local_catquizlab_render_navbar_output` callback: places a
  **CATQUIZ-Lab** button in the navbar directly next to the engine's CATQUIZ
  button, shown only to users with `local/catquizlab:manage`.
- Registration of the page under **Site administration › Reports** via an
  `admin_externalpage` (id `local_catquizlab_manage`) in `settings.php`, gated
  on `local/catquizlab:manage`.
- Behat coverage (`tests/behat/navigation.feature`) for both entry points.
- Language strings for the page, the navbar button and run status labels (en/de).

### Changed
- **Requirements clarification (architektur.md 2.6, normative):** different item
  parameterisations are realised as physically different questions grouped by
  **item scales, not CAT contexts**; each simulated person is a **distinct
  Moodle user**; **courses and CAT tests are specifiable per run** and persons
  are enrolled into them; **person and item/question names follow specifiable
  rules**, and questions are storable as **templates with blanks**. Threaded
  through backlog E1.1 and E2.1–E2.4.
- **Schema:** `local_catquizlab_pool` drops `contextid` and gains `scaleid`
  (root item scale of the variant) and `questioncategoryid` (question-bank
  category with the variant's questions), realising the correction above.
  `db/upgrade.php` performs the field changes; the generator is updated to
  match.
- `version.php`: 2026081000 → **2026081001**, release 0.1.1 → **0.1.2**.

---

## [0.1.1] — 2026-08-10

Round E0 — plugin foundation completed. Turns the single-table stub into the
full lab-store skeleton with web services and the reproducibility manifest.
Still does nothing at runtime beyond installing and exposing (disabled)
services; provisioning, orchestration, oracle logic, metrics and export
remain open (E1–E7).

### Added
- Full lab-store schema in `db/install.xml`: the seven tables `run`, `pool`,
  `person`, `attempt`, `result`, `exportlog`, `transfer` alongside the
  existing `experiment`, with foreign keys and indexes.
- `db/upgrade.php` creating those seven tables from the plugin's own
  install.xml (via `xmldb_file`, no duplicated definitions) with an upgrade
  savepoint, so the already-installed test system migrates cleanly.
- Five web-service external functions under `classes/external/`:
  `oracle_answer`, `job_claim`, `job_complete`, `hub_submit_run`,
  `hub_fetch_results`. Each authenticates, validates and returns a
  well-formed stub response; `hub_submit_run` already performs the real
  SHA-256 integrity check. Defined in `db/services.php` and grouped into two
  pre-built, disabled, restricted-user services (worker, hub).
- Two capabilities for the service users: `local/catquizlab:worker` and
  `local/catquizlab:hubtransfer`.
- Run manifest builder `classes/local/manifest.php` (plugin/engine versions,
  best-effort engine git hash, Moodle/PHP/DB environment, seeds/config) with
  `manifestjson` columns ready to receive it on `run`.
- Tests: `manifest_test.php`, `external_test.php` (stub responses plus
  capability enforcement), extended `stub_test.php` (all eight tables,
  related-record round-trip), and generator methods `create_run`,
  `create_pool`, `create_person`.
- Language strings for the new capabilities and service status messages
  (en/de).

### Changed
- `version.php`: version 2026080900 → **2026081000**, release 0.1.0 →
  **0.1.1**. The bump is required because schema and services changed and the
  plugin is already installed on the test system — without it the new tables
  would not be created on existing installs.
- Privacy `privacy:metadata` string reworded to mention the (still empty)
  lab-store scaffolding; the provider stays a null provider because no rows
  are written yet, with the upgrade-to-full-provider trigger unchanged
  (backlog E2.3).

---

## [0.1.0] — 2026-08-09

Initial stub (milestone M0). The plugin installs cleanly and does nothing
beyond that — by design. Consolidated from a provided plugin stub that mixed
material from two ancestor projects (`local_instantcoursecompletion` and
`mod_vimipad`); everything below was renamed, rewritten or pruned for
`local_catquizlab`.

### Added
- Plugin skeleton `local_catquizlab` (component, version 2026080900,
  release 0.1.0, `MATURITY_ALPHA`, Moodle 4.5+ / supported up to 5.2).
- Settings page under *Local plugins*: master switch `enabled` (default
  off), instance role `node`/`hub` (default node), read-only environment
  status showing whether `local_catquiz` and `mod_adaptivequiz` are
  installed.
- `classes/local/environment.php` — runtime detection of the CAT engine
  (soft-dependency pattern; hard dependencies deferred until the attempt
  runner exists, documented in `version.php`).
- `db/install.xml` with the first lab-store table
  `local_catquizlab_experiment` (definition records: name, tier,
  configjson, status) proving the install path; `db/access.php` with
  `local/catquizlab:manage` (RISK_CONFIG | RISK_DATALOSS, manager
  archetype) and `local/catquizlab:view`.
- Null privacy provider with an explicit note that it must become a full
  provider once cohort/person and trace tables land (backlog E0.2).
- Language packs `en` and `de`.
- Tests: PHPUnit (`stub_test.php`: table exists, generator round-trip,
  environment invariant; `privacy_test.php`), plugin data generator
  (`create_experiment()`), Behat feature for the settings page
  (`@local_catquizlab`).
- Puppeteer worker stub under `worker/` (`run_attempt.js` argument
  validation only, `package.json` with Puppeteer 24, README). The worker
  ships with the plugin (`.gitattributes`) because it is a runtime
  component, not a dev tool.
- CI: `moodle-ci.yml` (dev branches) and `moodle-release.yml` (main) with
  PHPCS, PHPMD (informational), Gherkin lint, PHPDoc, structure validation,
  savepoints, PHPUnit matrix (Moodle 4.5/5.0/5.2 × PHP 8.1–8.3 ×
  MariaDB/PostgreSQL) and Behat matrix, plus a worker syntax-check job and
  a combined gate. `worker-e2e.yml` as manual placeholder for later real
  end-to-end runs.
- Makefile mirroring the CI suite for `local/catquizlab`, with
  `worker-setup` / `worker-check` targets.
- Docs: architecture Rev. 2 (`docs/design/architektur.md`), backlog E0–E7
  with milestones M1–M5 (`docs/design/backlog.md`), test-system setup guide
  (`docs/dev/testsystem-setup.md`), session log (`docs/sessions/`).

### Changed (vs. the provided stub material)
- All identifiers, docblocks, namespaces, language strings, Behat tags and
  CI references renamed from `local_instantcoursecompletion` /
  `mod_vimipad` to `local_catquizlab`.
- CI trimmed to what this plugin actually contains: removed the
  bundle-reproducibility job, all Grunt/AMD build-and-verify steps and the
  Mustache lint (no JS bundle, no AMD modules, no templates yet). Stylelint
  removed with them; Gherkin lint kept.
- `.gitattributes` distribution rules rewritten: `/worker` ships, `/docs`,
  CI plumbing and the makefile do not; the ancestor's `/tools`, `/js` and
  load/playwright exclusions dropped with their subjects.

### Removed (ancestor material not carried over)
- `local_instantcoursecompletion` domain code: observer, completion booker,
  scope resolver, reconcile/book tasks, event class, their tests and the
  scope/processing settings.
- `mod_vimipad` infrastructure that has no subject here: jMeter/k6 load
  harness (`tests/load/`, `load.yml`), Playwright suite
  (`tests/playwright/`, `playwright.yml` — superseded by the Puppeteer
  worker + `worker-e2e.yml`), `tools/` helper scripts, and the
  vimipad-specific design documents and PDFs under `docs/`.
- Ancestor prompt templates and session logs (a fresh session log for this
  plugin starts at `docs/sessions/session-001.md`).
