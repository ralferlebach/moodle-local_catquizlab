# Levels, actions and diagnosis

The page "Execution & progress" shows four levels: all experiments, one experiment, one of its runs, one test sitting. Each level has its own line with its own actions. An action never reaches further than the line it stands in, and its label names what it reaches.

## The levels

| Level | Address | First button, by state | Holding | Diagnosis and log |
|---|---|---|---|---|
| All experiments | `runs.php` | Continue the queue, when it is paused or stopped | Pause, Stop all … | whole installation |
| Experiment | `runs.php?experimentid=…` | Start, Continue, Resume or Results | Stop experiment … | this experiment |
| Run | `runs.php?runid=…` | Start, end the pause, resume or Results | Pause, Cancel run … (separately) | this run |
| Sitting | `runs.php?runid=…&attemptid=…` | – | Stop sitting … | this sitting: history, answers, artefacts |

- The dark system bar always concerns the whole installation. A chosen experiment, run or filter does not change that.
- **"Continue" in the system bar only releases the queue.** It starts no planned experiments. Several experiments are started together only by choosing them under "Plan".
- Behind "More" are the actions that are needed rarely. The way back stands above each level. Filter, page, opened parts, focus and scroll position are kept.
- What cannot be done now is not offered. Where somebody looks for it, the reason is said.

## At work now (#220)

Directly below the selection stands what is at work: the chosen experiment first, then the rest of the installation, twelve lines at most. The others are counted.

| Entry | Meaning |
|---|---|
| State | Accepted, Setup, Running, Evaluating, Waiting, Paused, Stopping, No sign, Error, Finished |
| Amount | "… of …" with its unit. Where the total is not known, only what is done is shown, without a percentage. |
| Sittings | regular, technical diagnoses, failed for good, held, stopped, incomplete: each figure by itself |
| Last sign | The time of the last confirmed work. After 5 minutes without one it says that there is no sign. |
| Reason and next | what is waited for, and who looks next |
| Expected end | only with a sound basis, otherwise the reason why there is none |

It uses the poll the page has already. What has not changed is not sent again. Answers to an earlier selection are dropped. When the connection fails, the last state stays with its time until the updates are resumed. Whoever may not see the experiment gets no data.

Measured on 31 December 2026 on a machine with 4 cores, one answer to the poll of the progress page:

| Runs | Case | Reads PostgreSQL / MariaDB | Time in ms | Answer in bytes |
|---|---|---|---|---|
| 1 | cold | 168 / 137 | 334 / 377 | 9,638 |
| 1 | state known | 21 / 21 | 10 / 8 | 1,285 |
| 100 | cold | 140 / 112 | 351 / 236 | 339,910 |
| 100 | state known | 21 / 21 | 15 / 12 | 10,656 |
| 100 | the overview alone | 11 / 11 | 13 / 8 | – |

The number of reads does not grow with the number of runs.

## Diagnosis and repair

`diagnosis.php` reads and never changes anything. For each possible repair it names whom it concerns, the cause, what happens, what stays and what is left out. Only the button below that carries it out.

The button sends the state it was shown for. If the state has changed since, nothing is carried out; the page shows the preview again. A link or bookmark to an earlier repair address opens the same preview.

## Stopping one sitting

"Stop sitting …" stops only the chosen sitting and keeps its answers, history and place. A sitting that is waiting is stopped at once. One that is being played is told so and stops at its next question. Nobody hands it out again until it is put back with "Put this sitting back". Other sittings of the run go on.

## All actions

An action without a line in this list fails the test. For each of them [`actions_matrix.spec.js`](../../tests/playwright/actions_matrix.spec.js) tries the wrong way: without a session key, with a wrong one, by a link, without the confirmation, and as somebody without the right, also with the very form that would be carried out. After each attempt the plugin's tables, tasks and settings are compared with before. The last column says what the right way changed, or the test that plays it.

