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
sys.path.insert(0, HERE)
import d1_cells  # noqa: E402
import d1_compare  # noqa: E402  the pins of this checkout
CELL = 'pgsql:labbase:625:30'
PAGES = (('/mod/adaptivequiz/attempt.php', ''), ('/webservice/rest/server.php', 'local_catquizlab_oracle_answer'),
         ('/webservice/rest/server.php', 'local_catquizlab_job_complete'))


def run(*args):
    p = subprocess.run([sys.executable, *args], capture_output=True, text=True, check=False)
    return p.returncode, p.stdout + p.stderr


WORKERS, EFFECTIVE = 30, 624  # the cell's workers and the effective answers of 625 (d1_cells.effective_answers)
ORACLE = WORKERS * EFFECTIVE
OTHER = 40
ROWS = ORACLE + OTHER


def write_step(d1, step, slow):
    """A step's telemetry as load_matrix.sh leaves it: every file d1_telemetry_check.py requires, the W x effective
    oracle answers of the cell and the smoke summary of its W sittings (re-audit 2026122200 3.2)."""
    os.makedirs(d1, exist_ok=True)
    with open(os.path.join(d1, f'{step}-requests.csv'), 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f)
        w.writerow(['unixms', 'page', 'method', 'status', 'durationms', 'peakmb', 'rssmb', 'queries', 'connection',
                    'pid', 'attemptid', 'correlationid', 'wsfunction', 'dbms', 'dbreads', 'dbwrites'])
        for i in range(ROWS):
            page, ws = PAGES[1] if i < ORACLE else PAGES[(i % 2) * 2]
            w.writerow([1000 + i, page, 'POST', 200, slow * (20 + i % 7), 30, '', 12, 'normal', 1, 1 + i % 3, 'c', ws,
                        2 * slow, 5 * slow, 1])
    with open(os.path.join(d1, f'{step}-requests.json'), 'w', encoding='utf-8') as f:
        json.dump({'requests': ROWS, 'http5xx': 0, 'fatals': 0}, f)
    with open(os.path.join(d1, f'{step}-traces.json'), 'w', encoding='utf-8') as f:
        json.dump({'traces': 20, 'selector': {'p50': 50}}, f)
    with open(os.path.join(d1, f'{step}-spans.ndjson'), 'w', encoding='utf-8') as f:
        f.write('{"span": "strategy:select_question", "ms": 50}\n')
    with open(os.path.join(d1, f'{step}-samples.jsonl'), 'w', encoding='utf-8') as f:
        f.write(d1_compare._sample(1) + 'Terminated: 15\n')
    with open(os.path.join(d1, f'{step}-db.json'), 'w', encoding='utf-8') as f:
        json.dump({'connections': 10}, f)
    with open(os.path.join(d1, f'{step}-sqlstats.json'), 'w', encoding='utf-8') as f:
        json.dump({'statements': [{'calls': 100, 'rows': 1000 * slow, 'total_ms': 9.0, 'buffer_bytes': 8192}]}, f)
    with open(os.path.join(d1, f'{step}-smoke.json'), 'w', encoding='utf-8') as f:
        json.dump({'verdict': 'pass', 'sittings': {'total': WORKERS, 'collected': WORKERS, 'failed': 0},
                   'outputs': {'ids': {'valid': list(range(1, WORKERS + 1))}}, 'executions': {'failed': 0}}, f)
    with open(os.path.join(d1, 'matrix.jsonl'), 'a', encoding='utf-8') as f:
        f.write(json.dumps({'step': step, 'result': 'PASS', 'seconds': 600, 'samples': 1, 'requests': ROWS}) + '\n')
    with open(os.path.join(os.path.dirname(d1), 'vmstat.txt'), 'w', encoding='utf-8') as f:
        f.write('procs ---\n 1  0 0 100 0 0 0 0 0 0 1 1 1 1 98 0\n')


def write_current(base, step):
    """The leg measured now: its step and the manifest of this checkout (release set, its pins, the lab before)."""
    write_step(os.path.join(base, 'd1'), step, 1)
    pins = {k: v for k, v in d1_cells.release_pins().items() if k.endswith('_SHA')}
    with open(os.path.join(base, 'manifest.json'), 'w', encoding='utf-8') as f:
        json.dump({'runid': '9001', 'catquizlab': {'commit': 'c' * 40}, 'moodle': {'branch': 'MOODLE_405_STABLE'},
                   'engine': {'set': 'release', 'manifest': '\n'.join(
                       f'{d1_compare.component_of(k)}  ref  {v} 2026120401' for k, v in d1_compare.pins_of('release')[1].items())},
                   'database': 'postgres 16.16'}, f)
    with open(os.path.join(base, 'labbase.diff'), 'w', encoding='utf-8') as f:
        f.write('--- a/x\n+++ b/x\n')


