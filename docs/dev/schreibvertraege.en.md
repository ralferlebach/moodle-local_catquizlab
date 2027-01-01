# Writes to Moodle's and the CAT engine's tables (#209)

[Deutsch](schreibvertraege.md)

The plugin uses Moodle's functions wherever there is a suitable one: creating and deleting accounts, enrolments, roles, courses, sections, activities, questions, web services, sessions, files. This document names **every** case in which it writes directly to a table of somebody else instead, and why.

The list is binding: `tests/foreign_writes_test.php` reads the code and fails when a place is added or goes away.

## Moodle's tables

| Table | Where | What | Why no Moodle function | Cache, event, transaction |
|---|---|---|---|---|
| `user` | `simulated_account::open`, `::close` | password and suspension of **simulated** accounts, recognised by `@catlab.invalid` | `user_update_user()` checks and writes all fields and triggers an event per call; here it happens twice per sitting, hundreds of thousands of times | conditional UPDATE against concurrent processes; sessions are ended by Moodle's session manager; no event, because no person is concerned |
| `user` | `db/uninstall.php`, `db/upgrade.php` | suspend all simulated accounts | tens of thousands at once | one UPDATE; sessions through the session manager |
| `external_tokens` | `db/upgrade.php` | replace the plugin's own service key | there is no function to renew one in place | transaction together with the plugin's own setting |
| `question_categories` | `experiment_container::question_category`, `core_compat::top_question_category` | a category per experiment under the course's top category | Moodle's class for it is a form class that differs between 4.5 and 5.x and redirects | top category up to Moodle 4.5 through `question_get_top_category()`; from 5.0 that function serves activities only, there `core_compat::top_question_category()` finds or makes it; no cache |
| `question_bank_entries` | `materialiser::set_idnumber`, `::flush_idnumbers` | ID number of a question the plugin created | `save_question()` would create a second version of the question for it | checked for uniqueness per question before |
| `question_usages` | `purger::delete_engine_objects` | empty usages of the plugin's own attempts | Moodle's delete function leaves them behind on MySQL and MariaDB (inner join) | only ones that are provably its own and empty |
| `adaptivequiz_attempt` | `engine_dryrun::first_question` | trial attempt to check the first question | the activity creates attempts only within a browser session | transaction, always rolled back |
| `task_adhoc` | `runs.php`, `purger`, `work_budget::wake` | retry one of its own tasks now, remove its tasks of a deleted run, bring forward one of its own waiting tasks once a share of the capacity is free | Moodle offers no function for it | `component = local_catquizlab` only; Moodle reads the table without a cache |
| `task_scheduled` | `db/upgrade.php` | schedule of one of its own tasks in an old upgrade step | usual in upgrades | – |
| `config_plugins` | `global_control` | its own setting `globalcontrol` under a row lock | `set_config()` cannot compare and set; two operators at once would overwrite each other | Moodle's configuration cache is dropped afterwards |
| `logstore_standard_log`, `grade_grades_history`, `task_log` | `log_cleanup` | delete the entries **of the simulation** before a chosen moment, only on request and after a preview | Moodle's own clean-up tasks only delete everything older, not that of a simulation | in packets with a transaction each; entries of real people stay ([Deleting log entries](log-loeschen.en.md)) |
| `files` | `provider::forget_one` | remove an account from its own files (data request) | `stored_file` cannot | its own component only |

## The engine's tables (`local_catquiz`)

The engine offers no public interface for scales, contexts, item and person parameters that works without a file upload or a form. The plugin writes the rows that the engine's own import writes.

| Table | Where | What |
|---|---|---|
| `local_catquiz_catcontext`, `_catscales` | `scale_provisioner` | one context and one scale tree per run |
| `local_catquiz_items`, `_itemparams` | `cat_item_provisioner` | assignment and parameters of the generated items |
| `local_catquiz_personparams` | `user_provisioner` | starting ability of a simulated person; removed after the measurement |
| all five | `purger`, `scale_inventory`, `user_provisioner` | deletion, only by the stored ids of the run |

**Rules for these writes**

- **Ownership:** only what the plugin itself created is written and deleted, and only what the tables `scalemap`, `item` and `person` of a run point to. `engine_footprint` counts before and after a complete deletion.
- **Contract:** writes are made against the fixed versions in `.github/engine-pins*.env`. Before a run, `engine_policy` and `cat_readiness` check whether the engine can read what was written.
- **The engine's caches:** scales and contexts are new when they are written; there is no older state. The engine reads person parameters from the database for each attempt.
- **Untouched:** computation, estimation, priors, stopping rules. The plugin changes no code and no setting of the engine.
- **Fallback:** if the engine changes its schema, setting up a run stops with a message. Existing results stay readable because traces are kept in the plugin's own tables.

## What #209 changed

Moved to Moodle's functions, with cache and event: showing a course (`course_change_visibility()`), creating and naming a section (`course_create_section()`, `course_update_section()`), enabling the service and authorising the account (`webservice`), changing the technical account (`user_update_user()`), deleting keys (`webservice::delete_user_ws_tokens()`). Question categories always lie under the top category; before, a second top category could come into being in a course without questions.
