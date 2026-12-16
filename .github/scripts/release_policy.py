#!/usr/bin/env python3
"""The release report's policy (#188 AK05, DoD02): which cells are mandatory, and what counts as passed — fail closed.

A cell is one expected instance of a job: one combination of its matrix, computed from the workflow file with GitHub's
matrix rules (product, exclude, include), or — where the matrix is built at run time — from the cells that
.github/release-policy.json names for it. The report never takes the instances it happens to find, nor the number of
manifests, as the measure; it asks for every expected cell by its exact display name:

  PASS           the run is the one asked for (workflow file, commit, attempt, conclusion), the cell ran exactly once
                 and succeeded, and — when the job writes a manifest — left exactly one manifest of this commit, run,
                 attempt, workflow, job name, Moodle branch and engine set; a release leg names the release pins;
  FAIL           it did not succeed (failure, cancelled, timed out), ran more than once, left no or several manifests,
                 or a manifest of another commit, attempt, branch or engine set; a release leg without local_catquiz,
                 with another engine set or other commits than the pins; the pins themselves missing, partial or no
                 commits; a run of another workflow, commit or attempt than asked for; an instance no cell expects;
                 a manifest no cell expects (another campaign, another job, a duplicate);
  MISSING        a mandatory workflow, job or cell has no run or no instance — also when the other cells are green;
  SKIPPED        a mandatory cell was skipped — not passed;
  NOT_REQUESTED  a cell that was not asked for (a screen reader not requested, a campaign not selected, a candidate leg
                 not started): no verdict, never PASS; a cell that was asked for and is absent is MISSING instead;
  WARN           a candidate engine set (the branch heads) that failed: said, not blocking.

The verdict is PASS only when every mandatory cell is PASS and nothing else blocks. Nothing here waits: a workflow
without a finished run on the commit is MISSING. A configuration this script cannot read (an expression in a job name it
does not know, a run-time matrix the policy does not name) is an error, not a pass.

Pure functions; the workflow supplies the data (gh run list / runs and jobs API / downloaded manifests). The unit test
is .github/scripts/test_release_policy.py.
"""

import itertools
import json
import os
import re
import sys

PASS = 'PASS'
FAIL = 'FAIL'
MISSING = 'MISSING'
SKIPPED = 'SKIPPED'
NOT_REQUESTED = 'NOT_REQUESTED'
WARN = 'WARN'
BLOCKING = (FAIL, MISSING, SKIPPED)

MANIFEST_WRITER = re.compile(r'^[ \t]*bash[ \t]+\S*\.github/scripts/release-manifest\.sh(?:[ \t]|$)', re.M)
EXPRESSION = re.compile(r'\$\{\{(.*?)\}\}', re.S)
SHA40 = re.compile(r'^[0-9a-f]{40}$')
PIN_PARTS = (('local_catquiz', 'CATQUIZ'), ('mod_adaptivequiz', 'ADAPTIVEQUIZ'),
             ('adaptivequizcatmodel_catquiz', 'CATMODEL'))
REQUIRED_PINS = tuple(f'{line}_{key}_SHA' for line in ('LEGACY', 'M5') for _, key in PIN_PARTS) + (
    'WUNDERBYTE_TABLE_SHA',)
NOT_RUN = (None, '', 'skipped')


class PolicyError(Exception):
    """The policy or a workflow cannot be read as this script expects: the report fails, it does not guess."""


# --- matrices and names -------------------------------------------------------------------------------------------

def jobs_of(spec):
    """The jobs mapping of a parsed workflow (or the mapping itself, as the older callers pass it)."""
    spec = spec or {}
    return spec.get('jobs', spec) if isinstance(spec.get('jobs'), dict) else spec


def expand_matrix(matrix):
    """The combinations of a static matrix, by GitHub's rules: the product of its keys, every combination an exclude
    entry matches (all of its keys) removed, then each include entry added to every combination whose original values
    it does not contradict — or, where it fits none, appended as a combination of its own."""
    if not matrix:
        return [None]
    if not isinstance(matrix, dict):
        raise PolicyError(f'matrix {matrix!r} is not static')
    keys = [k for k in matrix if k not in ('include', 'exclude')]
    for key in keys:
        if not isinstance(matrix[key], list):
            raise PolicyError(f'matrix key {key!r} is not a static list')
    combos = [dict(zip(keys, values)) for values in itertools.product(*(matrix[k] for k in keys))] if keys else []
    for exclude in matrix.get('exclude') or []:
        combos = [c for c in combos if not all(k in c and c[k] == v for k, v in exclude.items())]
    originals = [dict(c) for c in combos]
    extra = []
    for include in matrix.get('include') or []:
        if not isinstance(include, dict):
            raise PolicyError(f'matrix include {include!r} is not static')
        matched = False
        for combo, original in zip(combos, originals):
            if all(original[k] == v for k, v in include.items() if k in original):
                combo.update({k: v for k, v in include.items() if k not in original})
                matched = True
        if not matched:
            extra.append(dict(include))
    return combos + extra


