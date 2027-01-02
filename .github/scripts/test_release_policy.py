#!/usr/bin/env python3
"""The CI policy of #188 (DoD02), tested with synthetic runs and events — no workflow is started.

1. The release report (release_policy.py), fail closed: the expected cells computed from the workflow files (GitHub's
   matrix rules) and checked against the names and manifests of the 0.7.97 runs; complete and green passes; a missing
   leg while the others are green, a duplicate or wrong manifest, no / partial / wrong pins, a run of another workflow,
   commit or attempt, a requested screen reader or stack missing, a wrong campaign or line, a report whose exit status
   is lost in a pipe — each fails.
2. The triggers: which jobs a push, a pull request, a plain dispatch and a dispatch asking for a campaign or a screen
   reader start, read from the workflow files with their `if:` expressions evaluated.
3. The engine sets (engine-sets.py): candidate legs left out only where every head equals its release pin.

    python3 .github/scripts/test_release_policy.py
"""

import copy
import functools
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
GITHUB = os.path.dirname(HERE)
sys.path.insert(0, HERE)

import yaml  # noqa: E402

import release_policy as rp  # noqa: E402

ENGINE_SETS = {'__name__': 'engine_sets'}
with open(os.path.join(HERE, 'engine-sets.py')) as handle:
    exec(compile(handle.read(), 'engine-sets.py', 'exec'), ENGINE_SETS)  # pylint: disable=exec-used

SHA = 'a' * 40
PINS = {'LEGACY_CATQUIZ_SHA': '1' * 40, 'LEGACY_ADAPTIVEQUIZ_SHA': '2' * 40, 'LEGACY_CATMODEL_SHA': '3' * 40,
        'M5_CATQUIZ_SHA': '4' * 40, 'M5_ADAPTIVEQUIZ_SHA': '5' * 40, 'M5_CATMODEL_SHA': '6' * 40,
        'WUNDERBYTE_TABLE_SHA': '7' * 40}
STACKS = ('legacy', 'moodle5', 'moodle53')
RUN_IDS = {'moodle-release.yml': 101, 'worker-e2e.yml': 102, 'ui-e2e.yml': 103, 'acceptance.yml': 109}

# The manifest job names ("job") of the 0.7.97 release report (run 47519877490, artifact release-manifest): every one
# of them is a cell the policy expects, and every manifest cell it expects is one of them.
REAL_MANIFEST_JOBS = sorted(
    [f'release-phpunit {m} {p} {d}' for m, p in (('MOODLE_405_STABLE', '8.2'), ('MOODLE_405_STABLE', '8.3'),
                                                 ('MOODLE_502_STABLE', '8.3'), ('MOODLE_503_STABLE', '8.3'),
                                                 ('MOODLE_503_STABLE', '8.4')) for d in ('mariadb', 'pgsql')]
    + ['release-behat MOODLE_405_STABLE 8.2', 'release-behat MOODLE_502_STABLE 8.3',
       'release-behat MOODLE_503_STABLE 8.3']
    + [f'ui-e2e {s}' for s in STACKS] + [f'worker-e2e {s} {p}' for s in STACKS for p in ('release', 'candidate')]
    + [f'scheduler {d} {w}' for d in ('mariadb', 'pgsql') for w in (11, 25)]
    + [f'load {m}' for m in ('allsubs', 'classic', 'control', 'highestsub')]
    + [f'{k} {line}' for k in ('long-run-2500', 'long-run-twenty-1', 'long-run-twenty-2', 'long-run-twenty-3',
                               'long-run-twenty-4', 'long-run-retry', 'worker-admission', 'long-run-paired', 'long-run-failure',
                               'setup-recovery') for line in ('legacy', 'moodle53')]
    + ['readiness-adapters', 'trace cold', 'trace warm'] + [f'engine-session {s} {p}' for s in STACKS
                                                            for p in ('release', 'candidate')]
    + [f'engine-migration {s}' for s in STACKS]
    + [f'engine-bench {s} {p}' for s in ('legacy', 'moodle53') for p in ('previous', 'release')]
    + ['clara-bench after', 'clara-bench before'])


# The display names (status checks) of the gate jobs in the 0.7.97 runs of b5b9846f (Release CI 47519877539, Worker CI
# 47519877541, Interface end-to-end 47519877591; joblist of the release-manifest artifact of 47519877490): the release
# check names are kept (#188 AK05).
REAL_CHECK_NAMES = [
    "Behat (MOODLE_405_STABLE / PHP 8.2 / Chrome)",
    "Behat (MOODLE_502_STABLE / PHP 8.3 / Chrome)",
    "Behat (MOODLE_503_STABLE / PHP 8.3 / Chrome)",
    "CI complete (release)",
    "Interface end-to-end (legacy, release engine set)",
    "Interface end-to-end (moodle5, release engine set)",
    "Interface end-to-end (moodle53, release engine set)",
    "Issue 170 — benchmark gate: negative matrix, reference replay",
    "Lint / structure (PHP 8.2)",
    "Lint / structure (PHP 8.3)",
    "Moodle 5.2 → 5.3 in place, this commit (mariadb)",
    "Moodle 5.2 → 5.3 in place, this commit (pgsql)",
    "PHPUnit (MOODLE_405_STABLE / PHP 8.2 / mariadb)",
    "PHPUnit (MOODLE_405_STABLE / PHP 8.2 / pgsql)",
    "PHPUnit (MOODLE_405_STABLE / PHP 8.3 / mariadb)",
    "PHPUnit (MOODLE_405_STABLE / PHP 8.3 / pgsql)",
    "PHPUnit (MOODLE_502_STABLE / PHP 8.3 / mariadb)",
    "PHPUnit (MOODLE_502_STABLE / PHP 8.3 / pgsql)",
    "PHPUnit (MOODLE_503_STABLE / PHP 8.3 / mariadb)",
    "PHPUnit (MOODLE_503_STABLE / PHP 8.3 / pgsql)",
    "PHPUnit (MOODLE_503_STABLE / PHP 8.4 / mariadb)",
    "PHPUnit (MOODLE_503_STABLE / PHP 8.4 / pgsql)",
    "Upgrade 0.7.60 → this commit (MOODLE_405_STABLE / mariadb)",
    "Upgrade 0.7.60 → this commit (MOODLE_405_STABLE / pgsql)",
    "Upgrade 0.7.60 → this commit (MOODLE_502_STABLE / mariadb)",
    "Upgrade 0.7.60 → this commit (MOODLE_502_STABLE / pgsql)",
    "Upgrade 0.7.60 → this commit (MOODLE_503_STABLE / mariadb)",
    "Upgrade 0.7.60 → this commit (MOODLE_503_STABLE / pgsql)",
    "Worker end-to-end (legacy, candidate engine set)",
    "Worker end-to-end (legacy, release engine set)",
    "Worker end-to-end (moodle5, candidate engine set)",
    "Worker end-to-end (moodle5, release engine set)",
    "Worker end-to-end (moodle53, candidate engine set)",
    "Worker end-to-end (moodle53, release engine set)",
    "Worker syntax check",
    "Worker toolchain and unit tests",
]


@functools.lru_cache(maxsize=None)
def load(name):
    """A workflow file of this .github, parsed (once; the tests read it, they do not change it)."""
    with open(os.path.join(GITHUB, 'workflows', name)) as handle:
        return yaml.safe_load(handle)


def triggers(name):
    """The `on:` of a workflow (YAML reads the key as True)."""
    data = load(name)
    return data.get('on', data.get(True))


def read(path):
    """A file's text."""
    with open(path) as handle:
        return handle.read()


def write_json(path, data):
    """A JSON file."""
    with open(path, 'w') as handle:
        json.dump(data, handle)


def policy():
    """The repository's release policy."""
    with open(os.path.join(GITHUB, 'release-policy.json')) as handle:
        return json.load(handle)


def specs():
    """Every workflow the policy names, and acceptance.yml, parsed."""
    return {wf: load(wf) for wf in list(policy()['workflows']) + ['acceptance.yml']}


def all_campaign_jobs():
    """Every measurement job of acceptance.yml."""
    return [k for jobs in policy()['campaigns'].values() for k in jobs]


def cells_of(wf, inputs=None, campaign=None, roles=('mandatory',)):
    """The expected cells of a workflow, by role."""
    pol = policy()
    rule = pol['workflows'].get(wf) or {'mandatory': rp.selected_jobs(pol, campaign) if campaign else
                                        all_campaign_jobs(), 'optional': []}
    return [c for c in rp.expected_cells(pol, wf, load(wf), rule, inputs or {}) if c['role'] in roles]


def manifest_for(cell, rid, attempt=1):
    """The manifest a cell writes: this commit, run and attempt, its Moodle branch, its engine set; a release leg the
    release pins of its line."""
    moodle = cell['moodle'] or 'MOODLE_405_STABLE'
    line = rp.line_of(moodle)
    engine = {'set': cell['set']}
    for part, key in rp.PIN_PARTS:
        sha = PINS[f'{line}_{key}_SHA'] if cell['set'] == 'release' else 'f' * 40
        engine[part] = f'ref {sha} 2026120401'
    engine['local_wunderbyte_table'] = f"main {PINS['WUNDERBYTE_TABLE_SHA']} 2026120200"
    return {'job': cell['manifest'], 'workflow': load(cell['workflow'])['name'], 'githubjob': cell['job'],
            'runid': str(rid), 'runattempt': str(attempt), 'catquizlab': {'commit': SHA},
            'moodle': {'branch': moodle}, 'engine': engine}


def run_of(wf, names, attempt=1, own=False):
    """A finished run of a workflow on the commit whose jobs (display names) all succeeded."""
    jobs = [{'name': n, 'status': 'completed', 'conclusion': 'success', 'run_attempt': attempt} for n in names]
    return {'run': RUN_IDS[wf], 'id': RUN_IDS[wf], 'name': load(wf)['name'], 'path': f'.github/workflows/{wf}',
            'head_sha': SHA, 'run_attempt': attempt, 'status': 'in_progress' if own else 'completed',
            'conclusion': None if own else 'success', 'event': 'workflow_dispatch' if own else 'push', 'self': own,
            'jobs': jobs}


