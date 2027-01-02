# Course gate, capacity shares and packets (#217, #218, #219)

Three parts rule what the suite does at the same time. They are always taken in this order: run lock
(`local_catquizlab_setup`), capacity share (`work_budget`), course gate (`course_gate`), chain row (`mass_chain`), the
sittings' rows. None of them waits for one that comes before it.

## 1 Course gate (`course_gate`)

While a course is being changed no simulated person is in it. The gate is per course, not per site.

| State | Meaning | New sittings of the course | Sittings being played in it | Other courses |
|---|---|---|---|---|
| `open` | normal | yes | play | untouched |
| `closing` | a change is announced and waits | no | hold when they next ask for an answer | untouched |
| `changing` | the change, in one transaction | no | hold | untouched |
| `checking` | written; what the course shows is checked | no | hold | untouched |

A sitting holds where its worker has no page open: when it asks for the answer (`oracle_answer`, reply `hold`). Each hold is
noted per sitting and execution in `local_catquizlab_gatehold`; the change begins only when every sitting being played in the
course holds or has ended. A sitting whose lease has run out still counts for 5 s: a heartbeat of its worker may be on its way in
the last second. After that the lease cannot be renewed. If one does not hold within 45 s, nothing is changed and the setup is
tried again later.

The gate's row is found by its number everywhere, also where its state is compared at the same time (`COALESCE(state, '')`).
Otherwise MariaDB took the index on the state and locked there first; of two setups at the same moment one ended in a deadlock. The
same holds for every other compare-and-set by a number and a column that stands in an index.

### What may run at the same time

| | Setup in the same course | Change of the same course | Sittings in the same course | Collecting, aggregating | Anything in other courses |
|---|---|---|---|---|---|
| Add an activity or section, change visibility, delete an activity | one after the other | one after the other | hold | yes | yes |
| Materialise, create people, plan sittings | yes | yes | yes | yes | yes |
| Play a sitting | yes | holds | yes | yes | yes |
| Collect, aggregate, export, snapshots | yes | yes | yes | yes | yes |
| Reset or delete a run | run lock | its activity goes through the gate | the run is stopped first | run lock | yes |

Courses that earlier versions made per run are deleted as a whole: nobody is left in them to see anything, so no gate is needed.

### When the process dies

- `closing`: nothing was changed. After 120 s without progress the course is opened again; the former owner gets no further,
  because every step compares owner and generation.
- `changing`, `checking`: the proof is the database lock `local_catquizlab_section`, held by the owner's connection. When it can
  be had, the database has undone or committed the change. The tick then checks what the course shows and opens it. No
  time-out decides this.
- Each change is in the run's log with its waiting time, duration, check time and number of holding sittings, without people.

### When Moodle cannot lock its structure cache

A change empties the course's structure cache. The first request after it builds the cache again and takes one of Moodle's locks for
that. With file locks Moodle creates a subfolder on the way. When two processes create the same folder at the same moment, one of
them gets `ex_unabletolock`, although nobody holds the lock and without waiting. This concerns the cold cache only; with a warm one
Moodle takes no lock.

| Who gets the error | What happens |
|---|---|
| The gate's check of the course, the setup | `course_structure` looks again after 50, 200 and 800 ms. Other errors are passed on at once. |
| A change that still cannot check after that | The course stays closed, with the reason `structure-locked`. The next tick checks and opens it; other courses' gates do not wait for that. |
| The setup of a run | counts as passing: 3 more tries at most, no failure, reason `course-structure-locked` |
| The worker | opens the page again. Moodle answers with HTTP 404, and the worker knows the error code. Any other 404 stays final. |

The change's line in the run's log says how often and how long it looked again (`missed`, `missedms`, `missedcold`).

`tests/course_gate_test.php` plays two sittings and a course change in processes of their own, with a cold and a warm cache, committed
and rolled back, and prints a time line of each round: sittings without people (`A`, `B`), wait for the lock, duration, database
queries, release.

`tests/course_race_test.php` stops the change before its commit, after its commit and after it was rolled back. Meanwhile
everything else happens in processes of its own: a run is stopped and continued, everything is paused and continued, a heartbeat
renews a lease, one that has run out stays lost, two people confirm the same recovery, and a late report arrives. Two runs in the
course and one in another are played meanwhile; each opens the page of its own activity. Both tests run in the CI on MariaDB and
PostgreSQL.

**What this does not explain:** exactly this error was produced in the lab. That it is behind the HTTP 500 on CLARA is not shown.
Moodle answers it with 404, and CLARA has logs of its own that are not available here. The two stay apart.

"Invalid course module ID" ends an execution, not the sitting: person, engine attempt and answers stay and the sitting goes on.
Only an activity that is proven to be gone, or to belong to something else, is a final failure.

## 2 Capacity shares (`work_budget`)

| Work | Needs | Bound | Does not need |
|---|---|---|---|
| Setup of a run | a cron process, database writes, the course | `setup` | a worker |
| Mass work: planning, aggregation, snapshots, export | a cron process, database reads and writes | `bulk` | a worker |
| A sitting | a worker slot with its browser, web requests | `worker_capacity`, `worker_registry` | a cron process |
| Closing, cleaning up, control (stop, collect, delete) | a cron process | none: this is what the reserve is for | |

All shares together are one fewer than `task_adhoc_concurrency_limit` (default 3, so 2 shares). With a single process there is one
share and no reserve; the packets then keep control from waiting long. The setting "Runs set up at the same time" (`setup_slots`,
0 = automatic, at most 2) cannot use up the reserve.

