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
"""The output, state and budget contract of a D1 segment (#172/#177/#183, re-audit 2026121703 section 5.1).

d1-segment.sh itself, played offline: Moodle's command-line scripts, the database tool and the services are stand-ins;
the segment's own logic, d1_segment_row.py, long_run_checkpoint.py and d1_telemetry_check.py are the real ones. What
the workflow relies on before any further segment is dispatched:

- a segment that played without finishing writes a fresh checkpoint and says checkpoint=written before any report;
- a report that fails after it ends the segment red, and the fresh checkpoint stays to be handed on;
- a segment that finishes the cell and whose report fails is red, says no done=true and leaves no done.json: no end
  is claimed without its reports;
- a finished segment with its reports leaves done.json and done=true; the next segment plays nothing;
- too little time left after the preparation: red before any play, no checkpoint;
- the phases are timed (start, prepared, played, checkpoint, reported, end): the measured budget for POST_MIN.
"""

import json
import os
import shutil
import stat
import subprocess
import tempfile
import time
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))

PHP = r'''#!/usr/bin/env python3
import json, os, sys
args = sys.argv[1:]
script = os.path.basename(args[0]) if args else ''
opts = dict(a[2:].split('=', 1) for a in args[1:] if a.startswith('--') and '=' in a)
fail = os.environ.get('STUB_FAIL', '').split(',')
if script.replace('.php', '') in fail:
    print(script + ': stand-in failure', file=sys.stderr)
    sys.exit(3)
if script == 'smoke.php':
    # As smoke.php sizes a classical pool: three subscales of max(12, ceil(2 * minanswers / 3)) items.
    minanswers = int(opts.get('minanswers', '0'))
    pool = int(os.environ.get('STUB_POOL') or 3 * max(12, -(-(2 * minanswers) // 3)))
    json.dump({'experimentid': 7, 'verdict': 'prepared', 'poolitems': pool}, open(opts['summary'], 'w'))
elif script == 'db_health.php':
    print('{}')
elif script == 'load_sampler.php':
    print(json.dumps({'t': 1, 'workerslive': 2}))
elif script == 'long_run_segment.php':
    before, after = int(os.environ.get('STUB_BEFORE', '0')), int(os.environ.get('STUB_AFTER', '40'))
    done = os.environ.get('STUB_DONE') == 'true'
    json.dump({'experimentid': 7, 'done': done, 'problems': [], 'before': {'1': {'answered': before}},
               'after': {'1': {'answered': after}}, 'answeredbefore': before, 'answeredafter': after},
              open(opts['summary'], 'w'))
elif script == 'request_report.php':
    with open(opts['raw'], 'w') as f:
        f.write('unixms,page,durationms\n1,/a,5\n2,/b,6\n')
    print(json.dumps({'requests': 2, 'http5xx': 0, 'fatals': 0}))
elif script == 'trace_report.php':
    with open(opts['spans-ndjson'], 'w') as f:
        f.write('{"span": "strategy:select_question"}\n')
    print(json.dumps({'traces': 2, 'selector': {'p50': 1}}))
elif script == 'long_run_check.php':
    # As the real check: every trace holds --answers answers; the stand-in's sittings answered the whole pool.
    pool = int(os.environ.get('STUB_TRACE') or 2502)
    want = int(opts.get('answers', '0'))
    problems = [] if want == pool else [f'sitting 1: trace holds {pool} answers, {want} expected']
    if '--json' in args:
        print(json.dumps({'runs': {'1': {'pool': pool, 'expected': want, 'sittings': 2}}, 'sittings': 2,
                          'problems': problems, 'retried': 0, 'baselines': []}))
    elif problems:
        print('long run check: FAIL — ' + problems[0].split(': ', 1)[1])
    else:
        print('long run check: PASS')
    sys.exit(1 if problems else 0)
elif script == 'export_lifecycle.php':
    print(json.dumps({'meta': {'filter': {'experimentid': int(opts.get('experimentid', '0'))}}}))
    for sitting in (1, 2):
        print(json.dumps({'attemptid': sitting, 'action': 'attempt_collected'}))
    print(json.dumps({'end': {'count': 2, 'nextcursor': None, 'complete': True}}))
'''

DB = r'''#!/bin/bash
# The database tool's stand-in: the statistics of a step, a dump, a restore.
case "$2" in
    begin) ;;
    end) echo '{"statements": [{"calls": 1, "rows": 1, "total_ms": 1}]}' > "$4/$3-sqlstats.json" ;;
    dump) echo "dump of $(date +%s%N)" > "$3" ;;
    restore) test -s "$3" ;;
esac
'''