def green(campaign=None, inputs=None, candidates=False):
    """Runs of the gate workflows where every expected cell succeeded, and their manifests; with a campaign, the
    acceptance run (this report's own) with that campaign's cells."""
    runs = {}
    manifests = []
    roles = ('mandatory', 'candidate') if candidates else ('mandatory',)
    for wf in policy()['workflows']:
        cells = cells_of(wf, inputs, roles=roles)
        names = [c['name'] for c in cells]
        if wf == 'worker-e2e.yml':
            names.append('Engine sets of this run')
        runs[wf] = run_of(wf, names)
        if wf == 'ui-e2e.yml':
            asked = {c['job'] for c in cells}
            for key, name in (('screen-reader', 'Screen reader (nvda, ${{ matrix.stack }})'),
                              ('screen-reader-voiceover', "Screen reader (voiceover, ${{ inputs.reader_stack || 'legacy' }})")):
                if key not in asked:
                    runs[wf]['jobs'].append({'name': name, 'status': 'completed', 'conclusion': 'skipped',
                                             'run_attempt': 1})
        manifests += [manifest_for(c, RUN_IDS[wf]) for c in cells if c['manifest']]
    names = ['Selection']
    if campaign:
        cells = cells_of('acceptance.yml', inputs, campaign, roles=roles + ('candidate',))
        names += [c['name'] for c in cells]
        manifests += [manifest_for(c, RUN_IDS['acceptance.yml']) for c in cells if c['manifest']]
    runs['acceptance.yml'] = run_of('acceptance.yml', names, own=True)
    runs['acceptance.yml']['jobs'].append({'name': 'Release report (every mandatory cell of this commit, one file)',
                                           'status': 'in_progress', 'conclusion': None, 'run_attempt': 1})
    return runs, manifests


def judge(runs, manifests, campaign='release-report', pins=None, inputs=None):
    """The report for synthetic data."""
    return rp.evaluate(policy(), specs(), runs, manifests, SHA, PINS if pins is None else pins, campaign, inputs)


def job_of(runs, wf, prefix):
    """The first job of a run whose name begins so."""
    return next(j for j in runs[wf]['jobs'] if j['name'].startswith(prefix))


def verdicts(report, verdict):
    """The cells of a verdict."""
    return [c for c in report['cells'] if c['verdict'] == verdict]


class ExpectedCells(unittest.TestCase):
    """The cells are computed from the workflow files, exactly — not taken from what a run happens to contain."""

    def test_the_static_matrices_have_their_exact_cells(self):
        counts = {}
        for cell in cells_of('moodle-release.yml'):
            counts[cell['job']] = counts.get(cell['job'], 0) + 1
        self.assertEqual(counts, {'worker-check': 1, 'gate-selftest': 1, 'static-analysis': 2, 'lint': 2, 'phpunit': 10,
                                  'behat': 3, 'upgrade': 6, 'upgrade-moodle': 2, 'ci-complete': 1})
        analysis = sorted(c['name'] for c in cells_of('moodle-release.yml') if c['job'] == 'static-analysis')
        self.assertEqual(analysis, ['Static analysis (MOODLE_405_STABLE / PHP 8.2)',
                                    'Static analysis (MOODLE_503_STABLE / PHP 8.3)'])
        phpunit = sorted(c['name'] for c in cells_of('moodle-release.yml') if c['job'] == 'phpunit')
        self.assertIn('PHPUnit (MOODLE_503_STABLE / PHP 8.4 / pgsql)', phpunit)
        self.assertNotIn('PHPUnit (MOODLE_502_STABLE / PHP 8.2 / pgsql)', phpunit, 'excluded')

    def test_the_release_check_names_are_kept(self):
        mine = set()
        for wf in policy()['workflows']:
            mine |= {c['name'] for c in cells_of(wf, roles=('mandatory', 'candidate'))}
        mine.add('Engine sets of this run')
        self.assertEqual(sorted(mine & set(REAL_CHECK_NAMES)), sorted(REAL_CHECK_NAMES))
        self.assertEqual(len(REAL_CHECK_NAMES), 36)

    def test_the_required_checks_of_main_run_on_every_pull_request(self):
        # #188/#190: the ruleset of main requires these names (required-checks.json). Each must be a mandatory cell
        # (never a candidate or optional one, which may not appear), and its workflow must run on a pull request to main
        # without a path filter, so that a required name always appears — or the pull request stays blocked.
        here = os.path.dirname(os.path.abspath(__file__))
        with open(os.path.join(here, '..', 'required-checks.json'), encoding='utf-8') as f:
            required = json.load(f)['checks']
        names = {}
        for wf in policy()['workflows']:
            for c in cells_of(wf, roles=('mandatory',)):
                names[c['name']] = wf
        self.assertEqual([n for n in required if n not in names], [], 'a required check is no mandatory cell')
        for wf in sorted(set(names[n] for n in required)):
            on = load(wf).get(True, load(wf).get('on'))
            pr = on.get('pull_request', 'missing') if isinstance(on, dict) else 'missing'
            self.assertNotEqual(pr, 'missing', f'{wf} does not run on pull requests')
            pr = pr or {}
            self.assertTrue(not pr.get('branches') or 'main' in pr['branches'], f'{wf}: pull requests to main left out')
            self.assertNotIn('main', pr.get('branches-ignore', []), f'{wf}: pull requests to main left out')
            self.assertFalse(pr.get('paths') or pr.get('paths-ignore'), f'{wf}: a path filter can leave the check out')
        self.assertEqual(len(required), len(set(required)))

    def test_matrix_rules_of_github(self):
        matrix = {'a': [1, 2], 'b': ['x', 'y'], 'exclude': [{'a': 2, 'b': 'y'}],
                  'include': [{'a': 1, 'c': 'added'}, {'a': 3, 'b': 'z'}]}
        self.assertEqual(rp.expand_matrix(matrix), [{'a': 1, 'b': 'x', 'c': 'added'}, {'a': 1, 'b': 'y', 'c': 'added'},
                                                    {'a': 2, 'b': 'x'}, {'a': 3, 'b': 'z'}])
        self.assertEqual(rp.expand_matrix(None), [None])
        with self.assertRaises(rp.PolicyError):
            rp.expand_matrix({'a': '${{ fromJSON(x) }}'})

    def test_every_manifest_name_of_the_0797_runs_is_an_expected_cell_and_back(self):
        mine = set()
        for wf in list(policy()['workflows']) + ['acceptance.yml']:
            for cell in cells_of(wf, roles=('mandatory', 'candidate')):
                if cell['manifest']:
                    mine.add(cell['manifest'])
        self.assertEqual(sorted(mine), REAL_MANIFEST_JOBS)

    def test_the_run_time_matrices_follow_their_inputs(self):
        e2e = cells_of('worker-e2e.yml', roles=('mandatory',))
        self.assertEqual(sorted(c['name'] for c in e2e if c['job'] == 'e2e'),
                         [f'Worker end-to-end ({s}, release engine set)' for s in STACKS])
        # Four segments (re-audit 2026121800 6: the twenty of moodle53 need up to four).
        legacy = [c for c in cells_of('acceptance.yml', {'line': 'legacy'}, 'long-run-twenty')]
        self.assertEqual(len(legacy), 4)
        self.assertTrue(all(c['moodle'] == 'MOODLE_405_STABLE' for c in legacy))
        self.assertEqual(len(cells_of('acceptance.yml', {'line': 'both'}, 'long-run-twenty')), 8)
        m53 = cells_of('acceptance.yml', {'line': 'moodle53'}, 'long-run-twenty')
        self.assertEqual(sorted(c['job'] for c in m53), [f'long-run-twenty-{n}' for n in (1, 2, 3, 4)])
        self.assertTrue(all(c['moodle'] == 'MOODLE_503_STABLE' for c in m53))
        readers = cells_of('ui-e2e.yml', {'screenreader': 'both', 'reader_stack': 'all'})
        self.assertEqual(sorted(c['name'] for c in readers if c['job'].startswith('screen-reader')),
                         ['Screen reader (nvda, legacy)', 'Screen reader (nvda, moodle5)',
                          'Screen reader (nvda, moodle53)', 'Screen reader (voiceover, all)'])
        with self.assertRaises(rp.PolicyError):
            cells_of('acceptance.yml', {'line': 'moodle5'}, 'long-run-2500')

    def test_the_policys_run_time_cells_are_those_the_workflows_build(self):
        text = read(os.path.join(GITHUB, 'workflows', 'worker-e2e.yml'))
        for cell in policy()['dynamic']['needs.engine-sets.outputs.include']['cells'] + \
                policy()['dynamic']['needs.engine-sets.outputs.include']['candidates']:
            self.assertIn(f'"stack": "{cell["stack"]}", "pins": "{cell["pins"]}", "moodle": "{cell["moodle"]}"', text)
        select = '\n'.join(str(s.get('run', '')) for s in load('acceptance.yml')['jobs']['select']['steps'])
        for cells in policy()['dynamic']['needs.select.outputs.lines']['cells'].values():
            for cell in cells:
                self.assertIn(json.dumps(cell, separators=(',', ':')), select)

    def test_unknown_expressions_fail_closed(self):
        with self.assertRaises(rp.PolicyError):
            rp.display_name('x', {'name': 'X (${{ github.ref }})'}, {}, {})
        with self.assertRaises(rp.PolicyError):
            rp.display_name('x', {'name': 'X (${{ matrix.nope }})'}, {'stack': 'legacy'}, {})


FAKE_GH = r"""#!/usr/bin/env python3
import json, os, sys
data = json.load(open(os.environ['FAKE_GH_DATA']))
args = sys.argv[1:]
def arg(flag):
    return args[args.index(flag) + 1] if flag in args else None
if args[:2] == ['run', 'list']:
    rid = data['latest'].get(arg('--workflow'))
    print(rid if rid and arg('--commit') == data['sha'] else '')
elif args[:2] == ['run', 'download']:
    for i, manifest in enumerate(data['artifacts'].get(args[2], [])):
        d = os.path.join(arg('-D'), 'manifest-%d' % i)
        os.makedirs(d, exist_ok=True)
        json.dump(manifest, open(os.path.join(d, 'manifest-%d.json' % i), 'w'))
elif args[0] == 'api':
    path = [a for a in args[1:] if a.startswith('repos/')][0]
    rid = path.split('/runs/')[1].split('/')[0].split('?')[0]
    if rid not in data['runs']:
        sys.stderr.write('HTTP 404'); sys.exit(1)
    if '/jobs' in path:
        for job in data['runs'][rid]['jobs']:
            print(json.dumps(job))
    else:
        print(json.dumps({k: v for k, v in data['runs'][rid].items() if k != 'jobs'}))
else:
    sys.exit(2)
"""