| Figure | Threshold | Effect | Why |
|---|---|---|---|
| Load guard of the workers | active | 1 share | The server reports overload; a setup adds to it. |
| Database connections | 85 % of `max_connections` | 0 shares | The rest belongs to people and workers. |

Work without a share does not fail. It waits, is asked again after 15 to 180 s at scattered times, and is woken at once when a
share is given back. Whoever waits longest comes first. A share belongs to the database connection of its process: when that dies
the share is taken back, and not before, however long the work takes. The same holds for "Set up now" on the page.

While the course is in use a setup is tried again up to 60 times, 20 to 120 s apart, without counting as a failure.

The load probe `cli/capacity_probe.php` measures the same work without and with shares and exits with 1 when one of the limits set
beforehand is broken.

## 3 Packets (`mass_chain`)

One row in `local_catquizlab_chain` per object, phase and generation holds the cursor, how much is done and of how much. A task
does one packet. The change of the data and the cursor are one commit; then the next task is queued. If the process dies between
the two, the tick closes the gap. A packet that fails is tried again from the same place after 30, 60, 120 … seconds and is
never skipped; after six failures the chain stands still, with the reason, until somebody has it go on.

### All mass work

| Work | Form | Bound per packet |
|---|---|---|
| Create a sweep | indivisible: one transaction, one row per run | the design's number of runs |
| Start drafts | chain `start_drafts` | 25 runs |
| Create scales and questions | indivisible: the engine checks the pool as a whole; confirmed, not repeated | one run, a new task after 90 s |
| Draw the people | indivisible: one sequence of random numbers | one run |
| Accounts and enrolments | packets of the setup | 200 people |
| Plan the sittings | indivisible: one SQL statement | one run |
| Queue failed sittings again | chain `requeue_failed` | 500 sittings |
| Queue incomplete sittings again | chain `requeue_incomplete` | 500 sittings; 2,500 per confirmation at most |
| Release held runs | chain `release_held_runs` | 10 runs |
| The sittings of a released run | chain `release_failed` | 500 sittings |
| Resume stopped sittings | chain `resume_cancelled` | 500 sittings |
| Close waiting sittings after a stop | chain `close_queued` | 500 sittings; the stop is in force at once |
| Collect | chain `collect_run` | 50 sittings |
| Aggregate a run | indivisible: distributions need every sitting; one commit | one run |
| Snapshots | packets by time | after 60 s from the next run on |
| Export, research package | indivisible: one file, written row by row, visible only when complete | one run or experiment |
| Fill in trace digests and engine measures | packets with a cursor, as before | a fixed number per task |
| Look for missing traces | bounded per tick, as before | a fixed number per tick |
| Delete an experiment | packets | one run or 200 accounts |
| Reset a run | indivisible: the engine's objects of a run belong together; the run is stopped before | one run |
| Measure again | chain `remeasure` | 25 sittings |
| Delete log entries | chain `logcleanup` | 20,000 rows or 5 s |
| Stop everything | one commit per sitting being played | as many as there are workers; the stop is in force at once |
| Information and deletion under the GDPR | indivisible: one account, one commit | one account, 500 simulated people per statement |
| Keep snapshots in order | by time | 300 s per run of the task, one experiment after the other |
| Compute a run that was handed over (central installation, off by default) | indivisible: one package, one commit | one run |

Pages take on one packet at most, the rest is background work. No packet reads all there is: each begins behind the cursor and
reads at most as many records as it works on. `test_docs_contract.py` checks that every chain stands in this table and in the German
one.

### Measured

`tests/mass_reference_test.php` takes the same experiment through twice. The second time its process is killed three times: while
accounts are made, while sittings are put back, and while they are collected. People, answers, figures and export are the same
afterwards. Every run of the CI writes the checksums and the largest effort of each work to its log ("Mass work (#219)"), on both
databases.

With 1,000 people in packets of 200 (test machine, 02.01.2027; memory above what was in use before):

| Work | PostgreSQL | MariaDB | Queries | Memory |
|---|---|---|---|---|
| Create the sweep | 13 ms | 10 ms | 20 | 1 MB |
| Setup, largest packet | 2.9 s | 2.2 s | 7,227 | 9 MB |
| Preview of the incomplete sittings | 14 ms | 11 ms | 14 | 1 MB |
| Put back, largest packet | 19 ms | 34 ms | 26 | below 1 MB |
| Collect, largest packet (200 sittings, not 50) | 5.9 s | 2.0 s | 12,210 | 2 MB |
| Aggregate, whole run | 0.6 s | 0.4 s | 4,148 | 7 MB |
| Read figures and export, whole run | 2.7 s | 2.1 s | 13,100 | 32 MB |

### A confirmed selection (`incomplete_recovery`, #221)

"Put all incomplete sittings back" changes only the sittings that the preview showed.

1. The preview reads 2,500 sittings at most, 500 at a time, and makes a fingerprint of each sitting's state, execution, lease and
   account. What is beyond that is counted and named for the next confirmation.
2. The confirmation reads again under a lock of the run: first what is confirmed already, then the sittings. So no choice counts a
   second time that has been carried out meanwhile. Only when the fingerprint is the same is each sitting written down in
   `local_catquizlab_recovery`. Otherwise nothing changes and the preview is shown again. The same confirmation a second time
   changes nothing.
3. Each packet reads every sitting once more under lock. One that has changed stays as it is, and its row says why. Change, history
   and row are one commit.

A lease that has run out does not prove that its worker has ended. Such a sitting is taken back only when its process is known to
have ended. The preview names the others; the automatic recovery takes care of them.

What fits into one packet is done at once, as before. A page takes on one packet at most; the rest runs in the background.