def write_reference(refroot, ref, commit=None, pins=None, flat=False):
    """The accepted artefact as its run uploaded it: manifest.json, engine manifest and the job's d1/ directory.

    flat: as download-artifact v5 and later extract a single artefact downloaded by id — straight into the path, not
    into path/<name> (re-audit 2026121800 5.2: D1 50507193371 fetched its one reference so, and the comparison of
    2026121800 said "not fetched"). The workflow downloads one reference: flat is what it gets.
    """
    base = refroot if flat else os.path.join(refroot, ref['name'])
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
        code, text = run(os.path.join(HERE, 'd1_cells.py'), 'plan', '--cells', CELL, '--expect', '1', '--github-output', out)
        self.assertEqual(0, code, text)
        with open(out, encoding='utf-8') as f:
            self.plan = dict(line.rstrip('\n').split('=', 1) for line in f if '=' in line)
        self.refs = json.loads(self.plan['references'])
        self.reffile = os.path.join(self.tmp.name, 'references.json')
        with open(self.reffile, 'w', encoding='utf-8') as f:
            json.dump(self.refs, f)
        self.d1 = os.path.join(self.tmp.name, 'd1')
        self.refroot = os.path.join(self.tmp.name, 'ref')
        write_current(os.path.join(self.d1, 'd1-pgsql-labbase-625'), 'classic-w30')
        self.design = os.path.join(self.tmp.name, 'design.json')
        with open(self.design, 'w', encoding='utf-8') as f:
            f.write(self.plan['design'])

    def compare(self):
        return run(os.path.join(HERE, 'd1_compare.py'), self.d1, self.plan['cells'], '--expect', '1', '--design',
                   self.design, '--references', self.reffile, '--reference-root', self.refroot)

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
        self.assertIn('Every planned cell measured, terminal and paired: PASS.', text)

    def test_a_single_reference_as_download_artifact_extracts_it(self):
        """v5+: one artefact by id lies at the top of ref/; it is found and checked, not "not fetched"."""
        write_reference(self.refroot, self.refs[0], flat=True)
        code, text = self.compare()
        self.assertEqual(0, code, text)
        self.assertNotIn('not fetched', text)
        self.assertIn(f'(artefact at {self.refroot})', text)
        self.assertIn('median B/A', text)
        self.assertIn('PASS.', text)

    def test_a_flat_reference_of_another_commit_is_still_a_gap(self):
        write_reference(self.refroot, self.refs[0], commit='f' * 40, flat=True)
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('manifest names commit ffffff', text)

    def test_both_layouts_at_once_are_a_gap(self):
        write_reference(self.refroot, self.refs[0], flat=True)
        write_reference(self.refroot, self.refs[0])
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('which one is the artefact is not clear', text)

    def test_flat_files_with_two_references_are_a_gap(self):
        refs = self.refs + [dict(self.refs[0], name='d1-pgsql-release-100', mate='pgsql:release:100:30')]
        with open(self.reffile, 'w', encoding='utf-8') as f:
            json.dump(refs, f)
        write_reference(self.refroot, self.refs[0], flat=True)
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('whose they are is not clear', text)

    def test_a_reference_listed_twice_is_a_gap(self):
        with open(self.reffile, 'w', encoding='utf-8') as f:
            json.dump(self.refs * 2, f)
        write_reference(self.refroot, self.refs[0], flat=True)
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('listed 2 times in the plan', text)

    def test_a_current_leg_that_failed_is_not_compared_as_valid(self):
        write_reference(self.refroot, self.refs[0], flat=True)
        matrix = os.path.join(self.d1, 'd1-pgsql-labbase-625', 'd1', 'matrix.jsonl')
        with open(matrix, 'w', encoding='utf-8') as f:
            f.write(json.dumps({'step': 'classic-w30', 'result': 'FAIL', 'seconds': 600, 'samples': 1,
                                'requests': ROWS, 'verdict_reasons': ['2 sittings failed']}) + '\n')
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('GAP FAILED', text)
        self.assertIn('NOT A PASS', text)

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
            f.write(json.dumps({'step': 'classic-w30', 'result': 'FAIL', 'samples': 1, 'requests': ROWS}) + '\n')
        code, text = self.compare()
        self.assertEqual(1, code, text)
        self.assertIn('not a PASS', text)

    def test_without_the_references_the_leg_is_unpaired(self):
        write_reference(self.refroot, self.refs[0])
        code, text = run(os.path.join(HERE, 'd1_compare.py'), self.d1, self.plan['cells'], '--expect', '1',
                         '--design', self.design)
        self.assertEqual(1, code, text)
        self.assertIn('without its release leg in the plan', text)

    def test_the_open_cells_plan_one_reference(self):
        # The eight open cells (re-audit 22.12.2026): chains whose legs pair among themselves, no accepted reference.
        out = os.path.join(self.tmp.name, 'missing-output')
        code, text = run(os.path.join(HERE, 'd1_cells.py'), 'plan', '--cells', 'missing', '--expect', '8',
                         '--github-output', out)
        self.assertEqual(0, code, text)
        with open(out, encoding='utf-8') as f:
            plan = dict(line.rstrip('\n').split('=', 1) for line in f if '=' in line)
        self.assertEqual([], json.loads(plan['references']))
        self.assertEqual(8, len(plan['cells'].split()))
        # The accepted labbase 625/30 asked by hand still pairs with its accepted release leg as the one reference.
        out = os.path.join(self.tmp.name, 'one-output')
        code, text = run(os.path.join(HERE, 'd1_cells.py'), 'plan', '--cells', 'pgsql:labbase:625:30', '--expect', '1',
                         '--github-output', out)
        self.assertEqual(0, code, text)
        with open(out, encoding='utf-8') as f:
            plan = dict(line.rstrip('\n').split('=', 1) for line in f if '=' in line)
        self.assertEqual(['pgsql:labbase:625:30'], [r['cell'] for r in json.loads(plan['references'])])