class ReportJob(unittest.TestCase):
    """The report job of acceptance.yml end to end, with a stand-in for gh: the run ids passed or found, the run's
    identity read from the API, the manifests downloaded run by run, the report's exit status the job's."""

    def job(self, data, release_runs=''):
        """Both script steps of the job in a scratch directory; the second step's exit status and the runs read."""
        steps = load('acceptance.yml')['jobs']['manifest']['steps']
        gather = next(st for st in steps if str(st.get('name', '')).startswith('The runs of the gate workflows'))
        report = next(st for st in steps if st.get('name') == 'The release report, judged cell by cell')
        work = tempfile.mkdtemp()
        try:
            gh = os.path.join(work, 'plugin', '.github')
            os.makedirs(gh)
            for name in ('workflows', 'scripts', 'release-policy.json'):
                os.symlink(os.path.join(GITHUB, name), os.path.join(gh, name))
            with open(os.path.join(gh, 'engine-pins.env'), 'w') as handle:
                handle.write(''.join(f'{k}={v}\n' for k, v in PINS.items()))
            os.makedirs(os.path.join(work, 'bin'))
            with open(os.path.join(work, 'bin', 'gh'), 'w') as handle:
                handle.write(FAKE_GH)
            os.chmod(os.path.join(work, 'bin', 'gh'), 0o755)
            write_json(os.path.join(work, 'data.json'), data)
            env = dict(os.environ, PATH=os.path.join(work, 'bin') + os.pathsep + os.environ['PATH'],
                       FAKE_GH_DATA=os.path.join(work, 'data.json'), GITHUB_REPOSITORY='o/r', GITHUB_SHA=SHA,
                       GITHUB_RUN_ID=str(RUN_IDS['acceptance.yml']), GITHUB_RUN_ATTEMPT='1', RELEASE_RUNS=release_runs,
                       CAMPAIGN='release-report', LINE='both', SCREENREADER='none', READER_STACK='legacy')
            first = subprocess.run(['bash', '-e', '-c', gather['run']], cwd=work, env=env, capture_output=True,
                                   text=True, timeout=120)
            self.assertEqual(first.returncode, 0, first.stdout + first.stderr)
            second = subprocess.run(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', report['run']], cwd=work,
                                    env=env, capture_output=True, text=True, timeout=120)
            with open(os.path.join(work, 'runs.json')) as handle:
                runs = json.load(handle)
            return second.returncode, second.stdout + second.stderr, runs
        finally:
            shutil.rmtree(work)

    @staticmethod
    def data():
        """The gate runs of green(), as the API answers them."""
        runs, manifests = green()
        out = {'sha': SHA, 'latest': {}, 'runs': {}, 'artifacts': {}}
        for wf, run in runs.items():
            rid = str(run['run'])
            out['runs'][rid] = {k: v for k, v in run.items() if k not in ('run', 'self')}
            if wf != 'acceptance.yml':
                out['latest'][wf] = rid
            out['artifacts'][rid] = [m for m in manifests if m['runid'] == rid]
        return out

    def test_the_latest_runs_on_the_commit_pass(self):
        code, out, runs = self.job(self.data())
        self.assertEqual(code, 0, out)
        self.assertTrue(runs['acceptance.yml']['self'])
        self.assertEqual(runs['moodle-release.yml']['path'], '.github/workflows/moodle-release.yml')
        self.assertEqual(runs['moodle-release.yml']['run_attempt'], 1)

    def test_a_passed_run_id_of_another_workflow_fails(self):
        data = self.data()
        code, out, _ = self.job(data, f"moodle-release.yml={RUN_IDS['ui-e2e.yml']}")
        self.assertEqual(code, 1, out)
        self.assertIn('a run of .github/workflows/ui-e2e.yml, not .github/workflows/moodle-release.yml', out)

    def test_a_passed_run_id_that_does_not_exist_or_is_no_id_fails(self):
        code, out, runs = self.job(self.data(), 'worker-e2e.yml=777')
        self.assertEqual(code, 1, out)
        self.assertIn('could not be read', out)
        code, out, runs = self.job(self.data(), 'worker-e2e.yml=$(id)')
        self.assertEqual(code, 1, out)
        self.assertIsNone(runs['worker-e2e.yml'])

    def test_no_run_on_the_commit_is_missing_and_fails(self):
        data = self.data()
        data['latest'].pop('ui-e2e.yml')
        code, out, _ = self.job(data)
        self.assertEqual(code, 1, out)
        self.assertIn('MISSING', out)

    def test_a_manifest_downloaded_twice_fails(self):
        data = self.data()
        rid = str(RUN_IDS['worker-e2e.yml'])
        data['artifacts'][rid].append(copy.deepcopy(data['artifacts'][rid][0]))
        code, out, _ = self.job(data)
        self.assertEqual(code, 1, out)
        self.assertIn('2 manifests of one cell', out)


class Resume(unittest.TestCase):
    """A failed job can be re-run alone (#188 AK04): its artifacts replace those of its failed attempt, and no two cells
    upload a manifest under one name (an overwrite would hide a duplicate)."""

    def test_every_upload_of_the_gate_and_campaigns_overwrites_its_earlier_attempt(self):
        for wf in list(policy()['workflows']) + ['acceptance.yml']:
            for key, job in load(wf)['jobs'].items():
                for step in job.get('steps', []):
                    if 'upload-artifact' in str(step.get('uses', '')):
                        self.assertIs(step['with'].get('overwrite'), True, f'{wf} {key} {step["with"].get("name")}')

    def test_every_manifest_cell_uploads_under_a_name_of_its_own(self):
        seen = {}
        for wf in list(policy()['workflows']) + ['acceptance.yml']:
            jobs = load(wf)['jobs']
            for cell in cells_of(wf, {'line': 'both'}, roles=('mandatory', 'candidate')):
                if not cell['manifest']:
                    continue
                uploads = [st['with']['name'] for st in jobs[cell['job']]['steps']
                           if 'upload-artifact' in str(st.get('uses', '')) and
                           str(st['with'].get('name', '')).startswith('manifest-')]
                self.assertEqual(len(uploads), 1, cell['name'])
                name = rp.render(uploads[0], {'matrix': cell['values'] or {}, 'inputs': {}})
                self.assertNotIn(name, seen, f"{cell['name']} and {seen.get(name)}")
                seen[name] = cell['name']
        self.assertEqual(len(seen), len(REAL_MANIFEST_JOBS))


