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
"""D1: where the time of a long run goes, from the telemetry a step already wrote (#177 AK01/AK03/DoD02, #183 AK04).

    d1_attribution.py ARTEFACT [ARTEFACT ...] [--json FILE]
    d1_attribution.py --self-test

ARTEFACT: a D1 artefact as its job uploaded it (manifest.json, vmstat.txt, d1/<step>-requests.csv|.json,
<step>-traces.json, <step>-samples.jsonl, <step>-sqlstats.json, segment-N.json). Nothing is measured again; every
figure is computed from those files, and a part a file lacks is said missing, never filled in.

Per step:
  endpoints   request time p50/p95/p99/max per page or web service function, with the database's time, the queries,
              the rows read and PHP's peak per request
  history     the same per answer already given in the sitting (buckets 1–100 … 2001–2500) for the answer path
              (the host's attempt.php and the lab's oracle_answer), the slope per 1000 answers and the ratio of the
              last bucket to the first — the queries and read statements per request are a deterministic measure of
              "bounded independently of the answers given" (#183 AK04), the rows per statement are in "sql"; the time
              also carries the machine's load, which the heartbeat shows:
  control     six equal slices of the step's time: the median of the heartbeat (a request of constant work, the
              machine's own drift), the oracle and attempt.php
  phases      the engine's and the host's spans (traces.json): the largest by total time, and how each grows from the
              first bucket of answers to the last
  outliers    requests above their endpoint's p99: per endpoint, per sitting, and in time — how many overlapped
              an interval in which the machine had no idle CPU (vmstat), against how many requests did at all
  machine     CPU (vmstat: idle ≤ 5 % share, run queue, I/O wait), memory and swap, web processes, database
              connections; PHP's peak against the memory limit (#177 AK03: the resource limits apart)
  integrity   answers persisted (segment summary) against the oracle's answers and the engine's traces, unlinked
              traces, reloads per sitting, the parts of the decomposition not measured (#177 AK03)
  sql         the statements by total time, and those reading many rows per call (a load growing with the history)
Across steps: the pairs labbase against release of the same database and worker count, bucket by bucket.

Interpretation is left to the reader; the report says what the files show and what they do not.
"""

import bisect
import csv
import datetime
import json
import os
import re
import statistics
import sys
import tempfile

BUCKETS = ((1, 100), (101, 250), (251, 625), (626, 1000), (1001, 1500), (1501, 2000), (2001, 2500))
ANSWER_PATH = ('/mod/adaptivequiz/attempt.php', 'local_catquizlab_oracle_answer')
CELL = re.compile(r'(pgsql|mariadb):(labbase|release|engprev):(\d+):(\d+)')


def pct(values, p):
    if not values:
        return None
    v = sorted(values)
    k = (len(v) - 1) * p / 100.0
    lo = int(k)
    hi = min(lo + 1, len(v) - 1)
    return v[lo] + (v[hi] - v[lo]) * (k - lo)


def num(x):
    try:
        return float(x)
    except (TypeError, ValueError):
        return None


def slope(points):
    """Least squares slope of (x, y); None with fewer than 3 points or no spread in x."""
    if len(points) < 3:
        return None
    mx = statistics.fmean(p[0] for p in points)
    my = statistics.fmean(p[1] for p in points)
    sxx = sum((p[0] - mx) ** 2 for p in points)
    if sxx == 0:
        return None
    return sum((p[0] - mx) * (p[1] - my) for p in points) / sxx


def bucket_of(i):
    for lo, hi in BUCKETS:
        if lo <= i <= hi:
            return f'{lo}–{hi}'
    return f'>{BUCKETS[-1][1]}'


def load_json(path):
    try:
        with open(path, encoding='utf-8') as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def endpoint(row):
    ws = row.get('wsfunction') or ''
    if ws:
        return ws
    page = row.get('page') or '?'
    if page.startswith(('/lib/javascript.php', '/theme/', '/lib/requirejs.php')):
        return 'static'
    return page


