#!/usr/bin/env python3
# This file is part of Moodle - https://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
"""A workflow step prepares as many sittings as the script it runs needs (Worker CI 21.12.2026, #184 DoD04).

    check_fixture_sizes.py [ROOT]      ROOT: the plugin (default: two levels above this file)
    check_fixture_sizes.py --self-test

Build 2026121600 raised identity_race.php to 22 queued sittings; its step in worker-e2e.yml still prepared 16, and the
dispatched worker end-to-end run failed there on all six legs — unnoticed until then, as that job only runs when
dispatched. A script states what it needs as "needs at least N queued sittings" (its cli_error); a step that runs it
prepares with e2e_prepare.php --persons=M (per run). M < N in one step is red, as is a script the step runs whose
need it cannot read while the step prepares a run for it.
"""

import glob
import os
import re
import sys
import tempfile

NEED = re.compile(r'needs at least (\d+) queued sittings')
PREPARE = re.compile(r'e2e_prepare\.php\s+[^\n|]*?--persons=(\d+)')
RUNS = re.compile(r'(?:local/catquizlab/|\$PLUGIN/|\$\{?PLUGIN\}?/)?cli/([a-z0-9_]+)\.php')


def needs(root):
    out = {}
    for path in glob.glob(os.path.join(root, 'cli', '*.php')):
        with open(path, encoding='utf-8') as f:
            m = NEED.findall(f.read())
        if m:
            out[os.path.basename(path)[:-4]] = max(int(x) for x in m)
    return out


def steps(text):
    """(name, run block) of every step with a run: block, by indentation."""
    out = []
    lines = text.splitlines()
    i = 0
    name = '?'
    while i < len(lines):
        line = lines[i]
        m = re.match(r'\s*- name:\s*(.*)', line)
        if m:
            name = m.group(1).strip()
        m = re.match(r'(\s*)run:\s*\|', line)
        if m:
            indent = len(m.group(1))
            block = []
            i += 1
            while i < len(lines) and (not lines[i].strip() or len(lines[i]) - len(lines[i].lstrip()) > indent):
                block.append(lines[i])
                i += 1
            out.append((name, '\n'.join(block)))
            continue
        i += 1
    return out


def check(root):
    need = needs(root)
    problems = []
    checked = 0
    for wf in sorted(glob.glob(os.path.join(root, '.github', 'workflows', '*.yml'))):
        with open(wf, encoding='utf-8') as f:
            text = f.read()
        for name, block in steps(text):
            prepared = [int(x) for x in PREPARE.findall(block)]
            if not prepared:
                continue
            for script in sorted(set(RUNS.findall(block)) - {'e2e_prepare'}):
                if script not in need:
                    continue
                checked += 1
                if min(prepared) < need[script]:
                    problems.append(f'{os.path.basename(wf)}: step "{name}" prepares --persons={min(prepared)}, '
                                    f'{script}.php needs at least {need[script]} queued sittings')
    return checked, problems


def self_test():
    cases = failed = 0

    def expect(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    with tempfile.TemporaryDirectory() as root:
        os.makedirs(os.path.join(root, 'cli'))
        os.makedirs(os.path.join(root, '.github', 'workflows'))
        with open(os.path.join(root, 'cli', 'race.php'), 'w', encoding='utf-8') as f:
            f.write("cli_error('The run needs at least 22 queued sittings (e2e_prepare.php --persons=22).');\n")

        def workflow(persons):
            with open(os.path.join(root, '.github', 'workflows', 'w.yml'), 'w', encoding='utf-8') as f:
                f.write('jobs:\n  e2e:\n    steps:\n      - name: race\n        run: |\n'
                        f'          runid=$(php local/catquizlab/cli/e2e_prepare.php --persons={persons} --name="r")\n'
                        '          php local/catquizlab/cli/race.php --runid="$runid"\n'
                        '      - name: other\n        run: |\n          php local/catquizlab/cli/race.php --help\n')

        workflow(16)
        n, p = check(root)
        expect('the drift of 21.12.2026 (16 prepared, 22 needed) is red', n == 1 and len(p) == 1 and '22' in p[0])
        workflow(22)
        n, p = check(root)
        expect('as many as needed is green', n == 1 and not p)
        workflow(30)
        expect('more than needed is green', not check(root)[1])
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


def main(argv):
    if argv[1:2] == ['--self-test']:
        return self_test()
    root = argv[1] if len(argv) > 1 else os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
    n, problems = check(root)
    for p in problems:
        print('FAIL ' + p)
    print(f'Fixture sizes: {n} step(s) checked, {len(problems)} too small.')
    return 1 if problems or n == 0 else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
