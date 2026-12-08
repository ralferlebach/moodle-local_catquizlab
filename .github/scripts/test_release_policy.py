#!/usr/bin/env python3
"""The CI policy of #188 (DoD02), tested with synthetic runs and events — no workflow is started.

1. The release report (release_policy.py): complete, missing, red, skipped, optional not started, candidate failures,
   manifests of another commit, pins changed, campaigns asked for or not, names that begin alike.
2. The triggers: which jobs a push, a pull request, a plain dispatch and a dispatch asking for a campaign or a screen
   reader start, read from the workflow files with their `if:` expressions evaluated.
3. The engine sets (engine-sets.py): candidate legs left out only where every head equals its release pin.

    python3 .github/scripts/test_release_policy.py
"""

import copy
import json
import os
import re
import sys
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
PINS = {'LEGACY_CATQUIZ_SHA': 'c1', 'LEGACY_ADAPTIVEQUIZ_SHA': 'h1', 'LEGACY_CATMODEL_SHA': 'm1',
        'M5_CATQUIZ_SHA': 'c5', 'M5_ADAPTIVEQUIZ_SHA': 'h5', 'M5_CATMODEL_SHA': 'm5', 'WUNDERBYTE_TABLE_SHA': 't'}
STACKS = ('legacy', 'moodle5', 'moodle53')


def load(name):
    """A workflow file of this .github, parsed."""
    with open(os.path.join(GITHUB, 'workflows', name)) as handle:
        return yaml.safe_load(handle)


def triggers(name):
    """The `on:` of a workflow (YAML reads the key as True)."""
    data = load(name)
    return data.get('on', data.get(True))


def policy():
    """The repository's release policy."""
    with open(os.path.join(GITHUB, 'release-policy.json')) as handle:
        return json.load(handle)


def specs():
    """The jobs of every workflow the policy names, and of acceptance.yml."""
    return {wf: load(wf)['jobs'] for wf in list(policy()['workflows']) + ['acceptance.yml']}


def display_names(spec, key, values):
    """The display names GitHub gives a job's instances: its name with its expressions replaced by each value."""
    template = str(spec[key].get('name') or key)
    return [re.sub(r'\$\{\{.*?\}\}', value, template) for value in values]


def manifest(name, key, run, line='MOODLE_405_STABLE'):
    """A job manifest of this commit, release engine set, release pins."""
    return {'job': name, 'githubjob': key, 'runid': run, 'catquizlab': {'commit': SHA}, 'moodle': {'branch': line},
            'engine': {'set': 'release', 'local_catquiz': 'local_catquiz c1', 'mod_adaptivequiz': 'mod_adaptivequiz h1',
                       'adaptivequizcatmodel_catquiz': 'catmodel m1'}}


def green():
    """Runs of the three gate workflows where every mandatory job succeeded, and their manifests."""
    s = specs()
    runs = {}
    manifests = []
    for wf, rid in (('moodle-release.yml', 1), ('worker-e2e.yml', 2), ('ui-e2e.yml', 3)):
        jobs = []
        for key, job in s[wf].items():
            if key in ('screen-reader', 'screen-reader-voiceover'):
                jobs += [{'name': n, 'conclusion': 'skipped'} for n in display_names(s[wf], key, ['legacy'])]
                continue
            if key == 'e2e':
                names = [f'Worker end-to-end ({st}, release engine set)' for st in STACKS]
            elif key == 'ui-e2e':
                names = display_names(s[wf], key, list(STACKS))
            else:
                names = display_names(s[wf], key, ['x'])
            for name in names:
                jobs.append({'name': name, 'conclusion': 'success'})
                if rp.writes_manifest(job):
                    manifests.append(manifest(name, key, rid))
        runs[wf] = {'run': rid, 'jobs': jobs}
    return runs, manifests


def judge(runs, manifests, campaign='release-report', pins=None):
    """The report for synthetic data."""
    return rp.evaluate(policy(), specs(), runs, manifests, SHA, pins or PINS, campaign)