class ReleaseReport(unittest.TestCase):
    """The report: PASS only when every expected mandatory cell passed; everything else fails closed."""

    def assertFails(self, report, text=None):  # noqa: N802
        """FAIL, and the reason said."""
        self.assertEqual(report['verdict'], rp.FAIL)
        if text:
            self.assertTrue(any(text in p for p in report['problems']), (text, report['problems']))

    def test_complete_and_green_passes_and_what_was_not_asked_for_is_not_requested(self):
        report = judge(*green())
        self.assertEqual(report['verdict'], rp.PASS, report['problems'])
        acceptance = [c for c in report['cells'] if c['workflow'] == 'acceptance.yml']
        self.assertTrue(acceptance)
        self.assertTrue(all(c['verdict'] == rp.NOT_REQUESTED for c in acceptance))
        readers = [c for c in report['cells'] if c['job'].startswith('screen-reader')]
        self.assertTrue(readers)
        self.assertTrue(all(c['verdict'] == rp.NOT_REQUESTED for c in readers))
        # moodle-release.yml: 28 cells with the two static analysis legs (#190).
        self.assertEqual(len([c for c in report['cells'] if c['verdict'] == rp.PASS]), 28 + 4 + 3)

    # --- a missing leg -------------------------------------------------------------------------------------------

    def test_a_missing_workflow_run_fails(self):
        runs, manifests = green()
        runs['worker-e2e.yml'] = None
        manifests = [m for m in manifests if m['githubjob'] != 'e2e']
        report = judge(runs, manifests)
        self.assertFails(report)
        self.assertTrue(any(c['verdict'] == rp.MISSING and c['workflow'] == 'worker-e2e.yml' for c in report['cells']))

    def test_a_missing_leg_fails_while_the_other_legs_are_green(self):
        for wf, name in (('worker-e2e.yml', 'Worker end-to-end (moodle53, release engine set)'),
                         ('moodle-release.yml', 'PHPUnit (MOODLE_503_STABLE / PHP 8.4 / pgsql)'),
                         ('ui-e2e.yml', 'Interface end-to-end (moodle5, release engine set)'),
                         ('moodle-release.yml', 'Lint / structure (PHP 8.3)')):
            runs, manifests = green()
            runs[wf]['jobs'] = [j for j in runs[wf]['jobs'] if j['name'] != name]
            report = judge(runs, manifests)
            self.assertFails(report, f'MISSING no job named {name!r}')

    def test_a_leg_replaced_by_another_does_not_count(self):
        runs, manifests = green()
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (moodle53')['name'] = \
            'Worker end-to-end (moodle53, heads engine set)'
        self.assertFails(judge(runs, manifests), 'an instance no expected cell names')

    def test_one_cell_twice_fails(self):
        runs, manifests = green()
        runs['ui-e2e.yml']['jobs'].append(dict(job_of(runs, 'ui-e2e.yml', 'Interface end-to-end (legacy')))
        self.assertFails(judge(runs, manifests), '2 instances of one cell')

    def test_a_red_mandatory_job_fails_although_it_left_its_manifest(self):
        runs, manifests = green()
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end')['conclusion'] = 'failure'
        runs['worker-e2e.yml']['conclusion'] = 'failure'
        report = judge(runs, manifests)
        self.assertFails(report)
        self.assertTrue(any(c['verdict'] == rp.FAIL and c['job'] == 'e2e' for c in report['cells']))

    def test_a_skipped_cancelled_or_timed_out_mandatory_job_fails(self):
        for conclusion in ('skipped', 'cancelled', 'timed_out'):
            runs, manifests = green()
            job_of(runs, 'ui-e2e.yml', 'Interface end-to-end (legacy')['conclusion'] = conclusion
            self.assertFails(judge(runs, manifests))

    def test_an_unfinished_cell_is_missing_not_waited_for(self):
        runs, manifests = green(candidates=True)
        job = job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (legacy, release')
        job.update(status='in_progress', conclusion=None)
        runs['worker-e2e.yml'].update(status='in_progress', conclusion=None)
        report = judge(runs, manifests)
        self.assertFails(report, 'MISSING not finished (status in_progress)')
        self.assertFails(report, "status 'in_progress', not completed")
        runs, manifests = green(candidates=True)
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (legacy, candidate').update(status='queued', conclusion=None)
        report = judge(runs, manifests)
        self.assertTrue(any('not finished (status queued)' in w for w in report['warnings']))

    def test_a_failed_helper_job_fails(self):
        runs, manifests = green()
        job_of(runs, 'worker-e2e.yml', 'Engine sets')['conclusion'] = 'failure'
        self.assertFails(judge(runs, manifests), 'a job the gate depends on')

    # --- manifests -----------------------------------------------------------------------------------------------

    def test_a_missing_manifest_fails(self):
        runs, manifests = green()
        manifests = [m for m in manifests if m['job'] != 'worker-e2e moodle5 release']
        self.assertFails(judge(runs, manifests), 'no manifest of this cell')

    def test_a_duplicate_manifest_fails(self):
        runs, manifests = green()
        manifests.append(copy.deepcopy(next(m for m in manifests if m['job'] == 'ui-e2e moodle53')))
        self.assertFails(judge(runs, manifests), '2 manifests of one cell')

    def test_a_manifest_of_one_cell_does_not_stand_in_for_another(self):
        runs, manifests = green()
        manifests = [m for m in manifests if m['job'] != 'release-behat MOODLE_503_STABLE 8.3']
        manifests.append(dict(copy.deepcopy(next(m for m in manifests if m['githubjob'] == 'behat'))))
        report = judge(runs, manifests)
        self.assertFails(report, 'no manifest of this cell')

    def test_a_wrong_manifest_fails(self):
        changes = (
            (lambda m: m.update(job='release-phpunit MOODLE_405_STABLE 8.2 sqlite'), 'no expected cell names'),
            (lambda m: m.update(githubjob='behat'), 'no expected cell names'),
            (lambda m: m.update(runid='999'), 'no expected cell names'),
            (lambda m: m['catquizlab'].update(commit='b' * 40), 'manifest of plugin commit'),
            (lambda m: m.update(runattempt='2'), 'manifest of attempt 2'),
            (lambda m: m.pop('runattempt'), 'manifest of attempt None'),
            (lambda m: m.update(workflow='Worker CI'), "manifest of workflow 'Worker CI'"),
            (lambda m: m['moodle'].update(branch='MOODLE_502_STABLE'), 'manifest of Moodle MOODLE_502_STABLE'),
        )
        for change, text in changes:
            runs, manifests = green()
            change(next(m for m in manifests if m['job'] == 'release-phpunit MOODLE_405_STABLE 8.2 mariadb'))
            self.assertFails(judge(runs, manifests), text)

    def test_an_unreadable_manifest_fails(self):
        runs, manifests = green()
        manifests.append({'job': 'manifests/x/manifest-x.json', 'githubjob': None, 'runid': None, 'unreadable': 'x'})
        self.assertFails(judge(runs, manifests), 'no expected cell names')

    # --- pins ----------------------------------------------------------------------------------------------------

    def test_no_partial_or_wrong_pins_fail(self):
        runs, manifests = green()
        self.assertFails(judge(runs, manifests, pins={}), 'release pins: none')
        partial = {k: v for k, v in PINS.items() if not k.startswith('M5_')}
        self.assertFails(judge(runs, manifests, pins=partial), 'release pins: partial, missing M5_CATQUIZ_SHA')
        self.assertFails(judge(runs, manifests, pins=dict(PINS, LEGACY_CATMODEL_SHA='v1.2')), 'not a commit')
        self.assertFails(judge(runs, manifests, pins=dict(PINS, LEGACY_CATQUIZ_SHA='9' * 40)),
                         f"release pin {'9' * 40}")
        self.assertFails(judge(runs, manifests, pins=dict(PINS, WUNDERBYTE_TABLE_SHA='8' * 40)),
                         'local_wunderbyte_table')

    def test_a_release_leg_without_the_release_set_fails(self):
        changes = (
            (lambda e: e.pop('local_catquiz'), 'without local_catquiz'),
            (lambda e: e.update(set='candidate'), "engine set 'candidate' on a release leg"),
            (lambda e: e.update(set='heads'), "engine set 'heads' on a release leg"),
            (lambda e: e.update(set=None), 'engine set None on a release leg'),
            (lambda e: e.update(mod_adaptivequiz=None), 'mod_adaptivequiz not recorded'),
            (lambda e: e.update(adaptivequizcatmodel_catquiz=f"ref {'4' * 40} 1"), 'release pin'),
        )
        for change, text in changes:
            runs, manifests = green()
            change(next(m for m in manifests if m['job'] == 'ui-e2e legacy')['engine'])
            self.assertFails(judge(runs, manifests), text)

    def test_a_previous_or_candidate_leg_must_name_its_own_set(self):
        runs, manifests = green('engine-bench')
        self.assertEqual(judge(runs, manifests, 'engine-bench')['verdict'], rp.PASS)
        next(m for m in manifests if m['job'] == 'engine-bench legacy previous')['engine']['set'] = 'release'
        self.assertFails(judge(runs, manifests, 'engine-bench'), "engine set 'release', the cell is 'previous'")

    # --- run identity --------------------------------------------------------------------------------------------

    def test_a_run_of_another_workflow_commit_or_attempt_fails(self):
        changes = (
            (lambda r: r.update(path='.github/workflows/moodle-ci.yml'), 'a run of .github/workflows/moodle-ci.yml'),
            (lambda r: r.update(name='Moodle Plugin CI'), "workflow 'Moodle Plugin CI'"),
            (lambda r: r.update(head_sha='c' * 40), f"commit {'c' * 40}"),
            (lambda r: r.update(id=4711), 'the API answered for run 4711'),
            (lambda r: r['jobs'][0].update(run_attempt=2), 'job(s) not of attempts 1..1'),
            (lambda r: r['jobs'][0].pop('run_attempt'), 'job(s) not of attempts 1..1'),
            (lambda r: r.update(run_attempt=None), 'no run attempt'),
            (lambda r: r.update(status='in_progress'), "status 'in_progress'"),
            (lambda r: r.update(conclusion='cancelled'), "run concluded 'cancelled'"),
            (lambda r: r.update(conclusion='failure'), "run concluded 'failure'"),
            (lambda r: r.update(error='HTTP 404'), 'could not be read'),
        )
        for change, text in changes:
            runs, manifests = green()
            change(runs['moodle-release.yml'])
            self.assertFails(judge(runs, manifests), text)

    def test_a_resumed_run_counts_each_job_at_its_own_attempt(self):
        """Re-run failed jobs (the resume after a preflight or artifact error): the jobs that had passed keep attempt 1,
        the re-run one is at 2 and needs the manifest of attempt 2; the manifest of its failed attempt is superseded."""
        runs, manifests = green()
        run = runs['ui-e2e.yml']
        run['run_attempt'] = 2
        job_of(runs, 'ui-e2e.yml', 'Interface end-to-end (moodle5')['run_attempt'] = 2
        self.assertFails(judge(runs, manifests), 'manifest of attempt 1, the job ran in attempt 2')
        again = copy.deepcopy(next(m for m in manifests if m['job'] == 'ui-e2e moodle5'))
        again['runattempt'] = '2'
        report = judge(runs, manifests + [again])
        self.assertEqual(report['verdict'], rp.PASS, report['problems'])
        self.assertFails(judge(runs, manifests + [again, copy.deepcopy(again)]), '2 manifests of one cell')
        run['run_attempt'] = 1
        self.assertFails(judge(runs, manifests + [again]), 'job(s) not of attempts 1..1')

    # --- candidates ----------------------------------------------------------------------------------------------

    def test_a_failed_candidate_leg_warns_and_does_not_block(self):
        runs, manifests = green(candidates=True)
        self.assertEqual(judge(runs, manifests)['verdict'], rp.PASS)
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (legacy, candidate')['conclusion'] = 'failure'
        runs['worker-e2e.yml']['conclusion'] = 'failure'
        report = judge(runs, manifests)
        self.assertEqual(report['verdict'], rp.PASS, report['problems'])
        self.assertTrue(report['warnings'])

    def test_candidate_legs_left_out_are_not_requested_and_a_red_release_leg_is_not_excused(self):
        report = judge(*green())
        left = [c for c in report['cells'] if c.get('role') == 'candidate']
        self.assertEqual(len(left), 3)
        self.assertTrue(all(c['verdict'] == rp.NOT_REQUESTED for c in left))
        runs, manifests = green(candidates=True)
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (legacy, candidate')['conclusion'] = 'failure'
        job_of(runs, 'worker-e2e.yml', 'Worker end-to-end (legacy, release')['conclusion'] = 'failure'
        runs['worker-e2e.yml']['conclusion'] = 'failure'
        self.assertFails(judge(runs, manifests))

    # --- screen readers ------------------------------------------------------------------------------------------

    def test_a_reader_asked_for_and_failed_fails(self):
        inputs = {'screenreader': 'nvda', 'reader_stack': 'legacy'}
        runs, manifests = green(inputs=inputs)
        self.assertEqual(judge(runs, manifests, inputs=inputs)['verdict'], rp.PASS)
        job_of(runs, 'ui-e2e.yml', 'Screen reader (nvda')['conclusion'] = 'failure'
        runs['ui-e2e.yml']['conclusion'] = 'failure'
        self.assertFails(judge(runs, manifests, inputs=inputs))

    def test_a_requested_reader_or_stack_missing_fails(self):
        inputs = {'screenreader': 'both', 'reader_stack': 'all'}
        runs, manifests = green(inputs=inputs)
        self.assertEqual(judge(runs, manifests, inputs=inputs)['verdict'], rp.PASS)
        runs['ui-e2e.yml']['jobs'] = [j for j in runs['ui-e2e.yml']['jobs'] if j['name'] != 'Screen reader (nvda, moodle53)']
        self.assertFails(judge(runs, manifests, inputs=inputs), "no job named 'Screen reader (nvda, moodle53)'")
        runs, manifests = green(inputs={'screenreader': 'nvda'})
        self.assertFails(judge(runs, manifests, inputs={'screenreader': 'voiceover'}),
                         "no job named 'Screen reader (voiceover, legacy)'")
        runs, manifests = green()
        self.assertFails(judge(runs, manifests, inputs={'screenreader': 'nvda', 'reader_stack': 'moodle5'}),
                         "no job named 'Screen reader (nvda, moodle5)'")

    def test_a_reader_not_requested_is_not_requested_not_pass(self):
        report = judge(*green())
        readers = [c for c in report['cells'] if c['job'].startswith('screen-reader')]
        self.assertEqual({c['verdict'] for c in readers}, {rp.NOT_REQUESTED})
        with self.assertRaises(rp.PolicyError):
            judge(*green(), inputs={'screenreader': 'jaws'})

    # --- campaigns -----------------------------------------------------------------------------------------------

    def test_a_campaign_asked_for_must_have_run_green(self):
        runs, manifests = green('long-run-twenty')
        self.assertEqual(judge(runs, manifests, 'long-run-twenty')['verdict'], rp.PASS)
        report = judge(runs, manifests, 'long-run-twenty')
        self.assertEqual(len([c for c in report['cells'] if c['workflow'] == 'acceptance.yml'
                              and c['verdict'] == rp.PASS]), 8)
        job_of(runs, 'acceptance.yml', 'Issue 172 — twenty classical sittings of 2502 items at once, segment 4 of 4 '
                                       '(moodle53')['conclusion'] = 'failure'
        self.assertFails(judge(runs, manifests, 'long-run-twenty'))
        # The fourth segment is a cell of its own: a run without it is not a PASS.
        runs, manifests = green('long-run-twenty')
        runs['acceptance.yml']['jobs'] = [j for j in runs['acceptance.yml']['jobs']
                                          if 'segment 4 of 4 (moodle53' not in j['name']]
        self.assertFails(judge(runs, manifests, 'long-run-twenty'))
        runs, manifests = green()
        self.assertFails(judge(runs, manifests, 'long-run-twenty'), 'MISSING')
        with self.assertRaises(ValueError):
            judge(runs, manifests, 'all')

    def test_a_wrong_campaign_fails(self):
        runs, manifests = green('scheduler')
        report = judge(runs, manifests, 'load')
        self.assertFails(report, 'MISSING')
        self.assertFails(report, 'no expected cell names')

    def test_a_wrong_line_fails(self):
        runs, manifests = green('long-run-2500', {'line': 'both'})
        self.assertEqual(judge(runs, manifests, 'long-run-2500', inputs={'line': 'both'})['verdict'], rp.PASS)
        self.assertFails(judge(runs, manifests, 'long-run-2500', inputs={'line': 'legacy'}),
                         'an instance no expected cell names')
        runs, manifests = green('long-run-2500', {'line': 'legacy'})
        self.assertFails(judge(runs, manifests, 'long-run-2500', inputs={'line': 'both'}), 'MISSING')

    def test_a_campaigns_manifest_without_a_campaign_fails(self):
        runs, manifests = green('trace')
        self.assertFails(judge(runs, manifests), 'no expected cell names')

    def test_names_that_begin_alike_are_kept_apart(self):
        pattern = rp.name_pattern('Issue 172 — one classical sitting of 2502 items (${{ matrix.line }})')
        self.assertTrue(pattern.match('Issue 172 — one classical sitting of 2502 items (legacy)'))
        self.assertFalse(pattern.match('Issue 172 — one classical sitting of 2502 items (legacy) again'))
        plain = rp.name_pattern('Release manifest')
        self.assertTrue(plain.match('Release manifest'))
        self.assertTrue(plain.match('Release manifest (a, b)'))
        self.assertFalse(plain.match('Release manifest of this job'))
        s = load('acceptance.yml')['jobs']
        twenty2 = [c['name'] for c in cells_of('acceptance.yml', {}, 'long-run-twenty') if c['job'] == 'long-run-twenty-2']
        self.assertEqual(rp.instances_of('long-run-twenty-1', s['long-run-twenty-1'], [{'name': n} for n in twenty2]),
                         [], 'segment 2 is not counted as segment 1')


class PipelineExit(unittest.TestCase):
    """The report step of acceptance.yml, run as GitHub runs it: its exit status survives the pipe to tee."""

    def step(self):
        """The step's script."""
        steps = load('acceptance.yml')['jobs']['manifest']['steps']
        return next(s for s in steps if s.get('name') == 'The release report, judged cell by cell')

    def run_step(self, runs, manifests, pins, shell):
        """The step in a scratch directory with plugin/.github of this tree; its exit status."""
        work = tempfile.mkdtemp()
        try:
            gh = os.path.join(work, 'plugin', '.github')
            os.makedirs(gh)
            for name in ('workflows', 'scripts', 'release-policy.json'):
                os.symlink(os.path.join(GITHUB, name), os.path.join(gh, name))
            with open(os.path.join(gh, 'engine-pins.env'), 'w') as handle:
                handle.write(''.join(f'{k}={v}\n' for k, v in pins.items()))
            if runs is not None:
                write_json(os.path.join(work, 'runs.json'), runs)
            write_json(os.path.join(work, 'manifests.json'), manifests)
            env = dict(os.environ, GITHUB_SHA=SHA, CAMPAIGN='release-report', LINE='both', SCREENREADER='none',
                       READER_STACK='legacy')
            done = subprocess.run(shell + ['-c', self.step()['run']], cwd=work, env=env, capture_output=True,
                                  text=True, timeout=120)
            report = os.path.join(work, 'release-report.txt')
            tee = read(report) if os.path.exists(report) else ''
            return done.returncode, done.stdout + done.stderr, tee
        finally:
            shutil.rmtree(work)

    def test_the_step_sets_pipefail_and_checks_pipestatus(self):
        step = self.step()
        self.assertEqual(step.get('shell'), 'bash')
        self.assertIn('set -o pipefail', step['run'])
        self.assertIn('PIPESTATUS', step['run'])
        self.assertIn('| tee release-report.txt', step['run'])
        self.assertEqual(load('acceptance.yml')['jobs']['manifest'].get('timeout-minutes'), 20)

    def test_a_failed_report_fails_the_step_despite_tee(self):
        runs, manifests = green()
        runs['ui-e2e.yml'] = None
        for shell in (['bash', '-e'], ['bash', '--noprofile', '--norc', '-eo', 'pipefail']):
            code, out, tee = self.run_step(runs, manifests, PINS, shell)
            self.assertNotEqual(code, 0, out)
            self.assertIn('Release report: FAIL', tee)

    def test_a_report_that_cannot_be_made_fails_the_step(self):
        code, out, tee = self.run_step(None, [], PINS, ['bash', '-e'])
        self.assertNotEqual(code, 0, out)
        self.assertIn('Release report: ERROR', tee)

    def test_a_green_report_passes_the_step(self):
        runs, manifests = green()
        code, out, tee = self.run_step(runs, manifests, PINS, ['bash', '-e'])
        self.assertEqual(code, 0, out)
        self.assertIn('Release report: PASS', tee)

    def test_the_old_step_lost_the_exit_status(self):
        """The step as 0.7.98 had it (no pipefail, default shell bash -e) passes a failed report: the gap closed."""
        runs, manifests = green()
        runs['ui-e2e.yml'] = None
        old = ('python3 plugin/.github/scripts/release_policy.py plugin/.github/release-policy.json '
               'plugin/.github/workflows runs.json manifests.json "$GITHUB_SHA" plugin/.github/engine-pins.env '
               '"$CAMPAIGN" release-report.json | tee release-report.txt')
        step = self.step

        def patched():
            return {'run': old}
        self.step = patched
        try:
            code, _, tee = self.run_step(runs, manifests, PINS, ['bash', '-e'])
        finally:
            self.step = step
        self.assertEqual(code, 0, 'without pipefail the pipe reports tee')
        self.assertIn('Release report: FAIL', tee)


class Expression:
    """A small evaluator of the GitHub expressions the workflows use in `if:` and `cancel-in-progress`: literals,
    contexts, ==, !=, &&, ||, !, parentheses and the status functions."""

    TOKEN = re.compile(r"\s*(==|!=|&&|\|\||!|\(|\)|'(?:[^']|'')*'|[A-Za-z_][A-Za-z0-9_.\-]*\(\)|"
                       r"[A-Za-z_][A-Za-z0-9_.\-]*|\d+)")

    def __init__(self, context):
        self.context = context
        self.tokens = []
        self.pos = 0

    def value(self, name):
        """A literal or a context value."""
        if name in ('true', 'false'):
            return name == 'true'
        if name == 'null':
            return None
        node = self.context
        for part in name.split('.'):
            node = node.get(part) if isinstance(node, dict) else None
        return node

    def evaluate(self, text):
        """The expression's truth."""
        if isinstance(text, bool):
            return text
        text = str(text).strip()
        text = re.sub(r'^\$\{\{(.*)\}\}$', r'\1', text, flags=re.S).strip()
        self.tokens = self.TOKEN.findall(text)
        self.pos = 0
        result = self.parse_or()
        if self.pos != len(self.tokens):
            raise ValueError(f'cannot read {text!r} at {self.tokens[self.pos:]}')
        return bool(result)

    def peek(self):
        """The next token."""
        return self.tokens[self.pos] if self.pos < len(self.tokens) else None

    def take(self):
        """The next token, consumed."""
        token = self.tokens[self.pos]
        self.pos += 1
        return token

    def parse_or(self):
        """a || b."""
        left = self.parse_and()
        while self.peek() == '||':
            self.take()
            right = self.parse_and()
            left = left or right
        return left

    def parse_and(self):
        """a && b."""
        left = self.parse_cmp()
        while self.peek() == '&&':
            self.take()
            right = self.parse_cmp()
            left = left and right
        return left

    def parse_cmp(self):
        """a == b, a != b (GitHub compares strings without case)."""
        left = self.parse_unary()
        while self.peek() in ('==', '!='):
            op = self.take()
            right = self.parse_unary()
            same = str('' if left is None else left).lower() == str('' if right is None else right).lower()
            left = same if op == '==' else not same
        return left

    def parse_unary(self):
        """!a, (a), a literal, a context or a status function."""
        if self.peek() == '!':
            self.take()
            return not self.parse_unary()
        if self.peek() == '(':
            self.take()
            value = self.parse_or()
            if self.take() != ')':
                raise ValueError('unbalanced')
            return value
        token = self.take()
        if token.startswith("'"):
            return token[1:-1].replace("''", "'")
        if token.endswith('()'):
            return {'cancelled()': False, 'always()': True, 'success()': True, 'failure()': False}[token]
        if token.isdigit():
            return int(token)
        return self.value(token)


def started(workflow, event, inputs=None, ref='refs/heads/main', base='main'):
    """The jobs an event starts in a workflow: [] when the workflow does not listen to it; otherwise the jobs whose
    `if` holds, given which of their needs ran."""
    on = triggers(workflow)
    listens = on if isinstance(on, dict) else {t: None for t in (on if isinstance(on, list) else [on])}
    if event not in listens:
        return []
    values = {}
    if event == 'workflow_dispatch':
        for name, spec in ((listens.get('workflow_dispatch') or {}).get('inputs') or {}).items():
            values[name] = spec.get('default', '')
        values.update(inputs or {})
    jobs = load(workflow)['jobs']
    ran = {}
    for _ in range(len(jobs) + 1):
        for key, job in jobs.items():
            if key in ran:
                continue
            needs = job.get('needs') or []
            needs = [needs] if isinstance(needs, str) else needs
            if any(n not in ran for n in needs):
                continue
            context = {'github': {'event_name': event, 'ref': ref, 'base_ref': base}, 'inputs': values,
                       # A pre-dispatch check that ran said dispatch (#188): its blocking is tested in DispatchCheck.
                       'needs': {n: {'result': 'success' if ran[n] else 'skipped',
                                     'outputs': {'dispatch': 'true' if ran[n] else ''}} for n in needs}}
            condition = job.get('if', True)
            # Without a status function in its `if`, a job whose needs did not all succeed is skipped.
            gate = all(ran[n] for n in needs) or 'cancelled()' in str(condition) or 'always()' in str(condition)
            ran[key] = gate and Expression(context).evaluate(condition)
    return sorted(k for k, v in ran.items() if v)


class Triggers(unittest.TestCase):
    """What starts what (#188, operator decision 05.12.2026)."""

    def test_no_push_pull_request_or_schedule_starts_a_measurement(self):
        for event in ('push', 'pull_request', 'schedule', 'workflow_run'):
            self.assertEqual(started('acceptance.yml', event), [], event)
        self.assertEqual(list(triggers('acceptance.yml')), ['workflow_dispatch'])

    def test_a_plain_dispatch_reports_and_measures_nothing(self):
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch'), ['manifest', 'precheck', 'select'])
        inputs = triggers('acceptance.yml')['workflow_dispatch']['inputs']
        self.assertEqual(inputs['campaign']['default'], 'release-report')
        self.assertNotIn('all', inputs['campaign']['options'])

    def test_a_dispatch_runs_the_campaign_asked_for_and_nothing_beside_it(self):
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'long-run-twenty'}),
                         ['long-run-twenty-1', 'long-run-twenty-2', 'long-run-twenty-3', 'long-run-twenty-4', 'manifest',
                      'precheck',
                          'select'])
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'worker-admission'}),
                         ['manifest', 'precheck', 'select', 'worker-admission'])
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'clara-bench'}),
                         ['clara-bench', 'clara-report', 'manifest', 'precheck', 'select'])

    def test_every_campaign_of_the_policy_is_a_choice_and_starts_exactly_its_jobs(self):
        options = triggers('acceptance.yml')['workflow_dispatch']['inputs']['campaign']['options']
        families = policy()['campaigns']
        self.assertEqual(sorted(options), sorted(['release-report'] + list(families)))
        for campaign, jobs in families.items():
            got = started('acceptance.yml', 'workflow_dispatch', {'campaign': campaign})
            self.assertEqual(sorted(set(got) - {'manifest', 'select', 'precheck'}), sorted(jobs), campaign)
        measured = set(load('acceptance.yml')['jobs']) - {'manifest', 'select', 'precheck'}
        self.assertEqual(measured, {j for jobs in families.values() for j in jobs}, 'every job belongs to a campaign')

    def test_manual_campaigns_are_never_cancelled_in_progress(self):
        concurrency = load('acceptance.yml')['concurrency']
        self.assertIs(concurrency['cancel-in-progress'], False)
        self.assertIn('inputs.campaign', concurrency['group'])

    def test_the_report_needs_every_measurement_and_waits_for_nothing(self):
        report = load('acceptance.yml')['jobs']['manifest']
        self.assertEqual(set(report['needs']), set(load('acceptance.yml')['jobs']) - {'manifest', 'precheck'})
        script = '\n'.join(str(step.get('run', '')) for step in report['steps'])
        self.assertNotIn('sleep', script)
        self.assertNotIn('--event', script, 'push and pull request runs count as well')

    def test_no_workflow_promotes_pins_or_writes_to_the_repository(self):
        """One pin freeze per round, by hand (#188 AK03): no job writes a pins file, commits, pushes or may write. One job
        may, to create the GitHub release: it checks nothing out and runs no code of the repository."""
        names = sorted(f for f in os.listdir(os.path.join(GITHUB, 'workflows')) if f.endswith('.yml'))
        writes = re.compile(r'>>?\s*\S*engine-pins\S*\.env|\b(cp|mv|tee|install|sed\s+-i)\b[^\n]*engine-pins\S*\.env')
        for name in names:
            text = read(os.path.join(GITHUB, 'workflows', name))
            self.assertIsNone(writes.search(text), name)
            self.assertNotIn('git push', text, name)
            self.assertNotIn('git commit', text, name)
            if name != 'release-artefact.yml':
                self.assertNotRegex(text, r'contents:\s*write', name)
        artefact = load('release-artefact.yml')
        self.assertEqual({}, artefact['permissions'])
        self.assertEqual(['publish'], [name for name, job in artefact['jobs'].items()
                                       if job['permissions'].get('contents') == 'write'])
        publish = artefact['jobs']['publish']
        self.assertEqual("github.ref_type == 'tag'", publish['if'])
        self.assertEqual(['artefact', 'install'], publish['needs'])
        self.assertNotIn('actions/checkout', str(publish['steps']))

    def test_screen_readers_run_only_when_asked_for(self):
        self.assertEqual(started('ui-e2e.yml', 'push'), ['ui-e2e'])
        self.assertEqual(started('ui-e2e.yml', 'pull_request'), ['ui-e2e'])
        self.assertEqual(started('ui-e2e.yml', 'workflow_dispatch'), ['ui-e2e'])
        self.assertEqual(started('ui-e2e.yml', 'workflow_dispatch', {'screenreader': 'nvda'}),
                         ['screen-reader', 'ui-e2e'])
        self.assertEqual(started('ui-e2e.yml', 'workflow_dispatch', {'screenreader': 'voiceover'}),
                         ['screen-reader-voiceover', 'ui-e2e'])
        self.assertEqual(started('ui-e2e.yml', 'workflow_dispatch', {'screenreader': 'both'}),
                         ['screen-reader', 'screen-reader-voiceover', 'ui-e2e'])
        self.assertEqual(triggers('ui-e2e.yml')['workflow_dispatch']['inputs']['screenreader']['default'], 'none')

    def test_the_regular_gate_still_runs_on_push_and_pull_request(self):
        for event in ('push', 'pull_request'):
            self.assertIn('ci-complete', started('moodle-release.yml', event))
            self.assertIn('e2e', started('worker-e2e.yml', event))
            self.assertIn('ui-e2e', started('ui-e2e.yml', event))
        self.assertIn('ci-complete', started('moodle-ci.yml', 'push', ref='refs/heads/topic'))

    def test_ci_complete_needs_and_checks_every_job_of_its_workflow(self):
        # 2026120900 (#188 AK02/DoD02): "CI complete" left lint-php and lint-structure out.
        for name in ('moodle-ci.yml', 'moodle-release.yml'):
            jobs = load(name)['jobs']
            complete = jobs['ci-complete']
            others = sorted(job for job in jobs if job != 'ci-complete')
            self.assertEqual(sorted(complete['needs']), others, name)
            self.assertEqual(complete.get('if'), 'always()', name)
            script = '\n'.join(str(step.get('run', '')) for step in complete['steps'])
            for job in others:
                self.assertIn('${{ needs.%s.result }}' % job, script, name + ': ' + job)
            expected = '-'.join(['success'] * len(others))
            self.assertIn('"%s"' % expected, script, name)

    def test_historical_load_steps_run_only_when_asked_for(self):
        guarded = 0
        for step in load('worker-e2e.yml')['jobs']['e2e']['steps']:
            name = str(step.get('name', ''))
            if 'Issue 100' in name or 'historical' in name:
                guarded += 1
                condition = step.get('if', True)
                self.assertFalse(Expression({'github': {'event_name': 'push'}, 'inputs': {}}).evaluate(condition), name)
                self.assertFalse(Expression({'github': {'event_name': 'workflow_dispatch'},
                                             'inputs': {'historical': False}}).evaluate(condition), name)
                self.assertTrue(Expression({'github': {'event_name': 'workflow_dispatch'},
                                            'inputs': {'historical': True}}).evaluate(condition), name)
        self.assertEqual(guarded, 2)

    def test_a_release_run_on_main_is_not_cancelled_by_the_next_push(self):
        for wf in ('worker-e2e.yml', 'ui-e2e.yml'):
            value = load(wf)['concurrency']['cancel-in-progress']
            self.assertFalse(Expression({'github': {'ref': 'refs/heads/main'}}).evaluate(value), wf)
            self.assertTrue(Expression({'github': {'ref': 'refs/heads/topic'}}).evaluate(value), wf)


