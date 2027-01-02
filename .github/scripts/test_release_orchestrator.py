#!/usr/bin/env python3
"""The release orchestrator with a stand-in for gh and a repository of its own; nothing is started on GitHub.

The stand-in answers from state.json, with the filters GitHub applies, and adds the run that a start would bring.
"""

import json
import os
import re
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPT = os.path.join(HERE, 'release_orchestrator.py')
WORKFLOWS = os.path.join(HERE, '..', 'workflows')
with open(os.path.join(HERE, '..', 'release-orchestrator.json'), encoding='utf-8') as handle:
    CONFIG = json.load(handle)
ENTRIES = {entry['workflow']: entry for stage in CONFIG['stages'] for entry in stage}
GATES = [entry['workflow'] for entry in CONFIG['stages'][0]]
REPORT, ARTEFACT = 'acceptance.yml', CONFIG['artefact']['workflow']
ENTRIES[ARTEFACT] = CONFIG['artefact']
TAG, OTHER = 'v0.8.0', 'f' * 40
NAME = 'moodle-local_catquizlab-0.8.0-2027010200'
FILES = [NAME + end for end in ('.zip', '.zip.sha256', '.cdx.json', '.cdx.json.sha256')]

GH = r'''#!/usr/bin/env python3
import json, os, re, sys
path = os.environ['STUB']
state = json.load(open(path))
args = sys.argv[1:]
def save():
    json.dump(state, open(path, 'w'))
if args[0] == 'api':
    if state.get('down'):
        sys.exit('gh: HTTP 502')
    url = args[1]
    found = re.search(r'/actions/workflows/([^/]+)/runs\?head_sha=(\w+)', url)
    if found:
        runs = [r for r in state['runs'] if r['workflow'] == found.group(1) and r['head_sha'] == found.group(2)]
        for run in runs:  # A running one ends after it was seen once.
            if run.get('then'):
                run['seen'] = run.get('seen', 0) + 1
                if run['seen'] > 1:
                    run.update(status='completed', conclusion=run.pop('then'))
        save()
        print(json.dumps({'workflow_runs': runs}))
    elif '/jobs' in url:
        run = next(r for r in state['runs'] if str(r['id']) == re.search(r'/runs/(\d+)/', url).group(1))
        print(json.dumps({'jobs': [{'name': n, 'conclusion': c} for n, c in run['jobs'].items()]}))
    elif '/releases' in url:
        print(json.dumps(state['releases']))
elif args[:2] == ['workflow', 'run']:
    state['started'].append(args[2:])
    after = state['after'].get(args[2])
    if after:
        inputs = dict(a.split('=', 1) for a in args if '=' in a)
        title = 'campaign=%s line=both gate=release release_runs="%s"' % (inputs.get('campaign'), inputs.get('release_runs'))
        state['runs'].append(dict(after['run'], display_title=title))
        state['releases'] = after.get('releases', state['releases'])
    save()
elif args[:2] == ['release', 'download']:
    print(state['bill'])
'''


def git(directory, *args):
    return subprocess.run(['git', '-C', directory, '-c', 'user.name=t', '-c', 'user.email=t@example.invalid',
                           '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', *args],
                          check=True, capture_output=True, text=True).stdout.strip()


