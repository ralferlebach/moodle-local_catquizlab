#!/usr/bin/env python3
"""The release report's policy (#188 AK05, DoD02): which cells are mandatory, and what counts as passed.

A cell is one instance of a job in one run of a gate workflow on the release commit. The report judges every cell of
the workflows named in .github/release-policy.json:

  PASS           the job ran and succeeded, and — when the job writes a manifest — left one of this commit and run;
  FAIL           it ran and did not succeed (failure, cancelled, timed out), or its manifest is missing or of another
                 commit, or a release job did not test the release pins;
  MISSING        a mandatory workflow or job has no run or no instance on the commit;
  SKIPPED        a mandatory job was skipped — not passed;
  NOT_REQUESTED  an optional job (a screen reader, an acceptance campaign not selected) that was not started: no
                 verdict, never PASS;
  WARN           an optional comparison (a candidate engine set) that failed: said, not blocking.

The verdict is PASS only when every mandatory cell is PASS (fail closed per cell, not by counting manifests). Nothing
here waits for a run: a workflow without a finished run on the commit is MISSING.

Pure functions; the workflow supplies the data (gh run list / jobs API / downloaded manifests). The unit test is
.github/scripts/test_release_policy.py.
"""

import json
import re
import sys

PASS = 'PASS'
FAIL = 'FAIL'
MISSING = 'MISSING'
SKIPPED = 'SKIPPED'
NOT_REQUESTED = 'NOT_REQUESTED'
WARN = 'WARN'

MANIFEST_WRITER = re.compile(r'^[ \t]*bash[ \t]+\S*\.github/scripts/release-manifest\.sh(?:[ \t]|$)', re.M)
EXPRESSION = re.compile(r'\$\{\{.*?\}\}')


def name_pattern(template):
    """The display names a job's instances can have: its name with every expression as a wildcard.

    GitHub appends " (matrix values)" to a matrix job whose name has no expression. Anchored at both ends, so that a
    job whose name begins like another's is not counted as the other (#188: no name prefix collisions).
    """
    parts = EXPRESSION.split(str(template))
    body = '.+?'.join(re.escape(p) for p in parts)
    return re.compile('^' + body + r'(?: \(.+\))?$')


def writes_manifest(job):
    """Whether a job writes a release manifest (a step calls the manifest script with bash)."""
    return any(MANIFEST_WRITER.search(str(step.get('run', ''))) for step in job.get('steps', []) or [])


def instances_of(key, job, runjobs):
    """The instances of a workflow job among a run's jobs, by its display name."""
    pattern = name_pattern(job.get('name') or key)
    return [r for r in runjobs if pattern.match(str(r.get('name', '')))]


def pin_problems(manifest, pins):
    """Where a release job's engine manifest names other commits than the release pins of its Moodle line."""
    engine = manifest.get('engine') or {}
    if engine.get('set') != 'release' or not engine.get('local_catquiz'):
        return []
    line = 'LEGACY' if (manifest.get('moodle') or {}).get('branch') == 'MOODLE_405_STABLE' else 'M5'
    out = []
    for part, key in (('local_catquiz', 'CATQUIZ'), ('mod_adaptivequiz', 'ADAPTIVEQUIZ'),
                      ('adaptivequizcatmodel_catquiz', 'CATMODEL')):
        got = (engine.get(part) or '').split()
        want = pins.get(f'{line}_{key}_SHA')
        if len(got) < 2 or got[1] != want:
            out.append(f"{manifest.get('job')}: {part} {got[1] if len(got) > 1 else None}, release pin {want}")
    return out


def selected_jobs(policy, campaign):
    """The acceptance jobs a campaign selection asks for; [] for the report alone."""
    if campaign in ('', 'release-report'):
        return []
    families = policy.get('campaigns', {})
    if campaign not in families:
        raise ValueError(f'unknown campaign {campaign!r}; known: {sorted(families)}')
    return list(families[campaign])


def judge_instance(conclusion, optional, candidate):
    """The verdict of one ran instance, by its conclusion alone."""
    if conclusion == 'success':
        return PASS, ''
    if conclusion in (None, '', 'skipped'):
        return (NOT_REQUESTED if optional else SKIPPED), str(conclusion or 'not run')
    if candidate:
        return WARN, f'candidate engine set: {conclusion}'
    return FAIL, str(conclusion)