class EngineSets(unittest.TestCase):
    """Candidate legs only where the heads differ (#188 AK03)."""

    MATRIX = [{'stack': s, 'pins': p} for s in STACKS for p in ('release', 'candidate')]

    @staticmethod
    def heads(**changes):
        """Heads equal to the pins, but for the changes."""
        out = {k[:-4]: v for k, v in PINS.items() if k.endswith('_SHA') and not k.startswith('WUNDERBYTE')}
        out['TABLE'] = PINS['WUNDERBYTE_TABLE_SHA']
        out.update(changes)
        return out

    def legs(self, heads):
        """The legs run for these heads."""
        decisions = ENGINE_SETS['decide'](PINS, {}, heads)
        return [(leg['stack'], leg['pins']) for leg in ENGINE_SETS['select'](copy.deepcopy(self.MATRIX), decisions)]

    def test_identical_heads_leave_the_candidate_legs_out(self):
        self.assertEqual(self.legs(self.heads()), [(s, 'release') for s in STACKS])

    def test_a_moved_head_runs_the_candidate_legs_of_its_line(self):
        legs = self.legs(self.heads(M5_CATQUIZ='9' * 40))
        self.assertIn(('moodle5', 'candidate'), legs)
        self.assertIn(('moodle53', 'candidate'), legs)
        self.assertNotIn(('legacy', 'candidate'), legs)

    def test_heads_not_readable_run_the_candidate_legs(self):
        self.assertIn(('legacy', 'candidate'), self.legs(self.heads(LEGACY_CATMODEL=None)))
        self.assertIn(('legacy', 'candidate'), self.legs(self.heads(TABLE=None)))