class Orchestrator(unittest.TestCase):

    def setUp(self):
        place = tempfile.TemporaryDirectory()
        self.addCleanup(place.cleanup)
        self.dir = place.name
        self.repo = os.path.join(self.dir, 'repo')
        os.mkdir(self.repo)
        git(self.repo, 'init', '-q')
        with open(os.path.join(self.repo, 'version.php'), 'w', encoding='utf-8') as out:
            out.write("<?php\n$plugin->release      = '0.8.0';\n")
        git(self.repo, 'add', '.')
        git(self.repo, 'commit', '-q', '-m', 'one')
        git(self.repo, 'tag', '-a', TAG, '-m', 'annotated')
        git(self.repo, 'tag', 'v0.9.0')
        self.sha = git(self.repo, 'rev-parse', 'HEAD')
        os.mkdir(os.path.join(self.dir, 'bin'))
        with open(os.path.join(self.dir, 'bin', 'gh'), 'w', encoding='utf-8') as out:
            out.write(GH)
        os.chmod(out.name, 0o755)
        self.state = {'runs': [], 'after': {}, 'releases': [], 'started': [], 'bill': '{"commit": "%s"}' % self.sha}
        for number, name in enumerate(GATES, start=1):
            self.state['runs'].append(self.run_of(name, number))
        ids = ' '.join(f'{name}={number}' for number, name in enumerate(GATES, start=1))
        self.state['runs'].append(self.run_of(
            REPORT, 8, display_title=f'campaign=release-report line=both gate=release release_runs="{ids}"'))
        self.state['after'][ARTEFACT] = {'run': self.run_of(ARTEFACT, 900), 'releases': self.release()}

    def run_of(self, workflow, number, **more):
        return {'workflow': workflow, 'id': number, 'status': 'completed', 'conclusion': 'success', 'event': 'push',
                'head_sha': self.sha, 'display_title': '', 'html_url': f'https://example.invalid/{number}',
                'jobs': {name: 'success' for name in ENTRIES[workflow].get('jobs', [])}, **more}

    def release(self, files=None):
        return [{'tag_name': TAG, 'draft': False, 'assets': [{'name': n} for n in files or FILES]}]

    def the(self, workflow):
        return next(run for run in self.state['runs'] if run['workflow'] == workflow)

    def call(self, command='run', tag=TAG):
        path = os.path.join(self.dir, 'state.json')
        with open(path, 'w', encoding='utf-8') as out:
            json.dump(self.state, out)
        done = subprocess.run(
            [sys.executable, '-I', SCRIPT, command, 'o/r', tag, f'--dir={self.repo}'], capture_output=True, text=True,
            env={**os.environ, 'STUB': path, 'PATH': os.path.join(self.dir, 'bin') + os.pathsep + os.environ['PATH'],
                 'ORCH_POLL_SECONDS': '0.01', 'ORCH_TIMEOUT_SECONDS': '4', 'ORCH_APPEAR_SECONDS': '0.3',
                 'ORCH_RETRY_SECONDS': '0', 'GITHUB_STEP_SUMMARY': os.path.join(self.dir, 'summary.md')})
        with open(path, encoding='utf-8') as back:
            self.started = [start[0] for start in json.load(back)['started']]
        with open(path, encoding='utf-8') as back:
            self.calls = json.load(back)['started']
        self.said = done.stdout + done.stderr
        return done.returncode

    def expect(self, code, started, text, **call):
        self.assertEqual(code, self.call(**call), self.said)
        self.assertEqual(started, self.started, self.said)
        self.assertIn(text, self.said)

    def test_all_green_builds_and_publishes_and_says_so_in_the_summary(self):
        self.expect(0, [ARTEFACT], f'https://github.com/o/r/releases/tag/{TAG}')
        with open(os.path.join(self.dir, 'summary.md'), encoding='utf-8') as out:
            summary = out.read()
        self.assertIn(self.sha, summary)
        for name in (*GATES, REPORT, ARTEFACT):
            self.assertIn(f'| {name} | success |', summary)

    def test_released_already_starts_nothing(self):
        self.state['releases'] = self.release()
        self.expect(0, [], 'Already released')

    def test_a_release_without_all_files_is_built(self):
        self.state['releases'] = self.release(FILES[2:3])
        self.expect(0, [ARTEFACT], 'Released:')

    def test_a_release_of_another_commit_stops_before_anything_starts(self):
        self.state['releases'] = self.release()
        self.state['bill'] = OTHER
        self.the(GATES[0])['conclusion'] = 'failure'
        self.expect(1, [], 'another commit')

    def test_a_missing_run_is_started_on_the_tag_and_waited_for(self):
        self.state['runs'].remove(self.the('worker-e2e.yml'))
        self.state['after']['worker-e2e.yml'] = {
            'run': self.run_of('worker-e2e.yml', 50, event='workflow_dispatch', status='in_progress', conclusion=None,
                               then='success')}
        self.state['after'][REPORT] = {'run': self.run_of(REPORT, 60)}
        self.expect(0, ['worker-e2e.yml', REPORT, ARTEFACT], 'Released:')
        self.assertEqual(['worker-e2e.yml', '--repo', 'o/r', '--ref', TAG, '-f', 'run_e2e=true'], self.calls[0])
        # The report of the earlier runs is not taken: the new one is told the runs that count.
        self.assertIn('release_runs=moodle-release.yml=1 worker-e2e.yml=50 ui-e2e.yml=3', self.calls[1])

    def test_a_red_run_is_started_once_and_a_second_red_one_blocks(self):
        self.the(GATES[0])['conclusion'] = 'failure'
        self.state['after'][GATES[0]] = {'run': self.run_of(GATES[0], 50, conclusion='failure')}
        self.expect(1, [GATES[0]], 'not every required run is green')

    def test_a_newer_red_run_outweighs_an_older_green_one(self):
        self.state['runs'].append(self.run_of(GATES[0], 50, conclusion='failure'))
        self.expect(1, [], 'not every required run is green', command='gate')

    def test_runs_that_are_no_proof(self):
        for change in ({'head_sha': OTHER}, {'event': 'pull_request'}, {'conclusion': 'cancelled'},
                       {'status': 'in_progress', 'conclusion': None}):
            with self.subTest(change):
                before = dict(self.the(GATES[2]))
                self.the(GATES[2]).update(change)
                self.expect(1, [], 'not every required run is green', command='gate')
                self.the(GATES[2]).update(before)
        self.expect(0, [], 'Proven', command='gate')

    def test_a_green_run_that_left_the_jobs_out_is_passed_over(self):
        # A push of the tag or to development runs the worker's unit tests alone and ends green.
        jobs = {name: 'skipped' if 'end-to-end' in name else 'success' for name in ENTRIES['worker-e2e.yml']['jobs']}
        self.state['runs'].append(self.run_of('worker-e2e.yml', 50, jobs=jobs))
        self.expect(0, [], 'Proven', command='gate')
        self.state['runs'].remove(self.the('worker-e2e.yml'))
        self.expect(1, [], 'did not run', command='gate')

    def test_the_candidate_leg_does_not_decide_but_a_needed_one_does(self):
        run = self.the('worker-e2e.yml')
        run.update(conclusion='failure', jobs={**run['jobs'], 'Worker end-to-end (legacy, candidate engine set)': 'failure'})
        self.expect(0, [], 'Proven', command='gate')
        run['jobs']['Worker end-to-end (legacy, release engine set)'] = 'failure'
        self.expect(1, [], 'not green', command='gate')

    def test_another_campaign_is_no_release_report(self):
        self.the(REPORT)['display_title'] = self.the(REPORT)['display_title'].replace('release-report', 'load')
        self.expect(1, [], '| acceptance.yml | missing |', command='gate')

    def test_a_start_without_a_run_blocks(self):
        self.state['runs'].remove(self.the(GATES[2]))
        self.expect(1, [GATES[2]], 'started, but no run on this commit')

    def test_a_failed_artefact_or_one_without_its_files_releases_nothing(self):
        self.state['after'][ARTEFACT]['run']['conclusion'] = 'failure'
        self.expect(1, [ARTEFACT], 'not built and published')
        self.state['after'][ARTEFACT] = {'run': self.run_of(ARTEFACT, 900), 'releases': self.release(FILES[:2])}
        self.expect(1, [ARTEFACT], 'does not carry all its files')

    def test_an_old_green_artefact_run_is_not_taken_for_the_new_one(self):
        self.state['runs'].append(self.run_of(ARTEFACT, 70))
        self.state['after'][ARTEFACT]['run']['conclusion'] = 'failure'
        self.expect(1, [ARTEFACT], 'not built and published')

    def test_no_answer_is_no_proof(self):
        self.state['down'] = True
        self.expect(1, [], 'HTTP 502')

    def test_tags_that_are_refused(self):
        for tag, text in (('0.8.0', 'no release tag'), ('v0.8.0;id', 'no release tag'), ('v0.8', 'no release tag'),
                          ('v0.8.1', 'there is no tag'), ('v0.9.0', 'declares release 0.8.0')):
            with self.subTest(tag):
                self.expect(1, [], text, tag=tag)
        self.expect(2, [], 'release_orchestrator.py run', tag='--all')


