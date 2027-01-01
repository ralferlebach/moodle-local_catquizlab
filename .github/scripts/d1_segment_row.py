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
"""The matrix row of one D1 segment (#177/#183), and what a segment summary says.

Re-audit of build 2026121702: all eight segment-1 jobs of D1 run 49918437499 ended in "Play segment 1" with
"AttributeError: 'str' object has no attribute 'get'". The row was built inline in d1-segment.sh and iterated the
summary's "before"/"after" as lists; cli/long_run_segment.php writes them as objects keyed by sitting id (a list
only when empty), so the loop met the keys. The producer also writes the counters "answeredbefore" and
"answeredafter". Now:

- the counters are read, and checked against the maps' sums (objects or lists; an "answered" of null is 0, as in
  the producer); disagreement, a missing or non-numeric counter or a malformed map is a problem of the row, never
  an exception;
- `state` says what the segment hands on: "done", "open" (played, no problem, not finished: a checkpoint) or
  "problem" — the same reading for the checkpoint and the row.

    d1_segment_row.py state SUMMARY RC
    d1_segment_row.py row SUMMARY MATRIX NAME WORKERS FROM UNTIL RC SAMPLES REQUESTS TRACES [WEBLIMIT]
    d1_segment_row.py --self-test
"""

import json
import os
import sys
import tempfile

FIXTURES = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'fixtures', 'd1-segment')


def load_summary(path):
    """The summary, or a stand-in that says it is missing."""
    try:
        with open(path, encoding='utf-8') as f:
            s = json.load(f)
    except (OSError, ValueError):
        return {'problems': ['no segment summary'], 'done': False}
    if not isinstance(s, dict):
        return {'problems': ['segment summary is not an object'], 'done': False}
    return s


def map_sum(sittings):
    """The answers of a sittings map: an object keyed by sitting id, or a list (empty). None where malformed."""
    if sittings is None:
        return 0
    if isinstance(sittings, dict):
        values = sittings.values()
    elif isinstance(sittings, list):
        values = sittings
    else:
        return None
    total = 0
    for v in values:
        if not isinstance(v, dict):
            return None
        a = v.get('answered')
        if a is None:
            continue
        if isinstance(a, bool) or not isinstance(a, (int, float)) or a < 0 or int(a) != a:
            return None
        total += int(a)
    return total


def answered(s):
    """(before, after, problems): the producer's counters, checked against the maps."""
    problems = []
    out = []
    for side in ('before', 'after'):
        counter = s.get('answered' + side)
        summed = map_sum(s.get(side))
        if summed is None:
            problems.append(f'sittings map "{side}" is malformed')
        if counter is None or isinstance(counter, bool) or not isinstance(counter, int) or counter < 0:
            problems.append(f'counter "answered{side}" missing or not a number')
            out.append(summed)
        else:
            if summed is not None and summed != counter:
                problems.append(f'counter "answered{side}" {counter} disagrees with its sittings map ({summed})')
            out.append(counter)
    return out[0], out[1], problems


def state(s, rc):
    """What the segment hands on: done, open or problem."""
    if s.get('problems') or int(rc) != 0:
        return 'problem'
    _, _, problems = answered(s)
    if problems:
        return 'problem'
    return 'done' if s.get('done') is True else 'open'


def build_row(s, name, workers, start, end, rc, samples, r, t, weblimit):
    """The matrix row, and whether the segment finished the cell without a problem."""
    problems = list(s.get('problems') or [])
    if int(rc) != 0 and not problems:
        problems.append(f'long_run_segment.php exit {rc}')
    before, after, counted = answered(s)
    problems += counted
    row = {'step': name, 'mode': 'classic', 'workers': int(workers), 'persons': int(workers), 'kind': 'segment',
           'result': 'FAIL' if problems else 'PASS', 'verdict_reasons': problems, 'seconds': int(end) - int(start),
           'from': int(start), 'until': int(end), 'samples': samples, 'requests': r.get('requests'),
           'http5xx': r.get('http5xx'), 'fatals': r.get('fatals'), 'php_peak_mb': r.get('peakmb'),
           'queries_per_request': r.get('queries'), 'request_ms': r.get('durationms'), 'web_memory_limit': weblimit,
           'engine_traces': t.get('traces'), 'engine_kinds': t.get('kinds'), 'engine_selector_ms': t.get('selector'),
           'answered_before': before, 'answered_after': after, 'done': s.get('done') is True}
    return row, bool(s.get('done') is True and not problems)


def count_samples(path):
    n = 0
    try:
        with open(path, encoding='utf-8') as f:
            for line in f:
                try:
                    json.loads(line)
                    n += 1
                except ValueError:
                    pass
    except OSError:
        pass
    return n


def load_object(path):
    try:
        with open(path, encoding='utf-8') as f:
            o = json.load(f)
        return o if isinstance(o, dict) else {}
    except (OSError, ValueError):
        return {}