def evaluate(policy, specs, runs, manifests, sha, pins, campaign='release-report'):
    """Judge every cell.

    :param policy: the parsed release-policy.json.
    :param specs: workflow file name -> its parsed jobs mapping (yaml 'jobs').
    :param runs: workflow file name -> {'run': id, 'event': event, 'jobs': [{'name', 'conclusion'}]} or None.
    :param manifests: the job manifests downloaded from those runs.
    :param sha: the commit judged.
    :param pins: the release pins (engine-pins.env as a dict).
    :param campaign: the acceptance campaign selected for this report.
    :return: {'verdict': PASS|FAIL, 'cells': [...], 'problems': [...], 'warnings': [...]}.
    """
    cells = []
    problems = []
    warnings = []
    for manifest in manifests:
        if str(manifest.get('catquizlab', {}).get('commit')) != sha:
            problems.append(f"{manifest.get('job')}: manifest of plugin commit "
                            f"{manifest.get('catquizlab', {}).get('commit')}, not {sha}")
        problems.extend(pin_problems(manifest, pins))

    workflows = dict(policy.get('workflows', {}))
    wanted = selected_jobs(policy, campaign)
    report_jobs = list(policy.get('report', []))
    if wanted:
        workflows['acceptance.yml'] = {'mandatory': wanted, 'optional': []}
    else:
        # No campaign asked for: every measurement is NOT_REQUESTED — said, and not counted as passed.
        for key in (specs.get('acceptance.yml') or {}):
            if key not in report_jobs:
                cells.append({'workflow': 'acceptance.yml', 'job': key, 'instance': '', 'verdict': NOT_REQUESTED,
                              'reason': 'no campaign selected'})

    for wf, rule in sorted(workflows.items()):
        spec = specs.get(wf) or {}
        run = runs.get(wf)
        mandatory = list(rule.get('mandatory', []))
        optional = list(rule.get('optional', []))
        if wf == 'acceptance.yml':
            optional = [k for k in spec if k not in mandatory and k not in report_jobs]
        if run is None:
            for key in mandatory:
                cells.append({'workflow': wf, 'job': key, 'instance': '', 'verdict': MISSING,
                              'reason': 'no finished run of this workflow on the commit'})
            for key in optional:
                cells.append({'workflow': wf, 'job': key, 'instance': '', 'verdict': NOT_REQUESTED, 'reason': ''})
            continue
        runjobs = run.get('jobs', [])
        for key in mandatory + optional:
            job = spec.get(key)
            is_optional = key in optional
            if job is None:
                cells.append({'workflow': wf, 'job': key, 'instance': '',
                              'verdict': NOT_REQUESTED if is_optional else MISSING,
                              'reason': 'no such job in the workflow file'})
                continue
            found = instances_of(key, job, runjobs)
            if not found:
                cells.append({'workflow': wf, 'job': key, 'instance': '',
                              'verdict': NOT_REQUESTED if is_optional else MISSING,
                              'reason': f"no job named like {job.get('name') or key!r} in run {run.get('run')}"})
                continue
            have = [m for m in manifests if str(m.get('githubjob')) == key and str(m.get('runid')) == str(run.get('run'))]
            succeeded = 0
            for inst in found:
                candidate = 'candidate' in str(inst.get('name', ''))
                verdict, reason = judge_instance(inst.get('conclusion'), is_optional, candidate)
                if verdict == PASS:
                    succeeded += 1
                cells.append({'workflow': wf, 'job': key, 'instance': inst.get('name'), 'verdict': verdict,
                              'reason': reason})
            if writes_manifest(job) and len(have) < succeeded:
                cells.append({'workflow': wf, 'job': key, 'instance': '(manifests)', 'verdict': FAIL,
                              'reason': f'{len(have)} manifest(s) for {succeeded} successful job(s) of run '
                                        f"{run.get('run')}"})

    for cell in cells:
        if cell['verdict'] == WARN:
            warnings.append(f"{cell['workflow']} {cell['instance'] or cell['job']}: {cell['reason']}")
    blocking = [c for c in cells if c['verdict'] in (FAIL, MISSING, SKIPPED)]
    problems += [f"{c['workflow']} {c['instance'] or c['job']}: {c['verdict']} {c['reason']}".strip() for c in blocking]
    return {'commit': sha, 'campaign': campaign, 'verdict': FAIL if problems else PASS, 'cells': cells,
            'problems': problems, 'warnings': warnings}


def read_pins(path):
    """engine-pins.env as a dict."""
    pins = {}
    with open(path) as handle:
        for line in handle:
            if '=' in line and not line.lstrip().startswith('#'):
                key, value = line.strip().split('=', 1)
                pins[key] = value
    return pins


def main(argv):
    """release_policy.py <policy.json> <workflows dir> <runs.json> <manifests.json> <sha> <pins.env> <campaign> <out>.

    Exits 1 when the verdict is not PASS.
    """
    import yaml
    policy_path, wfdir, runs_path, manifests_path, sha, pins_path, campaign, out = argv[1:9]
    policy = json.load(open(policy_path))
    specs = {}
    for wf in set(policy.get('workflows', {})) | {'acceptance.yml'}:
        specs[wf] = (yaml.safe_load(open(f'{wfdir}/{wf}')) or {}).get('jobs', {})
    runs = json.load(open(runs_path))
    manifests = json.load(open(manifests_path))
    report = evaluate(policy, specs, runs, manifests, sha, read_pins(pins_path), campaign)
    json.dump(report, open(out, 'w'), indent=2)
    for cell in report['cells']:
        print(f"{cell['verdict']:<14} {cell['workflow']:<20} {cell['instance'] or cell['job']} {cell['reason']}")
    for warning in report['warnings']:
        print('warning:', warning)
    if report['verdict'] != PASS:
        print('Release report: FAIL —', '; '.join(report['problems']))
        return 1
    print('Release report: PASS')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
