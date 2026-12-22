#!/usr/bin/env python3
"""Regression of the long run's state chain (#172 DoD02): deterministic, no Moodle, no long run.

The case of 0.7.97 (run 47519877490): segment 1 green and not finished, segment 2 red, segment 3 must not play
segment 1's state again. Checked twice: the checkpoint script on a simulated chain, and the wiring of
acceptance.yml's four segment jobs (the state uploaded only after a green segment, verified before the restore,
consumed after it; re-audit 2026121800 6: up to four segments for the twenty of moodle53, policy and jobs in step). Usage: test_long_run_checkpoint.py [acceptance.yml]; exit 1 on any case not as expected.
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
    four_segment_cases()


def four_segment_cases():
    """The chain over four segments (moodle53): resumed segment by segment, finished in the fourth or earlier."""
    with tempfile.TemporaryDirectory() as tmp:
        ev = os.path.join(tmp, 'evidence')
        os.makedirs(ev)
        line = 'moodle53'
        up = {}
        state = os.path.join(tmp, 's1')
        site(state, b'state after segment 1 ')
        cp.write(state, 1, line, summary(ev, 1, False, 0, 12000), ENV)
        up[1] = os.path.join(tmp, 'artifact-1')
        artifact(state, up[1])
        answered = 12000
        for seg in (2, 3):
            here = os.path.join(tmp, f's{seg}')
            artifact(up[seg - 1], here)
            todo, exp = cp.verify(here, seg, line, ENV)
            case(f'four segments: segment {seg} resumes the checkpoint of segment {seg - 1}', todo is True and exp == 7)
            cp.consume(here)
            site(here, f'state after segment {seg} '.encode())
            c = cp.write(here, seg, line, summary(ev, seg, False, answered, answered + 12000), ENV)
            answered += 12000
            case(f'four segments: segment {seg} green and open hands on its own checkpoint',
                 c['segment'] == seg and c['answeredafter'] == answered)
            up[seg] = os.path.join(tmp, f'artifact-{seg}')
            artifact(here, up[seg])
        s4 = os.path.join(tmp, 's4')
        artifact(up[3], s4)
        todo, exp = cp.verify(s4, 4, line, ENV)
        case('four segments: segment 4 resumes the checkpoint of segment 3', todo is True and exp == 7)
        cp.consume(s4)
        d = cp.finish(s4, 4, line, summary(ev, 4, True, answered, 50040), ENV)
        case('four segments: finished in segment 4, done.json of segment 4', d['segment'] == 4
             and sorted(os.listdir(s4)) == ['done.json'])
        # Segment 4 offered segment 2's checkpoint (the 0.7.97 mix-up one segment on), or nothing, or another line's.
        artifact(up[2], s4)
        why = refused(cp.verify, s4, 4, line, ENV)
        case('segment 4 offered the checkpoint of segment 2: refused', why is not None, why or '')
        empty = os.path.join(tmp, 'empty')
        os.makedirs(empty)
        case('segment 4 without any state (segment 3 red): refused', refused(cp.verify, empty, 4, line, ENV) is not None)
        artifact(up[3], s4)
        case('segment 4 offered another line\'s checkpoint: refused',
             refused(cp.verify, s4, 4, 'legacy', ENV) is not None)
        # Finished early (segment 2): segments 3 and 4 play nothing, the done.json carried on unchanged.
        s2 = os.path.join(tmp, 's2-early')
        artifact(up[1], s2)
        cp.verify(s2, 2, line, ENV)
        cp.consume(s2)
        cp.finish(s2, 2, line, summary(ev, 2, True, 12000, 50040), ENV)
        for seg in (3, 4):
            here = os.path.join(tmp, f's{seg}-early')
            artifact(s2, here)
            todo, _exp = cp.verify(here, seg, line, ENV)
            case(f'finished in segment 2: segment {seg} plays nothing (a valid early end)', todo is False)
    ended_cases()


def ended_cases():
    """A segment red without a checkpoint: its end handed on (ended.json), said by every later segment, never resumed."""
    with tempfile.TemporaryDirectory() as tmp:
        ev = os.path.join(tmp, 'evidence')
        os.makedirs(ev)
        line = 'd1-pgsql-labbase-2500-w30'
        s2 = os.path.join(tmp, 's2')
        site(s2, b'state after segment 1 ')
        cp.write(s2, 1, line, summary(ev, 1, False, 0, 12000), ENV)
        cp.verify(s2, 2, line, ENV)
        cp.consume(s2)
        # Segment 2 played, dumped part of its site and was red: the end, the site gone, nothing to resume.
        site(s2, b'partial dump of segment 2 ')
        e = cp.end(s2, 2, line, 'segment 2 red', ENV)
        case('a red segment 2 hands on its end, not its partial site',
             e['segment'] == 2 and sorted(os.listdir(s2)) == ['ended.json'])
        s3 = os.path.join(tmp, 's3')
        artifact(s2, s3)
        why = refused(cp.verify, s3, 3, line, ENV)
        case('segment 3 says the chain ended in segment 2 (not "artifact not found")',
             why is not None and 'ended red in segment 2' in why and 'segment 2 red' in why, why or '')
        carried = cp.end(s3, 3, line, 'segment 3: the chain had ended', ENV)
        case('segment 3 carries the end of segment 2 on unchanged', carried['segment'] == 2
             and carried['reason'] == 'segment 2 red')
        s4 = os.path.join(tmp, 's4')
        artifact(s3, s4)
        why = refused(cp.verify, s4, 4, line, ENV)
        case('segment 4 still names segment 2', why is not None and 'segment 2' in why, why or '')
        case('an end of another line is refused', refused(cp.end, s4, 4, 'legacy', 'x', ENV) is not None)
        case('an end of another run is refused',
             refused(cp.end, s4, 4, line, 'x', {'GITHUB_SHA': 'a' * 40, 'GITHUB_RUN_ID': '1002'}) is not None)
        s2b = os.path.join(tmp, 's2b')
        site(s2b, b'state after segment 2 ')
        cp.write(s2b, 2, line, summary(ev, 2, False, 12000, 24000), ENV)
        case('a segment with its own checkpoint is no end (a report failed after it: the next one resumes)',
             refused(cp.end, s2b, 2, line, 'x', ENV) is not None)
        case('an end without its reason is refused', refused(cp.end, os.path.join(tmp, 'new'), 1, line, ' ', ENV)
             is not None)
        mixed = os.path.join(tmp, 'mixed')
        artifact(s2b, mixed)
        shutil.copy(os.path.join(s4, 'ended.json'), mixed)
        case('ended.json beside a checkpoint: not one segment\'s state', refused(cp.verify, mixed, 3, line, ENV)
             is not None)


def d1_workflow_cases(path):
    """d1-attribution.yml: every segment job before the last hands on a state or its end; the later ones say it."""
    import yaml
    with open(path, encoding='utf-8') as f:
        jobs = yaml.safe_load(f)['jobs']
    for n in (1, 2, 3, 4):
        job = jobs.get(f'segment-{n}') or {}
        steps = job.get('steps') or []
        text = json.dumps(steps)
        ends = [s for s in steps if 'long_run_checkpoint.py end ' in str(s.get('run', ''))]
        case(f'd1 segment {n}: a red segment marks its end', len(ends) == 1 and 'failure()' in str(ends[0].get('if', '')),
             str([s.get('if') for s in ends]))
        if n < 4:
            uploads = [s for s in steps if str(s.get('uses', '')).startswith('actions/upload-artifact')
                       and 'd1-state-' in str(s.get('with', {}).get('name', ''))]
            case(f'd1 segment {n}: the state is uploaded with an end too', len(uploads) == 1
                 and "hashFiles('state/ended.json')" in str(uploads[0].get('if', '')), str([s.get('if') for s in uploads]))
            ix = [i for i, s in enumerate(steps) if s in ends + uploads]
            case(f'd1 segment {n}: the end is marked before the upload', len(ix) == 2 and steps[ix[0]] in ends)
        if n > 1:
            case(f'd1 segment {n}: an end of the chain kept as evidence', 'ended-earlier.json' in text)


def workflow_cases(path):
    import yaml
    with open(path, encoding='utf-8') as f:
        jobs = yaml.safe_load(f)['jobs']
    segments = sorted(int(k.rsplit('-', 1)[1]) for k in jobs if k.startswith('long-run-twenty-'))
    case('long-run-twenty: four segment jobs, 1 to 4', segments == [1, 2, 3, 4], str(segments))
    with open(os.path.join(os.path.dirname(os.path.abspath(path)), '..', 'release-policy.json'), encoding='utf-8') as f:
        policy = json.load(f)
    case('the release policy names exactly these segment jobs',
         policy['campaigns']['long-run-twenty'] == [f'long-run-twenty-{n}' for n in segments])
    report = jobs.get('manifest') or {}
    case('the manifest job (the release report) waits for every segment',
         all(f'long-run-twenty-{n}' in (report.get('needs') or []) for n in segments))
    last = segments[-1] if segments else 0
    for n in segments:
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
        if n < last:
            case(f'segment {n}: writes its checkpoint', 'long_run_checkpoint.py write' in text)
            case(f'segment {n}: an open end is no failure here (the next segment resumes)',
                 'did not reach their end' not in text)
        else:
            case(f'segment {n} (the last): not finished is red', 'did not reach their end in four segments' in text)
            case(f'segment {n} (the last): writes no checkpoint', 'long_run_checkpoint.py write' not in text)
        if n > 1:
            case(f'segment {n}: loads the state of segment {n - 1}', f'long-run-twenty-state-${{{{ matrix.line }}}}-{n - 1}'
                 in text and f'long-run-twenty-{n - 1}' in (job.get('needs') or []))
            case(f'segment {n}: verifies as segment {n}', f'verify --state state --segment {n} ' in text)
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
    d1_workflow_cases(os.path.join(HERE, '..', 'workflows', 'd1-attribution.yml'))
    failed = RESULTS.count(False)
    print(f'{len(RESULTS) - failed} of {len(RESULTS)} cases as expected.')
    return 0 if failed == 0 and RESULTS else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv))
