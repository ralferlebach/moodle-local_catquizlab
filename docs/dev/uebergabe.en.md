# Hand-over: the pushed tree is the checked export (#210)

[Deutsch](uebergabe.md)

A delivery is a full export of every versioned file, as a ZIP. It is copied over an existing checkout. Copying deletes nothing, and
on the way through a ZIP the right to execute can get lost. On 29.12.2026 four deleted files stayed behind that way, and three
scripts lost that right. The local check was green, the pushed tree was another one.

## What the hand-over records

`.github/handover.json` is made at the freeze and is part of the delivery. It holds:

| Entry | Meaning |
|---|---|
| `files` | every versioned file with its mode and its git blob id |
| `content` | a SHA-256 over all these lines, so that a list changed by hand is noticed |
| `version` | `$plugin->version` |
| `base` | the commit the work started from |
| `deleted`, `modes` | what was deleted since `base`, which modes changed |
| `executable` | every file with the right to execute |

The list itself is the only file that is not in it.

## Putting a delivery in place

1. Start from the commit named as `base`.
2. Copy the export over it and run `git add -A`.
3. `python3 .github/scripts/handover.py steps` prints the commands for deletions and modes. They can be run as they are:
   `python3 .github/scripts/handover.py steps | sh`
4. Commit and check: `python3 .github/scripts/handover.py check --history`

The commands are also in the message that comes with the delivery.

## What is checked

`handover.py check` compares both ways. Red are: missing, additional and changed files, a wrong mode, another version, a commit
other than the one expected (`--sha`), a base that is not among the ancestors (`--history`), and a list that is missing,
unreadable or changed. For each deviation the output names the command that puts it right. The script itself changes nothing.

| Where | What |
|---|---|
| Local gate (`tools/qs.sh`, row `handover`) | the frozen commit and the copy the checks run on |
| Moodle Plugin CI, every push to a development branch | the pushed commit, with its base |
| Release CI, every pull request to `main` and every push to `main` | the commit, without its base: after a squashed merge there is none |
| `check --zip=…` | the ZIP before it is delivered |

`test_handover.py` checks the opposite cases on a small repository of its own: every deviation is red, the same tree is green.

## A change without a delivery

Whoever changes something in the repository directly renews the list with it:

```
git commit …
python3 .github/scripts/handover.py write --base=$(git rev-parse HEAD~1)
git add .github/handover.json && git commit -m "Handover list"
```

This says explicitly that this tree is the intended one. Without this step the CI turns red.

## Not to be confused

The installable archive (`tools/release_archive.py`, #204) is something else: it holds only what belongs on a server and has a
manifest of its own.
