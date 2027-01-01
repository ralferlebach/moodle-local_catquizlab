# Trust boundaries: who may do what, and what leaves the site (#204, #205)

[Deutsch](vertrauensgrenzen.md)

## Rights

All rights apply to the whole site. The manager role has them from the start, except the two for services.

| Right `local/catquizlab:…` | Allows |
|---|---|
| `view` | reading the pages |
| `edit` | creating and changing designs |
| `execute` | starting, stopping, cancelling and repeating runs; some operating values |
| `export` | downloading data |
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
- The key is on no page, in no log and on no command line.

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

## Files beside the pages

Moodle is served as a whole directory. Every PHP file that is not a page stops at once when asked over the web, or only declares
classes and functions (`tests/web_reach_test.php`). Tests and development tools are not in the archive
(`tools/release_archive.py`).

## A browser without a sandbox

The worker starts Chrome with `--no-sandbox`, because a web server's account usually may not create the namespaces it needs. The
browser opens the site itself only. Details and the remaining risk: [worker-runtime.md](worker-runtime.md).

## Checks

`tests/service_contract_test.php` (every web service refuses without the right), `tests/site_authority_test.php`,
`tests/simulated_account_test.php`, `tools/coverage/http_parts.py` (`refused`: every action of every page without the right,
without the key and as a link changes no row of the database; `elsewhere`: every other file over the web).
