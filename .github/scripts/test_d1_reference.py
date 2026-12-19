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
"""D1 offline, plan to comparison, with the accepted reference leg (#177/#183, re-audit 2026121703 section 5.1).

The way the workflow takes it, through the command lines: d1_cells.py plans the cells and names the accepted leg a
planned leg pairs with; the reference is fetched from its own run (here: a fixture in the artefact's layout, with the
manifest the real one carries); d1_compare.py checks it and compares. A valid pair gives a real comparison and exit 0;
a reference missing, altered or incompatible, and a leg with neither a planned nor an accepted partner, give exit 1 with
the gap named. Synthetic figures, no measurement.
"""

import csv
import json
import os
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
CELL = 'pgsql:labbase:625:30'
PAGES = (('/mod/adaptivequiz/attempt.php', ''), ('/webservice/rest/server.php', 'local_catquizlab_oracle_answer'),
         ('/webservice/rest/server.php', 'local_catquizlab_job_complete'))


def run(*args):
    p = subprocess.run([sys.executable, *args], capture_output=True, text=True, check=False)
    return p.returncode, p.stdout + p.stderr


def write_step(d1, step, slow, n=60):
    """A step's telemetry as load_matrix.sh leaves it: every file d1_telemetry_check.py requires."""
    os.makedirs(d1, exist_ok=True)
    with open(os.path.join(d1, f'{step}-requests.csv'), 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f)
        w.writerow(['unixms', 'page', 'method', 'status', 'durationms', 'peakmb', 'rssmb', 'queries', 'connection',
                    'pid', 'attemptid', 'correlationid', 'wsfunction', 'dbms', 'dbreads', 'dbwrites'])
        for i in range(n):
            page, ws = PAGES[i % len(PAGES)]
            w.writerow([1000 + i, page, 'POST', 200, slow * (20 + i % 7), 30, '', 12, 'normal', 1, 1 + i % 3, 'c', ws,
                        2 * slow, 5 * slow, 1])
    rows = n
    with open(os.path.join(d1, f'{step}-requests.json'), 'w', encoding='utf-8') as f:
        json.dump({'requests': rows, 'http5xx': 0, 'fatals': 0}, f)
    with open(os.path.join(d1, f'{step}-traces.json'), 'w', encoding='utf-8') as f:
        json.dump({'traces': 20, 'selector': {'p50': 50}}, f)
    with open(os.path.join(d1, f'{step}-spans.ndjson'), 'w', encoding='utf-8') as f:
        f.write('{"span": "strategy:select_question", "ms": 50}\n')
    with open(os.path.join(d1, f'{step}-samples.jsonl'), 'w', encoding='utf-8') as f:
        f.write('{"t": 1, "workerslive": 30}\n')
    with open(os.path.join(d1, f'{step}-db.json'), 'w', encoding='utf-8') as f:
        json.dump({'connections': 10}, f)
    with open(os.path.join(d1, f'{step}-sqlstats.json'), 'w', encoding='utf-8') as f:
        json.dump({'statements': [{'calls': 100, 'rows': 1000 * slow, 'total_ms': 9.0, 'buffer_bytes': 8192}]}, f)
    with open(os.path.join(d1, 'matrix.jsonl'), 'a', encoding='utf-8') as f:
        f.write(json.dumps({'step': step, 'result': 'PASS', 'seconds': 600, 'samples': 1, 'requests': rows}) + '\n')
    with open(os.path.join(os.path.dirname(d1), 'vmstat.txt'), 'w', encoding='utf-8') as f:
        f.write('procs ---\n 1  0 0 100 0 0 0 0 0 0 1 1 1 1 98 0\n')


def write_reference(refroot, ref, commit=None, pins=None):
    """The accepted artefact as its run uploaded it: manifest.json, engine manifest and the job's d1/ directory."""
    base = os.path.join(refroot, ref['name'])
    write_step(os.path.join(base, 'd1'), ref['step'], 3)
    listed = '\n'.join(f'component {v}' for v in (pins or ref['pins']).values())
    manifest = {'runid': ref['run'], 'catquizlab': {'commit': commit or ref['commit']},
                'engine': {'set': 'release', 'manifest': listed}, 'moodle': {'branch': ref['moodle']},
                'database': 'postgres 16.16'}
    with open(os.path.join(base, 'manifest.json'), 'w', encoding='utf-8') as f:
        json.dump(manifest, f)
    return base


