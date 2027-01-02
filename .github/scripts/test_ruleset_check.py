#!/usr/bin/env python3
"""Tests of ruleset_check.py (#234): a ruleset as GitHub answers it, put right, and wrong in one thing at a time.

    python3 .github/scripts/test_ruleset_check.py
"""

import copy
import json
import os
import subprocess
import sys
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import ruleset_check as rc  # noqa: E402

# As read from GitHub on 02.01.2027: active, strict, and without a single check.
READ = {
    'id': 1, 'name': 'main', 'target': 'branch', 'source_type': 'Repository', 'source': 'owner/repository',
    'enforcement': 'active', 'bypass_actors': [], 'current_user_can_bypass': 'never',
    'conditions': {'ref_name': {'exclude': [], 'include': ['~DEFAULT_BRANCH']}},
    'rules': [
        {'type': 'deletion'}, {'type': 'non_fast_forward'},
        {'type': 'pull_request', 'parameters': {'required_approving_review_count': 0}},
        {'type': 'required_status_checks', 'parameters': {
            'strict_required_status_checks_policy': True, 'do_not_enforce_on_create': False, 'required_status_checks': []}},
    ],
}


class Ruleset(unittest.TestCase):
    def setUp(self):
        self.names = rc.required()
        self.right = rc.body(READ, self.names)

    def checks(self, ruleset):
        return next(r['parameters'] for r in ruleset['rules'] if r['type'] == 'required_status_checks')

    def wrong(self, said, change):
        ruleset = copy.deepcopy(self.right)
        change(ruleset)
        self.assertEqual([p for p in rc.problems(ruleset, self.names) if said in p], rc.problems(ruleset, self.names))
        self.assertNotEqual(rc.problems(ruleset, self.names), [])

    def test_without_checks_it_fails_for_each(self):
        self.assertEqual(rc.problems(READ, self.names), [f'not required: {name}' for name in self.names])

    def test_put_right_it_passes_and_nothing_else_has_changed(self):
        self.assertEqual(rc.problems(self.right, self.names), [])
        self.assertEqual([r for r in self.right['rules'] if r['type'] != 'required_status_checks'],
                         [r for r in READ['rules'] if r['type'] != 'required_status_checks'])
        for key in ('name', 'target', 'enforcement', 'bypass_actors', 'conditions'):
            self.assertEqual(self.right[key], READ[key])
        self.assertNotIn('id', self.right)

    def test_each_thing_wrong_is_said(self):
        self.wrong('not required', lambda r: self.checks(r)['required_status_checks'].pop())
        self.wrong('not named', lambda r: self.checks(r)['required_status_checks'].append(
            {'context': 'Something else', 'integration_id': rc.GITHUB_ACTIONS}))
        self.wrong('any app', lambda r: self.checks(r)['required_status_checks'][0].pop('integration_id'))
        self.wrong('up to date', lambda r: self.checks(r).update(strict_required_status_checks_policy=False))
        self.wrong('new branch', lambda r: self.checks(r).update(do_not_enforce_on_create=True))
        self.wrong('not active', lambda r: r.update(enforcement='evaluate'))
        self.wrong('not for main', lambda r: r['conditions']['ref_name'].update(include=['refs/heads/other']))
        self.wrong('pass it by', lambda r: r.update(bypass_actors=[{'actor_id': 5, 'actor_type': 'RepositoryRole'}]))
        self.wrong('pull_request', lambda r: r.update(rules=[x for x in r['rules'] if x['type'] != 'pull_request']))
        self.wrong('no status checks', lambda r: r.update(rules=[x for x in r['rules'] if x['type'] != 'required_status_checks']))

    def test_the_exit_code_reaches_the_shell(self):
        def run(text, *args):
            return subprocess.run([sys.executable, os.path.join(HERE, 'ruleset_check.py'), *args], input=text, text=True,
                                  capture_output=True, check=False)
        self.assertEqual(run(json.dumps(READ), 'check').returncode, 1)
        put = run(json.dumps(READ), 'body')
        self.assertEqual(put.returncode, 0)
        self.assertEqual(run(put.stdout, 'check').returncode, 0)
        self.assertEqual(run('{"message": "Not Found"}', 'check').returncode, 1)
        self.assertEqual(run('', 'check').returncode, 1)
        self.assertEqual(run(json.dumps(READ)).returncode, 2)


if __name__ == '__main__':
    unittest.main()
