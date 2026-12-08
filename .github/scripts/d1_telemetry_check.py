#!/usr/bin/env python3
"""D1: every step of a cell has its whole telemetry, or the job is red (#177 DoD01: no missing samples as PASS).

    d1_telemetry_check.py OUTDIR STEP [STEP ...]          the steps load_matrix.sh or d1-segment.sh played in OUTDIR
    d1_telemetry_check.py --self-test

Per step NAME, from OUTDIR:
  NAME-requests.json   request_report.php --json: requests > 0, no 5xx, no fatal
  NAME-requests.csv    the raw requests (one line per request, header and at least one request)
  NAME-traces.json     trace_report.php --json: engine traces > 0 and the selector's time
  NAME-spans.ndjson    the engine's spans per request (at least one line of JSON)
  NAME-samples.jsonl   load_sampler.php: at least one sample (machine, web server, database)
  NAME-db.json         db_health.php: readable JSON
  NAME-sqlstats.json   d1-db.sh end: statements of the step (rows, time, bytes as the server counts them)
  matrix.jsonl         a row for NAME (load_matrix.sh; d1-segment.sh writes one per segment) whose result is PASS or
                       CAPACITY - FAIL is a red cell; CAPACITY is a measured outcome, said in the comparison
and OUTDIR/../vmstat.txt with at least one line of figures. A missing or empty file is a red step, not a step without
figures.
"""
import json
import os
import sys
import tempfile


def load(path):
    with open(path, encoding='utf-8') as f:
        return json.load(f)


def problems_of(outdir, step):
    out = []

    def need(name, test, what):
        path = os.path.join(outdir, name)
        if not os.path.isfile(path) or os.path.getsize(path) == 0:
            out.append(f'{name}: missing or empty')
            return
        try:
            if not test(path):
                out.append(f'{name}: {what}')
        except (OSError, ValueError, KeyError, TypeError) as e:
            out.append(f'{name}: unreadable ({e.__class__.__name__}: {e})')

    def requests_ok(p):
        r = load(p)
        return int(r.get('requests') or 0) > 0 and int(r.get('http5xx') or 0) == 0 and int(r.get('fatals') or 0) == 0

    def csv_ok(p):
        with open(p, encoding='utf-8') as f:
            return sum(1 for _ in f) >= 2

    def traces_ok(p):
        t = load(p)
        selector = t.get('selector') or (t.get('spans') or {}).get('strategy:select_question')
        return int(t.get('traces') or 0) > 0 and bool(selector)

    def ndjson_ok(p):
        with open(p, encoding='utf-8') as f:
            for line in f:
                if line.strip():
                    json.loads(line)
                    return True
        return False

    def samples_ok(p):
        n = 0
        with open(p, encoding='utf-8') as f:
            for line in f:
                try:
                    json.loads(line)
                    n += 1
                except ValueError:
                    pass
        return n > 0

    def json_ok(p):
        load(p)
        return True

    def sql_ok(p):
        return len(load(p).get('statements') or []) > 0

    need(f'{step}-requests.json', requests_ok, 'no requests, or a 5xx or a fatal')
    need(f'{step}-requests.csv', csv_ok, 'no raw request')
    need(f'{step}-traces.json', traces_ok, 'no engine trace or no selector time')
    need(f'{step}-spans.ndjson', ndjson_ok, 'no span')
    need(f'{step}-samples.jsonl', samples_ok, 'no sample')
    need(f'{step}-db.json', json_ok, 'not JSON')
    need(f'{step}-sqlstats.json', sql_ok, 'no SQL statement statistics')
    row = None
    matrix = os.path.join(outdir, 'matrix.jsonl')
    if os.path.isfile(matrix):
        with open(matrix, encoding='utf-8') as f:
            for line in f:
                try:
                    r = json.loads(line)
                except ValueError:
                    continue
                if r.get('step') == step:
                    row = r
    if row is None:
        out.append(f'matrix.jsonl: no row for {step}')
    else:
        if row.get('result') not in ('PASS', 'CAPACITY'):
            out.append(f"matrix.jsonl: {step} {row.get('result')}: " + '; '.join(row.get('verdict_reasons') or [])[:300])
        if not row.get('samples'):
            out.append(f'matrix.jsonl: {step} without samples')
    return out