def vmstat_rows(path):
    """(epoch, run queue, us, sy, id, wa, swpd, free KB) per line of vmstat -t -w."""
    out = []
    try:
        with open(path, encoding='utf-8') as f:
            for line in f:
                parts = line.split()
                if len(parts) < 19 or not parts[0].isdigit():
                    continue
                try:
                    t = datetime.datetime.strptime(parts[-2] + ' ' + parts[-1], '%Y-%m-%d %H:%M:%S')
                except ValueError:
                    continue
                epoch = t.replace(tzinfo=datetime.timezone.utc).timestamp()
                out.append((epoch, int(parts[0]), int(parts[12]), int(parts[13]), int(parts[14]), int(parts[15]),
                            int(parts[2]), int(parts[3])))
    except OSError:
        pass
    return out


def analyse_step(base, d1, step, manifest):
    rep = {'step': step, 'missing': []}
    rows = []
    try:
        with open(os.path.join(d1, f'{step}-requests.csv'), encoding='utf-8') as f:
            rows = list(csv.DictReader(f))
    except OSError:
        rep['missing'].append(f'{step}-requests.csv')
    reqjson = load_json(os.path.join(d1, f'{step}-requests.json')) or {}
    traces = load_json(os.path.join(d1, f'{step}-traces.json'))
    if traces is None:
        rep['missing'].append(f'{step}-traces.json')
    sql = load_json(os.path.join(d1, f'{step}-sqlstats.json'))
    if sql is None:
        rep['missing'].append(f'{step}-sqlstats.json')
    samples = []
    try:
        with open(os.path.join(d1, f'{step}-samples.jsonl'), encoding='utf-8') as f:
            for line in f:
                try:
                    samples.append(json.loads(line))
                except ValueError:
                    pass
    except OSError:
        rep['missing'].append(f'{step}-samples.jsonl')
    vm = vmstat_rows(os.path.join(base, 'vmstat.txt'))
    if not vm:
        rep['missing'].append('vmstat.txt')

    # Endpoints.
    groups = {}
    for r in rows:
        ms = num(r.get('durationms'))
        if ms is None:
            continue
        g = groups.setdefault(endpoint(r), {'ms': [], 'db': [], 'q': [], 'reads': [], 'peak': []})
        g['ms'].append(ms)
        for col, key in (('dbms', 'db'), ('queries', 'q'), ('dbreads', 'reads'), ('peakmb', 'peak')):
            v = num(r.get(col))
            if v is not None:
                g[key].append(v)
    rep['endpoints'] = {
        k: {'n': len(g['ms']), 'p50': pct(g['ms'], 50), 'p95': pct(g['ms'], 95), 'p99': pct(g['ms'], 99),
            'max': max(g['ms']), 'db_p50': pct(g['db'], 50), 'db_p95': pct(g['db'], 95),
            'queries_p50': pct(g['q'], 50), 'queries_p95': pct(g['q'], 95), 'reads_p50': pct(g['reads'], 50),
            'reads_p95': pct(g['reads'], 95), 'peak_p95': pct(g['peak'], 95), 'peak_max': max(g['peak'], default=None)}
        for k, g in sorted(groups.items(), key=lambda kv: -len(kv[1]['ms']))}

    # History: the answer path by answers already given in the sitting.
    seen = {}
    hist = {e: {} for e in ANSWER_PATH}
    points = {e: {'ms': [], 'q': [], 'reads': []} for e in ANSWER_PATH}
    for r in sorted(rows, key=lambda x: num(x.get('unixms')) or 0):
        e = endpoint(r)
        if e not in ANSWER_PATH:
            continue
        if e == ANSWER_PATH[0] and r.get('method') != 'POST':
            continue
        key = (e, r.get('attemptid'))
        seen[key] = seen.get(key, 0) + 1
        i = seen[key]
        b = hist[e].setdefault(bucket_of(i), {'ms': [], 'q': [], 'reads': []})
        for col, k in (('durationms', 'ms'), ('queries', 'q'), ('dbreads', 'reads')):
            v = num(r.get(col))
            if v is not None:
                b[k].append(v)
                points[e][k].append((i, v))
    rep['history'] = {}
    for e in ANSWER_PATH:
        order = [f'{lo}–{hi}' for lo, hi in BUCKETS] + [f'>{BUCKETS[-1][1]}']
        bs = {name: {k: pct(v, 50) for k, v in hist[e][name].items()} | {'n': len(hist[e][name]['ms'])}
              for name in order if name in hist[e]}
        names = list(bs)
        growth = {}
        for k in ('ms', 'q', 'reads'):
            s = slope(points[e][k])
            first = bs[names[0]].get(k) if names else None
            last = bs[names[-1]].get(k) if names else None
            growth[k] = {'per1000': None if s is None else s * 1000,
                         'last_over_first': (last / first) if first and last is not None else None}
        rep['history'][e] = {'buckets': bs, 'growth': growth}

    # Control: the drift of the machine over the step, against the answer path.
    stamped = [(num(r.get('unixms')), endpoint(r), num(r.get('durationms'))) for r in rows]
    stamped = [x for x in stamped if x[0] is not None and x[2] is not None]
    rep['control'] = {}
    if stamped:
        t0 = min(x[0] for x in stamped)
        t1 = max(x[0] for x in stamped)
        width = (t1 - t0) / 6 or 1
        for e in ('local_catquizlab_worker_heartbeat',) + ANSWER_PATH:
            sl = [[] for _ in range(6)]
            for t, ep, ms in stamped:
                if ep == e:
                    sl[min(5, int((t - t0) / width))].append(ms)
            rep['control'][e] = [pct(x, 50) for x in sl]

    # Phases.
    if traces is not None:
        spans = (traces.get('allspans') or {}).get('spans') or {}
        buckets = (traces.get('allspans') or {}).get('buckets') or {}
        bnames = list(buckets)
        total = []
        for name, s in spans.items():
            ms = s.get('ms') or {}
            if ms.get('mean') is None:
                continue
            total.append((ms['mean'] * (ms.get('n') or 0), name, ms))
        total.sort(reverse=True)
        rep['phases'] = []
        for tot, name, ms in total[:16]:
            first = ((buckets.get(bnames[0]) or {}).get('spans') or {}).get(name) if bnames else None
            last = ((buckets.get(bnames[-1]) or {}).get('spans') or {}).get(name) if bnames else None
            rep['phases'].append({'span': name, 'n': ms.get('n'), 'total_s': round(tot / 1000), 'p50': ms.get('p50'),
                                  'p95': ms.get('p95'), 'p99': ms.get('p99'), 'max': ms.get('max'),
                                  'first_bucket_ms': first, 'last_bucket_ms': last,
                                  'buckets': (bnames[0], bnames[-1]) if bnames else None})
        rep['regression'] = (traces.get('allspans') or {}).get('regression')
        dec = traces.get('decomposition') or {}
        rep['decomposition'] = {k: (v.get('status') if isinstance(v, dict) else v) for k, v in dec.items()
                                if k in ('persistence', 'server', 'client', 'verdict')}
        rep['decomposition_missing'] = dec.get('missing') or []
        server = dec.get('server') or {}
        rep['server_split'] = {k: server.get(k) for k in ('durationms', 'dbms', 'lockwaitms', 'lockheldms', 'otherms')
                               if isinstance(server.get(k), dict)}

    # Outliers in time against the machine.
    saturated = [(t, t + 10) for (t, rq, us, sy, idle, wa, swpd, free) in vm if idle <= 5]
    sat_starts = sorted(s for s, _ in saturated)

    def in_saturated(start, end):
        """Whether the request's time [start, end] overlaps an interval of 10 s without idle CPU."""
        k = bisect.bisect_left(sat_starts, start - 10)
        return k < len(sat_starts) and sat_starts[k] <= end

    p99 = {k: v['p99'] for k, v in rep['endpoints'].items()}
    out_by_ep = {}
    out_by_attempt = {}
    out_sat = 0
    all_sat = 0
    n_all = 0
    for r in rows:
        ms = num(r.get('durationms'))
        t = num(r.get('unixms'))
        if ms is None or t is None:
            continue
        sat = in_saturated(t / 1000.0, (t + ms) / 1000.0) if saturated else False
        n_all += 1
        all_sat += 1 if sat else 0
        e = endpoint(r)
        if p99.get(e) is not None and ms > p99[e] and rep['endpoints'][e]['n'] >= 100:
            out_by_ep[e] = out_by_ep.get(e, 0) + 1
            a = r.get('attemptid') or '?'
            out_by_attempt[a] = out_by_attempt.get(a, 0) + 1
            out_sat += 1 if sat else 0
    n_out = sum(out_by_ep.values())
    rep['outliers'] = {'n': n_out, 'by_endpoint': out_by_ep,
                       'top_sittings': sorted(out_by_attempt.items(), key=lambda kv: -kv[1])[:5],
                       'share_in_saturated': (out_sat / n_out) if n_out else None,
                       'share_of_all_in_saturated': (all_sat / n_all) if n_all else None,
                       'synchronous_peaks': (reqjson.get('synchronouspeaks') or {}).get('n')}

    # Machine and limits.
    rep['machine'] = {
        'cpus': manifest.get('cpus'), 'vmstat_samples': len(vm),
        'cpu_saturated_share': (len(saturated) / len(vm)) if vm else None,
        'runqueue_p50': pct([x[1] for x in vm], 50), 'runqueue_max': max((x[1] for x in vm), default=None),
        'iowait_max': max((x[5] for x in vm), default=None), 'swap_used_max_kb': max((x[6] for x in vm), default=None),
        'free_min_kb': min((x[7] for x in vm), default=None),
        'db_connections_max': max((s.get('dbconnections') or 0 for s in samples), default=None),
        'mem_available_min_mb': min((s['memavailablemb'] for s in samples if s.get('memavailablemb')), default=None),
        'web_procs_max': max((s.get('webprocs') or 0 for s in samples), default=None),
        'web_rss_max_mb': max((s.get('webrssmb') or 0 for s in samples), default=None),
        'load1_p50': pct([s['load1'] for s in samples if isinstance(s.get('load1'), (int, float))], 50),
        'php_peak_max_mb': (reqjson.get('peakmb') or {}).get('max'), 'memory_limit': reqjson.get('memorylimit'),
        'rss_max_mb': (reqjson.get('rssmb') or {}).get('max'), 'http5xx': reqjson.get('http5xx'),
        'fatals': reqjson.get('fatals'), 'processes': reqjson.get('processes')}

    # Integrity.
    summary = None
    for name in sorted(os.listdir(d1)):
        if re.fullmatch(r'segment-\d+\.json', name):
            summary = load_json(os.path.join(d1, name))
    oracle = rep['endpoints'].get('local_catquizlab_oracle_answer', {}).get('n')
    integ = {'oracle_answers': oracle, 'requests': reqjson.get('requests'), 'csv_rows': len(rows)}
    if summary is not None:
        integ.update({'answered_before': summary.get('answeredbefore'), 'answered_after': summary.get('answeredafter'),
                      'done': summary.get('done'), 'problems': summary.get('problems')})
    if traces is not None:
        kinds = traces.get('kinds') or {}
        integ.update({'traces': traces.get('traces'), 'kinds': {k: (v or {}).get('n') for k, v in kinds.items()},
                      'links': traces.get('links'), 'unlinked': len(traces.get('unlinked') or []),
                      'reloads_by_sitting': {k: v['kinds']['reload'] for k, v in (traces.get('bysitting') or {}).items()
                                             if (v.get('kinds') or {}).get('reload')}})
    rep['integrity'] = integ

    # SQL.
    if sql is not None:
        st = sql.get('statements') or []
        def brief(s):
            calls = int(s.get('calls') or 0)
            rows_ = int(s.get('rows') or s.get('rows_sent') or 0)
            return {'calls': calls, 'rows': rows_, 'rows_per_call': (rows_ / calls) if calls else None,
                    'total_s': round(float(s.get('total_ms') or 0) / 1000, 1), 'mean_ms': s.get('mean_ms'),
                    'sql': re.sub(r'\s+', ' ', str(s.get('sql') or ''))[:140]}
        rep['sql_by_time'] = [brief(s) for s in sorted(st, key=lambda s: -float(s.get('total_ms') or 0))[:8]]
        rep['sql_history_loads'] = [brief(s) for s in sorted(st, key=lambda s: -int(s.get('rows') or 0))
                                    if int(s.get('calls') or 0) >= 1000
                                    and int(s.get('rows') or 0) / max(1, int(s.get('calls') or 0)) >= 100][:5]
        rep['sql_statements'] = len(st)
    return rep