class DispatchCheck(unittest.TestCase):
    """#188 AK02/DoD02: the pre-dispatch contract — every gate workflow (no subset), the runs' identity, the release pins,
    duplicates, and evidence only with a verified PASS report of the same commit, campaign, inputs and pins. Synthetic
    runs; nothing is dispatched or polled."""

    # The gate runs as the release policy expects them, every mandatory cell green with its manifest (green()); both
    # gates judge them cell by cell (re-audit rev2 16.12.2026, #188).
    SHA = SHA
    PINS = PINS

    def gate(self, **over):
        runs, manifests = green()
        runs = {wf: {**runs[wf], 'run': runs[wf].get('id'), 'path': f'.github/workflows/{wf}'} for wf in rp.GATE_WORKFLOWS}
        for wf, change in over.items():
            wf = wf.replace('_', '-') + '.yml'
            runs[wf] = None if change is None else {**runs[wf], **change}
        self.manifests = [m for m in manifests if m['workflow'] != 'Acceptance measurements']
        return runs

    # The development gate: judged like the release gate, no release evidence.
    INPUTS = {'line': 'both', 'gate': 'development'}

    def report(self, **over):
        report = {'commit': self.SHA, 'campaign': 'setup-recovery', 'inputs': dict(self.INPUTS), 'pins': dict(self.PINS),
                  'verdict': rp.PASS}
        report.update(over)
        return report

    def acceptance(self, status='completed', conclusion='success', **over):
        run = {'run': 99, 'head_sha': self.SHA, 'status': status, 'conclusion': conclusion,
               'inputs': {'campaign': 'setup-recovery', **self.INPUTS}, 'report': self.report()}
        run.update(over)
        return run

    def check(self, gate, runs, inputs=None, pins=None, self_run=None):
        return rp.dispatch_check(gate, runs, self.SHA, self.PINS if pins is None else pins, 'setup-recovery',
                                 inputs if inputs is not None else dict(self.INPUTS), self_run=self_run,
                                 policy=policy(), specs=specs(), manifests=getattr(self, 'manifests', []))

    def test_a_green_gate_and_no_earlier_measurement_dispatches(self):
        out = self.check(self.gate(), [])
        self.assertTrue(out['dispatch'], out)

    def test_premature_missing_running_red_or_wrong_commit_gate_blocks(self):
        for over, text in [({'worker_e2e': None}, 'no run'),
                           ({'worker_e2e': {'status': 'in_progress', 'conclusion': None}}, 'in_progress'),
                           ({'ui_e2e': {'conclusion': 'failure'}}, 'failure'),
                           ({'moodle_release': {'head_sha': 'b' * 40}}, 'not ' + self.SHA)]:
            out = self.check(self.gate(**over), [])
            self.assertFalse(out['dispatch'])
            self.assertTrue(any(text in b for b in out['blockers']), (over, out))
        self.assertFalse(self.check({}, [])['dispatch'])

    def test_a_partial_gate_is_no_gate(self):
        gate = self.gate()
        del gate['ui-e2e.yml']
        out = self.check(gate, [])
        self.assertFalse(out['dispatch'])
        self.assertIn('ui-e2e.yml: no run on ' + self.SHA, out['blockers'])
        # A run of another workflow file, without its attempt, or without its jobs read: not the gate run.
        for over, text in [({'ui_e2e': {'path': '.github/workflows/other.yml'}}, 'other.yml'),
                           ({'ui_e2e': {'run_attempt': None}}, 'no run attempt'),
                           ({'ui_e2e': {'jobs': []}}, 'jobs were not read')]:
            out = self.check(self.gate(**over), [])
            self.assertFalse(out['dispatch'], over)
            self.assertTrue(any(text in b for b in out['blockers']), (over, out))

    def test_missing_partial_or_malformed_pins_block(self):
        for pins, text in [({}, 'none'), ({rp.REQUIRED_PINS[0]: 'b' * 40}, 'partial'),
                           ({**self.PINS, rp.REQUIRED_PINS[0]: 'main'}, 'not a commit')]:
            out = self.check(self.gate(), [], pins=pins)
            self.assertFalse(out['dispatch'], pins)
            self.assertTrue(any(text in b for b in out['blockers']), (pins, out))

    def test_a_queued_or_running_duplicate_is_not_dispatched_again(self):
        for status in ('queued', 'in_progress'):
            out = self.check(self.gate(), [self.acceptance(status=status, conclusion=None, report=None)])
            self.assertFalse(out['dispatch'])
            self.assertEqual(['acceptance.yml run 99: ' + status], out['duplicates'])
        # Its own run is no duplicate of itself.
        out = self.check(self.gate(), [self.acceptance(status='in_progress', conclusion=None)], self_run=99)
        self.assertTrue(out['dispatch'], out)

    def test_two_concurrent_dispatches_do_not_both_measure_nothing(self):
        """Re-audit rev2 16.12.2026, #188: two dispatches of one measurement, each seeing the other active. The earlier
        one (lower run id) measures, the later one is its duplicate — not both no-op, not both measuring."""
        first = self.acceptance(run=100, status='in_progress', conclusion=None, report=None)
        second = self.acceptance(run=101, status='in_progress', conclusion=None, report=None)
        runs = [first, second]
        a = self.check(self.gate(), runs, self_run=100)
        b = self.check(self.gate(), runs, self_run=101)
        self.assertEqual('dispatch', a['decision'], a)
        self.assertEqual('duplicate', b['decision'], b)
        self.assertEqual(['acceptance.yml run 100: in_progress'], b['duplicates'])
        self.assertTrue(any('defers to this one' in n for n in a['notes']), a)
        # Queued as well as running; and a later measurement that already finished is no blocker to an earlier one.
        a = self.check(self.gate(), [dict(first, status='queued'), dict(second, status='queued')], self_run=100)
        self.assertEqual('dispatch', a['decision'], a)

    def test_a_green_conclusion_with_skipped_mandatory_jobs_is_no_gate(self):
        """Re-audit rev2 16.12.2026, #188: Worker-E2E concludes success on a push with its end-to-end jobs skipped. The
        development gate accepted the bare conclusion; now a skipped mandatory job blocks, an optional one does not."""
        gate = self.gate()
        jobs = [dict(j, conclusion='skipped') if j['name'].startswith('Worker end-to-end') else j
                for j in gate['worker-e2e.yml']['jobs']]
        out = self.check(self.gate(worker_e2e={'jobs': jobs}), [])
        self.assertFalse(out['dispatch'], out)
        self.assertTrue(any(b.startswith('development gate: worker-e2e.yml') for b in out['blockers']), out['blockers'])
        # A mandatory job absent from a green run, and a manifest of another commit: blocked as well.
        gate = self.gate()
        out = self.check(self.gate(ui_e2e={'jobs': gate['ui-e2e.yml']['jobs'][1:]}), [])
        self.assertFalse(out['dispatch'], out)
        green_runs = self.gate()
        self.manifests = [dict(m, catquizlab={'commit': 'c' * 40}) for m in self.manifests]
        out = self.check(green_runs, [])
        self.assertFalse(out['dispatch'], out)
        self.assertTrue(any('manifest of plugin commit ' + 'c' * 40 in b for b in out['blockers']), out['blockers'])
        # Optional cells skipped (the screen readers not asked for): not required — the gate passes.
        out = self.check(self.gate(), [])
        self.assertTrue(out['dispatch'], out)
        self.assertTrue(any('optional cell(s) not required' in n for n in out['notes']), out['notes'])

    def test_existing_green_evidence_is_referenced_not_measured_again(self):
        out = self.check(self.gate(), [self.acceptance()])
        self.assertFalse(out['dispatch'])
        self.assertEqual(['acceptance.yml run 99'], out['evidence'])

    def test_a_green_run_without_a_verified_report_is_no_evidence(self):
        for report, text in [(None, 'no release report'), (self.report(verdict=rp.FAIL), 'report FAIL'),
                             (self.report(pins=None), 'without pins'),
                             (self.report(pins={**self.PINS, rp.REQUIRED_PINS[0]: 'c' * 40}), 'other pins'),
                             (self.report(commit='c' * 40), 'report of'),
                             (self.report(inputs={**self.INPUTS, 'line': 'legacy'}), 'other inputs')]:
            out = self.check(self.gate(), [self.acceptance(report=report)])
            self.assertFalse(out['dispatch'], report)
            self.assertEqual([], out['evidence'], report)
            self.assertTrue(any(text in b for b in out['blockers']), (report, out))

    def test_runs_of_another_commit_campaign_or_parameters_count_for_nothing(self):
        for other in [self.acceptance(head_sha='c' * 40),
                      self.acceptance(inputs={'campaign': 'release-report', **self.INPUTS}),
                      self.acceptance(inputs={'campaign': 'setup-recovery', **self.INPUTS, 'line': 'legacy'}),
                      self.acceptance(conclusion='failure')]:
            out = self.check(self.gate(), [other])
            self.assertTrue(out['dispatch'], (other, out))

    def test_the_manual_dispatch_runs_the_check_before_anything(self):
        spec = yaml.safe_load(open(os.path.join(os.path.dirname(__file__), '..', 'workflows', 'acceptance.yml')))
        jobs = spec['jobs']
        self.assertIn('precheck', jobs)
        self.assertEqual(['precheck'], jobs['select'].get('needs') if isinstance(jobs['select'].get('needs'), list)
                         else [jobs['select'].get('needs')])
        self.assertIn("needs.precheck.outputs.dispatch == 'true'", jobs['select'].get('if', ''))
        steps = ' '.join(str(step.get('run', '')) for step in jobs['precheck']['steps'])
        self.assertIn('release_policy.py --dispatch-check', steps)
        # Nothing dispatched or polled from it.
        self.assertNotIn('gh workflow run', steps)
        self.assertNotIn('gh run watch', steps)
        # Every other job waits for the selection (directly or through another job).
        for key, job in jobs.items():
            if key in ('precheck', 'select'):
                continue
            needs = job.get('needs') or []
            needs = needs if isinstance(needs, list) else [needs]
            self.assertIn('select', needs, key)

    def test_the_cli_says_its_decision_by_exit_status(self):
        import subprocess
        import tempfile
        script = os.path.join(os.path.dirname(__file__), 'release_policy.py')
        with tempfile.TemporaryDirectory() as tmp:
            gate, acc, pins, mans = (os.path.join(tmp, n) for n in ('gate.json', 'acc.json', 'pins.env', 'man.json'))
            with open(pins, 'w') as handle:
                handle.write(''.join(f'{k}={v}\n' for k, v in self.PINS.items()))
            root = os.path.join(os.path.dirname(__file__), '..')
            # As acceptance.yml calls it: the policy, the workflow files and the gate runs' manifests, in both gates.
            options = [f"--policy={os.path.join(root, 'release-policy.json')}",
                       f"--workflows={os.path.join(root, 'workflows')}", f'--manifests={mans}']
            for runs, gate_runs, code, said in [([], self.gate(), 0, 'dispatch=true'),
                                                ([self.acceptance()], self.gate(), 0, 'dispatch=false'),
                                                ([], self.gate(ui_e2e=None), 1, 'dispatch=false')]:
                json.dump(gate_runs, open(gate, 'w'))
                json.dump(runs, open(acc, 'w'))
                json.dump(self.manifests, open(mans, 'w'))
                done = subprocess.run([sys.executable, script, '--dispatch-check', gate, acc, self.SHA, pins,
                                       'setup-recovery', '1000', *options, 'line=both', 'gate=development'],
                                      capture_output=True, text=True)
                self.assertEqual(code, done.returncode, done.stdout + done.stderr)
                self.assertIn(said, done.stdout)