| Action | Reaches | Place | Carried out | Right | Right way, tested |
|---|---|---|---|---|---|
| `runs.php` · `globalresume` | whole installation | direct | preview first | `operateglobal` | runs.php: globalop, task_adhoc, settings |
| `runs.php` · `globalpause` | whole installation | direct | at once | `operateglobal` | runs.php: globalop, settings |
| `runs.php` · `globalstop` | whole installation | direct | preview first | `operateglobal` | runs.php: attempt, attemptlog, globalop, task_adhoc, settings |
| `operations.php` · `killpipeline` | whole installation | Operation & settings, or Preparation | preview first | `operateglobal` | runs.php: globalop, task_adhoc, settings |
| `runs.php` · `resetallheld` | whole installation | Diagnosis & repair | preview first | `execute` | diagnosis.php: chain, runlog, task_adhoc |
| `runs.php` · `goonchain` (new) | whole installation | Operation & settings, or Preparation | at once | `execute` | `live_overview_test.php` |
| `operations.php` · `wizard` | whole installation | Operation & settings, or Preparation | at once | `execute` | `playwright/experiment.spec.js` |
| `operations.php` · `wizardstart` | whole installation | Operation & settings, or Preparation | at once | `execute` | `playwright/experiment.spec.js` |
| `operations.php` · `setupruntime` | whole installation | Operation & settings, or Preparation | at once | `execute` | `runtime_installer_test.php` |
| `operations.php` · `setupaccess` | whole installation | Operation & settings, or Preparation | at once | `execute` | answer only |
| `operations.php` · `installbrowser` | whole installation | Operation & settings, or Preparation | at once | `execute` | `runtime_installer_test.php` |
| `operations.php` · `setphpcli` | whole installation | Operation & settings, or Preparation | at once | `config` | answer only |
| `operations.php` · `selftest` | whole installation | Operation & settings, or Preparation | at once | `execute` | `selftest_probe_test.php` |
| `operations.php` · `dbrefresh` (new) | whole installation | Operation & settings, or Preparation | only reads | `execute` | answer only |
| `operations.php` · `startworkers` | whole installation | Operation & settings, or Preparation | at once | `execute` | `worker_start_feedback_test.php` |
| `operations.php` · `reap` | whole installation | Diagnosis & repair | preview first | `execute` | `repair_plan_test.php` |
| `operations.php` · `releaseorphans` | whole installation | Diagnosis & repair | preview first | `execute` | `repair_plan_test.php` |
| `operations.php` · `releaseguard` | whole installation | Operation & settings, or Preparation | at once | `config` | `loadguard_release_test.php` |
| `operations.php` · `killtasks` | whole installation | Operation & settings, or Preparation | at once | `operateglobal` | runs.php: answer only |
| `operations.php` · `killworkers` | whole installation | Operation & settings, or Preparation | at once | `operateglobal` | worker |
| `operations.php` · `purgeempty` | whole installation | nowhere, refused | at once | `execute` | refused to everybody |
| `operations.php` · `exportdebug` | whole installation | Operation & settings, or Preparation | only reads | `debug` | a file, nothing changed |
| `operations.php` · `cleardebug` | whole installation | Operation & settings, or Preparation | at once | `debug` | answer only |
| `tasks.php` · `runscheduled` | whole installation | Operation & settings, or Preparation | at once | `execute` | runs.php: runlog, execqueue, task_adhoc, settings |
| `runs.php` · `requeuetask` | whole installation | Operation & settings, or Preparation | at once | `execute` | answer only |
| `experiment.php` · `createsweep` | experiment | Plan | at once | `execute` | experiment.php?id=…: experiment, run |
| `experiment.php` · `createsweepandstart` | experiment | Plan | at once | `execute` | experiment.php?id=…: experiment, run, runlog, task_adhoc |
| `experiment.php` · `startdrafts` | experiment | Plan | at once | `execute` | experiment, run, runlog, task_adhoc |
| `runs.php` · `prepareexperiment` | experiment | “More” | at once | `execute` | `playwright/experiment.spec.js` |
| `runs.php` · `startruns` | experiment | “More” | at once | `execute` | runs.php?experimentid=…: experiment, run, runlog, task_adhoc |
| `runs.php` · `startexperiment` | experiment | first button of its line | at once | `execute` | runs.php?experimentid=…: execqueue |
| `runs.php` · `stopexperiment` | experiment | direct | preview first | `execute` | runs.php?experimentid=…: experiment, run, attempt, runlog, execqueue, attemptlog |
| `runs.php` · `resumeexperiment` | experiment | first button of its line | preview first | `execute` | `playwright/experiments_resume.spec.js` |
| `runs.php` · `continueexperiment` | experiment | first button of its line | preview first | `execute` | `playwright/experiments_continue.spec.js` |
| `runs.php` · `restartstopped` | experiment | “More” | preview first | `execute` | `playwright/experiments_resume.spec.js` |
| `experiment.php` · `duplicate` | experiment | Plan | at once | `edit` | index.php?tab=experiments&q=: experiment |
| `experiment.php` · `export` | experiment | Plan | only reads | `export` | a file, nothing changed |
| `experiment.php` · `archive` | experiment | Plan | at once | `edit` | index.php?tab=experiments&q=: experiment |
| `experiment.php` · `delete` | experiment | Plan | preview first | `purge` | `behat/experiment_workflow.feature` |
| `import.php` · `storearchive` | experiment | Plan | preview first | `edit` | `behat/import_batch.feature` |
| `presets.php` · `extract` | experiment | Plan | at once | `edit` | preset |
| `presets.php` · `delete` | experiment | Plan | at once | `edit` | `preset_library_test.php` |
| `runs.php` · `provision` | run | first button of its line | at once | `execute` | `experiment_continue_test.php` |
| `runs.php` · `recheck` | run | first button of its line | at once | `execute` | `experiment_continue_test.php` |
| `runs.php` · `start` | run | first button of its line | at once | `execute` | runs.php?runid=…: experiment, run, runlog, task_adhoc |
| `operations.php` · `pauserun` | run | direct | at once | `execute` | runs.php?runid=…: run, runlog |
| `operations.php` · `resumerun` | run | first button of its line | at once | `execute` | runs.php?runid=…: run, runlog |
| `runs.php` · `resumerun` | run | first button of its line | preview first | `execute` | `experiment_resume_test.php` |
| `runs.php` · `cancel` | run | direct | preview first | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `resetcircuit` | run | Diagnosis & repair | preview first | `execute` | `run_recovery_test.php` |
| `runs.php` · `repairaccess` | run | Diagnosis & repair | preview first | `execute` | `access_readiness_test.php` |
| `runs.php` · `cleanscales` | run | Diagnosis & repair | preview first | `purge` | `scale_inventory_test.php` |
| `runs.php` · `requeuefailed` | run | Diagnosis & repair | preview first | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `requeueincomplete` | run | Diagnosis & repair | preview first | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `reset` | run | “More” | preview first | `execute` | diagnosis.php: experiment, run, person, attempt, runlog, attemptlog |
| `runs.php` · `resetrerun` | run | “More” | preview first | `execute` | runs.php?runid=…: run, person, attempt, runlog, attemptlog, task_adhoc |
| `runs.php` · `reproduce` | run | “More” | at once | `execute` | runs.php?runid=…: run |
| `runs.php` · `delete` | run | “More” | preview first | `purge` | runs.php?runid=…: run, attempt, runlog, attemptlog, task_adhoc |
| `runs.php` · `deletedeep` | run | “More” | preview first | `purge` | runs.php?runid=…: run, attempt, runlog, attemptlog |
| `runs.php` · `queueexport` | run | “More” | at once | `export` | runs.php?runid=…: task_adhoc |
| `runs.php` · `artefactzip` | run | “More” | only reads | `debug` | `playwright/downloads.spec.js` |
| `runs.php` · `requeueattempt` | sitting | Diagnosis & repair | preview first | `execute` | diagnosis.php: attempt, attemptlog, task_adhoc |
| `runs.php` · `restartattempt` | sitting | Diagnosis & repair | preview first | `execute` | `playwright/restart_changed.spec.js` |
| `runs.php` · `stopattempt` (new) | sitting | Diagnosis & repair | preview first | `execute` | diagnosis.php: attempt, attemptlog |
| `results.php` · `package` | results | Results | only reads | `view` | a file, nothing changed |
| `results.php` · `researchpackage` | results | Results | only reads | `export` | a file, nothing changed |
| `results.php` · `researchpackagelater` | results | Results | at once | `export` | task_adhoc |
| `results.php` · `csv` | results | Results | only reads | `export` | a file, nothing changed |
| `results.php` · `json` | results | Results | only reads | `export` | a file, nothing changed |
| `results.php` · `meta` | results | Results | only reads | `export` | a file, nothing changed |
| `compare.php` · `export` | results | Results | only reads | `export` | a file, nothing changed |
| `classicref.php` · `assign` | results | Results | at once | `edit` | `classic_reference_test.php` |
| `classicref.php` · `revoke` | results | Results | at once | `edit` | `classic_reference_test.php` |
| `classicref.php` · `export` | results | Results | only reads | `export` | a file, nothing changed |

## Before and after the rebuild

Both versions were read from the same copy of a database, with an administrator, somebody who may look and somebody who may run: 32 pages each before, all controls with target and form values. Compared afterwards:

- Every action of before is reachable at the same object: directly, behind "More", in the diagnosis or under "Operation & settings".
- "Put all incomplete sittings back" (earlier "Try every incomplete test sitting of this run again") is offered only where there are such sittings. Before, the button was there without any effect.
- "Clear the errors and continue" is not offered for a run whose setup was never finished. The diagnosis says so and leads to "Continue experiment", which sets it up first.
- "Read again" of the database findings is a button instead of a link, because it measures.
- Somebody who may only look no longer sees buttons that would be refused.
- No role has gained a right. `purgeempty` stays refused.