class Configuration(unittest.TestCase):
    """What the configuration names exists, or the orchestrator would wait for jobs that cannot come."""

    def test_every_workflow_can_be_started_and_every_job_and_input_exists(self):
        import yaml
        sys.path.insert(0, HERE)
        import release_policy as rp
        with open(os.path.join(HERE, '..', 'release-policy.json'), encoding='utf-8') as source:
            policy = json.load(source)
        self.assertEqual(sorted(policy['workflows']), sorted(GATES))
        for name, entry in ENTRIES.items():
            with open(os.path.join(WORKFLOWS, name), encoding='utf-8') as source:
                spec = yaml.safe_load(source)
            listens = spec.get('on', spec.get(True))
            self.assertIn('workflow_dispatch', listens, name)
            known = (listens['workflow_dispatch'] or {}).get('inputs') or {}
            self.assertEqual(set(), set(entry.get('inputs', {})) - set(known), name)
            for text in entry.get('title', []):
                self.assertIn(text.split('=')[0] + '=', spec['run-name'], name)
            if name in GATES:
                names = {cell['name'] for cell in rp.expected_cells(
                    policy, name, spec, {**policy['workflows'][name], 'optional': []}, {})}
            else:
                names = {job['name'] for job in spec['jobs'].values()}
            self.assertEqual(set(), set(entry['jobs']) - names, name)

    def test_the_artefact_asks_the_gate_first(self):
        import yaml
        with open(os.path.join(WORKFLOWS, ARTEFACT), encoding='utf-8') as source:
            steps = yaml.safe_load(source)['jobs']['artefact']['steps']
        gate = next(i for i, s in enumerate(steps) if 'release_orchestrator.py gate' in s.get('run', ''))
        build = next(i for i, s in enumerate(steps) if 'release_archive.py' in s.get('run', ''))
        self.assertLess(gate, build)
        self.assertEqual("github.ref_type == 'tag'", steps[gate]['if'])
        self.assertTrue(all(re.fullmatch(p, n) for p, n in zip(CONFIG['assets'], FILES)))


if __name__ == '__main__':
    unittest.main(verbosity=2)