def is_dynamic(matrix):
    """Whether a matrix is built at run time (an expression where a list or the include list belongs)."""
    if isinstance(matrix, str):
        return True
    return isinstance(matrix, dict) and any(isinstance(v, str) and '${{' in v for v in matrix.values())


def dynamic_rule(policy, matrix):
    """The policy's rule for a run-time matrix: the one whose source the matrix expression names."""
    text = json.dumps(matrix)
    hits = [source for source in (policy.get('dynamic') or {}) if source in text]
    if len(hits) != 1:
        raise PolicyError(f'run-time matrix {text} has {len(hits)} rules in the policy, needs exactly one')
    return policy['dynamic'][hits[0]]


def lookup(context, path):
    """A dotted context value; a missing matrix value is an error, a missing input is None."""
    node = context
    for part in path.split('.'):
        if not isinstance(node, dict) or part not in node:
            if path.startswith('inputs.'):
                return None
            raise PolicyError(f'{path} is not known here')
        node = node[part]
    return node


def evaluate_expression(expr, context):
    """The value of a name expression: contexts and quoted literals joined by ||, nothing else."""
    for alternative in (a.strip() for a in expr.split('||')):
        literal = re.fullmatch(r"'((?:[^']|'')*)'", alternative)
        if literal:
            value = literal.group(1).replace("''", "'")
        elif re.fullmatch(r'(?:matrix|inputs)(?:\.[A-Za-z0-9_-]+)+', alternative):
            value = lookup(context, alternative)
        else:
            raise PolicyError(f'expression {expr.strip()!r} is not one the report can evaluate')
        if value not in (None, '', False):
            return 'true' if value is True else str(value)
    return ''


def render(template, context):
    """A template with its expressions evaluated."""
    return EXPRESSION.sub(lambda m: evaluate_expression(m.group(1), context), str(template))


def display_name(key, job, values, inputs):
    """The display name GitHub gives one instance: the name template rendered; a matrix job whose name has no
    expression gets its values appended in brackets."""
    template = str(job.get('name') or key)
    context = {'matrix': values or {}, 'inputs': inputs or {}}
    name = render(template, context)
    if values and not EXPRESSION.search(template):
        if any(isinstance(v, (dict, list)) for v in values.values()):
            raise PolicyError(f'{key}: a matrix of objects needs an expression in the job name')
        name += ' (' + ', '.join(str(v) for v in values.values()) + ')'
    return name


def name_pattern(template):
    """Every display name a job's instances can have: its name with every expression as a wildcard; anchored, so that
    a job whose name begins like another's is not taken for the other."""
    parts = EXPRESSION.split(str(template))[::2]
    body = '.+?'.join(re.escape(p) for p in parts)
    return re.compile('^' + body + r'(?: \(.+\))?$')


def writes_manifest(job):
    """Whether a job writes a release manifest (a step calls the manifest script with bash)."""
    return any(MANIFEST_WRITER.search(str(step.get('run', ''))) for step in job.get('steps', []) or [])


def manifest_job_template(key, job):
    """The JOB_NAME the manifest step gives the manifest ("job"); the job's key when it sets none."""
    for step in job.get('steps', []) or []:
        if MANIFEST_WRITER.search(str(step.get('run', ''))):
            name = (step.get('env') or {}).get('JOB_NAME') or (job.get('env') or {}).get('JOB_NAME')
            return str(name) if name else key
    return None


def instances_of(key, job, runjobs):
    """The instances of a workflow job among a run's jobs, by the pattern of its name."""
    pattern = name_pattern(job.get('name') or key)
    return [r for r in runjobs if pattern.match(str(r.get('name', '')))]


# --- the expected cells -------------------------------------------------------------------------------------------

def selected_jobs(policy, campaign):
    """The acceptance jobs a campaign selection asks for; [] for the report alone; an unknown campaign is an error."""
    if campaign in ('', 'release-report'):
        return []
    families = policy.get('campaigns', {})
    if campaign not in families:
        raise ValueError(f'unknown campaign {campaign!r}; known: {sorted(families)}')
    return list(families[campaign])


def requested(policy, key, inputs):
    """For a job run only on request (a screen reader): whether the report's inputs say it was requested; None for a
    job the policy does not tie to a request."""
    rule = (policy.get('requested') or {}).get(key)
    if rule is None:
        return None
    value = (inputs or {}).get(rule['input']) or rule.get('default', '')
    known = rule.get('known')
    if known and value not in known:
        raise PolicyError(f"input {rule['input']}={value!r} is none of {known}")
    return value in rule['when']


