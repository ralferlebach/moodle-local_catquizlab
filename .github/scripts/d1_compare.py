#!/usr/bin/env python3
"""D1: each cell's two legs side by side (#183 DoD03 before/after, #177 AK01/DoD02).

    d1_compare.py DIR "CELLS"        DIR: the downloaded artefacts (d1-<db>-<variant>-<answers>/d1/ of the step jobs,
                                     d1-<db>-<variant>-2500-w<W>-seg<N>/d1/ of the segmented cells); CELLS: the plan's
    d1_compare.py --self-test

A cell is DB:VARIANT:ANSWERS:WORKERS; its pair is labbase against release (the lab's optimisation alone) or engprev
against release (the engine's change alone). Per pair and page: n, p50, p95, p99, max of the request time of A and B and
the ratio B/A of the medians with a 95 % bootstrap interval (from the raw requests); the database's time per request
(p50/p95) and the reads per request by page; PHP peak and queries per request; the throughput — oracle answers per
minute of the step, the persisted answers (answered after minus before in a segment) where the segment says them; and
the statement statistics of the step (calls, rows, time, the bytes as the server counts them).

No cause is named here. Exit 1 when a planned cell has no data, or a leg has no pair: never left out, never a PASS.
"""
import csv
import json
import os
import random
import statistics
import sys
import tempfile

PAIRS = {'labbase': 'release', 'engprev': 'release'}


def pct(values, p):
    if not values:
        return None
    v = sorted(values)
    k = (len(v) - 1) * p / 100.0
    lo = int(k)
    hi = min(lo + 1, len(v) - 1)
    return v[lo] + (v[hi] - v[lo]) * (k - lo)


def boot_ratio(a, b, rounds=1000, seed=177):
    """95 % bootstrap interval of median(b)/median(a); None when a side has fewer than 20 values."""
    if len(a) < 20 or len(b) < 20:
        return None
    rnd = random.Random(seed)
    ratios = []
    for _ in range(rounds):
        ma = statistics.median(rnd.choices(a, k=len(a)))
        mb = statistics.median(rnd.choices(b, k=len(b)))
        if ma > 0:
            ratios.append(mb / ma)
    ratios.sort()
    if not ratios:
        return None
    return ratios[int(0.025 * len(ratios))], ratios[int(0.975 * len(ratios)) - 1]


def step_dirs(root, db, variant, answers, workers):
    """(directory, step name) holding the cell's data: the step of a job, or every segment of a chain."""
    out = []
    job = os.path.join(root, f'd1-{db}-{variant}-{answers}', 'd1')
    if os.path.isdir(job):
        out.append((job, f'classic-w{workers}'))
    for seg in range(1, 5):
        d = os.path.join(root, f'd1-{db}-{variant}-{answers}-w{workers}-seg{seg}', 'd1')
        if os.path.isdir(d):
            out.append((d, f'seg{seg}'))
    return [(d, s) for d, s in out if os.path.isfile(os.path.join(d, f'{s}-requests.csv'))]