class DispatchInputsAndGates(unittest.TestCase):
    """#188 AK02/DoD02, re-audit 16.12.2026: every input decides what "the same measurement" is and travels in the run's
    name; both gates judge the gate workflows by the release policy (cells, manifests, pins — rev2: the development gate
    no longer by conclusions only); a run that measured nothing (its own check found a duplicate or evidence) is neither evidence
    nor a blocker; an unknown gate blocks."""

    INPUTS = {'line': 'both', 'gate': 'release', 'load_workers': '1 5 12 25 50', 'release_runs': '',
              'screenreader': 'none', 'reader_stack': 'legacy'}

    def gate_and_manifests(self):
        runs, manifests = green()
        return {wf: runs[wf] for wf in rp.GATE_WORKFLOWS}, [m for m in manifests if m['workflow'] != 'Acceptance measurements']

    def check(self, gate_runs, manifests, acceptance=(), inputs=None, self_run=None, with_policy=True):
        return rp.dispatch_check(gate_runs, list(acceptance), SHA, PINS, 'load', dict(inputs or self.INPUTS),
                                 self_run=self_run, policy=policy() if with_policy else None,
                                 specs=specs() if with_policy else None, manifests=manifests if with_policy else None)

    def acceptance(self, **over):
        report = {'commit': SHA, 'campaign': 'load', 'inputs': dict(self.INPUTS), 'pins': dict(PINS), 'verdict': rp.PASS}
        run = {'run': 77, 'head_sha': SHA, 'status': 'completed', 'conclusion': 'success',
               'inputs': {'campaign': 'load', **self.INPUTS}, 'report': report, 'decision': 'dispatch'}
        run.update(over)
        return run

    def test_the_release_gate_passes_a_gate_green_by_the_policy(self):
        gate, manifests = self.gate_and_manifests()
        out = self.check(gate, manifests)
        self.assertTrue(out['dispatch'], out)
        self.assertEqual('dispatch', out['decision'])
        self.assertTrue(any('PASS by the release policy' in n for n in out['notes']), out)

    def test_the_release_gate_blocks_a_green_run_without_its_cells_manifests_or_pins(self):
        gate, manifests = self.gate_and_manifests()
        # The run concluded success, but a mandatory cell's manifest is missing: green is not enough.
        missing = [m for m in manifests if m['githubjob'] != 'e2e']
        out = self.check(gate, missing)
        self.assertFalse(out['dispatch'])
        self.assertEqual('blocked', out['decision'])
        self.assertTrue(any(b.startswith('release gate: worker-e2e.yml') for b in out['blockers']), out['blockers'])
        # A manifest of other pins.
        wrong = [dict(m, engine={**m['engine'], 'local_catquiz': 'ref ' + 'e' * 40 + ' 1'}) if m['githubjob'] == 'e2e'
                 else m for m in manifests]
        self.assertFalse(self.check(gate, wrong)['dispatch'])
        # A mandatory cell missing from a green run.
        gate['ui-e2e.yml'] = dict(gate['ui-e2e.yml'], jobs=gate['ui-e2e.yml']['jobs'][1:])
        self.assertFalse(self.check(gate, manifests)['dispatch'])

    def test_the_release_gate_without_the_policy_fails_closed(self):
        gate, manifests = self.gate_and_manifests()
        out = self.check(gate, manifests, with_policy=False)
        self.assertFalse(out['dispatch'])
        self.assertTrue(any('were not all read' in b for b in out['blockers']), out)

    def test_the_development_gate_is_judged_like_the_release_gate_and_is_no_release_evidence(self):
        """Re-audit rev2 16.12.2026, #188: the development gate accepted a bare conclusion; a green run whose mandatory
        manifests are missing, or the policy not read at all, now blocks it as it blocks the release gate."""
        gate, manifests = self.gate_and_manifests()
        development = {**self.INPUTS, 'gate': 'development'}
        out = self.check(gate, manifests, inputs=development)
        self.assertTrue(out['dispatch'], out)
        self.assertTrue(any('no release evidence' in n for n in out['notes']))
        missing = [m for m in manifests if m['githubjob'] != 'e2e']
        out = self.check(gate, missing, inputs=development)
        self.assertFalse(out['dispatch'], out)
        self.assertTrue(any(b.startswith('development gate: worker-e2e.yml') for b in out['blockers']), out['blockers'])
        out = self.check(gate, manifests, inputs=development, with_policy=False)
        self.assertFalse(out['dispatch'], out)
        self.assertTrue(any('development gate: the policy' in b for b in out['blockers']), out)
        # An unknown gate blocks.
        self.assertFalse(self.check(gate, manifests, inputs={**self.INPUTS, 'gate': 'none'})['dispatch'])

    def test_every_input_decides_the_same_measurement(self):
        gate, manifests = self.gate_and_manifests()
        self.assertEqual('evidence', self.check(gate, manifests, [self.acceptance()])['decision'])
        for key, value in (('load_workers', '1 5'), ('gate', 'development'), ('line', 'legacy'),
                           ('screenreader', 'nvda'), ('release_runs', 'ui-e2e.yml=5')):
            other = self.acceptance(inputs={'campaign': 'load', **self.INPUTS, key: value})
            out = self.check(gate, manifests, [other])
            self.assertTrue(out['dispatch'], (key, out))
        # Running with the same inputs: a duplicate.
        out = self.check(gate, manifests, [self.acceptance(status='in_progress', conclusion=None, report=None)])
        self.assertEqual('duplicate', out['decision'])

    def test_a_run_that_measured_nothing_is_neither_evidence_nor_blocker(self):
        gate, manifests = self.gate_and_manifests()
        for decision in rp.NO_OP:
            noop = self.acceptance(report=None, decision=decision)
            out = self.check(gate, manifests, [noop])
            self.assertTrue(out['dispatch'], (decision, out))
            self.assertEqual([], out['evidence'])
            self.assertTrue(any('measured nothing' in n for n in out['notes']))
        # Without its decision read (an older run) a green run without a report still blocks (not verified).
        out = self.check(gate, manifests, [self.acceptance(report=None, decision=None)])
        self.assertEqual('blocked', out['decision'])

    def test_the_run_name_carries_every_input_and_is_read_back(self):
        spec = load('acceptance.yml')
        title = str(spec.get('run-name'))
        for key in ('campaign', 'line', 'gate', 'load_workers', 'release_runs', 'screenreader', 'reader_stack'):
            self.assertIn(key + '=', title, key)
        self.assertIn('gate', spec[True]['workflow_dispatch']['inputs'] if True in spec else spec['on']['workflow_dispatch']['inputs'])
        rendered = ('Acceptance — campaign=load line=both gate=release load_workers="1 5 12 25 50" release_runs="" '
                    'screenreader=none reader_stack=legacy')
        self.assertEqual({'campaign': 'load', **self.INPUTS}, rp.run_name_inputs(rendered))
        # The precheck passes every input and the policy, and the report records every input.
        steps = ' '.join(str(step.get('run', '')) for step in spec['jobs']['precheck']['steps'])
        for arg in ('--policy=', '--manifests=', 'gate=$GATE', 'load_workers=$LOAD_WORKERS', 'release_runs=$RELEASE_RUNS',
                    'screenreader=$SCREENREADER', 'reader_stack=$READER_STACK'):
            self.assertIn(arg, steps)
        report = ' '.join(str(step.get('run', '')) for job in spec['jobs'].values() for step in job.get('steps', [])
                          if 'release-report.json' in str(step.get('run', '')))
        for arg in ('gate=$GATE', 'load_workers=$LOAD_WORKERS', 'release_runs=$RELEASE_RUNS'):
            self.assertIn(arg, report)

    def test_concurrent_dispatches_of_one_campaign_are_serialised(self):
        spec = load('acceptance.yml')
        concurrency = spec.get('concurrency') or {}
        self.assertIn('inputs.campaign', str(concurrency.get('group')))
        self.assertFalse(concurrency.get('cancel-in-progress'))