def matrix_cells(policy, key, job, inputs):
    """[(values, candidate)] — every expected cell of a job."""
    matrix = (job.get('strategy') or {}).get('matrix')
    if matrix and is_dynamic(matrix):  # candidates of a run-time matrix may be left out (engine-sets.py)
        rule = dynamic_rule(policy, matrix)
        if 'input' in rule:
            choice = (inputs or {}).get(rule['input']) or rule.get('default')
            if choice not in rule['cells']:
                raise PolicyError(f"input {rule['input']}={choice!r} is none of {sorted(rule['cells'])}")
            cells = rule['cells'][choice]
        else:
            cells = rule['cells']
        out = [(dict(c), False) for c in cells]
        out += [(dict(c), True) for c in rule.get('candidates', [])]
        return out
    return [(values, bool(values and values.get('pins') == 'candidate')) for values in expand_matrix(matrix)]


def expected_cells(policy, wf, spec, rule, inputs, campaign_jobs=None):
    """Every expected cell of a workflow with its role: mandatory, optional (no verdict when not started), candidate
    (a comparison: WARN on failure) or not_requested."""
    jobs = jobs_of(spec)
    out = []
    mandatory = list(rule.get('mandatory', []))
    optional = list(rule.get('optional', []))
    for key in mandatory + optional:
        job = jobs.get(key)
        if job is None:
            out.append({'workflow': wf, 'job': key, 'role': 'mandatory' if key in mandatory else 'optional',
                        'missing_job': True})
            continue
        if key in mandatory:
            role = 'mandatory'
        else:
            asked = requested(policy, key, inputs)
            role = 'optional' if asked is None else ('mandatory' if asked else 'not_requested')
        for values, candidate in matrix_cells(policy, key, job, inputs):
            jobname = manifest_job_template(key, job)
            cell = {'workflow': wf, 'job': key, 'values': values,
                    'role': 'candidate' if candidate and role == 'mandatory' else role,
                    'name': display_name(key, job, values, inputs),
                    'manifest': render(jobname, {'matrix': values or {}, 'inputs': inputs or {}}) if jobname else None,
                    'set': (values or {}).get('pins') or (policy.get('sets') or {}).get(key) or 'release',
                    'moodle': (values or {}).get('moodle'),
                    'dynamic': is_dynamic((job.get('strategy') or {}).get('matrix'))}
            out.append(cell)
    return out


# --- runs, manifests, pins ----------------------------------------------------------------------------------------

def pins_problems(pins, required=REQUIRED_PINS):
    """The release pins themselves: every one there, every one a commit."""
    missing = [k for k in required if not (pins or {}).get(k)]
    if len(missing) == len(required):
        return ['release pins: none (engine-pins.env empty or not read)']
    out = []
    if missing:
        out.append(f"release pins: partial, missing {', '.join(missing)}")
    wrong = [k for k in required if (pins or {}).get(k) and not SHA40.match(pins[k])]
    if wrong:
        out.append(f"release pins: not a commit: {', '.join(f'{k}={pins[k]}' for k in wrong)}")
    return out


def pin_problems(manifest, pins, line=None):
    """Where a release leg's engine manifest is not the release set: another set, a component not recorded, another
    commit than the pin of its Moodle line (local_wunderbyte_table included). An empty list only when all match."""
    engine = manifest.get('engine') or {}
    label = manifest.get('job')
    if engine.get('set') != 'release':
        return [f"{label}: engine set {engine.get('set')!r} on a release leg, not 'release'"]
    if line is None:
        line = 'LEGACY' if (manifest.get('moodle') or {}).get('branch') == 'MOODLE_405_STABLE' else 'M5'
    out = []
    wanted = [(part, f'{line}_{key}_SHA') for part, key in PIN_PARTS] + [('local_wunderbyte_table',
                                                                           'WUNDERBYTE_TABLE_SHA')]
    for part, pin in wanted:
        got = (engine.get(part) or '').split()
        want = (pins or {}).get(pin)
        if not want:
            out.append(f'{label}: {part}: no release pin {pin}')
        elif len(got) < 2:
            out.append(f'{label}: {part} not recorded in the manifest')
        elif got[1] != want:
            out.append(f'{label}: {part} {got[1]}, release pin {want}')
    return out


def line_of(moodle):
    """The engine line of a Moodle branch."""
    return 'LEGACY' if moodle == 'MOODLE_405_STABLE' else 'M5'