def analyse(base):
    manifest = load_json(os.path.join(base, 'manifest.json')) or {}
    m = CELL.search(str(manifest.get('job') or '')) or CELL.search(os.path.basename(os.path.abspath(base)))
    d1 = os.path.join(base, 'd1')
    steps = sorted(n[:-len('-requests.csv')] for n in os.listdir(d1) if n.endswith('-requests.csv')) \
        if os.path.isdir(d1) else []
    return {'artefact': os.path.basename(os.path.abspath(base)), 'job': manifest.get('job'),
            'cell': m.group(0) if m else None, 'commit': (manifest.get('catquizlab') or {}).get('commit'),
            'database': manifest.get('database'), 'cpus': manifest.get('cpus'),
            'steps': [analyse_step(base, d1, s, manifest) for s in steps] or [{'missing': ['d1/*-requests.csv']}]}


def f0(x, nd=0):
    return '-' if x is None else (f'{x:.{nd}f}' if isinstance(x, (int, float)) else str(x))


def text(reports):
    out = []
    for r in reports:
        out.append(f"\n=== {r['cell'] or r['artefact']} — artefact {r['artefact']}, commit {str(r['commit'])[:7]}, "
                   f"{r['database']}, {r['cpus']} CPUs")
        for s in r['steps']:
            if s.get('missing'):
                out.append('  MISSING: ' + ', '.join(s['missing']))
            if 'endpoints' not in s:
                continue
            out.append(f"  -- step {s['step']}: endpoints (ms n/p50/p95/p99/max; DB ms p50/p95; queries p50/p95; "
                       f"read statements p50/p95; PHP peak MB p95/max)")
            for k, e in list(s['endpoints'].items())[:8]:
                out.append(f"     {k[:40]:<40} {e['n']:>6}/{f0(e['p50'])}/{f0(e['p95'])}/{f0(e['p99'])}/{f0(e['max'])}"
                           f"; {f0(e['db_p50'])}/{f0(e['db_p95'])}; {f0(e['queries_p50'])}/{f0(e['queries_p95'])}"
                           f"; {f0(e['reads_p50'])}/{f0(e['reads_p95'])}; {f0(e['peak_p95'], 1)}/{f0(e['peak_max'], 1)}")
            out.append('  -- history: the answer path by answers already given (median ms / queries / read statements)')
            for e, h in s['history'].items():
                cells = ', '.join(f"{b} {f0(v.get('ms'))}/{f0(v.get('q'))}/{f0(v.get('reads'))}"
                                  for b, v in h['buckets'].items())
                g = h['growth']
                out.append(f"     {e}: {cells}")
                out.append(f"       per 1000 answers: ms {f0(g['ms']['per1000'], 1)}, queries {f0(g['q']['per1000'], 2)}"
                           f", read statements {f0(g['reads']['per1000'], 1)}; last/first bucket: ms "
                           f"{f0(g['ms']['last_over_first'], 2)}, queries {f0(g['q']['last_over_first'], 2)}, reads "
                           f"{f0(g['reads']['last_over_first'], 2)}")
            if s.get('control'):
                out.append('  -- control: median ms in six equal slices of the step (heartbeat = constant work)')
                for e, v in s['control'].items():
                    ratio = (v[-1] / v[0]) if v and v[0] and v[-1] is not None else None
                    out.append(f"     {e[:40]:<40} " + ' '.join(f0(x) for x in v) + f"   last/first {f0(ratio, 2)}")
            if s.get('phases'):
                b = s['phases'][0]['buckets']
                out.append(f"  -- phases (spans by total time; ms p50/p95/p99/max; mean in bucket {b[0]} → {b[1]})"
                           if b else '  -- phases')
                for p in s['phases']:
                    out.append(f"     {p['span'][:38]:<38} {f0(p['total_s']):>7} s  {f0(p['p50'])}/{f0(p['p95'])}/"
                               f"{f0(p['p99'])}/{f0(p['max'])}  {f0(p['first_bucket_ms'])} → {f0(p['last_bucket_ms'])}")
                ss = s.get('server_split') or {}
                if ss:
                    out.append('     server split (p50/p95/p99 ms): ' + '; '.join(
                        f"{k} {f0(v.get('p50'))}/{f0(v.get('p95'))}/{f0(v.get('p99'))}" for k, v in ss.items()))
                if s.get('decomposition_missing'):
                    out.append('     not measured: ' + ' | '.join(s['decomposition_missing']))
            o = s['outliers']
            out.append(f"  -- outliers above their endpoint's p99: {o['n']} {o['by_endpoint']}; top sittings "
                       f"{o['top_sittings']}; overlapping a CPU-saturated interval {f0(_pc(o['share_in_saturated']))} % "
                       f"(all requests: {f0(_pc(o['share_of_all_in_saturated']))} %); synchronous peaks "
                       f"{o['synchronous_peaks']}")
            m = s['machine']
            out.append(f"  -- machine: {m['cpus']} CPUs, no idle CPU in {f0(_pc(m['cpu_saturated_share']))} % of "
                       f"{m['vmstat_samples']} vmstat samples, run queue p50 {f0(m['runqueue_p50'])} max "
                       f"{f0(m['runqueue_max'])}, I/O wait max {f0(m['iowait_max'])} %, swap max {f0(m['swap_used_max_kb'])}"
                       f" KB, free min {f0(m['free_min_kb'])} KB; DB connections max {f0(m['db_connections_max'])}; "
                       f"web processes {f0(m['web_procs_max'])} ({f0(m['processes'])} PHP-FPM), RSS max "
                       f"{f0(m['web_rss_max_mb'])} MB; PHP peak max {f0(m['php_peak_max_mb'], 1)} MB of "
                       f"{m['memory_limit']}; 5xx {m['http5xx']}, fatals {m['fatals']}")
            i = s['integrity']
            out.append('  -- integrity: ' + json.dumps(i, ensure_ascii=False))
            if s.get('sql_by_time'):
                out.append(f"  -- SQL ({s['sql_statements']} statements) by total time:")
                for q in s['sql_by_time'][:5]:
                    out.append(f"     {f0(q['total_s'], 1):>8} s {q['calls']:>7} calls {f0(q['rows_per_call'], 1):>8} "
                               f"rows/call  {q['sql']}")
                for q in s.get('sql_history_loads') or []:
                    out.append(f"     history load: {q['calls']} calls × {f0(q['rows_per_call'], 0)} rows  {q['sql']}")
    out.extend(pairs_text(reports))
    return '\n'.join(out)