class AuditorNegativeProbe(unittest.TestCase):
    """The re-audit's probe of 21.12.2026 (2026122100, section 4), as the auditor built it: two failed segments, one
    per leg of PG 2500/20 (result FAIL, done false, one answer), each with a minimal request CSV and statistics JSON.
    The comparison of 2026122100 read both, said A/B ['FAIL'], then "Every planned cell measured and paired." and
    exit 0. It must not pass."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = os.path.join(self.tmp.name, 'd1')
        for variant in ('labbase', 'release'):
            d = os.path.join(self.root, f'd1-pgsql-{variant}-2500-w20-seg1', 'd1')
            os.makedirs(d)
            with open(os.path.join(d, 'seg1-requests.csv'), 'w', encoding='utf-8') as f:
                f.write('unixms,page,durationms,wsfunction\n1,/webservice/rest/server.php,40,'
                        'local_catquizlab_oracle_answer\n')
            with open(os.path.join(d, 'seg1-sqlstats.json'), 'w', encoding='utf-8') as f:
                json.dump({'statements': [{'calls': 1, 'rows': 1, 'total_ms': 1.0}]}, f)
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps({'step': 'seg1', 'kind': 'segment', 'result': 'FAIL', 'done': False,
                                    'answered_before': 0, 'answered_after': 1, 'seconds': 60}) + '\n')

    def test_two_failed_segments_are_not_a_pass(self):
        code, text = run(os.path.join(HERE, 'd1_compare.py'), self.root, 'pgsql:labbase:2500:20 pgsql:release:2500:20')
        self.assertEqual(1, code, text)
        self.assertNotIn('Every planned cell measured', text)
        self.assertIn('GAP FAILED', text)
        self.assertIn('GAP NOT TERMINAL', text)
        self.assertIn('GAP MISSING', text)  # the telemetry a segment must carry: traces, spans, samples, vmstat
        self.assertIn('NOT A PASS', text)


class AuditorProbes20261222(unittest.TestCase):
    """The re-audit's two probes of 22.12.2026 (2026122200, section 3.2), through the command line: an empty cells
    string, and both PG 2500/20 legs of one segment with one oracle answer and one persisted answer, done, check.txt
    "PASS" and a lifecycle of one empty JSON line. Both were "Every planned cell measured, terminal and paired: PASS."
    and exit 0; the target of a leg is 20 x 2502 = 50040 answers."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = os.path.join(self.tmp.name, 'd1')
        os.makedirs(self.root)
        self.design = os.path.join(self.tmp.name, 'design.json')
        with open(self.design, 'w', encoding='utf-8') as f:
            json.dump({'design': 1, 'cells': {c: {'nominal': 2500, 'effective': 2502}
                                              for c in ('pgsql:labbase:2500:20', 'pgsql:release:2500:20')}}, f)

    def test_an_empty_plan_is_red(self):
        for args in ([], ['--expect', '0', '--design', self.design]):
            code, text = run(os.path.join(HERE, 'd1_compare.py'), self.root, '', *args)
            self.assertEqual(1, code, text)
            self.assertIn('GAP PLAN: the plan names no cell', text)
            self.assertNotIn('terminal and paired: PASS', text)
            self.assertIn('NOT A PASS', text)

    def test_legs_of_one_answer_are_red(self):
        for variant in ('labbase', 'release'):
            d = os.path.join(self.root, f'd1-pgsql-{variant}-2500-w20-seg1', 'd1')
            write_step(d, 'seg1', 1)
            with open(os.path.join(d, 'seg1-requests.csv'), 'w', encoding='utf-8') as f:
                f.write('unixms,page,durationms,wsfunction\n1,/webservice/rest/server.php,40,'
                        'local_catquizlab_oracle_answer\n')
            with open(os.path.join(d, 'seg1-requests.json'), 'w', encoding='utf-8') as f:
                json.dump({'requests': 1, 'http5xx': 0, 'fatals': 0}, f)
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps({'step': 'seg1', 'kind': 'segment', 'result': 'PASS', 'done': True, 'samples': 1,
                                    'requests': 1, 'answered_before': 0, 'answered_after': 1, 'seconds': 60}) + '\n')
            with open(os.path.join(d, 'check.txt'), 'w', encoding='utf-8') as f:
                f.write('PASS\n')
            with open(os.path.join(d, 'lifecycle.ndjson'), 'w', encoding='utf-8') as f:
                f.write('{}\n')
        code, text = run(os.path.join(HERE, 'd1_compare.py'), self.root, 'pgsql:labbase:2500:20 pgsql:release:2500:20',
                         '--expect', '2', '--design', self.design)
        self.assertEqual(1, code, text)
        self.assertNotIn('Every planned cell measured', text)
        self.assertIn('the chain persisted 1 answers in its segments, 20 x 2502 = 50040 expected', text)
        self.assertIn('GAP NOT TERMINAL', text)
        self.assertIn('GAP MANIFEST', text)
        self.assertIn('NOT A PASS', text)


