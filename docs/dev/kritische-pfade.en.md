# Critical paths and their tests (#205)

[Deutsch](kritische-pfade.md)

Line coverage does not say whether a decision is tested both ways. This table does, for the decisions that rights, data or
running experiments depend on. Both outcomes have a test. Tests without a note are in `tests/`; "site" means `tools/coverage/`
([testabdeckung.en.md](testabdeckung.en.md)).

| Decision | Allowed | Refused, or the error case |
|---|---|---|
| Who may carry out an action? | site: every page and action with the right it needs | site: every action with every lesser right, without a login, without the session key, as a link; nothing has changed afterwards |
| Who may set the site up? | `site_authority_test`: the administrator, on record | `site_authority_test`: an operator changes nothing |
| Who may call a web service? | `external_test`, `hub_test`, the real worker | `service_contract_test`: every service without the right |
| Which files answer over the web? | site: all pages | `web_reach_test`, site: every other file does nothing |
| Where may the service key go? | `site_authority_test`: its own address | `site_authority_test`: a foreign address, a redirect; worker: `login.test.js` |
| Is a simulated account open? | `simulated_account_test`: while its sitting is played | `simulated_account_test`: closed afterwards, after an abort, an upgrade and the uninstallation |
| May this be deleted? | `purger_test`, site: with the name typed in | `purger_test`: without the right, while played, with a wrong name |
| Pause, stop, resume | `global_control_test`, `experiment_resume_test`, site: a whole life | `global_control_test`: no new work, refused interventions; `fence_race_test`: at the same time |
| Who gets a sitting? | `external_test`, worker end-to-end | `claim_order_test`, `worker_admission_test`: too early, wrong order, an old generation |
| Does a result count? | `host_reconciliation_test`, `golden_pairs_test` | `host_reconciliation_test`: a crash at every point, double and late reports |
| Is a stored result still right? | `result_snapshots_test` | `result_snapshots_test`: every change ends it, also during its building |
| Does the central installation take a run? | `hub_test`: whole, the same figures | `hub_test`: not offered, wrong role, damaged, contradictory, interrupted |
| Data requests under the GDPR | `privacy/provider_test` | the same: other people's data stay as they are |
| May a repair be carried out? | `repair_plan_test`, `actions_matrix.spec.js`: the form of the preview | `repair_plan_test`: a state that is out of date; `actions_matrix.spec.js`: each of the 74 actions without a key, as a link, without the confirmation and without the right; nothing is changed afterwards |
| May one sitting be stopped? | `sitting_control_test`: waiting and being played, put back afterwards | `sitting_control_test`: over already, another execution meanwhile, a late report |
| May all incomplete sittings be put back? | `incomplete_recovery_test`, `incomplete_recovery_race_test` | `incomplete_recovery_race_test`: a crash at every point, a late report, a second confirmation while the first is carried out |
| May a course be changed while it is played in? | `course_gate_test`: every sitting goes on afterwards | `course_gate_test`, `course_race_test`: before and after the commit, rolled back; two runs in one course; stop, continue, a renewed and a lost lease, a late report |
| May something be measured again? | `remeasure_test`, real worker | `remeasure_test`: each obstacle by itself; `remeasure_race_test`: four confirmations at once, a crash, a stop in between |
| May the course be changed now? | `course_gate_test`: when no sitting opens a page; then they go on | `course_gate_test`: a sitting does not hold, then nothing changes; a crashed change is undone; a late holder changes nothing |
| How much background work at once? | `work_budget_test`: up to the limit | `work_budget_test`: no work beyond it, shares of crashed processes become free |
| Does work in packets go on? | `mass_chain_test`, `setup_packets_test`: each piece exactly once | `mass_chain_test`: a crash within a packet, a stop, a chain that was replaced |
| Which log entries are deleted? | `log_cleanup_test`: only those of the simulation, before the moment | `log_cleanup_test`: real people, later entries and other components stay |
| Deletion while a worker reports | `privacy_race_test`: the report first, then the deletion | `privacy_race_test`: the late report brings nothing back |
| Installation, upgrade, uninstallation | site and `tools/artifact_drill.sh` on PostgreSQL and MariaDB | `simulated_account_test`, `runtime_installer_test`: errors on the way |

**Branches as a figure:** only Node measures branches; the worker's figure is in the CI's report. PHP's driver pcov knows none.
For PHP, this table is the evidence, not a percentage.
