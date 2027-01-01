#!/usr/bin/env python3
"""The checkpoint of a long run between its segments (#172 DoD02, acceptance.yml long-run-twenty-1..3).

A segment that ends green with sittings still open leaves a checkpoint: the site's database dump and data directory,
and checkpoint.json naming them with their SHA-256, the segment, the line, the commit, the workflow run and the
answers before and after the segment. A segment whose run ended and whose check passed leaves done.json instead. The
next segment verifies what it downloaded before it restores anything: the right commit, run, line and segment, intact
files, progress made. Anything else ends the segment red, so a red segment can no longer hand its predecessor's state
on as its own (0.7.97, run 47519877490: segment 2 red, its upload the restored state of segment 1 again, segment 3
played segment 1's state a second time).

    long_run_checkpoint.py write  --state DIR --segment N --line L --summary segment-N.json
    long_run_checkpoint.py finish --state DIR --segment N --line L --summary segment-N.json
    long_run_checkpoint.py verify --state DIR --segment N --line L      (N: the segment about to play)
    long_run_checkpoint.py consume --state DIR                           (after the restore: the inputs removed)
    long_run_checkpoint.py end    --state DIR --segment N --line L --reason TEXT   (a red segment: the chain's end)

verify prints todo=true|false and experiment=E for $GITHUB_OUTPUT. The commit and run come from GITHUB_SHA,
GITHUB_RUN_ID (the attempt may differ: a re-run of one red job resumes from the green segment before it).

A segment that ends red without a checkpoint of its own hands on ended.json — the segment the chain ended in and why —
instead of nothing (re-audit 2026122200, D1 50874566701: segment 4 of a chain whose segment 3 was red stopped at
"Artifact not found" and left no evidence). The next segment's verify then fails with that segment named, its job
keeps the marker as evidence (ended-earlier.json) and carries it on unchanged: a chain that ended is never resumed,
and its end is said, not inferred from a missing download.
"""
import hashlib
import json
import os
import sys

FILES = ('moodle.dump', 'moodledata.tgz')


class CheckpointError(Exception):
    """A checkpoint that must not be written or loaded."""


def sha256(path):
    h = hashlib.sha256()
    with open(path, 'rb') as f:
        for block in iter(lambda: f.read(1 << 20), b''):
            h.update(block)
    return h.hexdigest()


def identity(env):
    commit, run = env.get('GITHUB_SHA', ''), env.get('GITHUB_RUN_ID', '')
    if not commit or not run:
        raise CheckpointError('GITHUB_SHA and GITHUB_RUN_ID are needed')
    return commit, run


def read_summary(path):
    with open(path, encoding='utf-8') as f:
        summary = json.load(f)
    for key in ('experimentid', 'done', 'problems', 'answeredbefore', 'answeredafter'):
        if key not in summary:
            raise CheckpointError(f'the segment summary has no {key}')
    return summary


def write(state, segment, line, summarypath, env):
    """The checkpoint of a green segment that did not finish the run."""
    commit, run = identity(env)
    summary = read_summary(summarypath)
    if summary['done']:
        raise CheckpointError('the run is done: finish, not write')
    if summary['problems']:
        raise CheckpointError('the segment had problems: ' + '; '.join(map(str, summary['problems'])))
    before, after = int(summary['answeredbefore']), int(summary['answeredafter'])
    if after <= before:
        raise CheckpointError(f'no progress in segment {segment}: {before} -> {after} answers')
    files = {}
    for name in FILES:
        path = os.path.join(state, name)
        if not os.path.isfile(path) or os.path.getsize(path) == 0:
            raise CheckpointError(f'{name} missing or empty')
        files[name] = {'sha256': sha256(path), 'bytes': os.path.getsize(path)}
    checkpoint = {'kind': 'continue', 'segment': segment, 'line': line, 'commit': commit, 'run': run,
                  'experimentid': int(summary['experimentid']), 'answeredbefore': before, 'answeredafter': after,
                  'files': files}
    with open(os.path.join(state, 'checkpoint.json'), 'w', encoding='utf-8') as f:
        json.dump(checkpoint, f, indent=1)
    return checkpoint


def finish(state, segment, line, summarypath, env):
    """The end of a run whose check passed: done.json, no site to hand on."""
    commit, run = identity(env)
    summary = read_summary(summarypath)
    if not summary['done'] or summary['problems']:
        raise CheckpointError('the run is not done without problems')
    done = {'kind': 'done', 'segment': segment, 'line': line, 'commit': commit, 'run': run,
            'experimentid': int(summary['experimentid']), 'answeredafter': int(summary['answeredafter'])}
    for name in FILES + ('checkpoint.json',):
        path = os.path.join(state, name)
        if os.path.exists(path):
            os.remove(path)
    with open(os.path.join(state, 'done.json'), 'w', encoding='utf-8') as f:
        json.dump(done, f, indent=1)
    return done