class PlanToComparison(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        out = os.path.join(self.tmp.name, 'github-output')
        code, text = run(os.path.join(HERE, 'd1_cells.py'), 'plan', '--cells', CELL, '--github-output', out)
        self.assertEqual(0, code, text)
        with open(out, encoding='utf-8') as f:
            self.plan = dict(line.rstrip('\n').split('=', 1) for line in f if '=' in line)
        self.refs = json.loads(self.plan['references'])
        self.reffile = os.path.join(self.tmp.name, 'references.json')
        with open(self.reffile, 'w', encoding='utf-8') as f:
            json.dump(self.refs, f)
        self.d1 = os.path.join(self.tmp.name, 'd1')
        self.refroot = os.path.join(self.tmp.name, 'ref')
        write_step(os.path.join(self.d1, 'd1-pgsql-labbase-625', 'd1'), 'classic-w30', 1)

    def compare(self):
        return run(os.path.join(HERE, 'd1_compare.py'), self.d1, self.plan['cells'], '--references', self.reffile,
                   '--reference-root', self.refroot)

    def test_the_plan_names_the_accepted_leg(self):
        self.assertEqual(CELL, self.plan['cells'])
        self.assertEqual('17068134678', self.plan['refids'])
        self.assertEqual('49918437499', self.plan['refrun'])
        self.assertEqual([('pgsql:release:625:30', 'd1-pgsql-release-625', 'classic-w30')],
                         [(r['mate'], r['name'], r['step']) for r in self.refs])

    def test_a_valid_reference_gives_a_real_comparison(self):
        write_reference(self.refroot, self.refs[0])
        code, text = self.compare()
        self.assertEqual(0, code, text)
        self.assertIn('historical reference of run 49918437499, artefact 17068134678', text)
        self.assertIn('median B/A', text)
        self.assertIn('sha256 ', text)
        self.assertIn('before/after of the commits', text)
        self.assertIn('Every planned cell measured and paired.', text)

    def test_a_missing_reference_is_a_gap(self):
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('not fetched', text)

    def test_an_altered_reference_is_a_gap(self):
        base = write_reference(self.refroot, self.refs[0])
        path = os.path.join(base, 'd1', 'classic-w30-requests.csv')
        with open(path, encoding='utf-8') as f:
            lines = f.readlines()
        with open(path, 'w', encoding='utf-8') as f:
            f.writelines(lines[:-10])
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('requests disagree', text)

    def test_a_reference_of_another_commit_is_a_gap(self):
        write_reference(self.refroot, self.refs[0], commit='1' * 40)
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('manifest names commit 1111111', text)

    def test_a_reference_of_another_engine_set_is_a_gap(self):
        write_reference(self.refroot, self.refs[0], pins={'LEGACY_CATQUIZ_SHA': 'f' * 40})
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('its engine manifest does not carry', text)

    def test_a_reference_of_another_design_is_a_gap(self):
        write_reference(self.refroot, self.refs[0])
        refs = [dict(self.refs[0], design=self.refs[0]['design'] + 1)]
        with open(self.reffile, 'w', encoding='utf-8') as f:
            json.dump(refs, f)
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('measured with design', text)

    def test_a_reference_whose_step_failed_is_a_gap(self):
        base = write_reference(self.refroot, self.refs[0])
        with open(os.path.join(base, 'd1', 'matrix.jsonl'), 'w', encoding='utf-8') as f:
            f.write(json.dumps({'step': 'classic-w30', 'result': 'FAIL', 'samples': 1, 'requests': 60}) + '\n')
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('not a PASS', text)

    def test_without_the_references_the_leg_is_unpaired(self):
        write_reference(self.refroot, self.refs[0])
        code, text = run(os.path.join(HERE, 'd1_compare.py'), self.d1, self.plan['cells'])
        self.assertEqual(1, code, text)
        self.assertIn('without its release leg in the plan', text)

    def test_the_open_cells_plan_one_reference(self):
        out = os.path.join(self.tmp.name, 'missing-output')
        code, text = run(os.path.join(HERE, 'd1_cells.py'), 'plan', '--cells', 'missing', '--github-output', out)
        self.assertEqual(0, code, text)
        with open(out, encoding='utf-8') as f:
            plan = dict(line.rstrip('\n').split('=', 1) for line in f if '=' in line)
        self.assertEqual(['pgsql:labbase:625:30'], [r['cell'] for r in json.loads(plan['references'])])
        self.assertEqual(9, len(plan['cells'].split()))


if __name__ == '__main__':
    unittest.main()