class AuditorProbe20261223(unittest.TestCase):
    """The re-audit's probe of 23.12.2026 (2026122201, section 4.1), as described there: both PG 2500/20 legs one
    segment of 50040 oracle and persisted answers, the matrix row done, the summary not, every sitting cancelled with
    its engine attempt in progress, no check.json and no lifecycle. It was "terminal and paired: PASS", exit 0."""

    def test_a_row_alone_ends_no_chain(self):
        cells = 'pgsql:labbase:2500:20 pgsql:release:2500:20'
        with tempfile.TemporaryDirectory() as tmp:
            root = os.path.join(tmp, 'd1')
            for variant in ('labbase', 'release'):
                base = os.path.join(root, f'd1-pgsql-{variant}-2500-w20-seg1')
                d = os.path.join(base, 'd1')
                os.makedirs(d)
                d1_compare._manifest(base, 'pgsql', variant)
                n = d1_compare._requests(d, 'seg1', 1, n=50040, other=3)
                d1_compare._telemetry(d, 'seg1', n)
                ids = range(1, 21)
                with open(os.path.join(d, 'design.json'), 'w', encoding='utf-8') as f:
                    json.dump({'nominal': 2500, 'effective': 2502, 'poolitems': 2502}, f)
                with open(os.path.join(d, 'segment-1.json'), 'w', encoding='utf-8') as f:
                    json.dump({'experimentid': 1, 'done': False, 'problems': [], 'counts': {'45': 20},
                               'before': {str(i): {'status': 0, 'tries': 0, 'engineattemptid': 0, 'answered': None,
                                                   'hoststate': ''} for i in ids},
                               'after': {str(i): {'status': 45, 'tries': 1, 'engineattemptid': i, 'answered': 2502,
                                                  'hoststate': 'inprogress'} for i in ids},
                               'answeredbefore': 0, 'answeredafter': 50040}, f)
                with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                    f.write(json.dumps({'step': 'seg1', 'kind': 'segment', 'result': 'PASS', 'seconds': 60, 'samples': 1,
                                        'workers': 20, 'persons': 20, 'requests': 50043, 'answered_before': 0,
                                        'answered_after': 50040, 'done': True}) + '\n')
            plan = os.path.join(tmp, 'plan.json')
            with open(plan, 'w', encoding='utf-8') as f:
                json.dump(d1_compare._design(cells), f)
            code, text = run(os.path.join(HERE, 'd1_compare.py'), root, cells, '--expect', '2', '--design', plan,
                             '--run', '9001', '--commit', 'c' * 40)
        self.assertEqual(1, code, text)
        self.assertNotIn('Every planned cell measured', text)
        for side in ('A', 'B'):
            for words in ('contradict each other', 'said to end the cell', 'check.json missing', 'lifecycle.ndjson missing'):
                self.assertTrue(any(x.startswith('GAP NOT TERMINAL') and f' {side}: ' in x and words in x
                                    for x in text.splitlines()), f'{side}: {words}')


if __name__ == '__main__':
    unittest.main()
