#!/usr/bin/env python3
# This file is part of Moodle - http://moodle.org/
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
# along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

"""The real load comparison of the forecast (#181 DoD06), from what eta_load_compare.sh left in its directory.

Reads the forecast snapshots (eta-probe.jsonl, one every 5 s, each with the experiment's and every run's remaining
time, finish, range, slots and own work), the slot changes (caps.log) and the probe's own summary. Writes report.txt
and report.json:

- every forecast against the actual end of its run and of the experiment (the end read from the snapshots: the first
  one in which the run has nothing left, so to within one snapshot interval);
- by slot phase (the effective slots when the forecast was made): signed and relative error, the share of actual ends
  within the forecast's range;
- the deviation explained or not: the forecast assumes the slots of its moment for the rest of the run. Scaled by the
  slots actually available until the end (time-weighted over the slot changes), the forecast is set against the actual
  end again. Where the scaled error is markedly smaller, the slot change explains the deviation; where it is not, the
  report says so;
- units: a run's remaining calendar time times the slots (or the sittings in play, where more are: the slots were just
  lowered) is never less than its own remaining worker time; that the experiment's remaining time is its last run's the probe itself checks;
- the poll: the page readings beside the snapshots (watch-page.jsonl) counted, and the probe's contradictions.

Exit 1 when there is no forecast to check, a unit is violated, or the probe found a contradiction.
"""

import json
import os
import statistics
import sys


def load_snapshots(path):
    """The snapshots, oldest first."""
    rows = []
    with open(path, encoding='utf-8') as handle:
        for line in handle:
            line = line.strip()
            if line:
                rows.append(json.loads(line))
    rows.sort(key=lambda s: s['at'])
    return rows


def load_caps(path):
    """The slot changes as (time, slots), and the time the play ended (or None)."""
    caps, ended = [], None
    with open(path, encoding='utf-8') as handle:
        for line in handle:
            parts = line.split()
            if len(parts) >= 3 and parts[1] == '-':
                ended = int(parts[0])
            elif len(parts) >= 2:
                caps.append((int(parts[0]), int(parts[1])))
    caps.sort()
    return caps, ended


def slots_at(caps, t):
    """The effective slots set at time t."""
    value = caps[0][1]
    for at, slots in caps:
        if at <= t:
            value = slots
    return value


def mean_slots(caps, a, b):
    """The time-weighted effective slots over [a, b]."""
    if b <= a:
        return slots_at(caps, a)
    points = [a] + [at for at, _ in caps if a < at < b] + [b]
    total = 0.0
    for left, right in zip(points, points[1:]):
        total += slots_at(caps, left) * (right - left)
    return total / (b - a)


def ends_of(snapshots):
    """When each run and the experiment ended: the first snapshot with nothing left after one with something left."""
    ends, last = {}, {}
    for s in snapshots:
        for r in s['runs']:
            busy = r['ownsittings'] > 0 or r['inflight'] > 0
            if busy:
                last[r['runid']] = s['at']
                ends.pop(r['runid'], None)
            elif r['runid'] in last and r['runid'] not in ends:
                ends[r['runid']] = s['at']
    experiment = max(ends.values()) if ends and len(ends) == len({r['runid'] for s in snapshots for r in s['runs']}) \
        else None
    return ends, experiment


def describe(values):
    """Median and the 10th/90th percentile, or None."""
    if not values:
        return None
    values = sorted(values)
    n = len(values)
    return {'n': n, 'median': round(statistics.median(values), 3), 'p10': round(values[int(0.1 * (n - 1))], 3),
            'p90': round(values[int(0.9 * (n - 1))], 3)}