def vmstat_ok(outdir):
    path = os.path.join(os.path.dirname(os.path.abspath(outdir)), 'vmstat.txt')
    if not os.path.isfile(path):
        return False
    with open(path, encoding='utf-8') as f:
        return sum(1 for line in f if line.strip()[:1].isdigit()) > 0


def check(outdir, steps):
    problems = []
    if not steps:
        problems.append('no step named')
    for step in steps:
        problems.extend(f'{step}: {p}' for p in problems_of(outdir, step))
    if not vmstat_ok(outdir):
        problems.append('vmstat.txt: missing or without figures')
    return problems


def self_test():
    cases = failed = 0

    def expect(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    with tempfile.TemporaryDirectory() as tmp:
        out = os.path.join(tmp, 'd1')
        os.makedirs(out)

        def write(name, text):
            with open(os.path.join(out, name), 'w', encoding='utf-8') as f:
                f.write(text)

        def complete(step, result='PASS'):
            write(f'{step}-requests.json', json.dumps({'requests': 10, 'http5xx': 0, 'fatals': 0}))
            write(f'{step}-requests.csv', 'time,page,ms\n1,/a,3\n')
            write(f'{step}-traces.json', json.dumps({'traces': 4, 'selector': {'p50': 1}}))
            write(f'{step}-spans.ndjson', '{"span": "x"}\n')
            write(f'{step}-samples.jsonl', '{"cpupercent": 3}\n')
            write(f'{step}-db.json', '{}')
            write(f'{step}-sqlstats.json', json.dumps({'statements': [{'calls': 1}]}))
            with open(os.path.join(out, 'matrix.jsonl'), 'a', encoding='utf-8') as f:
                f.write(json.dumps({'step': step, 'result': result, 'samples': 3}) + '\n')

        with open(os.path.join(tmp, 'vmstat.txt'), 'w', encoding='utf-8') as f:
            f.write('procs ---\n 1  0 0 0\n')
        complete('classic-w1')
        expect('a complete step passes', check(out, ['classic-w1']) == [])
        complete('classic-w5', 'CAPACITY')
        expect('a CAPACITY step passes as a measured outcome', check(out, ['classic-w5']) == [])
        complete('classic-w20', 'FAIL')
        expect('a FAIL step is red', any('FAIL' in p for p in check(out, ['classic-w20'])))
        expect('a step never played is red', len(check(out, ['classic-w30'])) >= 8)
        os.remove(os.path.join(out, 'classic-w1-sqlstats.json'))
        expect('missing SQL statistics are red', any('sqlstats' in p for p in check(out, ['classic-w1'])))
        write('classic-w5-traces.json', json.dumps({'traces': 0}))
        expect('no engine trace is red', any('traces.json' in p for p in check(out, ['classic-w5'])))
        write('classic-w5-traces.json', json.dumps({'traces': 4, 'selector': {'p50': 1}}))
        write('classic-w5-requests.json', json.dumps({'requests': 10, 'http5xx': 2, 'fatals': 0}))
        expect('a 5xx is red', any('requests.json' in p for p in check(out, ['classic-w5'])))
        write('classic-w5-requests.json', json.dumps({'requests': 10, 'http5xx': 0, 'fatals': 0}))
        write('classic-w5-samples.jsonl', 'not json\n')
        expect('a sample file without a sample is red', any('samples' in p for p in check(out, ['classic-w5'])))
        write('classic-w5-samples.jsonl', '{"cpupercent": 3}\n')
        expect('repaired, the step passes again', check(out, ['classic-w5']) == [])
        os.remove(os.path.join(tmp, 'vmstat.txt'))
        expect('no vmstat is red', any('vmstat' in p for p in check(out, ['classic-w5'])))
        expect('no step named is red', check(out, []) != [])
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


if __name__ == '__main__':
    if sys.argv[1:2] == ['--self-test']:
        sys.exit(self_test())
    if len(sys.argv) < 3:
        print(__doc__)
        sys.exit(2)
    found = check(sys.argv[1], sys.argv[2:])
    for p in found:
        print('MISSING ' + p)
    print(f"telemetry: {len(sys.argv) - 2} step(s), {len(found)} problem(s)")
    sys.exit(0 if not found else 1)