class PinnedActions(unittest.TestCase):
    """#190 AK06: every action of every workflow by its full commit SHA (immutable), with the tag it was in a comment;
    the Scorecard workflow with no write permission at the top and its report read back by commit."""

    def test_every_action_is_pinned_by_commit(self):
        root = os.path.join(os.path.dirname(__file__), '..', 'workflows')
        loose = []
        for name in sorted(os.listdir(root)):
            if not name.endswith('.yml'):
                continue
            for number, line in enumerate(read(os.path.join(root, name)).splitlines(), start=1):
                match = re.search(r'uses:\s*([^\s#]+)', line)
                if match and not match.group(1).startswith('./') and not re.search(r'@[0-9a-f]{40}$', match.group(1)):
                    loose.append(f'{name}:{number} {match.group(1)}')
        self.assertEqual([], loose)

    def test_the_scorecard_workflow_is_least_privilege_and_verifies_its_report(self):
        spec = load('scorecard.yml')
        self.assertEqual('read-all', spec['permissions'])
        self.assertNotIn('env', spec)
        analysis = spec['jobs']['analysis']
        self.assertEqual({'security-events': 'write', 'id-token': 'write', 'contents': 'read', 'actions': 'read'},
                         analysis['permissions'])
        self.assertEqual({}, spec['jobs']['report']['permissions'])
        steps = ' '.join(str(step.get('run', '')) for step in spec['jobs']['report']['steps'])
        self.assertIn('api.scorecard.dev', steps)
        self.assertIn('.repo.commit', steps)
        triggers_of = spec.get(True, spec.get('on'))
        self.assertEqual({'push', 'schedule', 'branch_protection_rule'}, set(triggers_of))


if __name__ == '__main__':
    unittest.main(verbosity=2)