class ReleaseReport(unittest.TestCase):
    """The report: PASS only when every mandatory cell passed."""

    def test_complete_and_green_passes_and_what_was_not_asked_for_is_not_requested(self):
        report = judge(*green())
        self.assertEqual(report['verdict'], rp.PASS, report['problems'])
        acceptance = [c for c in report['cells'] if c['workflow'] == 'acceptance.yml']
        self.assertTrue(acceptance)
        self.assertTrue(all(c['verdict'] == rp.NOT_REQUESTED for c in acceptance))
        readers = [c for c in report['cells'] if c['job'].startswith('screen-reader')]
        self.assertTrue(readers)
        self.assertTrue(all(c['verdict'] == rp.NOT_REQUESTED for c in readers))

    def test_a_missing_workflow_run_fails(self):
        runs, manifests = green()
        runs['worker-e2e.yml'] = None
        report = judge(runs, manifests)
        self.assertEqual(report['verdict'], rp.FAIL)
        self.assertTrue(any(c['verdict'] == rp.MISSING and c['workflow'] == 'worker-e2e.yml' for c in report['cells']))

    def test_a_red_mandatory_job_fails_although_it_left_its_manifest(self):
        runs, manifests = green()
        e2e = [j for j in runs['worker-e2e.yml']['jobs'] if j['name'].startswith('Worker end-to-end')]
        e2e[0]['conclusion'] = 'failure'
        self.assertTrue(any(m['githubjob'] == 'e2e' for m in manifests))
        report = judge(runs, manifests)
        self.assertEqual(report['verdict'], rp.FAIL)
        self.assertTrue(any(c['verdict'] == rp.FAIL and c['job'] == 'e2e' for c in report['cells']))

    def test_a_skipped_cancelled_or_timed_out_mandatory_job_fails(self):
        for conclusion in ('skipped', 'cancelled', 'timed_out'):
            runs, manifests = green()
            for job in runs['ui-e2e.yml']['jobs']:
                if job['name'].startswith('Interface end-to-end (legacy'):
                    job['conclusion'] = conclusion
            self.assertEqual(judge(runs, manifests)['verdict'], rp.FAIL, conclusion)

    def test_a_missing_job_instance_fails(self):
        runs, manifests = green()
        runs['ui-e2e.yml']['jobs'] = [j for j in runs['ui-e2e.yml']['jobs'] if not j['name'].startswith('Interface')]
        self.assertEqual(judge(runs, manifests)['verdict'], rp.FAIL)

    def test_a_missing_manifest_fails(self):
        runs, manifests = green()
        manifests = [m for m in manifests if m['githubjob'] != 'e2e']
        self.assertEqual(judge(runs, manifests)['verdict'], rp.FAIL)

    def test_a_manifest_of_another_commit_fails(self):
        runs, manifests = green()
        manifests[0]['catquizlab']['commit'] = 'b' * 40
        self.assertEqual(judge(runs, manifests)['verdict'], rp.FAIL)

    def test_changed_pins_fail_the_release_legs(self):
        runs, manifests = green()
        report = judge(runs, manifests, pins=dict(PINS, LEGACY_CATQUIZ_SHA='c2'))
        self.assertEqual(report['verdict'], rp.FAIL)
        self.assertTrue(any('release pin c2' in p for p in report['problems']))

    def test_a_failed_candidate_leg_warns_and_does_not_block(self):
        runs, manifests = green()
        runs['worker-e2e.yml']['jobs'].append({'name': 'Worker end-to-end (legacy, candidate engine set)',
                                               'conclusion': 'failure'})
        report = judge(runs, manifests)
        self.assertEqual(report['verdict'], rp.PASS, report['problems'])
        self.assertTrue(report['warnings'])

    def test_a_reader_asked_for_and_failed_fails(self):
        runs, manifests = green()
        for job in runs['ui-e2e.yml']['jobs']:
            if job['name'].startswith('Screen reader (nvda'):
                job['conclusion'] = 'failure'
        self.assertEqual(judge(runs, manifests)['verdict'], rp.FAIL)

    def test_a_campaign_asked_for_must_have_run_green(self):
        runs, manifests = green()
        s = specs()['acceptance.yml']
        runs['acceptance.yml'] = {'run': 9, 'jobs': []}
        self.assertEqual(judge(runs, manifests, 'long-run-twenty')['verdict'], rp.FAIL, 'not run: missing')
        names = []
        for key in ('long-run-twenty-1', 'long-run-twenty-2', 'long-run-twenty-3'):
            names += [(key, n) for n in display_names(s, key, ['legacy', 'moodle53'])]
        runs['acceptance.yml']['jobs'] = [{'name': n, 'conclusion': 'success'} for _, n in names]
        extra = [manifest(n, k, 9) for k, n in names]
        self.assertEqual(judge(runs, manifests + extra, 'long-run-twenty')['verdict'], rp.PASS)
        runs['acceptance.yml']['jobs'][-1]['conclusion'] = 'failure'
        self.assertEqual(judge(runs, manifests + extra, 'long-run-twenty')['verdict'], rp.FAIL)
        with self.assertRaises(ValueError):
            judge(runs, manifests, 'all')

    def test_names_that_begin_alike_are_kept_apart(self):
        pattern = rp.name_pattern('Issue 172 — one classical sitting of 2502 items (${{ matrix.line }})')
        self.assertTrue(pattern.match('Issue 172 — one classical sitting of 2502 items (legacy)'))
        self.assertFalse(pattern.match('Issue 172 — one classical sitting of 2502 items (legacy) again'))
        plain = rp.name_pattern('Release manifest')
        self.assertTrue(plain.match('Release manifest'))
        self.assertTrue(plain.match('Release manifest (a, b)'))
        self.assertFalse(plain.match('Release manifest of this job'))
        s = specs()['acceptance.yml']
        twenty1 = rp.instances_of('long-run-twenty-1', s['long-run-twenty-1'],
                                  [{'name': n} for n in display_names(s, 'long-run-twenty-2', ['legacy'])])
        self.assertEqual(twenty1, [], 'segment 2 is not counted as segment 1')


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
                       'needs': {n: {'result': 'success' if ran[n] else 'skipped'} for n in needs}}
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
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch'), ['manifest', 'select'])
        inputs = triggers('acceptance.yml')['workflow_dispatch']['inputs']
        self.assertEqual(inputs['campaign']['default'], 'release-report')
        self.assertNotIn('all', inputs['campaign']['options'])

    def test_a_dispatch_runs_the_campaign_asked_for_and_nothing_beside_it(self):
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'long-run-twenty'}),
                         ['long-run-twenty-1', 'long-run-twenty-2', 'long-run-twenty-3', 'manifest', 'select'])
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'worker-admission'}),
                         ['manifest', 'select', 'worker-admission'])
        self.assertEqual(started('acceptance.yml', 'workflow_dispatch', {'campaign': 'clara-bench'}),
                         ['clara-bench', 'clara-report', 'manifest', 'select'])

    def test_every_campaign_of_the_policy_is_a_choice_and_starts_exactly_its_jobs(self):
        options = triggers('acceptance.yml')['workflow_dispatch']['inputs']['campaign']['options']
        families = policy()['campaigns']
        self.assertEqual(sorted(options), sorted(['release-report'] + list(families)))
        for campaign, jobs in families.items():
            got = started('acceptance.yml', 'workflow_dispatch', {'campaign': campaign})
            self.assertEqual(sorted(set(got) - {'manifest', 'select'}), sorted(jobs), campaign)
        measured = set(load('acceptance.yml')['jobs']) - {'manifest', 'select'}
        self.assertEqual(measured, {j for jobs in families.values() for j in jobs}, 'every job belongs to a campaign')

    def test_manual_campaigns_are_never_cancelled_in_progress(self):
        concurrency = load('acceptance.yml')['concurrency']
        self.assertIs(concurrency['cancel-in-progress'], False)
        self.assertIn('inputs.campaign', concurrency['group'])

    def test_the_report_needs_every_measurement_and_waits_for_nothing(self):
        report = load('acceptance.yml')['jobs']['manifest']
        self.assertEqual(set(report['needs']), set(load('acceptance.yml')['jobs']) - {'manifest'})
        script = '\n'.join(str(step.get('run', '')) for step in report['steps'])
        self.assertNotIn('sleep', script)
        self.assertNotIn('--event', script, 'push and pull request runs count as well')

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
        out = {'LEGACY_CATQUIZ': 'c1', 'LEGACY_ADAPTIVEQUIZ': 'h1', 'LEGACY_CATMODEL': 'm1', 'M5_CATQUIZ': 'c5',
               'M5_ADAPTIVEQUIZ': 'h5', 'M5_CATMODEL': 'm5', 'TABLE': 't'}
        out.update(changes)
        return out

    def legs(self, heads):
        """The legs run for these heads."""
        decisions = ENGINE_SETS['decide'](PINS, {}, heads)
        return [(leg['stack'], leg['pins']) for leg in ENGINE_SETS['select'](copy.deepcopy(self.MATRIX), decisions)]

    def test_identical_heads_leave_the_candidate_legs_out(self):
        self.assertEqual(self.legs(self.heads()), [(s, 'release') for s in STACKS])

    def test_a_moved_head_runs_the_candidate_legs_of_its_line(self):
        legs = self.legs(self.heads(M5_CATQUIZ='c6'))
        self.assertIn(('moodle5', 'candidate'), legs)
        self.assertIn(('moodle53', 'candidate'), legs)
        self.assertNotIn(('legacy', 'candidate'), legs)

    def test_heads_not_readable_run_the_candidate_legs(self):
        self.assertIn(('legacy', 'candidate'), self.legs(self.heads(LEGACY_CATMODEL=None)))
        self.assertIn(('legacy', 'candidate'), self.legs(self.heads(TABLE=None)))


if __name__ == '__main__':
    unittest.main(verbosity=2)