def run_problems(wf, run, sha, workflow_name):
    """Whether a run is the one asked for: its workflow file, its commit, its id, its attempt, and the attempt of every
    job; a run not finished (other than the report's own) is not judged."""
    rid = run.get('run')
    if run.get('error'):
        return [f"{wf} run {rid}: could not be read: {run['error']}"]
    out = []
    if str(run.get('id', rid)) != str(rid):
        out.append(f"{wf} run {rid}: the API answered for run {run.get('id')}")
    path = str(run.get('path') or '').split('@')[0]
    if path != f'.github/workflows/{wf}':
        out.append(f"{wf} run {rid}: a run of {run.get('path') or 'no known workflow'}, not .github/workflows/{wf}")
    if workflow_name and run.get('name') not in (None, workflow_name):
        out.append(f"{wf} run {rid}: workflow {run.get('name')!r}, not {workflow_name!r}")
    if run.get('head_sha') != sha:
        out.append(f"{wf} run {rid}: commit {run.get('head_sha')}, not {sha}")
    attempt = run.get('run_attempt')
    if not isinstance(attempt, int) or attempt < 1:
        out.append(f'{wf} run {rid}: no run attempt')
    else:
        # A re-run of the failed jobs only (the resume after a preflight or artifact error) keeps the jobs that had
        # passed at their earlier attempt; a job of a later attempt than the run's, or of none, is not this run's.
        stale = [j.get('name') for j in run.get('jobs', [])
                 if not isinstance(j.get('run_attempt'), int) or not 1 <= j['run_attempt'] <= attempt]
        if stale:
            out.append(f"{wf} run {rid}: job(s) not of attempts 1..{attempt}: {', '.join(map(str, stale[:5]))}")
    if not run.get('self') and run.get('status') != 'completed':
        out.append(f"{wf} run {rid}: status {run.get('status')!r}, not completed")
    return out


def judge_instance(conclusion, optional, candidate):
    """The verdict of one instance, by its conclusion alone."""
    if conclusion == 'success':
        return PASS, ''
    if conclusion in NOT_RUN:
        return (NOT_REQUESTED if optional else SKIPPED), str(conclusion or 'not run')
    if candidate:
        return WARN, f'candidate engine set: {conclusion}'
    return FAIL, str(conclusion)


def manifest_problems(cell, manifest, attempt, sha, pins, workflow_name):
    """Whether one manifest is the one of this cell in the attempt its job last ran in."""
    label = cell['name']
    out = []
    commit = (manifest.get('catquizlab') or {}).get('commit')
    if str(commit) != sha:
        out.append(f'{label}: manifest of plugin commit {commit}, not {sha}')
    if str(manifest.get('runattempt')) != str(attempt):
        out.append(f"{label}: manifest of attempt {manifest.get('runattempt')}, the job ran in attempt {attempt}")
    if workflow_name and manifest.get('workflow') != workflow_name:
        out.append(f"{label}: manifest of workflow {manifest.get('workflow')!r}, not {workflow_name!r}")
    branch = (manifest.get('moodle') or {}).get('branch')
    if cell.get('moodle') and branch != cell['moodle']:
        out.append(f"{label}: manifest of Moodle {branch}, the cell is {cell['moodle']}")
    engine = manifest.get('engine') or {}
    if not engine.get('local_catquiz'):
        out.append(f'{label}: manifest without local_catquiz')
    if cell['set'] == 'release':
        out += pin_problems(manifest, pins, line_of(cell.get('moodle') or branch))
    elif engine.get('set') != cell['set']:
        out.append(f"{label}: engine set {engine.get('set')!r}, the cell is {cell['set']!r}")
    return out


# --- the report ---------------------------------------------------------------------------------------------------