def executable(path, text):
    with open(path, 'w', encoding='utf-8') as f:
        f.write(text)
    os.chmod(path, os.stat(path).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)


class SegmentContract(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        t = self.tmp.name
        self.bin = os.path.join(t, 'bin')
        self.scripts = os.path.join(t, 'scripts')
        for d in (self.bin, self.scripts, os.path.join(t, 'home', 'moodledata'), os.path.join(t, 'initd'),
                  os.path.join(t, 'moodle'), os.path.join(t, 'core'), os.path.join(t, 'state'),
                  os.path.join(t, 'evidence', 'd1')):
            os.makedirs(d, exist_ok=True)
        executable(os.path.join(self.bin, 'php'), PHP)
        executable(os.path.join(self.bin, 'sudo'), '#!/bin/bash\nif [ "$1" = service ]; then exit 0; fi\nexec "$@"\n')
        executable(os.path.join(t, 'initd', 'php8.3-fpm'), '#!/bin/bash\n')
        executable(os.path.join(self.scripts, 'd1-db.sh'), DB)
        for name in ('d1_segment_row.py', 'long_run_checkpoint.py', 'd1_telemetry_check.py'):
            shutil.copy(os.path.join(HERE, name), self.scripts)
        with open(os.path.join(t, 'home', 'moodledata', 'site.txt'), 'w', encoding='utf-8') as f:
            f.write('data')
        with open(os.path.join(t, 'evidence', 'vmstat.txt'), 'w', encoding='utf-8') as f:
            f.write(' 1  0 0 100 0 0 0 0 0 0 1 1 1 1 98 0\n')
        self.state = os.path.join(t, 'state')
        self.out = os.path.join(t, 'evidence', 'd1')

    def play(self, seg, deadline=None, **stub):
        t = self.tmp.name
        output = os.path.join(t, f'output-{seg}-{time.time_ns()}')
        env = dict(os.environ, PATH=self.bin + os.pathsep + os.environ['PATH'], HOME=os.path.join(t, 'home'),
                   DB='pgsql', ANSWERS='2500', EFFECTIVE=os.environ.get('TEST_EFFECTIVE', '2502'), WORKERS='2', SEG=str(seg), LINE='d1-pgsql-labbase-2500-w20',
                   STATE=self.state, OUT=self.out, MOODLE_ROOT=os.path.join(t, 'moodle'),
                   CORE_ROOT=os.path.join(t, 'core'), SCRIPTS=self.scripts, INITD=os.path.join(t, 'initd'),
                   GITHUB_OUTPUT=output, GITHUB_SHA='a' * 40, GITHUB_RUN_ID='42', SEGMENT_MIN='250', POST_MIN='45')
        if deadline is not None:
            env['STEP_DEADLINE'] = str(deadline)
        env.update({f'STUB_{k.upper()}': v for k, v in stub.items()})
        p = subprocess.run(['bash', os.path.join(HERE, 'd1-segment.sh')], env=env, capture_output=True, text=True,
                           check=False, timeout=120)
        outputs = {}
        if os.path.isfile(output):
            with open(output, encoding='utf-8') as f:
                for line in f:
                    k, _, v = line.strip().partition('=')
                    outputs[k] = v  # the last value of a key counts, as on GitHub
        return p.returncode, outputs, p.stdout + p.stderr

    def phases(self, seg):
        with open(os.path.join(self.out, f'seg{seg}-phases.jsonl'), encoding='utf-8') as f:
            return [json.loads(line)['phase'] for line in f]

    def test_an_open_segment_hands_on_a_fresh_checkpoint(self):
        code, out, log = self.play(1, done='false')
        self.assertEqual(0, code, log)
        self.assertEqual('written', out.get('checkpoint'))
        self.assertEqual('false', out.get('done'))
        with open(os.path.join(self.state, 'checkpoint.json'), encoding='utf-8') as f:
            cp = json.load(f)
        self.assertEqual((1, 0, 40), (cp['segment'], cp['answeredbefore'], cp['answeredafter']))
        self.assertEqual(['start', 'prepared', 'played', 'checkpoint', 'reported', 'end'], self.phases(1))

    def test_a_report_failing_after_the_checkpoint_is_red_and_keeps_it(self):
        code, out, log = self.play(1, done='false', fail='request_report')
        self.assertNotEqual(0, code, log)
        self.assertEqual('written', out.get('checkpoint'))
        self.assertNotIn('done', out)
        self.assertTrue(os.path.isfile(os.path.join(self.state, 'checkpoint.json')))
        self.assertIn('request_report.php exit', log)

    def test_a_terminal_segment_whose_report_fails_claims_no_end(self):
        self.assertEqual(0, self.play(1, done='false')[0])
        code, out, log = self.play(2, done='true', before='40', after='80', fail='trace_report')
        self.assertNotEqual(0, code, log)
        self.assertNotEqual('true', out.get('done'))
        self.assertNotEqual('written', out.get('checkpoint'))
        self.assertFalse(os.path.exists(os.path.join(self.state, 'done.json')))
        self.assertFalse(os.path.exists(os.path.join(self.state, 'checkpoint.json')))

    def test_a_terminal_segment_with_its_reports_ends_the_cell(self):
        self.assertEqual(0, self.play(1, done='false')[0])
        code, out, log = self.play(2, done='true', before='40', after='80')
        self.assertEqual(0, code, log)
        self.assertEqual('true', out.get('done'))
        with open(os.path.join(self.state, 'done.json'), encoding='utf-8') as f:
            self.assertEqual(2, json.load(f)['segment'])
        code, out, log = self.play(3)
        self.assertEqual(0, code, log)
        self.assertEqual('true', out.get('done'))
        self.assertIn('nothing to play', log)

    def test_the_design_is_manifested_before_the_play(self):
        """Nominal and effective answers beside the evidence of segment 1, written before the play (5.3)."""
        code, out, log = self.play(1, done='false')
        self.assertEqual(0, code, log)
        with open(os.path.join(self.out, 'design.json'), encoding='utf-8') as f:
            self.assertEqual({'nominal': 2500, 'effective': 2502, 'poolitems': 2502}, json.load(f))
        self.assertIn('2500 nominal answers, 2502 effective', log)

    def test_a_pool_of_another_size_plays_nothing(self):
        code, out, log = self.play(1, done='false', pool='2500')
        self.assertNotEqual(0, code, log)
        self.assertIn('the prepared pool holds 2500 items, the plan manifests 2502', log)
        self.assertNotIn('played', self.phases(1))
        self.assertFalse(os.path.exists(os.path.join(self.state, 'checkpoint.json')))

    def test_the_finished_traces_are_checked_against_the_effective_count(self):
        """D1 50507193371: complete traces of 2502 answers were checked against the nominal 2500 and failed."""
        self.assertEqual(0, self.play(1, done='false')[0])
        code, out, log = self.play(2, done='true', before='40', after='80')
        self.assertEqual(0, code, log)
        with open(os.path.join(self.out, 'check.txt'), encoding='utf-8') as f:
            self.assertIn('PASS', f.read())
        # The structured proofs d1_compare.py reads (re-audit 2026122200 3.2): the check as JSON, the lifecycle.
        with open(os.path.join(self.out, 'check.json'), encoding='utf-8') as f:
            check = json.load(f)
        self.assertEqual([], check['problems'])
        self.assertEqual(2502, check['runs']['1']['expected'])
        with open(os.path.join(self.out, 'lifecycle.ndjson'), encoding='utf-8') as f:
            lines = [json.loads(x) for x in f]
        self.assertTrue(lines[-1]['end']['complete'])

    def test_a_trace_short_of_the_effective_count_is_red(self):
        """The effective count is the target, not whatever the run holds: a short trace stays a failure."""
        self.assertEqual(0, self.play(1, done='false')[0])
        code, out, log = self.play(2, done='true', before='40', after='80', trace='2499')
        self.assertNotEqual(0, code, log)
        self.assertIn('trace holds 2499 answers, 2502 expected', log)
        self.assertFalse(os.path.exists(os.path.join(self.state, 'done.json')))
        # The lifecycle is kept for the analysis although the check failed (D1 50507193371 lost it to set -e).
        self.assertTrue(os.path.getsize(os.path.join(self.out, 'lifecycle.ndjson')) > 0)
        with open(os.path.join(self.out, 'check.json'), encoding='utf-8') as f:
            self.assertEqual(['sitting 1: trace holds 2499 answers, 2502 expected'], json.load(f)['problems'])

    def test_a_checkpoint_of_no_progress_is_red(self):
        code, out, log = self.play(1, done='false', before='0', after='0')
        self.assertNotEqual(0, code, log)
        self.assertNotEqual('written', out.get('checkpoint'))

    def test_too_little_time_after_the_preparation_plays_nothing(self):
        code, out, log = self.play(1, deadline=int(time.time()) + 60 * 60, done='false')
        self.assertNotEqual(0, code, log)
        self.assertEqual('none', out.get('checkpoint'))
        self.assertIn('nothing played', log)
        self.assertFalse(os.path.exists(os.path.join(self.state, 'checkpoint.json')))


if __name__ == '__main__':
    unittest.main()
