#!/usr/bin/env python3
"""Regression of the long run's state chain (#172 DoD02): deterministic, no Moodle, no long run.

The case of 0.7.97 (run 47519877490): segment 1 green and not finished, segment 2 red, segment 3 must not play
segment 1's state again. Checked twice: the checkpoint script on a simulated chain, and the wiring of
acceptance.yml's three segment jobs (the state uploaded only after a green segment, verified before the restore,
consumed after it). Usage: test_long_run_checkpoint.py [acceptance.yml]; exit 1 on any case not as expected.
"""
import json
import os
import shutil
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import long_run_checkpoint as cp  # noqa: E402

ENV = {'GITHUB_SHA': 'a' * 40, 'GITHUB_RUN_ID': '1001'}
RESULTS = []


def case(name, ok, detail=''):
    RESULTS.append(ok)
    print(('ok   ' if ok else 'FAIL ') + name + (': ' + detail if detail else ''))


def summary(directory, segment, done, before, after, problems=()):
    path = os.path.join(directory, f'segment-{segment}.json')
    with open(path, 'w', encoding='utf-8') as f:
        json.dump({'experimentid': 7, 'done': done, 'problems': list(problems), 'answeredbefore': before,
                   'answeredafter': after}, f)
    return path


def site(state, content):
    os.makedirs(state, exist_ok=True)
    for name in cp.FILES:
        with open(os.path.join(state, name), 'wb') as f:
            f.write(content + name.encode())


def refused(fn, *args):
    try:
        fn(*args)
    except cp.CheckpointError as e:
        return str(e)
    return None


def artifact(src, dst):
    """What upload-artifact and download-artifact carry: the directory as it is."""
    if os.path.exists(dst):
        shutil.rmtree(dst)
    shutil.copytree(src, dst)


def chain_cases():
    with tempfile.TemporaryDirectory() as tmp:
        ev = os.path.join(tmp, 'evidence')
        os.makedirs(ev)
        # Segment 1: green, not finished: the checkpoint.
        s1 = os.path.join(tmp, 's1')
        site(s1, b'state after segment 1 ')
        c = cp.write(s1, 1, 'legacy', summary(ev, 1, False, 0, 36203), ENV)
        case('segment 1 green leaves a checkpoint', c['segment'] == 1 and c['answeredafter'] == 36203)
        up1 = os.path.join(tmp, 'artifact-1')
        artifact(s1, up1)
        # Segment 2 loads it.
        s2 = os.path.join(tmp, 's2')
        artifact(up1, s2)
        todo, exp = cp.verify(s2, 2, 'legacy', ENV)
        case('segment 2 loads the checkpoint of segment 1', todo and exp == 7)
        cp.consume(s2)
        case('segment 2 consumed its inputs after the restore', os.listdir(s2) == [])
        # Segment 2 red (the run played to its end, the check failed): no finish, no write, nothing uploaded.
        # In the workflow the upload step is skipped (if: success()); even an upload of state/ would carry nothing.
        up2 = os.path.join(tmp, 'artifact-2')
        artifact(s2, up2)
        s3 = os.path.join(tmp, 's3')
        artifact(up2, s3)
        why = refused(cp.verify, s3, 3, 'legacy', ENV)
        case('segment 3 after a red segment 2: refused, not segment 1 played again', why is not None, why or '')
        # The 0.7.97 artifact itself: segment 1's state uploaded once more under segment 2's name.
        artifact(up1, s3)
        why = refused(cp.verify, s3, 3, 'legacy', ENV)
        case('segment 1\'s checkpoint offered to segment 3: refused', why is not None and 'segment' in why, why or '')
        # Wrong commit, run, line; a changed dump; no progress; problems.
        artifact(up1, s2)
        case('another commit refused', refused(cp.verify, s2, 2, 'legacy', dict(ENV, GITHUB_SHA='b' * 40)) is not None)
        case('another workflow run refused', refused(cp.verify, s2, 2, 'legacy', dict(ENV, GITHUB_RUN_ID='9')) is not None)
        case('another line refused', refused(cp.verify, s2, 2, 'moodle53', ENV) is not None)
        with open(os.path.join(s2, 'moodle.dump'), 'ab') as f:
            f.write(b'x')
        case('a changed dump refused', refused(cp.verify, s2, 2, 'legacy', ENV) is not None)
        s1b = os.path.join(tmp, 's1b')
        site(s1b, b'x')
        case('no progress: no checkpoint', refused(cp.write, s1b, 1, 'legacy', summary(ev, 1, False, 5, 5), ENV) is not None)
        case('problems: no checkpoint',
             refused(cp.write, s1b, 1, 'legacy', summary(ev, 1, False, 0, 9, ['1 sitting(s) failed']), ENV) is not None)
        case('a done run: no checkpoint', refused(cp.write, s1b, 1, 'legacy', summary(ev, 1, True, 0, 9), ENV) is not None)
        os.remove(os.path.join(s1b, 'moodledata.tgz'))
        case('a missing data directory: no checkpoint',
             refused(cp.write, s1b, 1, 'legacy', summary(ev, 1, False, 0, 9), ENV) is not None)
        # Finished in segment 2 with the check passed: done.json, carried on to segment 3, which plays nothing.
        artifact(up1, s2)
        cp.verify(s2, 2, 'legacy', ENV)
        cp.consume(s2)
        d = cp.finish(s2, 2, 'legacy', summary(ev, 2, True, 36203, 50040), ENV)
        case('finished in segment 2: done.json only', sorted(os.listdir(s2)) == ['done.json'] and d['segment'] == 2)
        artifact(s2, s3)
        todo, exp = cp.verify(s3, 3, 'legacy', ENV)
        case('segment 3 after done in segment 2: nothing to play', todo is False and exp == 7)
        case('a done run not done: refused',
             refused(cp.finish, s2, 2, 'legacy', summary(ev, 2, False, 1, 2), ENV) is not None)
        # Both records at once.
        artifact(up1, s3)
        shutil.copy(os.path.join(s2, 'done.json'), os.path.join(s3, 'done.json'))
        case('checkpoint and done.json together: refused', refused(cp.verify, s3, 3, 'legacy', ENV) is not None)
        case('segment 1 loads nothing', refused(cp.verify, s1, 1, 'legacy', ENV) is not None)


