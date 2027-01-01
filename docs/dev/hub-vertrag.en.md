# Handing finished runs to a central installation (#203)

[Deutsch](hub-vertrag.md)

An installation that runs experiments (node) can hand a finished run to a central installation (hub). The hub computes every figure anew and names each difference. Both are off by default.

## Offer it or leave it off

The switch *Hand runs to a central installation* (`hub_offered`, site administration, Hub connection) decides for the whole installation. While it is off, accepting, asking, sending and computing all refuse, with the same reason. Role, address, key, web service, token and capability do not change that.

**After an upgrade** from a version before 2027010100 it is off, also on an installation that was a hub or had one before. The old settings stay and take effect again only when you switch it on. Runs already received are kept. `--list` and `--remove` go on working so that you can tidy up.

## Roles and rights

| | Node (default) | Hub |
|---|---|---|
| Switch `hub_offered` | on | on |
| Setting *Instance role* | `node` | `hub` |
| Takes runs | no, not even with a token and the capability | yes |
| Sends runs | only with `cli/hub_transfer.php --submit=RUNID` | no |
| Also needed | address (`https://` only, with a certificate this server trusts) and key of the hub | service `local_catquizlab_hub` enabled, account authorised, capability `local/catquizlab:hubtransfer` |

## Who sent it?

- **The source is the account of the call.** Create one account with its own token on the hub for each installation. Two installations sharing an account count as one source.
- Each account sees and repeats only its own runs. Equal cell names (`cellkey`) in two installations do not interfere.
- What a package says about its origin (name of the installation, version) is stored but not used as proof.
- The checksum (SHA-256) shows that nothing was lost. It does not prove who sent it.
- **Trust boundary:** the hub confirms that the figures follow from the data handed over. It cannot confirm that the measurement took place that way.

## What is handed over

Format `catquizlab-run`, version 2, at most 64 MiB. Hand larger runs on as a research package.

| Part | Content |
|---|---|
| Design | name, tier and configuration of the experiment, cell, replication |
| Seeds | master seed and seed of the run |
| Manifest | as stored: versions of the plugin and the engine, environment. Where sittings were [measured again](nachmessung.en.md), it names which, how often and how the measurement before ended |
| People | twin key and index, severity, stratum, true ability and profile |
| Sittings | status, runtime, the whole trace with the answers, byte for byte |
| Decisions | for each result: how it ended, whether it counts, estimated ability, standard error |
| Items | true and stored parameters, category, fingerprint |
| Scales | the tree with category and subscale |
| Figures | the node's, for comparison |

Accounts, ids of attempts in the engine and details of operators are **not** handed over.

**Why the decisions travel along:** whether a sitting counts is decided by the engine installation it took place on. The hub does not have that record. It therefore does not decide again but computes from these decisions.

**Not offered:** runs handed over do not appear on the hub's results pages and are not compared with the hub's own runs. The engine side of the run is missing there, and such a comparison would only look like one.

## What the hub refuses

- missing, unknown or wrongly typed fields, texts that are too long, wrong counts
- sittings without a person, decisions without a sitting, scales without their parent
- sittings that have not ended, and packages of another format version

The whole package is refused, always. The answer names the place, not the value.

## Repeat, conflict, interruption

| Case | Result |
|---|---|
| The same package again | the same answer, no second entry |
| Other content for the same run | refused, the existing entry stays unchanged |
| Interrupted while storing | nothing is left behind; send it again |
| Interrupted while computing | state *failed*, Moodle tries again; there are no figures until then |
| Replacing | `cli/hub_transfer.php --remove=ENTRY` on the hub, then send again |

Entry, package and computing task are created in one transaction. An entry is ready only together with its figures.

## Entries of older versions

Up to version 2026122500 the hub stored received runs as an experiment "Hub ingest". Existing ones stay as they are. No source is assigned to them afterwards because none was recorded.