def leg(root, db, variant, answers, workers):
    parts = step_dirs(root, db, variant, answers, workers)
    if not parts:
        return None
    pages = {}
    seconds = 0
    oracle = 0
    persisted = 0
    sql = {'calls': 0, 'rows': 0, 'total_ms': 0.0, 'bytes': 0}
    results = []
    problems = []
    for d, step in parts:
        with open(os.path.join(d, f'{step}-requests.csv'), encoding='utf-8') as f:
            for r in csv.DictReader(f):
                page = (r.get('wsfunction') or '') or r.get('page') or '?'
                p = pages.setdefault(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
                try:
                    p['ms'].append(float(r['durationms']))
                except (TypeError, ValueError):
                    continue
                for col, key in (('dbms', 'db'), ('dbreads', 'reads'), ('peakmb', 'peak'), ('queries', 'queries')):
                    try:
                        p[key].append(float(r.get(col)))
                    except (TypeError, ValueError):
                        pass
                if r.get('wsfunction') == 'local_catquizlab_oracle_answer':
                    oracle += 1
        # A step directory without its matrix row (a segment that failed before writing it, run 134224899386) is a
        # gap the comparison names, not a FileNotFoundError that hides every other cell.
        rows = 0
        try:
            with open(os.path.join(d, 'matrix.jsonl'), encoding='utf-8') as f:
                for line in f:
                    try:
                        row = json.loads(line)
                    except ValueError:
                        problems.append(f'{os.path.basename(os.path.dirname(d))}: unreadable matrix.jsonl line')
                        continue
                    if row.get('step') == step:
                        rows += 1
                        seconds += int(row.get('seconds') or 0)
                        results.append(row.get('result'))
                        if row.get('kind') == 'segment':
                            persisted += int(row.get('answered_after') or 0) - int(row.get('answered_before') or 0)
        except OSError:
            problems.append(f'{os.path.basename(os.path.dirname(d))}: matrix.jsonl missing')
        else:
            if rows == 0:
                problems.append(f'{os.path.basename(os.path.dirname(d))}: no matrix row for {step}')
        try:
            with open(os.path.join(d, f'{step}-sqlstats.json'), encoding='utf-8') as f:
                st = json.load(f)
            for s in st.get('statements') or []:
                sql['calls'] += int(s.get('calls') or 0)
                sql['rows'] += int(s.get('rows') or s.get('rows_sent') or 0)
                sql['total_ms'] += float(s.get('total_ms') or 0)
                sql['bytes'] += int(s.get('buffer_bytes') or 0)
        except (OSError, ValueError):
            sql = None
    return {'pages': pages, 'seconds': seconds, 'oracle': oracle, 'persisted': persisted, 'sql': sql,
            'results': results, 'problems': problems}


def fmt(values):
    if not values:
        return '-'
    return f"{len(values)}/{pct(values, 50):.0f}/{pct(values, 95):.0f}/{pct(values, 99):.0f}/{max(values):.0f}"


def compare(root, cells):
    lines = []
    missing = []
    wanted = []
    for c in cells.split():
        db, variant, answers, workers = c.split(':')
        wanted.append((db, variant, int(answers), int(workers)))
    done = set()
    for db, variant, answers, workers in wanted:
        if variant == 'release':
            continue
        other = PAIRS.get(variant)
        a = leg(root, db, variant, answers, workers)
        b = leg(root, db, other, answers, workers)
        done.add((db, variant, answers, workers))
        done.add((db, other, answers, workers))
        title = f'{db}, {answers} answers, {workers} workers: {variant} (A) against {other} (B)'
        lines.append('\n== ' + title)
        if (db, other, answers, workers) not in wanted:
            missing.append(f'{db}:{variant}:{answers}:{workers} without its {other} leg in the plan')
        if a is None or b is None:
            missing.append(f'{db}:{answers}:{workers}: ' + ', '.join(n for n, x in ((variant, a), (other, b)) if x is None)
                           + ' without data')
            lines.append('   MISSING data: no comparison')
            continue
        lines.append(f"   steps: A {a['results']}, B {b['results']}")
        for label, x in (('A', a), ('B', b)):
            for problem in x['problems']:
                lines.append(f'   {label}: {problem}')
                missing.append(f'{db}:{answers}:{workers} {label}: {problem}')
        for page in sorted(set(a['pages']) | set(b['pages'])):
            pa = a['pages'].get(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
            pb = b['pages'].get(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
            ratio = ''
            if pa['ms'] and pb['ms'] and pct(pa['ms'], 50):
                ci = boot_ratio(pa['ms'], pb['ms'])
                ratio = f"  median B/A {pct(pb['ms'], 50) / pct(pa['ms'], 50):.2f}"
                ratio += f" [{ci[0]:.2f}, {ci[1]:.2f}]" if ci else ' [n<20: no interval]'
            lines.append(f"   {page[:44]:<44} ms n/p50/p95/p99/max A {fmt(pa['ms']):<24} B {fmt(pb['ms']):<24}{ratio}")
            lines.append(f"   {'':<44} DB ms p50/p95 A {pct(pa['db'], 50) or '-'}/{pct(pa['db'], 95) or '-'}"
                         f" B {pct(pb['db'], 50) or '-'}/{pct(pb['db'], 95) or '-'}; reads p95 A {pct(pa['reads'], 95) or '-'}"
                         f" B {pct(pb['reads'], 95) or '-'}; PHP peak MB max A {max(pa['peak'], default='-')}"
                         f" B {max(pb['peak'], default='-')}; queries p95 A {pct(pa['queries'], 95) or '-'}"
                         f" B {pct(pb['queries'], 95) or '-'}")
        for label, x in (('A', a), ('B', b)):
            rate = 60.0 * x['oracle'] / x['seconds'] if x['seconds'] else None
            lines.append(f"   {label}: {x['seconds']} s, oracle answers {x['oracle']}"
                         f" ({rate:.1f}/min)" if rate is not None else f"   {label}: no step time")
            if x['persisted']:
                lines.append(f"   {label}: answers persisted in the segments {x['persisted']}")
            lines.append(f"   {label}: SQL " + (json.dumps(x['sql']) if x['sql'] is not None else 'statistics missing'))
            if x['sql'] is None:
                missing.append(f'{db}:{answers}:{workers} {label}: SQL statistics missing')
    for db, variant, answers, workers in wanted:
        if (db, variant, answers, workers) not in done:
            missing.append(f'{db}:{variant}:{answers}:{workers} without its other leg in the plan')
    return lines, missing


def self_test():
    cases = failed = 0

    def expect(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    with tempfile.TemporaryDirectory() as root:
        def make(variant, slow):
            d = os.path.join(root, f'd1-pgsql-{variant}-25', 'd1')
            os.makedirs(d, exist_ok=True)
            with open(os.path.join(d, 'classic-w1-requests.csv'), 'w', encoding='utf-8', newline='') as f:
                w = csv.writer(f)
                w.writerow(['unixms', 'page', 'method', 'status', 'durationms', 'peakmb', 'rssmb', 'queries',
                            'connection', 'pid', 'attemptid', 'correlationid', 'wsfunction', 'dbms', 'dbreads',
                            'dbwrites'])
                for i in range(40):
                    w.writerow([i, '/webservice/rest/server.php', 'POST', 200, 30 * slow + i % 5, 9, '', 7, 'normal',
                                1, 1, 'c', 'local_catquizlab_oracle_answer', 3 * slow, 7, 0])
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps({'step': 'classic-w1', 'seconds': 60, 'result': 'PASS'}) + '\n')
            with open(os.path.join(d, 'classic-w1-sqlstats.json'), 'w', encoding='utf-8') as f:
                json.dump({'statements': [{'calls': 10, 'rows': 100 * slow, 'total_ms': 5.0, 'buffer_bytes': 8192}]}, f)

        make('labbase', 3)
        make('release', 1)
        lines, missing = compare(root, 'pgsql:labbase:25:1 pgsql:release:25:1')
        text = '\n'.join(lines)
        expect('a complete pair has no gap', missing == [])
        expect('the median ratio is said with its interval', 'median B/A 0.3' in text and '[' in text)
        expect('the throughput is said', '(40.0/min)' in text)
        lines, missing = compare(root, 'pgsql:labbase:25:1 pgsql:release:25:1 pgsql:labbase:25:5 pgsql:release:25:5')
        expect('a planned cell without data is a gap', any('without data' in m for m in missing))
        lines, missing = compare(root, 'pgsql:release:25:1')
        expect('a release leg without its pair is a gap', any('other leg' in m for m in missing))
        os.remove(os.path.join(root, 'd1-pgsql-release-25', 'd1', 'classic-w1-sqlstats.json'))
        lines, missing = compare(root, 'pgsql:labbase:25:1 pgsql:release:25:1')
        expect('missing SQL statistics are a gap', any('SQL statistics missing' in m for m in missing))
        os.remove(os.path.join(root, 'd1-pgsql-release-25', 'd1', 'matrix.jsonl'))
        try:
            lines, missing = compare(root, 'pgsql:labbase:25:1 pgsql:release:25:1')
            expect('a step without matrix.jsonl is a named gap', any('matrix.jsonl missing' in m for m in missing))
        except OSError:
            expect('a step without matrix.jsonl is a named gap', False)
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


if __name__ == '__main__':
    if sys.argv[1:2] == ['--self-test']:
        sys.exit(self_test())
    if len(sys.argv) != 3:
        print(__doc__)
        sys.exit(2)
    out, gaps = compare(sys.argv[1], sys.argv[2])
    print('D1 paired comparison (A: the variant, B: release)')
    print('\n'.join(out))
    for g in gaps:
        print('GAP ' + g)
    print(f'\n{len(gaps)} gap(s).' if gaps else '\nEvery planned cell measured and paired.')
    sys.exit(1 if gaps else 0)
