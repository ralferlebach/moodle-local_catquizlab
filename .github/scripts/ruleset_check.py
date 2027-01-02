#!/usr/bin/env python3
"""Whether main requires the checks that .github/required-checks.json names (#234). Reads only.

    python3 .github/scripts/ruleset_check.py check  < ruleset.json
    python3 .github/scripts/ruleset_check.py body   < ruleset.json > body.json

ruleset.json is what GitHub answers for the ruleset:

    gh api repos/<owner>/<repo>/rulesets/<id> > ruleset.json

check: exit 0 where the ruleset is active for the default branch, requires exactly the named checks, each from GitHub Actions,
  on the current head of the pull request (strict), and nobody may pass it by. Anything else is said, exit 1.
body: the same ruleset with that rule put right and everything else as it was: name, target, conditions, who may bypass it, the
  other rules. Its owner sends it with "gh api -X PUT … --input body.json"; this script sends nothing.
"""

import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))

# The app that reports the checks of GitHub Actions; a check of this name by anything else does not count.
GITHUB_ACTIONS = 15368
KEPT = ('name', 'target', 'enforcement', 'bypass_actors', 'conditions', 'rules')


def required():
    """The names of the checks, as the repository has them."""
    with open(os.path.join(HERE, '..', 'required-checks.json'), encoding='utf-8') as f:
        return json.load(f)['checks']


def problems(ruleset, names):
    """What keeps the ruleset from requiring these checks."""
    found = []
    if ruleset.get('enforcement') != 'active':
        found.append(f"the ruleset is not active: {ruleset.get('enforcement')}")
    refs = ruleset.get('conditions', {}).get('ref_name', {})
    if not {'~DEFAULT_BRANCH', 'refs/heads/main', '~ALL'} & set(refs.get('include', [])):
        found.append(f"the ruleset is not for main: {refs.get('include')}")
    if ruleset.get('bypass_actors'):
        found.append(f"who may pass it by: {len(ruleset['bypass_actors'])}")
    rules = {rule['type']: rule.get('parameters', {}) for rule in ruleset.get('rules', [])}
    for kind in ('pull_request', 'non_fast_forward', 'deletion'):
        if kind not in rules:
            found.append(f'the rule "{kind}" is missing')
    checks = rules.get('required_status_checks')
    if checks is None:
        return found + ['no status checks are required']
    if not checks.get('strict_required_status_checks_policy'):
        found.append('a pull request need not be up to date with main')
    if checks.get('do_not_enforce_on_create'):
        found.append('the checks are not required of a new branch')
    have = {check['context']: check.get('integration_id') for check in checks.get('required_status_checks', [])}
    found += [f'not required: {name}' for name in names if name not in have]
    found += [f'required, but not named in the repository: {name}' for name in have if name not in names]
    found += [f'taken from any app, not only from GitHub Actions: {name}' for name in names
              if name in have and have[name] != GITHUB_ACTIONS]
    return found


def body(ruleset, names):
    """The ruleset as it is, with the rule of the status checks put right."""
    out = {key: ruleset[key] for key in KEPT if key in ruleset}
    rule = {'type': 'required_status_checks', 'parameters': {
        'strict_required_status_checks_policy': True,
        'do_not_enforce_on_create': False,
        'required_status_checks': [{'context': name, 'integration_id': GITHUB_ACTIONS} for name in names]}}
    out['rules'] = [r for r in ruleset.get('rules', []) if r['type'] != 'required_status_checks'] + [rule]
    return out


def main(args):
    if args not in (['check'], ['body']):
        print(__doc__, file=sys.stderr)
        return 2
    try:
        ruleset = json.load(sys.stdin)
        if not isinstance(ruleset, dict) or 'rules' not in ruleset:
            raise ValueError('no ruleset')
    except ValueError as e:
        print(f'ruleset: FAIL\n{e}', file=sys.stderr)
        return 1
    if args == ['body']:
        print(json.dumps(body(ruleset, required()), indent=2, ensure_ascii=False))
        return 0
    found = problems(ruleset, required())
    print('ruleset: FAIL' if found else f'ruleset: {len(required())} checks required')
    print('\n'.join(found))
    return 1 if found else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