def end(state, segment, line, reason, env):
    """The marker of a chain that ended red in this segment (or, carried, in an earlier one): ended.json."""
    commit, run = identity(env)
    endedpath = os.path.join(state, 'ended.json')
    if os.path.isfile(endedpath):
        with open(endedpath, encoding='utf-8') as f:
            record = json.load(f)
        for key, value in {'kind': 'ended', 'line': line, 'commit': commit, 'run': run}.items():
            if record.get(key) != value:
                raise CheckpointError(f'ended.json: {key} is {record.get(key)!r}, expected {value!r}')
        if not isinstance(record.get('segment'), int) or not 1 <= record['segment'] < segment:
            raise CheckpointError(f'ended.json names segment {record.get("segment")!r}, not one before {segment}')
        return record
    for name in ('done.json', 'checkpoint.json'):
        if os.path.isfile(os.path.join(state, name)):
            raise CheckpointError(f'{name} is there: the segment hands that on, not an end')
    if not str(reason).strip():
        raise CheckpointError('an end needs its reason')
    os.makedirs(state, exist_ok=True)
    for name in FILES:
        path = os.path.join(state, name)
        if os.path.exists(path):
            os.remove(path)
    record = {'kind': 'ended', 'segment': segment, 'line': line, 'commit': commit, 'run': run,
              'reason': str(reason).strip()}
    with open(endedpath, 'w', encoding='utf-8') as f:
        json.dump(record, f, indent=1)
    return record


def verify(state, segment, line, env):
    """(todo, experimentid) for the segment about to play, from what the segment before left."""
    commit, run = identity(env)
    if segment < 2:
        raise CheckpointError('segment 1 starts a new run and loads nothing')
    donepath, cppath = os.path.join(state, 'done.json'), os.path.join(state, 'checkpoint.json')
    endedpath = os.path.join(state, 'ended.json')
    present = [n for n, p in (('done.json', donepath), ('checkpoint.json', cppath), ('ended.json', endedpath))
               if os.path.isfile(p)]
    if len(present) > 1:
        raise CheckpointError(' and '.join(present) + ': the state is not one segment\'s')
    if present == ['ended.json']:
        with open(endedpath, encoding='utf-8') as f:
            record = json.load(f)
        for key, value in {'kind': 'ended', 'line': line, 'commit': commit, 'run': run}.items():
            if record.get(key) != value:
                raise CheckpointError(f'ended.json: {key} is {record.get(key)!r}, expected {value!r}')
        raise CheckpointError(f'the chain {line} ended red in segment {record.get("segment")} '
                              f'({record.get("reason")}): nothing to resume, no measurement of the cell')
    if os.path.isfile(donepath):
        with open(donepath, encoding='utf-8') as f:
            record = json.load(f)
        expected = {'kind': 'done', 'line': line, 'commit': commit, 'run': run}
    elif os.path.isfile(cppath):
        with open(cppath, encoding='utf-8') as f:
            record = json.load(f)
        expected = {'kind': 'continue', 'line': line, 'commit': commit, 'run': run, 'segment': segment - 1}
    else:
        raise CheckpointError(f'the segment before left no checkpoint for {line}: nothing to resume')
    for key, value in expected.items():
        if record.get(key) != value:
            raise CheckpointError(f'{key} is {record.get(key)!r}, expected {value!r}')
    if record['kind'] == 'done':
        if not isinstance(record.get('segment'), int) or not 1 <= record['segment'] < segment:
            raise CheckpointError(f'done in segment {record.get("segment")!r}, not before segment {segment}')
        return False, int(record['experimentid'])
    if int(record['answeredafter']) <= int(record['answeredbefore']):
        raise CheckpointError('the checkpoint records no progress')
    for name in FILES:
        path = os.path.join(state, name)
        want = record['files'].get(name, {})
        if not os.path.isfile(path):
            raise CheckpointError(f'{name} missing')
        if os.path.getsize(path) != want.get('bytes') or sha256(path) != want.get('sha256'):
            raise CheckpointError(f'{name} is not the file of the checkpoint')
    return True, int(record['experimentid'])


def consume(state):
    """After the restore: the inputs leave state/, so that only this segment's own checkpoint can be uploaded."""
    for name in FILES + ('checkpoint.json',):
        path = os.path.join(state, name)
        if os.path.exists(path):
            os.remove(path)


def main(argv, env):
    if len(argv) < 2:
        print(__doc__)
        return 2
    command, args = argv[1], dict(zip(argv[2::2], argv[3::2]))
    try:
        state = args['--state']
        if command == 'consume':
            consume(state)
            return 0
        if command == 'end':
            e = end(state, int(args['--segment']), args['--line'], args.get('--reason', ''), env)
            print(f'chain {e["line"]} ended in segment {e["segment"]}: {e["reason"]}')
            return 0
        segment, line = int(args['--segment']), args['--line']
        if command == 'write':
            c = write(state, segment, line, args['--summary'], env)
            print(f'checkpoint of segment {segment} ({line}): {c["answeredbefore"]} -> {c["answeredafter"]} answers')
        elif command == 'finish':
            d = finish(state, segment, line, args['--summary'], env)
            print(f'run done in segment {segment} ({line}) at {d["answeredafter"]} answers')
        elif command == 'verify':
            todo, experiment = verify(state, segment, line, env)
            print(f'todo={"true" if todo else "false"}')
            print(f'experiment={experiment}')
        else:
            print(__doc__)
            return 2
    except (CheckpointError, KeyError, ValueError, OSError) as e:
        print(f'::error::long-run checkpoint: {e}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv, os.environ))