def evaluate(policy, specs, runs, manifests, sha, pins, campaign='release-report', inputs=None):
    """Judge every expected cell.

    :param policy: the parsed release-policy.json.
    :param specs: workflow file name -> the parsed workflow (or its jobs mapping).
    :param runs: workflow file name -> None (no finished run on the commit) or {'run', 'id', 'path', 'name',
        'head_sha', 'run_attempt', 'status', 'conclusion', 'self', 'jobs': [{'name', 'conclusion', 'run_attempt'}]}.
    :param manifests: the job manifests downloaded from those runs.
    :param sha: the commit judged.
    :param pins: the release pins (engine-pins.env as a dict).
    :param campaign: the acceptance campaign selected for this report.
    :param inputs: the report's inputs that decide cells: line, screenreader, reader_stack.
    :return: {'verdict': PASS|FAIL, 'cells': [...], 'problems': [...], 'warnings': [...]}.
    """
    inputs = dict(inputs or {})
    cells = []
    problems = list(pins_problems(pins, tuple(policy.get('pins') or REQUIRED_PINS)))
    warnings = []

    workflows = dict(policy.get('workflows', {}))
    wanted = selected_jobs(policy, campaign)
    report_jobs = set(policy.get('report', []))
    helpers = policy.get('helpers') or {}
    acceptance = jobs_of(specs.get('acceptance.yml'))
    if wanted:
        workflows['acceptance.yml'] = {'mandatory': wanted, 'optional': []}
    unselected = [k for k in acceptance if k not in report_jobs and k not in wanted
                  and k not in helpers.get('acceptance.yml', [])]
    for key in unselected:
        cells.append({'workflow': 'acceptance.yml', 'job': key, 'instance': '', 'verdict': NOT_REQUESTED,
                      'reason': f'campaign {campaign!r} selected' if wanted else 'no campaign selected'})

    used = set()
    for wf, rule in sorted(workflows.items()):
        spec = specs.get(wf) or {}
        workflow_name = spec.get('name') if isinstance(spec.get('jobs'), dict) else None
        jobs = jobs_of(spec)
        expected = expected_cells(policy, wf, spec, rule, inputs)
        run = runs.get(wf)
        if run is None:
            for cell in expected:
                blocking = cell['role'] == 'mandatory'
                cells.append({'workflow': wf, 'job': cell['job'], 'instance': cell.get('name', ''),
                              'verdict': MISSING if blocking else NOT_REQUESTED,
                              'reason': 'no finished run of this workflow on the commit'})
            continue
        for problem in run_problems(wf, run, sha, workflow_name):
            cells.append({'workflow': wf, 'job': '(run)', 'instance': f"run {run.get('run')}", 'verdict': FAIL,
                          'reason': problem})
        runjobs = run.get('jobs', [])
        byname = {}
        for index, rj in enumerate(runjobs):
            byname.setdefault(str(rj.get('name', '')), []).append(index)
        claimed = set()
        warned = set()
        for cell in expected:
            key, role = cell['job'], cell['role']
            if cell.get('missing_job'):
                cells.append({'workflow': wf, 'job': key, 'instance': '',
                              'verdict': MISSING if role == 'mandatory' else NOT_REQUESTED,
                              'reason': 'no such job in the workflow file'})
                continue
            found = byname.get(cell['name'], [])
            claimed.update(found)
            ran = [runjobs[i] for i in found if runjobs[i].get('conclusion') not in NOT_RUN]
            entry = {'workflow': wf, 'job': key, 'instance': cell['name'], 'role': role}
            mine = [m for m in manifests if cell['manifest'] is not None
                    and str(m.get('githubjob')) == key and str(m.get('runid')) == str(run.get('run'))
                    and str(m.get('job')) == cell['manifest']]
            for m in mine:
                used.add(id(m))
            if len(found) > 1:
                cells.append(dict(entry, verdict=FAIL, reason=f'{len(found)} instances of one cell in run '
                                                              f"{run.get('run')}"))
                continue
            if role == 'not_requested':
                if ran:
                    verdict, reason = judge_instance(ran[0].get('conclusion'), False, False)
                    cells.append(dict(entry, verdict=verdict, reason=reason + ' (ran, though not requested)'))
                else:
                    cells.append(dict(entry, verdict=NOT_REQUESTED, reason='not requested'))
                continue
            if not found:
                if role == 'mandatory':
                    cells.append(dict(entry, verdict=MISSING, reason=f"no job named {cell['name']!r} in run "
                                                                     f"{run.get('run')}"))
                elif role == 'candidate' and not cell['dynamic']:
                    warned.add(cell['name'])
                    cells.append(dict(entry, verdict=WARN, reason='candidate leg of a fixed matrix did not start'))
                else:
                    cells.append(dict(entry, verdict=NOT_REQUESTED,
                                      reason='candidate leg not started (identical with the pins)'
                                      if role == 'candidate' else 'not started'))
                continue
            instance = runjobs[found[0]]
            verdict, reason = judge_instance(instance.get('conclusion'), role == 'optional', role == 'candidate')
            if instance.get('status') not in (None, 'completed'):
                # Not finished: the report does not wait for it, and it is not passed.
                verdict = {'mandatory': MISSING, 'candidate': WARN}.get(role, NOT_REQUESTED)
                reason = f"not finished (status {instance.get('status')})"
            elif role == 'candidate' and verdict == SKIPPED:
                verdict, reason = WARN, f'candidate engine set: {reason}'
            if verdict == WARN:
                warned.add(cell['name'])
            # The manifest of the attempt the job last ran in; one of an earlier attempt of the same cell is superseded
            # (a resumed job), never counted, and two of the same attempt are a duplicate.
            attempt = instance.get('run_attempt')
            current = [m for m in mine if str(m.get('runattempt')) == str(attempt)]
            if verdict == PASS and cell['manifest'] is not None:
                if not mine:
                    verdict, reason = (WARN if role == 'candidate' else FAIL), 'no manifest of this cell'
                elif len(current) > 1 or (not current and len(mine) > 1):
                    verdict, reason = FAIL, f'{len(current) or len(mine)} manifests of one cell'
                else:
                    wrong = manifest_problems(cell, (current or mine)[0], attempt, sha, pins, workflow_name)
                    if wrong:
                        verdict = WARN if role == 'candidate' and cell['set'] != 'release' else FAIL
                        reason = '; '.join(wrong)
            elif len(current) > 1:
                verdict, reason = FAIL, f'{len(current)} manifests of one cell'
            cells.append(dict(entry, verdict=verdict, reason=reason))

        # Instances no cell expects: a stray leg is not counted as passed, and a failure anywhere in the run blocks.
        known = {k: jobs[k] for k in jobs}
        for index, rj in enumerate(runjobs):
            if index in claimed or rj.get('conclusion') in NOT_RUN:
                continue
            name = str(rj.get('name', ''))
            owner = next((k for k, j in known.items() if name_pattern(j.get('name') or k).match(name)), None)
            if owner in report_jobs or owner in helpers.get(wf, []) or (owner is not None and
                                                                     owner not in rule.get('mandatory', [])
                                                                     and owner not in rule.get('optional', [])):
                if rj.get('conclusion') != 'success':
                    cells.append({'workflow': wf, 'job': owner, 'instance': name, 'verdict': FAIL,
                                  'reason': f"{rj.get('conclusion')} (a job the gate depends on)"})
                continue
            if owner is None:
                if rj.get('conclusion') != 'success':
                    cells.append({'workflow': wf, 'job': '?', 'instance': name, 'verdict': FAIL,
                                  'reason': f"{rj.get('conclusion')} (a job the policy does not know)"})
                continue
            if 'candidate' in name and rj.get('conclusion') != 'success':
                warned.add(name)
                cells.append({'workflow': wf, 'job': owner, 'instance': name, 'verdict': WARN,
                              'reason': f"candidate engine set: {rj.get('conclusion')} (not an expected cell)"})
                continue
            cells.append({'workflow': wf, 'job': owner, 'instance': name, 'verdict': FAIL,
                          'reason': f"{rj.get('conclusion')}: an instance no expected cell names"})

        # The run's own conclusion: success, or a failure that only candidate legs account for.
        if not run.get('self') and not run.get('error'):
            conclusion = run.get('conclusion')
            failed = {str(j.get('name')) for j in runjobs if j.get('conclusion') not in NOT_RUN + ('success',)}
            if conclusion != 'success' and not (conclusion == 'failure' and failed and failed <= warned):
                cells.append({'workflow': wf, 'job': '(run)', 'instance': f"run {run.get('run')}", 'verdict': FAIL,
                              'reason': f'run concluded {conclusion!r}'})

    for manifest in manifests:
        if id(manifest) not in used:
            cells.append({'workflow': str(manifest.get('workflow')), 'job': str(manifest.get('githubjob')),
                          'instance': str(manifest.get('job')), 'verdict': FAIL,
                          'reason': f"manifest of run {manifest.get('runid')} that no expected cell names "
                                    f"(another campaign, job or run, or a duplicate)"})

    for cell in cells:
        if cell['verdict'] == WARN:
            warnings.append(f"{cell['workflow']} {cell['instance'] or cell['job']}: {cell['reason']}")
    blocking = [c for c in cells if c['verdict'] in BLOCKING]
    problems += [f"{c['workflow']} {c['instance'] or c['job']}: {c['verdict']} {c['reason']}".strip() for c in blocking]
    return {'commit': sha, 'campaign': campaign, 'inputs': inputs, 'pins': pins, 'verdict': FAIL if problems else PASS,
            'cells': cells, 'problems': problems, 'warnings': warnings}