def _pc(x):
    return None if x is None else 100 * x


def pairs_text(reports):
    """labbase against release, same database and workers: the answer path bucket by bucket."""
    by = {}
    for r in reports:
        if not r['cell'] or not r['steps'] or 'history' not in r['steps'][0]:
            continue
        db, variant, answers, workers = r['cell'].split(':')
        by[(db, answers, workers, variant)] = r['steps'][0]
    out = []
    for (db, answers, workers, variant), lab in sorted(by.items()):
        if variant != 'labbase' or (db, answers, workers, 'release') not in by:
            continue
        rel = by[(db, answers, workers, 'release')]
        out.append(f'\n=== pair {db} {answers}/{workers}: labbase (A) against release (B), medians per bucket')
        for e in ANSWER_PATH:
            ha, hb = lab['history'][e]['buckets'], rel['history'][e]['buckets']
            parts = []
            for b in ha:
                if b in hb and ha[b].get('ms') and hb[b].get('ms'):
                    parts.append(f"{b}: ms {f0(hb[b]['ms'] / ha[b]['ms'], 2)}×, read statements "
                                 f"{f0(ha[b].get('reads'))}→{f0(hb[b].get('reads'))}")
            out.append(f'   {e}: ' + '; '.join(parts))
    return out


def self_test():
    cases = failed = 0

    def expect(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    with tempfile.TemporaryDirectory() as root:
        def make(variant, growing):
            base = os.path.join(root, f'd1-pgsql-{variant}-2500-w2-seg1')
            d1 = os.path.join(base, 'd1')
            os.makedirs(d1)
            with open(os.path.join(base, 'manifest.json'), 'w', encoding='utf-8') as f:
                json.dump({'job': f'd1 pgsql:{variant}:2500:2 segment 1', 'cpus': '4',
                           'catquizlab': {'commit': 'c' * 40}, 'database': 'postgres 16'}, f)
            t0 = 1797459600
            with open(os.path.join(base, 'vmstat.txt'), 'w', encoding='utf-8') as f:
                for k in range(0, 4000, 10):
                    ts = datetime.datetime.fromtimestamp(t0 + k, datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S')
                    idle = 0 if 1000 <= k < 1100 else 50
                    f.write(f' 9 0 0 1000 1 1 0 0 0 0 1 1 {100 - idle} 0 {idle} 0 0 0 {ts}\n')
            with open(os.path.join(d1, 'seg1-requests.csv'), 'w', encoding='utf-8', newline='') as f:
                w = csv.writer(f)
                w.writerow(['unixms', 'page', 'method', 'status', 'durationms', 'peakmb', 'rssmb', 'queries',
                            'connection', 'pid', 'attemptid', 'correlationid', 'wsfunction', 'dbms', 'dbreads',
                            'dbwrites'])
                t = t0 * 1000
                for i in range(1, 1201):
                    for a in (1, 2):
                        t += 1000
                        slow = 60000 if (1000 * 1000 <= t - t0 * 1000 < 1100 * 1000 and a == 1) else 0
                        w.writerow([t, '/mod/adaptivequiz/attempt.php', 'POST', 200, 100 + i + slow, 30, 90, 120,
                                    'n', 1, a, 'c', '', 10, 100 + i, 5])
                        reads = 30 + (i if growing else 0)
                        w.writerow([t + 1, '/webservice/rest/server.php', 'POST', 200, 30 + (i // 10 if growing else 0),
                                    4, 50, 38, 'n', 2, a, 'c', 'local_catquizlab_oracle_answer', 5, reads, 1])
            with open(os.path.join(d1, 'seg1-requests.json'), 'w', encoding='utf-8') as f:
                json.dump({'requests': 4800, 'peakmb': {'max': 40}, 'memorylimit': '512M', 'http5xx': 0, 'fatals': 0,
                           'synchronouspeaks': {'n': 3}}, f)
            with open(os.path.join(d1, 'segment-1.json'), 'w', encoding='utf-8') as f:
                json.dump({'answeredbefore': 0, 'answeredafter': 2400, 'done': False, 'problems': []}, f)
            with open(os.path.join(d1, 'seg1-sqlstats.json'), 'w', encoding='utf-8') as f:
                json.dump({'statements': [{'calls': 2400, 'rows': 2400 * 600, 'total_ms': 5000,
                                           'sql': 'SELECT id, slot FROM mdl_question_attempts WHERE questionusageid = $1'}]},
                          f)
            return base

        lab = analyse(make('labbase', True))
        rel = analyse(make('release', False))
        hl = lab['steps'][0]['history']['local_catquizlab_oracle_answer']['growth']
        hr = rel['steps'][0]['history']['local_catquizlab_oracle_answer']['growth']
        expect('a lookup reading the whole history grows with the answers', hl['reads']['per1000'] > 900)
        expect('a bounded lookup reads the same rows at every answer', abs(hr['reads']['per1000']) < 1e-9)
        expect('the cell is read from the manifest', rel['cell'] == 'pgsql:release:2500:2')
        o = rel['steps'][0]['outliers']
        expect('outliers are found above the p99', o['n'] > 0)
        expect('outliers in the saturated interval are said as such',
               o['share_in_saturated'] is not None and o['share_in_saturated'] > o['share_of_all_in_saturated'])
        expect('the machine says its saturated share', 0 < rel['steps'][0]['machine']['cpu_saturated_share'] < 0.1)
        expect('missing telemetry is said', 'seg1-traces.json' in rel['steps'][0]['missing'])
        expect('a history load is named', rel['steps'][0]['sql_history_loads'][0]['rows_per_call'] == 600)
        report = text([lab, rel])
        expect('the pair is compared bucket by bucket', '=== pair pgsql 2500/2' in report and '1001–1500' in report)
        expect('the control slices the step in six', len(rel['steps'][0]['control']['local_catquizlab_oracle_answer']) == 6)
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


def main(argv):
    if argv[1:2] == ['--self-test']:
        return self_test()
    args = [a for a in argv[1:]]
    jsonout = None
    if '--json' in args:
        k = args.index('--json')
        jsonout = args[k + 1]
        del args[k:k + 2]
    if not args:
        print(__doc__)
        return 2
    reports = [analyse(a) for a in args]
    print('D1 attribution from the step telemetry (no new measurement)')
    print(text(reports))
    if jsonout:
        with open(jsonout, 'w', encoding='utf-8') as f:
            json.dump(reports, f, indent=1, ensure_ascii=False)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
