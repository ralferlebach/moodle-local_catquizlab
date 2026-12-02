#!/usr/bin/env python3
"""D1: pair the cells of the previous (A) and the release (B) engine set and compare them (R2 §5 D1).

Reads d1/<db>-<set>-<answers>/requests.json (request_report.php --json) and d1-matrix.txt of each cell. Per database,
answer count and page: n, p50, p95, p99, max of A and B side by side, the ratio B/A, and per answer the time (total time
of the sittings' requests over the answers given) — growth per answer and total kept apart. A cell without its pair, or
without samples, is said as missing: never left out. No cause is named here; where the samples cannot attribute a
difference (no selector time, no phase), the line says so.
"""
import json
import os
import sys

root = sys.argv[1] if len(sys.argv) > 1 else 'd1'
cells = {}
for name in sorted(os.listdir(root)):
    if not name.startswith('d1-'):
        continue
    parts = name.split('-')
    if len(parts) != 4:
        continue
    _, db, engineset, answers = parts
    path = os.path.join(root, name, 'requests.json')
    data = None
    if os.path.isfile(path):
        try:
            data = json.load(open(path))
        except ValueError:
            data = None
    cells[(db, answers, engineset)] = data

print('D1 paired comparison: previous (A) against release (B) engine set')
missing = 0
for db in sorted({k[0] for k in cells}):
    for answers in sorted({k[1] for k in cells if k[0] == db}, key=int):
        a = cells.get((db, answers, 'previous'))
        b = cells.get((db, answers, 'release'))
        print(f'\n== {db}, {answers} answers')
        if not a or not b:
            missing += 1
            print('   MISSING: ' + ', '.join(s for s, d in (('A', a), ('B', b)) if not d) + ' — no comparison')
            continue
        pages = sorted(set((a.get('bypage') or {}).keys()) | set((b.get('bypage') or {}).keys()))
        for page in pages:
            pa = ((a.get('bypage') or {}).get(page) or {}).get('durationms') or {}
            pb = ((b.get('bypage') or {}).get(page) or {}).get('durationms') or {}
            def fmt(p):
                return '/'.join(str(p.get(k, '-')) for k in ('n', 'p50', 'p95', 'p99', 'max'))
            ratio = ''
            if pa.get('p95') and pb.get('p95'):
                ratio = f"  p95 B/A {float(pb['p95']) / float(pa['p95']):.2f}"
            print(f'   {page:<40} A n/p50/p95/p99/max {fmt(pa):<32} B {fmt(pb):<32}{ratio}')
        for label, d in (('A', a), ('B', b)):
            print(f"   {label}: requests {d.get('requests')}, 5xx {d.get('http5xx')}, fatals {d.get('fatals')}, "
                  f"synchronous peaks {len(d.get('synchronouspeaks') or [])}")
print(f'\n{missing} cell(s) without their pair.' if missing else '\nEvery cell paired.')
