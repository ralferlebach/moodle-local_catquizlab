# Trust boundaries: who may do what, and what leaves the site (#204, #205, #222, #223)

[Deutsch](vertrauensgrenzen.md)

## Rights

All rights apply to the whole site. The manager role has them from the start, except the two for services.

| Right `local/catquizlab:…` | Allows |
|---|---|
| `view` | reading the pages |
| `edit` | creating and changing designs |
| `execute` | starting, stopping, cancelling and repeating runs; some operating values |
| `export` | downloading data, the reproducibility package included |
| `purge` | deleting experiments and runs, with the name typed in |
| `operateglobal` | pausing, stopping and resuming all execution at once |
| `debug` | reading the record of what operators did |
| `manage` | seeing the suite in the navigation |
| `worker`, `hubtransfer` | only for the accounts of the web services; no role has them by itself |

**Only site administrators** (`moodle/site:config`) decide which programs the server starts and to which address the service key
goes: the paths to Node and PHP, the worker's address, setting up the access and the runtime. Others see these values without a
field for them.

Whatever changes something is accepted as a POST with the session key only. A link changes nothing.

## The worker's service key

- It belongs to the account `catquizlab_worker`, which may use the service `local_catquizlab_worker` only.
- It goes to the site itself, to the same machine, or to an address named in `config.php`:

  ```php
  $CFG->local_catquizlab_worker_origins = ['http://moodle-web:8080'];
  ```

- Redirects are not followed, neither by Moodle nor by the worker. The worker signs in at no other address.
- It is sent only when the other side's certificate is valid and issued by a known authority (`http_client`; Moodle's `\curl` does
  not check that by itself). An authority of your own goes into `moodleorgca.crt` in the data directory, `curl.cainfo` in `php.ini`
  or the system's list. The same holds for the key of the hub.
- The key is on no page, in no log and on no command line.

## What a worker's call reaches (#222)

The account and its key say only that the caller is a worker. Which sitting it may read or change is said by the call: worker id,
execution (the `executionid` of its claim) and the generation of the running process. `lease_fence::caller()` checks all three
against the database, and the sitting's status and the end of the lease with them. A call that lacks one of them or names another is refused.

| Service `local_catquizlab_…` | Bound to | A call of somebody else, or after the lease |
|---|---|---|
| `job_claim` | worker id and generation; whether the process is admitted stands in the registry | no job |
| `worker_heartbeat` | worker id and generation; renews the lease of its own execution only | `known: false` or `leaselost` |
| `sitting_state` | worker id, execution, generation, a valid lease | `not-lease-holder`, the same for sittings that exist and that do not |
| `sitting_bind` | the same, checked under the sitting's lock | nothing is bound |
| `oracle_answer` | the same, and the run, the engine attempt and the question | no answer |
| `diagnose_attempt` | the same, before and after the replay | `not-lease-holder`, nothing is replayed |
| `job_complete` | the same, checked under the sitting's lock | not applied |

- **Diagnosis:** the question selection is replayed at most once per execution, one at a time on the whole site, and rolled back. The
  worker learns a reason as a code and the class of the error. Message, file, line and trace stay in the history on the server. PHP
  code of the plugin calls `engine_dryrun` itself and is not affected.
- **Reports:** the message is limited to 4000 characters, the diagnosis to 60 000 bytes and to the fields a worker knows.
  Each field has its form (`worker_report`): what has another one is left out, when it is stored and when an older row is read. That holds
  inside what the browser saw as well: `browser.statuses` is a list of answers (`status`, `url`, `at`), `browser.submits` holds counts
  by name and the last submissions. What only
  the server finds out cannot be set by a worker. A late report is noted once per execution and reason, a report on somebody else's
  sitting not at all.

## Simulated people

- They are Moodle accounts whose address ends in `@catlab.invalid`. The plugin changes no other accounts.
- Outside a sitting they are suspended. Each execution gets a new random password; afterwards the account is suspended again and
  its sessions end.
- They can do nothing beyond what the courses they are enrolled in allow.

## What leaves the site

| Where to | What | Requires |
|---|---|---|
| npm registry and browser download | nothing about the site; pinned packages with checksums are fetched | setup or an upgrade of the plugin |
| Central installation (hub) | a finished run, see the [hub contract](hub-vertrag.en.md) | `cli/hub_transfer.php --submit`, by hand; switched off by default |
| Downloads | CSV, JSON, research package | the right `export` |

## Names and texts from files

An imported design can hold any text. It is stored as it is; every page puts it out as text. `html_writer::select()` does not
escape its entries, so the pages use `output\menu::select()`. The static analysis refuses whatever goes around either
(`moodle-select-unescaped-labels`, `moodle-curl-unverified-tls`).

## Files beside the pages

Moodle is served as a whole directory. Every PHP file that is not a page stops at once when asked over the web, or only declares
classes and functions (`tests/web_reach_test.php`). Tests and development tools are not in the archive
(`tools/release_archive.py`).

## A browser without a sandbox

The worker starts Chrome with `--no-sandbox`, because a web server's account usually may not create the namespaces it needs. The
browser opens the site itself only. Details and the remaining risk: [worker-runtime.md](worker-runtime.md).

## Checks

`tests/service_contract_test.php` (every web service refuses without the right), `tests/worker_lease_scope_test.php` (every service
of the worker through its real registration, called by its own and by another process), `tests/worker_report_test.php`, `tests/http_client_test.php`,
`tests/menu_test.php`, `tests/site_authority_test.php`,
`tests/simulated_account_test.php`, `tools/coverage/http_parts.py` (`refused`: every action of every page without the right,
without the key and as a link changes no row of the database; `elsewhere`: every other file over the web).