def workflow_cases(path):
    import yaml
    with open(path, encoding='utf-8') as f:
        jobs = yaml.safe_load(f)['jobs']
    for n in (1, 2, 3):
        job = jobs.get(f'long-run-twenty-{n}')
        if job is None:
            case(f'long-run-twenty-{n} exists', False)
            continue
        steps = job['steps']
        text = json.dumps(steps)
        uploads = [s for s in steps if str(s.get('uses', '')).startswith('actions/upload-artifact')
                   and 'long-run-twenty-state' in str(s.get('with', {}).get('name', ''))]
        bad = [s.get('if', '') for s in uploads if 'success()' not in str(s.get('if', '')) or 'always()' in str(s.get('if', ''))]
        case(f'segment {n}: state uploaded only after a green segment', not bad, '; '.join(map(str, bad)))
        case(f'segment {n}: no unverified state files (state/done, state/experimentid)',
             'state/done"' not in text and 'state/done ' not in text and 'state/experimentid' not in text)
        if n < 3:
            case(f'segment {n}: writes its checkpoint', 'long_run_checkpoint.py write' in text)
        case(f'segment {n}: done.json only through finish',
             'long_run_checkpoint.py finish' in text or 'long_run_checkpoint.py\\" finish' in text)
        if n > 1:
            names = [s.get('name', '') for s in steps]
            verify = next((i for i, s in enumerate(steps) if 'long_run_checkpoint.py verify' in str(s.get('run', ''))), None)
            restore = next((i for i, nm in enumerate(names) if nm == 'The site of the segment before'), None)
            case(f'segment {n}: verified before the restore', verify is not None and restore is not None and verify < restore)
            case(f'segment {n}: inputs consumed after the restore',
                 restore is not None and 'long_run_checkpoint.py" consume' in str(steps[restore].get('run', '')))


def main(argv):
    chain_cases()
    workflow = argv[1] if len(argv) > 1 else os.path.join(HERE, '..', 'workflows', 'acceptance.yml')
    workflow_cases(workflow)
    failed = RESULTS.count(False)
    print(f'{len(RESULTS) - failed} of {len(RESULTS)} cases as expected.')
    return 0 if failed == 0 and RESULTS else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv))
