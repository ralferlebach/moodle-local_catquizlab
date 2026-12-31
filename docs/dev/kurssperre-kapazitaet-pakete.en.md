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
course holds or has ended. If one does not within 45 s, nothing is changed and the setup is tried again later.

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

What fits into one packet is done at once, as before. A page takes on one packet at most; the rest runs in the background.
