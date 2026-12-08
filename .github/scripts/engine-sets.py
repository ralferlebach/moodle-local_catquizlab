#!/usr/bin/env python3
"""The engine sets an end-to-end matrix runs (#188 AK03): the release legs always, a candidate leg only where the branch
heads of its line differ from the release pins.

A candidate leg on a commit identical to the release pins plays the same thing twice and proves nothing new; it is left
out and said as such ("identical", not PASS). Where the heads cannot be read, the candidate leg runs: a check that
cannot be made is not taken as a difference avoided.

    engine-sets.py <engine-pins.env> <engine-pins-candidate.env> <matrix.json> [--heads heads.json]

<matrix.json> is the full include list (release and candidate legs, each with "stack" and "pins"). Prints one line
"include=<json>" for $GITHUB_OUTPUT and writes engine-sets.json beside the working directory: per line, the release
pins, the heads found and the decision. --heads takes the heads from a file instead of git ls-remote (the unit test).
"""

import json
import subprocess
import sys

REPOS = {
    'CATQUIZ': 'https://github.com/ralferlebach/moodle-local_catquiz.git',
    'ADAPTIVEQUIZ': 'https://github.com/ralferlebach/moodle-mod_adaptivequiz.git',
    'CATMODEL': 'https://github.com/ralferlebach/moodle-adaptivequizcatmodel_catquiz.git',
}
TABLE_REPO = 'https://github.com/Wunderbyte-GmbH/moodle-local_wunderbyte_table.git'
LINE_OF_STACK = {'legacy': 'LEGACY', 'moodle5': 'M5', 'moodle53': 'M5'}


def read_env(path):
    """KEY=VALUE lines of an env file."""
    out = {}
    with open(path) as handle:
        for line in handle:
            if '=' in line and not line.lstrip().startswith('#'):
                key, value = line.strip().split('=', 1)
                out[key] = value
    return out


def ls_remote(repo, ref):
    """The commit a branch or tag names now, or None."""
    try:
        out = subprocess.run(['git', 'ls-remote', repo, ref, f'{ref}^{{}}'], capture_output=True, text=True,
                             timeout=60).stdout
    except (OSError, subprocess.SubprocessError):
        return None
    rows = [line.split('\t') for line in out.splitlines() if '\t' in line]
    peeled = [sha for sha, name in rows if name.endswith('^{}')]
    plain = [sha for sha, name in rows if not name.endswith('^{}')]
    found = peeled or plain
    return found[0] if found else None


def decide(release, candidate, heads):
    """Per engine line: identical (True), different (False) or unknown (None), with what was compared."""
    out = {}
    for line in ('LEGACY', 'M5'):
        compared = {}
        same = True
        for key in REPOS:
            want = release.get(f'{line}_{key}_SHA')
            got = heads.get(f'{line}_{key}')
            compared[key] = {'release': want, 'head': got, 'ref': candidate.get(f'{line}_{key}_REF')}
            if got is None:
                same = None if same is not False else False
            elif got != want:
                same = False
        table = heads.get('TABLE')
        compared['TABLE'] = {'release': release.get('WUNDERBYTE_TABLE_SHA'), 'head': table,
                             'ref': candidate.get('WUNDERBYTE_TABLE_REF')}
        if table is None:
            same = None if same is not False else False
        elif table != release.get('WUNDERBYTE_TABLE_SHA'):
            same = False
        out[line] = {'identical': same, 'compared': compared}
    return out


def select(matrix, decisions):
    """The include list to run: every release leg; a candidate leg unless its line is identical with the pins."""
    keep = []
    for leg in matrix:
        if leg.get('pins') != 'candidate':
            keep.append(leg)
            continue
        if decisions[LINE_OF_STACK[leg['stack']]]['identical'] is True:
            continue
        keep.append(leg)
    return keep


def resolve_heads(candidate):
    """git ls-remote of every candidate ref."""
    heads = {}
    for line in ('LEGACY', 'M5'):
        for key, repo in REPOS.items():
            ref = candidate.get(f'{line}_{key}_REF')
            heads[f'{line}_{key}'] = ls_remote(repo, ref) if ref else None
    ref = candidate.get('WUNDERBYTE_TABLE_REF')
    heads['TABLE'] = ls_remote(TABLE_REPO, ref) if ref else None
    return heads


def main(argv):
    release = read_env(argv[1])
    candidate = read_env(argv[2])
    matrix = json.load(open(argv[3]))
    if len(argv) > 5 and argv[4] == '--heads':
        heads = json.load(open(argv[5]))
    else:
        heads = resolve_heads(candidate)
    decisions = decide(release, candidate, heads)
    include = select(matrix, decisions)
    json.dump({'decisions': decisions, 'include': include}, open('engine-sets.json', 'w'), indent=2)
    for line, decision in decisions.items():
        state = {True: 'identical with the release pins: candidate legs left out',
                 False: 'different from the release pins: candidate legs run',
                 None: 'heads not readable: candidate legs run'}[decision['identical']]
        print(f'{line}: {state}', file=sys.stderr)
    print('include=' + json.dumps(include, separators=(',', ':')))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