GATE_WORKFLOWS = ('moodle-release.yml', 'worker-e2e.yml', 'ui-e2e.yml')
ACTIVE = ('queued', 'in_progress', 'waiting', 'requested', 'pending')


def normal_pins(pins):
    """Pins as a comparable dict (engine-pins.env read, or the dict a report recorded); None when there are none."""
    if isinstance(pins, dict):
        return {str(k): str(v) for k, v in pins.items() if v} or None
    return None


GATES = ('release', 'development')
NO_OP = ('duplicate', 'evidence')


def gate_policy(policy, required=GATE_WORKFLOWS):
    """The release policy restricted to the gate workflows: what the release report requires of them, cell by cell."""
    policy = dict(policy or {})
    policy['workflows'] = {wf: rule for wf, rule in dict(policy.get('workflows') or {}).items() if wf in required}
    return policy


def dispatch_check(gate_runs, acceptance_runs, sha, pins, campaign, inputs=None, required=GATE_WORKFLOWS,
                   self_run=None, policy=None, specs=None, manifests=None):
    """Whether one acceptance run may go on to measure now (#188 AK02/DoD02): the pre-dispatch contract, checked by the
    manual dispatch itself (acceptance.yml, job "Pre-dispatch check") before anything is measured or reported. It
    dispatches and polls nothing; the decision is said.

    gate_runs: {workflow file: run} — the latest run of each gate workflow on the commit as the API reads it (id, path,
    head_sha, run_attempt, status, conclusion, jobs). acceptance_runs: the runs of acceptance.yml on the commit, each with
    every input (from its run name), its pre-dispatch decision ('decision': dispatch, duplicate, evidence or blocked,
    from its pre-dispatch artifact) and, once completed, the release report it left ('report'). pins: engine-pins.env of
    the commit, as a dict. self_run: this run's own id (not its own duplicate). inputs: every input of this dispatch —
    gate, line, load_workers, release_runs, screenreader, reader_stack — all of which decide what "the same
    measurement" is.

    The gate (re-audit 16.12.2026 and rev2, #188 AK02): both judge the gate workflows by the release policy itself
    (evaluate(): every mandatory job and cell of each, skipped ones not passed, its manifest, the pins, the run's identity
    — policy, specs and manifests required, fail closed without them); a conclusion alone is never enough. "development"
    differs only in what it is: no release evidence, said as such. Concurrent dispatches of one measurement: the one
    with the lowest run id measures, the others are its duplicates — never all of them no-op.

    Blocked (fail closed): an unknown gate; every required gate workflow, not a subset — one missing, of another commit
    or workflow file, without its attempt or jobs, not completed or not green, and in the release gate any blocking
    cell; the release pins missing, partial or not commits; a green run of the same measurement whose report cannot be
    verified (no report, another commit, campaign, inputs or pins, not PASS). A duplicate: the same measurement queued
    or running. Not needed: the same measurement completed green with a verified PASS report of these pins — referenced
    as evidence. A run whose own check found a duplicate or evidence measured nothing: it counts for nothing (no
    evidence, no blocker). Runs of another commit, campaign or input count for nothing.
    """
    inputs = {k: str(v) for k, v in dict(inputs or {}).items()}
    out = {'dispatch': False, 'blockers': [], 'duplicates': [], 'evidence': [], 'notes': []}
    gate = inputs.get('gate', 'release')
    if gate not in GATES:
        out['blockers'].append(f'gate {gate!r}: not one of {", ".join(GATES)}')
    gate_runs = gate_runs or {}
    for wf in required:
        run = gate_runs.get(wf)
        if not run:
            out['blockers'].append(f'{wf}: no run on {sha}')
            continue
        problems = run_problems(wf, run, sha, None)
        if run.get('status') == 'completed' and run.get('conclusion') != 'success':
            problems.append(f"{wf} run {run.get('run')}: {run.get('conclusion')}, not success")
        if not run.get('jobs'):
            problems.append(f"{wf} run {run.get('run')}: its jobs were not read")
        out['blockers'] += problems
    unknown = sorted(set(gate_runs) - set(required))
    if unknown:
        out['blockers'].append(f"not a gate workflow: {', '.join(unknown)}")
    wanted = normal_pins(pins)
    out['blockers'] += pins_problems(wanted or {})
    if gate in GATES:
        # Both gates judge the gate runs cell by cell (re-audit rev2 16.12.2026, #188 AK02): a green conclusion is no
        # proof — Worker-E2E concludes success on a push with its end-to-end jobs skipped. Every mandatory job and cell
        # of the policy ran on this commit and attempt, exactly once and green (a skipped mandatory one is SKIPPED, not
        # passed), its manifest of this commit, run, attempt and pins where it writes one; optional ones (candidate
        # legs, cells not requested) are said, not required. The development gate differs only in what the measurement
        # is: no release evidence.
        if not policy or specs is None or manifests is None:
            out['blockers'].append(f'{gate} gate: the policy, the workflow files and the gate runs\' manifests were not '
                                   'all read')
        else:
            judged = evaluate(gate_policy(policy, required), {wf: specs.get(wf) for wf in required},
                              {wf: gate_runs.get(wf) for wf in required}, manifests, sha, wanted or {},
                              'release-report', {k: v for k, v in inputs.items()
                                                 if k in ('line', 'screenreader', 'reader_stack')})
            out['blockers'] += [f'{gate} gate: {p}' for p in judged['problems']]
            optional = sum(1 for c in judged['cells'] if c['verdict'] in (NOT_REQUESTED, WARN))
            out['notes'].append(f"{gate} gate: {sum(1 for c in judged['cells'] if c['verdict'] == PASS)} mandatory "
                                f"cell(s) PASS by the release policy, {optional} optional cell(s) not required")
    if gate == 'development':
        out['notes'].append('development gate: judged like the release gate — this measurement is no release '
                            'evidence')
    for run in acceptance_runs or []:
        if self_run is not None and str(run.get('run')) == str(self_run):
            continue
        given = {k: str(v) for k, v in dict(run.get('inputs') or {}).items()}
        if run.get('head_sha') != sha or given.pop('campaign', None) != campaign:
            continue
        if {k: given.get(k) for k in inputs} != inputs:
            continue
        if run.get('status') in ACTIVE:
            # Two dispatches of the same measurement started together each see the other active (re-audit rev2
            # 16.12.2026, #188): both deferring would measure nothing. The earlier run (the lower run id) measures; a
            # later one is its duplicate. Without its own id a check defers to any active run.
            if self_run is not None and str(self_run).isdigit() and str(run.get('run')).isdigit() \
                    and int(run.get('run')) > int(self_run):
                out['notes'].append(f"acceptance.yml run {run.get('run')}: {run.get('status')}, started after this one "
                                    f"— it defers to this one")
                continue
            out['duplicates'].append(f"acceptance.yml run {run.get('run')}: {run.get('status')}")
            continue
        if run.get('status') != 'completed' or run.get('conclusion') != 'success':
            continue
        if run.get('decision') in NO_OP:
            # Its own check measured nothing (a duplicate or existing evidence): green, and no evidence of anything.
            out['notes'].append(f"acceptance.yml run {run.get('run')}: measured nothing ({run.get('decision')})")
            continue
        report = run.get('report') or {}
        why = ('no release report read' if not report
               else f"report of {report.get('commit')}" if report.get('commit') != sha
               else f"report of campaign {report.get('campaign')}" if report.get('campaign') != campaign
               else 'report of other inputs' if any(str((report.get('inputs') or {}).get(k)) != v
                                                    for k, v in inputs.items())
               else 'report without pins' if normal_pins(report.get('pins')) is None
               else 'report of other pins' if normal_pins(report.get('pins')) != wanted
               else f"report {report.get('verdict')}" if report.get('verdict') != PASS else '')
        if why:
            out['blockers'].append(f"acceptance.yml run {run.get('run')}: green, its evidence not verified ({why})")
        else:
            out['evidence'].append(f"acceptance.yml run {run.get('run')}")
    out['dispatch'] = not out['blockers'] and not out['duplicates'] and not out['evidence']
    out['decision'] = ('blocked' if out['blockers'] else 'duplicate' if out['duplicates']
                       else 'evidence' if out['evidence'] else 'dispatch')
    return out


