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
| Does the central installation take a run? | `hub_test`: whole, the same figures | `hub_test`: wrong role, damaged, contradictory, interrupted |
| Data requests under the GDPR | `privacy/provider_test` | the same: other people's data stay as they are |
| Installation, upgrade, uninstallation | site and `tools/artifact_drill.sh` on PostgreSQL and MariaDB | `simulated_account_test`, `runtime_installer_test`: errors on the way |

**Branches as a figure:** only Node measures branches; the worker's figure is in the CI's report. PHP's driver pcov knows none.
For PHP, this table is the evidence, not a percentage.