def main():
    if len(sys.argv) < 2:
        print('usage: eta_load_compare.py DIR [PLANNED] [GUARD]', file=sys.stderr)
        return 2
    out = sys.argv[1]
    planned = sys.argv[2] if len(sys.argv) > 2 else '?'
    guard = sys.argv[3] if len(sys.argv) > 3 else '?'
    snapshots = load_snapshots(os.path.join(out, 'eta-probe.jsonl'))
    caps, played = load_caps(os.path.join(out, 'caps.log'))
    try:
        with open(os.path.join(out, 'eta-probe.jsonl.summary.json'), encoding='utf-8') as handle:
            probe = json.load(handle)
    except OSError:
        probe = {'violations': ['the probe wrote no summary']}
    pagereadings = 0
    if os.path.exists(os.path.join(out, 'watch-page.jsonl')):
        with open(os.path.join(out, 'watch-page.jsonl'), encoding='utf-8') as handle:
            pagereadings = sum(1 for line in handle if line.strip())

    ends, experimentend = ends_of(snapshots)
    forecasts, units = [], []
    for s in snapshots:
        slots = float(s['slots']) if s.get('slots') else None
        # Right after the slots were lowered the sittings in play go on: what is played at once is then more than the
        # slots, and a run may end sooner than its work over the slots says. No more than that at once, though.
        atonce = max(slots or 0.0, float(sum(r.get('inflight') or 0 for r in s['runs'])))
        for r in s['runs']:
            if r['ownsittings'] > 0 and r.get('remaining') is not None and r.get('own') is not None and slots:
                if r['remaining'] * atonce + 1 < r['own']:
                    units.append({'at': s['at'], 'runid': r['runid'], 'remaining': r['remaining'], 'slots': slots,
                                  'own': r['own']})
            if r['runid'] not in ends or r.get('remaining') is None or r['ownsittings'] == 0:
                continue
            actual = ends[r['runid']] - s['at']
            if actual <= 0:
                continue
            forecast = r['remaining']
            available = mean_slots(caps, s['at'], ends[r['runid']]) if caps else None
            scaled = forecast * (slots_at(caps, s['at']) / available) if caps and available else forecast
            margin = float(r.get('margin') or 0)
            forecasts.append({
                'at': s['at'], 'runid': r['runid'], 'phase': slots_at(caps, s['at']) if caps else None,
                'slots': s.get('slots'), 'physical': s.get('physical'), 'forecast': forecast, 'actual': actual,
                'error': forecast - actual, 'relerror': abs(forecast - actual) / actual,
                'inside': abs(forecast - actual) <= margin * forecast,
                'available': round(available, 2) if available else None,
                'scaledrelerror': abs(scaled - actual) / actual,
            })

    phases = {}
    for f in forecasts:
        phases.setdefault(f['phase'], []).append(f)
    byphase = {}
    for phase, rows in sorted(phases.items(), key=lambda kv: (kv[0] is None, kv[0])):
        rel = [f['relerror'] for f in rows]
        scaled = [f['scaledrelerror'] for f in rows]
        signed = [f['error'] for f in rows]
        verdict = 'no deviation to explain'
        if statistics.median(rel) > 0.25:
            if statistics.median(scaled) < 0.6 * statistics.median(rel):
                verdict = ('explained by the slot change: the forecast held the slots of its moment, the run had '
                           + 'fewer or more until its end; scaled by the slots it had, the error falls')
            else:
                verdict = 'not explained by the slots: see the runs and the snapshots of this phase'
        byphase[str(phase)] = {
            'forecasts': len(rows), 'signederror_s': describe(signed), 'relerror': describe(rel),
            'scaledrelerror': describe(scaled), 'withinrange': round(sum(1 for f in rows if f['inside']) / len(rows), 3),
            'verdict': verdict,
        }
    byrun = {}
    for f in forecasts:
        byrun.setdefault(str(f['runid']), []).append(f)
    runs = {runid: {'end': ends[int(runid)], 'forecasts': len(rows),
                    'relerror': describe([f['relerror'] for f in rows]),
                    'withinrange': round(sum(1 for f in rows if f['inside']) / len(rows), 3)}
            for runid, rows in byrun.items()}

    report = {
        'planned': planned, 'guard': guard, 'slotchanges': caps, 'played_until': played,
        'snapshots': len(snapshots), 'pagereadings': pagereadings, 'experimentend': experimentend,
        'runends': ends, 'forecasts': len(forecasts), 'byphase': byphase, 'byrun': runs,
        'overall': {'relerror': describe([f['relerror'] for f in forecasts]),
                    'scaledrelerror': describe([f['scaledrelerror'] for f in forecasts]),
                    'withinrange': round(sum(1 for f in forecasts if f['inside']) / len(forecasts), 3)
                    if forecasts else None},
        'units_violated': units, 'probe': probe,
    }
    with open(os.path.join(out, 'report.json'), 'w', encoding='utf-8') as handle:
        json.dump(report, handle, indent=1)

    start = snapshots[0]['at'] if snapshots else 0
    lines = [
        'Real load comparison of the forecast (#181 DoD06)',
        f'planned workers {planned}, population guard {guard}, slot changes '
        + ', '.join(f'+{at - start}s:{slots}' for at, slots in caps),
        f'snapshots {len(snapshots)}, page readings {pagereadings}, runs ended {len(ends)}, experiment end '
        + (f'+{experimentend - start}s' if experimentend else 'not reached'),
        f'forecasts checked against actual ends: {len(forecasts)}',
    ]
    for phase, row in byphase.items():
        lines.append(f'  phase {phase} slots: {row["forecasts"]} forecasts, relative error {row["relerror"]}, '
                     + f'scaled by the slots actually had {row["scaledrelerror"]}, signed error (s) '
                     + f'{row["signederror_s"]}, within range {row["withinrange"]} — {row["verdict"]}')
    for runid, row in runs.items():
        lines.append(f'  run {runid}: ended +{row["end"] - start}s, {row["forecasts"]} forecasts, relative error '
                     + f'{row["relerror"]}, within range {row["withinrange"]}')
    lines.append(f'overall: {report["overall"]}')
    lines.append(f'units violated: {len(units)}' + (f' (first: {units[0]})' if units else ''))
    lines.append(f'probe contradictions: {len(probe.get("violations") or [])}')
    with open(os.path.join(out, 'report.txt'), 'w', encoding='utf-8') as handle:
        handle.write('\n'.join(lines) + '\n')
    print('\n'.join(lines))
    return 1 if not forecasts or units or probe.get('violations') else 0


if __name__ == '__main__':
    sys.exit(main())