RUN_NAME = re.compile(r'(\w+)=(?:"([^"]*)"|(\S+))')


def run_name_inputs(title):
    """Every input a run name of acceptance.yml carries (#188 AK02): key=value or key="value with spaces"."""
    return {m.group(1): m.group(2) if m.group(2) is not None else m.group(3) for m in RUN_NAME.finditer(title or '')}


def read_pins(path):
    """engine-pins.env as a dict."""
    pins = {}
    with open(path) as handle:
        for line in handle:
            if '=' in line and not line.lstrip().startswith('#'):
                key, value = line.strip().split('=', 1)
                pins[key] = value
    return pins


def dispatch_main(argv):
    """release_policy.py --dispatch-check <gate-runs.json> <acceptance-runs.json> <sha> <pins.env> <campaign> <self run>
    [--policy=FILE --workflows=DIR --manifests=FILE] [key=value ...] (#188): exit 0 and "dispatch=true" when the
    measurement may go on; exit 0 and "dispatch=false" with "decision=duplicate|evidence" when it measures nothing; exit 1
    when blocked; exit 2 when it cannot be judged.
    """
    try:
        gate_path, acceptance_path, sha, pins_path, campaign, self_run = argv[2:8]
        options = dict(arg[2:].split('=', 1) for arg in argv[8:] if arg.startswith('--'))
        inputs = dict(arg.split('=', 1) for arg in argv[8:] if not arg.startswith('--'))
        policy = specs = manifests = None
        if 'policy' in options:
            import yaml
            policy = json.load(open(options['policy']))
            specs = {wf: yaml.safe_load(open(os.path.join(options['workflows'], wf))) or {} for wf in GATE_WORKFLOWS}
            manifests = json.load(open(options['manifests']))
        out = dispatch_check(json.load(open(gate_path)), json.load(open(acceptance_path)), sha, read_pins(pins_path),
                             campaign, inputs, self_run=self_run, policy=policy, specs=specs, manifests=manifests)
    except Exception as error:  # pylint: disable=broad-except
        print(f'Pre-dispatch check: ERROR — {type(error).__name__}: {error}')
        return 2
    for kind in ('blockers', 'duplicates', 'evidence', 'notes'):
        for line in out[kind]:
            print(f'{kind[:-1] if kind != "evidence" else kind}: {line}')
    print(f"decision={out['decision']}")
    print(f"dispatch={'true' if out['dispatch'] else 'false'}")
    return 1 if out['blockers'] else 0


def main(argv):
    """release_policy.py <policy.json> <workflows dir> <runs.json> <manifests.json> <sha> <pins.env> <campaign> <out>
    [key=value ...] (the report's inputs: line, screenreader, reader_stack).

    Exits 0 on PASS, 1 on FAIL, 2 when the report cannot be made — never 0 without a complete judgement.
    """
    try:
        import yaml
        policy_path, wfdir, runs_path, manifests_path, sha, pins_path, campaign, out = argv[1:9]
        inputs = dict(arg.split('=', 1) for arg in argv[9:])
        policy = json.load(open(policy_path))
        specs = {}
        for wf in set(policy.get('workflows', {})) | {'acceptance.yml'}:
            specs[wf] = yaml.safe_load(open(f'{wfdir}/{wf}')) or {}
        runs = json.load(open(runs_path))
        manifests = json.load(open(manifests_path))
        report = evaluate(policy, specs, runs, manifests, sha, read_pins(pins_path), campaign, inputs)
    except Exception as error:  # pylint: disable=broad-except
        print(f'Release report: ERROR — {type(error).__name__}: {error}')
        return 2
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
    sys.exit(dispatch_main(sys.argv) if sys.argv[1:2] == ['--dispatch-check'] else main(sys.argv))