def self_test():
    failures = []

    def check(label, ok):
        print(('ok   ' if ok else 'FAIL ') + label)
        if not ok:
            failures.append(label)

    first = load_summary(os.path.join(FIXTURES, 'nonterminal-first.json'))
    last = load_summary(os.path.join(FIXTURES, 'terminal-last.json'))
    # The producer's format itself (cli/long_run_segment.php, local run 17.12.2026, three sittings kept).
    check('fixture maps are objects keyed by sitting id', isinstance(first['before'], dict)
          and all(isinstance(k, str) for k in first['before']))
    # The old inline code on these maps: the error of the eight D1 jobs.
    try:
        sum(int(x.get('answered') or 0) for x in (first.get('before') or []))
        old = 'no error'
    except AttributeError as e:
        old = str(e)
    check("the old loop fails as in run 49918437499 ('str' object has no attribute 'get')",
          "'str' object has no attribute 'get'" in old)
    check('first segment: counters 0 → 59 read, map sums agree', answered(first) == (0, 59, []))
    check('first segment: open (a checkpoint), not done', state(first, 0) == 'open')
    row, done = build_row(first, 'd1-x-seg1', '20', 100, 200, 0, 3, {'requests': 9}, {'traces': 5}, '512M')
    check('first segment: row PASS, not done', row['result'] == 'PASS' and row['answered_after'] == 59 and not done)
    check('last segment: done, counters agree', state(last, 0) == 'done' and answered(last)[2] == []
          and build_row(last, 'n', '6', 0, 1, 0, 0, {}, {}, '')[1])
    # As in the eight D1 summaries (audit 17.12.2026): before 0 answers, done false, no problems.
    d1like = {'done': False, 'problems': [], 'before': {'1': {'answered': 0}, '2': {'answered': None}},
              'after': {'1': {'answered': 1500}, '2': {'answered': 1400}}, 'answeredbefore': 0, 'answeredafter': 2900}
    check('D1-like segment 1: open, 0 → 2900', state(d1like, 0) == 'open' and answered(d1like)[:2] == (0, 2900))
    check('an empty map is a list', answered({'before': [], 'after': [], 'answeredbefore': 0,
                                               'answeredafter': 0}) == (0, 0, []))
    bad = dict(d1like, answeredafter=2899)
    check('counter and map disagree: a problem, no checkpoint', state(bad, 0) == 'problem'
          and build_row(bad, 'n', '1', 0, 1, 0, 0, {}, {}, '')[0]['result'] == 'FAIL')
    nocounter = {k: v for k, v in d1like.items() if k != 'answeredafter'}
    check('a missing counter: a problem, the map sum reported', state(nocounter, 0) == 'problem'
          and answered(nocounter)[1] == 2900)
    check('a malformed map: a problem, no exception', state(dict(d1like, after={'1': 'x'}), 0) == 'problem')
    check('a non-numeric answered: a problem', state(dict(d1like, after={'1': {'answered': 'many'}}), 0) == 'problem')
    check('a problem of the producer: problem', state(dict(d1like, problems=['1 sitting(s) failed']), 0) == 'problem')
    check('an exit code without a problem: problem', state(d1like, 1) == 'problem')
    with tempfile.TemporaryDirectory() as d:
        missing = load_summary(os.path.join(d, 'none.json'))
        check('no summary: problem, no exception', state(missing, 0) == 'problem'
              and build_row(missing, 'n', '1', 0, 1, 0, 0, {}, {}, '')[0]['result'] == 'FAIL')
        with open(os.path.join(d, 'list.json'), 'w') as f:
            f.write('[]')
        check('a summary that is not an object: problem', state(load_summary(os.path.join(d, 'list.json')), 0)
              == 'problem')
        # The CLI path the segment script takes: a row appended, "true|false" printed.
        summary = os.path.join(d, 's.json')
        with open(summary, 'w') as f:
            json.dump(d1like, f)
        matrix = os.path.join(d, 'matrix.jsonl')
        code = main(['x', 'row', summary, matrix, 'cell', '20', '10', '20', '0', os.path.join(d, 'no'),
                     os.path.join(d, 'no'), os.path.join(d, 'no')])
        with open(matrix) as f:
            rows = [json.loads(line) for line in f]
        check('CLI row: written, PASS, not done (exit 0)', code == 0 and len(rows) == 1
              and rows[0]['answered_after'] == 2900 and rows[0]['result'] == 'PASS')
    print(f'{len(failures)} failure(s)')
    return 1 if failures else 0


def main(argv):
    if len(argv) > 1 and argv[1] == '--self-test':
        return self_test()
    if len(argv) == 4 and argv[1] == 'state':
        print(state(load_summary(argv[2]), argv[3]))
        return 0
    if len(argv) in (12, 13) and argv[1] == 'row':
        summaryf, matrix, name, workers, start, end, rc, samplesf, reqf, tracesf = argv[2:12]
        weblimit = argv[12] if len(argv) == 13 else ''
        row, done = build_row(load_summary(summaryf), name, workers, start, end, rc, count_samples(samplesf),
                              load_object(reqf), load_object(tracesf), weblimit)
        with open(matrix, 'a', encoding='utf-8') as f:
            f.write(json.dumps(row) + '\n')
        print('true' if done else 'false')
        return 0
    print(__doc__, file=sys.stderr)
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
