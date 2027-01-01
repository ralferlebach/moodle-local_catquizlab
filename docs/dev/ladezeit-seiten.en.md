# Loading time of the settings page: causes and fix

[Deutsch](ladezeit-seiten.md)

Found on 29 December 2026: the page with the number of workers (`index.php?tab=settings`) loaded very slowly on a site with many
experiments. Fixed with build 2026122900.

## Causes

| No. | What the page did | Where | Affects |
|---|---|---|---|
| 1 | It read the sittings of each experiment in the queue by itself, although one query serves them all. | `db_readiness::plan_for()` | settings, global stop, batch start |
| 2 | For each open sitting with an engine attempt it searched the whole table for a second one with the same attempt. The column `engineattemptid` had no index. | `db_readiness::plan()` | as 1, also the preview before a start and the progress view |
| 3 | While the worker's packages or browser were missing it asked two download hosts, up to 10 s each and several times a view. A mere view did not keep the answer. | `worker_runtime::reachable()` | every page of the plugin |
| 4 | Counting the queue grouped by the whole manifest of each run. | `attempt_scheduler::queue_breakdown()` | every page with the common header, the live poll |
| 5 | For the menu of every administration page Moodle built all settings of the plugin and checked the worker's access. | `settings.php` | all administration pages |

1 and 2 are the main cause. The cost grew with experiments × sittings, and with begun × all sittings. On PostgreSQL 1 weighed more, on
MariaDB 2. The form itself was never slow: the time went into the check below it, whether the database can carry the configured
workers.

## Fix

1. The plan of all experiments is read once (`reads()`) and then calculated per experiment (`plan_from()`). The count comes from the
   index over run and status alone.
2. Engine attempts bound twice are looked up in one query for just the attempts concerned. The upgrade adds the index
   `engineattemptid`.
3. Only the "Preparation" page asks the download hosts, at most 3 s each, and keeps the answer in the cache for 10 minutes. All other
   pages show the last answer or "Not checked yet". The setup action and the command line check as before.
4. Runs are counted first, the manifest is joined afterwards.
5. The settings are built only where Moodle shows, searches or saves them (`$ADMIN->fulltree`).

The results are unchanged: 80 comparisons of the old with the new calculation on random bindings (own, foreign, doubled and missing
engine attempts), 40 on each database, without a difference.

## Measurement

Whole page over HTTP, second to fourth view, test server:

| Case | before | after |
|---|---:|---:|
| Settings, PostgreSQL: 40 experiments in the queue, 135,400 sittings, 50 begun | 10.0–10.2 s | 0.42–0.45 s |
| Settings, MariaDB: 13 experiments, 67,630 sittings, 50 begun | 5.3–5.4 s | 0.42–0.44 s |
| Preparation, PostgreSQL | 0.88–0.95 s | 0.43–0.46 s |
| Preparation, MariaDB | 1.6–1.7 s | 0.52–0.59 s |

The browser is missing and the firewall does not answer; empty queue, second view:

| Page | before | after |
|---|---:|---:|
| Settings | 16.8 s | 0.37 s |
| Preparation | 41.5 s | 0.57 s (first view 2.7 s) |

With 200 instead of 50 sittings begun, the plan alone took 16–17 s before.

## What holds it

- `db_readiness_test::test_the_plan_of_the_line_is_read_once`: number of queries, same results, index present
- `request_readonly_test::test_only_the_preparation_page_asks_the_network` and
  `test_an_unknown_answer_is_not_a_failure_of_the_network`
- `capacity_settings_callback_test::test_the_settings_are_built_only_where_they_are_shown`
